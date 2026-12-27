<?php
/**
 * Runs one tick (WORKER.md "Ticks"): start / continue / status / reset of
 * the job the driver names. The caller holds the TickLock and has verified
 * the request.
 *
 *  - start is idempotent: the job of that id answers its state; another
 *    unfinished job refuses with run_conflict, unless no tick ran it for
 *    STALE_AFTER (the service no longer drives it, #771): that one is
 *    canceled like a reset and replaced, as a finished one is.
 *  - continue runs phases until the budget is spent; an unknown job id
 *    answers idle (the driver starts it again).
 *  - reset cancels the job (temp files removed) and answers idle.
 * A restore killed while it removed its files does not go on
 * (Context::end_tmp).
 *
 * Errors: a Failure fails the job with its code; anything else rolls back
 * to the last checkpoint and is retried by the next tick, up to
 * MAX_CONSECUTIVE_ERRORS in a row. A service that answers busy with a time
 * to wait is no error: the tick answers with that retry_after, for up to
 * MAX_BUSY without progress (GitLab #1175).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Job;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use Throwable;
use KamraBackup\Backup\PreUpdate;
use KamraBackup\Backup\PreUpdateFile;
use KamraBackup\Restore\LinkedDirs;
use KamraBackup\Wire;
use KamraBackup\Wire\Tick;

/**
 * Tick runner.
 */
final class Runner {

	const MAX_CONSECUTIVE_ERRORS = 5;
	/**
	 * Seconds a job waits for a busy service without progress before the
	 * answer counts as an error like any other. Longer than what it waits
	 * for takes (room in the service's five minutes of signed requests, the
	 * worker's read of the staged copy), and well below the 30 minutes
	 * without progress after which the service ends the job.
	 */
	const MAX_BUSY = 900;
	/**
	 * An unfinished job that no tick ran for this long (seconds; 12 hours,
	 * the service's maximum time for a whole backup or restore) is one the
	 * service no longer drives: a start of another job cancels it instead of
	 * refusing with run_conflict (#771). A job the service drives is ticked
	 * every few seconds, at most a few minutes apart (retry_after, retries);
	 * one handed back (the service's shutdown) resumes with its own start,
	 * which this does not affect.
	 */
	const STALE_AFTER = 43200;
	/** The failure message of a backup an automatic update overtook (Failure::UPDATE_STARTED). */
	const OVERTAKEN = 'an automatic update started before this backup finished';

	/** @var Context */
	private $ctx;
	/** @var PhaseRegistry */
	private $registry;

	public function __construct( Context $ctx, PhaseRegistry $registry ) {
		$this->ctx      = $ctx;
		$this->registry = $registry;
	}

	/**
	 * @param array{job_id:string,kind:string,action:string,budget:int} $req decoded TickRequest
	 * @return array<string,mixed> TickResponse
	 * @throws Refusal When another job is running.
	 */
	public function tick( array $req ): array {
		$jobs = $this->ctx->jobs();
		$job  = $jobs->current();
		$id   = $req['job_id'];
		$mine = null !== $job && $job->id() === $id && Job::CANCELED !== $job->state();

		switch ( $req['action'] ) {
			case Wire::TICK_START:
				if ( $mine ) {
					return $job->tick_response();
				}
				if ( null !== $job && ! $job->is_finished() ) {
					if ( ! $this->stale( $job ) ) {
						// the service reads the id from details.job_id, or from
						// the message before 1.1.0 (Wire::RUN_CONFLICT_PREFIX)
						throw new Refusal( Wire::E_RUN_CONFLICT, Wire::RUN_CONFLICT_PREFIX . $job->id(), array( 'job_id' => $job->id() ) );
					}
					$job->cancel( $this->ctx->now() );
					LinkedDirs::clean( $this->ctx, $job );
					$jobs->save( $job );
				}
				$job = Job::create( $id, $req['kind'], $this->registry->phases( $req['kind'] ), $this->ctx->now() );
				$this->ctx->clean_tmp();
				$jobs->save( $job, true );
				return $job->tick_response();

			case Wire::TICK_RESET:
				if ( $mine && ! $job->is_finished() ) {
					$job->cancel( $this->ctx->now() );
					LinkedDirs::clean( $this->ctx, $job );
					$jobs->save( $job );
					$this->ctx->clean_tmp();
				}
				return Tick::response( $id, Wire::TICK_IDLE );

			case Wire::TICK_STATUS:
				return $mine ? $job->tick_response() : Tick::response( $id, Wire::TICK_IDLE );

			default: // continue
				if ( ! $mine ) {
					return Tick::response( $id, Wire::TICK_IDLE );
				}
				if ( ! $job->is_finished() && $this->overtaken( $job ) ) {
					$job->fail( Failure::UPDATE_STARTED, self::OVERTAKEN, $this->ctx->now() );
					$this->ctx->clean_tmp();
					$jobs->save( $job );
					return $job->tick_response();
				}
				if ( ! $job->is_finished() ) {
					$budget = TimeBudget::fit( min( (float) $req['budget'], (float) $this->ctx->config->get( 'tick_budget' ) ) );
					$job    = $this->run( $job, new Deadline( max( 1.0, $budget - 0.5 ) ) );
				}
				return $job->tick_response();
		}
	}

	/**
	 * Run phases until the deadline, checkpointing after each step.
	 */
	public function run( Job $job, Deadline $deadline ): Job {
		$umask = umask( 0077 );
		$store = $this->ctx->store;
		$store->begin();
		try {
			$ended = $this->ctx->ended( $job );
			if ( null !== $ended ) {
				throw $ended;
			}
			while ( ! $job->is_finished() && ! $deadline->expired() ) {
				if ( $this->overtaken( $job ) ) {
					// a tick in flight stops before its next step (the commit
					// among them): the update window began meanwhile
					throw new Failure( Failure::UPDATE_STARTED, self::OVERTAKEN );
				}
				$phase    = $job->phase();
				$complete = $this->registry->create( $job->kind(), $phase, $this->ctx )->step( $job, $deadline );
				if ( $complete ) {
					$job->advance( $this->ctx->now() );
				}
				$this->ctx->checkpoint( $job );
				if ( ! $complete ) {
					break;
				}
			}
			$job->set_runner( 'errors', null );
			$job->set_runner( 'busy', null );
		} catch ( Failure $e ) {
			$job = $this->reload( $job );
			$job->fail( $e->error_code(), $e->getMessage(), $this->ctx->now() );
		} catch ( Throwable $e ) {
			// Work since the last checkpoint is rolled back; the cursor still
			// points at it, so the next tick redoes it.
			$job = $this->reload( $job );
			$job->set_runner( 'last_error', get_class( $e ) . ': ' . $e->getMessage() );
			if ( ! $this->waits( $job, $e ) ) {
				$n = (int) $job->runner( 'errors', 0 ) + 1;
				$job->set_runner( 'errors', $n );
				$job->count( 'tick_errors' );
				if ( $n >= self::MAX_CONSECUTIVE_ERRORS ) {
					$job->fail( Failure::TOO_MANY_ERRORS, $e->getMessage(), $this->ctx->now() );
				}
			}
		}
		if ( $job->is_finished() ) {
			LinkedDirs::clean( $this->ctx, $job );
			$this->ctx->end_tmp( $job );
		}
		$job->touch( $this->ctx->now() );
		$this->ctx->jobs()->save( $job );
		$store->commit();
		if ( $job->is_finished() ) {
			$this->ctx->clean_tmp();
		}
		umask( $umask );
		return $job;
	}

	/**
	 * Whether $e is a busy service the job waits for: noted in the runner's
	 * "busy" {since, work, wait}, whose wait the tick answers as retry_after
	 * (Job::tick_response). The time runs from the first such answer since
	 * the job's last progress; past MAX_BUSY, and for every other error,
	 * the wait is only kept for its start.
	 */
	private function waits( Job $job, Throwable $e ): bool {
		$busy = $job->runner( 'busy' );
		$wait = $e instanceof Transient ? min( Wire::MAX_TICK_RETRY_AFTER, $e->retry_after() ) : 0;
		if ( 0 === $wait ) {
			if ( is_array( $busy ) ) {
				$job->set_runner( 'busy', array( 'wait' => 0 ) + $busy );
			}
			return false;
		}
		$now  = $this->ctx->now();
		$work = $job->counter( 'work' );
		if ( ! is_array( $busy ) || $work !== (int) $busy['work'] ) {
			$busy = array(
				'since' => $now,
				'work'  => $work,
			);
		}
		$over = $now - (int) $busy['since'] >= self::MAX_BUSY;
		$job->set_runner( 'busy', array( 'wait' => $over ? 0 : $wait ) + $busy );
		if ( $over ) {
			return false;
		}
		$job->count( 'tick_waits' );
		return true;
	}

	/**
	 * Whether an automatic update went ahead without waiting any longer for
	 * this backup and the run overlaps its window (Backup\PreUpdate::stops):
	 * the tree is changing under it.
	 */
	private function overtaken( Job $job ): bool {
		if ( Wire::TICK_KIND_BACKUP !== $job->kind() ) {
			return false;
		}
		$file = new PreUpdateFile( $this->ctx->state_file( PreUpdate::FILE ) );
		return PreUpdate::stops( $file->fence(), $job->id(), $job->created(), $this->ctx->now() );
	}

	/**
	 * Whether no tick ran $job for STALE_AFTER: its last checkpoint (Job's
	 * updated, written by every continue) is that old.
	 */
	private function stale( Job $job ): bool {
		return $this->ctx->now() - $job->updated() >= self::STALE_AFTER;
	}

	private function reload( Job $job ): Job {
		$this->ctx->store->rollback();
		$this->ctx->store->begin();
		$fresh = $this->ctx->jobs()->get( $job->id() );
		return null === $fresh ? $job : $fresh;
	}
}
