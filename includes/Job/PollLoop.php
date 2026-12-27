<?php
/**
 * A site that the service cannot reach asks for the steps of its backup or
 * restore and runs them (GitLab #122, docs/PLUGIN.md "Asking for work"): the
 * other half of Rest\TickHandler, for the same Runner.
 *
 *  - One process of the site asks at a time (poll.lock), and a step runs
 *    under the TickLock as a pushed tick does. The service gives a step that
 *    has no answer yet to whoever asks, so these two locks are what keeps
 *    two processes from running the same step side by side.
 *  - The answer to a step is stored before it is sent. A process that is
 *    killed before the store has it has run a step the service gives again,
 *    which the Runner takes up at its last checkpoint; after it, the next
 *    process sends the answer. An answer the service has already is dropped
 *    there.
 *  - run() ends after $seconds, or when PHP's time limit has no room for
 *    another step, and says how things stand; the caller starts the next
 *    process (PollHook), after the lock was released here: that process may
 *    begin before the one that starts it goes on, and would find it held.
 *  - A restore replaces the code and the database under the process that
 *    runs its steps. So each step (the action continue; start, status and
 *    reset replace nothing) runs in a process that was started after the
 *    step before it had ended, and none in one of the command line, whose
 *    opcode cache is not the web server's. The process ends after its step:
 *    see restored().
 *
 * WordPress-free: the client, the runner and the sleep are passed in.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Job;

use Throwable;
use KamraBackup\Protocol\Client;
use KamraBackup\Protocol\Response;
use KamraBackup\Protocol\TransportError;
use KamraBackup\Wire;
use KamraBackup\Wire\Json;
use KamraBackup\Wire\Work;

/**
 * The loop of a site that asks.
 */
final class PollLoop {

	/** Seconds a process of the web server works at most before it hands over to a new one. */
	const SECONDS = 45;
	/**
	 * The same where the web server waits for the process, because PHP
	 * cannot end the request before it (GitLab #1230): a server may stop a
	 * process that sends nothing for 40 seconds (PollHook::seconds).
	 */
	const BRIEF = 25;
	/** Seconds kept free of PHP's limit beside a step's budget. */
	const SPARE = 5;
	/** Seconds a step gets at least when it follows a question or another step in the same process. */
	const LEAST = 10;
	/** Seconds to wait for an answer beyond the time the service may hold the request. */
	const ANSWER = 15;
	/** Seconds between two questions when the service did not hold the first one. */
	const PAUSE = 5;
	/** Seconds without a step after which waiting for the next one is left to the site's next event. */
	const PATIENCE = 600;
	/** Seconds a site waits for its next question at most after failed ones. */
	const MAX_BACKOFF = 3600;
	const DAY         = 86400;

	const LOCKED  = 'locked';  // another process of this site asks already
	const PUSH    = 'push';    // the service sends its ticks itself
	const IDLE    = 'idle';    // no backup or restore of this site
	const WAITING = 'waiting'; // there is one, without a step for this site now
	const GOES_ON = 'goes_on'; // there is or may be a next step: start the next process
	const FAILED  = 'failed';  // the service could not be asked, or refused

	/** @var PollState */
	private $state;
	/** @var TickLock */
	private $lock;
	/** @var TickLock */
	private $tick_lock;
	/** @var callable():Client */
	private $client;
	/** @var callable():Runner */
	private $runner;
	/** @var string */
	private $instance;
	/** @var callable(int):void */
	private $seen;
	/** @var bool */
	private $restores;
	/** @var callable(float):void */
	private $sleep;
	/** @var callable(int):float */
	private $php_left;

	/** @var float when this process was started */
	private $began;
	/** @var int the seconds left for a step when a question is asked */
	private $room = Wire::MAX_TICK_BUDGET;

	/** @var array<string,mixed>|null the answer the service does not have yet */
	private $answer;
	/** @var bool */
	private $restored = false;

	/**
	 * @param TickLock                  $lock      poll.lock: held while this process asks
	 * @param TickLock                  $tick_lock tick.lock, as in TickHandler: held while a step runs
	 * @param callable():Client         $client
	 * @param callable():Runner         $runner    called with $tick_lock held
	 * @param string                    $instance  this installation (Wire\Work::request)
	 * @param callable(int):void        $seen      told the tick version of each step; its failure is ignored
	 * @param bool                      $restores  whether this process may run a restore's steps
	 * @param callable(float):void      $sleep
	 * @param (callable(int):float)|null $php_left  TimeBudget::left()
	 * @param float|null                $began     when this process was started, before it loaded WordPress (null: now)
	 */
	public function __construct( PollState $state, TickLock $lock, TickLock $tick_lock, callable $client, callable $runner, string $instance, callable $seen, bool $restores, callable $sleep, ?callable $php_left = null, ?float $began = null ) {
		$this->state     = $state;
		$this->lock      = $lock;
		$this->tick_lock = $tick_lock;
		$this->client    = $client;
		$this->runner    = $runner;
		$this->instance  = $instance;
		$this->seen      = $seen;
		$this->restores  = $restores;
		$this->sleep     = $sleep;
		$this->php_left  = null === $php_left ? array( TimeBudget::class, 'left' ) : $php_left;
		$this->began     = null === $began ? microtime( true ) : $began;
	}

	/**
	 * Whether run() ran a restore's step, so that this process may hold code
	 * that is no longer the site's: it starts the next process and ends.
	 */
	public function restored(): bool {
		return $this->restored;
	}

	/**
	 * Ask and work for at most $seconds. $patience: end after that many
	 * seconds without a step. $last: only bring the answer and hear who
	 * drives the site; no step is taken (this process can start no other).
	 *
	 * The time counts the longest question the service may hold and the step
	 * that comes with its answer. A short run of a job that is under way
	 * halves what it has between the two; a step that comes at once still
	 * gets its whole budget.
	 *
	 * @return array{outcome:string,steps:int,error:string}
	 */
	public function run( string $via, float $seconds = self::SECONDS, float $patience = INF, bool $last = false ): array {
		if ( ! $this->lock->acquire() ) {
			return self::result( self::LOCKED, 0 );
		}
		$this->room = (int) min( Wire::MAX_TICK_BUDGET, max( self::LEAST, ( $seconds - self::SPARE ) / 2 ) );
		try {
			$this->answer = $this->state->answer(); // read with the lock held: its writer is done
			return $this->ask( $via, microtime( true ) + $seconds, $patience, $last );
		} finally {
			$this->lock->release();
		}
	}

	/**
	 * @return array{outcome:string,steps:int,error:string}
	 */
	private function ask( string $via, float $end, float $patience, bool $last ): array {
		$steps    = 0;
		$failures = 0;
		$active   = microtime( true ); // the last step, or the start
		while ( true ) {
			$left = min( $end - microtime( true ), (float) call_user_func( $this->php_left, Wire::MAX_WORK_WAIT + self::ANSWER + 2 * self::SPARE ) );
			$wait = 0;
			if ( ! $last && $this->state->polls() ) {
				// a short run waits longer for the first step of a job, a
				// start, which needs no time, than for the one after a step
				$room = $this->room < Wire::MAX_TICK_BUDGET && ! $this->under_way() ? 0 : $this->room;
				$wait = (int) max( 0, min( Wire::MAX_WORK_WAIT, floor( $left - $room - self::SPARE ) ) );
			}
			if ( ! $last ) {
				$this->state->hurry_done(); // what was asked for until now, this question covers
			}
			$asked = microtime( true );
			try {
				$r = call_user_func( $this->client )->work( Work::request( $this->instance, $via, $wait, $last, $this->answer ), $wait + self::ANSWER );
				if ( ! $r->ok() ) {
					$again = $this->refused( $r, $end );
					if ( null === $again ) {
						return self::result( self::FAILED, $steps, $r->code() . ( '' === $r->message() ? '' : ': ' . $r->message() ) );
					}
					call_user_func( $this->sleep, (float) $again );
					continue;
				}
				$w = self::decode( $r );
			} catch ( Throwable $e ) {
				// a lost answer costs seconds here, minutes when the next event
				// asks; and a job that is under way outlasts a restart of the
				// service by its chain of processes
				$pause = min( 10.0, 2.0 * ++$failures );
				$retry = $this->state->polls() && ! self::unknown_route( $e );
				if ( $retry && $end - microtime( true ) > $pause + $this->room ) {
					call_user_func( $this->sleep, $pause );
					continue;
				}
				$this->failed( $e );
				return $retry && ! $last && $this->under_way() ? $this->go_on( $steps, $e->getMessage() ) : self::result( self::FAILED, $steps, $e->getMessage() );
			}
			$failures = 0;
			$now      = (int) microtime( true );
			if ( null !== $this->answer ) {
				$this->answer = null;
				$this->state->answer_done();
			}
			if ( '' !== $w['probe'] ) {
				$this->state->announce( $w['probe'], $now ); // the service comes in a few seconds
			}
			$this->state->write(
				array(
					'drive'    => $w['drive'],
					'next'     => $w['next'],
					'next_at'  => $now + $w['next'],
					'asked_at' => $now,
					'failures' => 0,
					'via'      => $via,
					'copy'     => $w['copy'],
				) + ( Wire::DRIVE_PUSH === $w['drive'] ? array( 'unverified' => false ) : array() )
			);
			$this->state->called_done();

			if ( null !== $w['tick'] && ! $last ) {
				$restore  = Wire::TICK_KIND_RESTORE === $w['tick']['request']['kind'];
				$replaces = $restore && Wire::TICK_CONTINUE === $w['tick']['request']['action'];
				if ( $restore && ( ! $this->restores || ( $replaces && ! $this->fresh() ) ) ) {
					return $this->go_on( $steps ); // the service gives the step again to the process that may run it
				}
				if ( $replaces ) {
					$this->restored = true;
					$this->state->write( array( 'restoring' => true ) );
				}
				$this->answer = $this->step( $w['tick'], min( $end - microtime( true ), (float) $w['tick']['request']['budget'] ) );
				$this->state->put_answer( $this->answer ); // first: a write that fails leaves it to this process
				$active = microtime( true );
				$ended  = array( 'ticked_at' => (int) $active );
				if ( $replaces ) {
					$ended['restoring']   = false;
					$ended['restored_at'] = $active;
				}
				$this->state->write( $ended );
				++$steps;
				if ( $replaces || $this->left( $end ) < $this->room + self::SPARE ) {
					return $this->go_on( $steps );
				}
				continue;
			}
			if ( Wire::DRIVE_POLL !== $w['drive'] ) {
				return self::result( self::PUSH, $steps );
			}
			if ( $last ) {
				return self::result( self::WAITING, $steps );
			}
			// No step. The service holds the request while a job runs or waits
			// and answers at once when there is none, which alone may take as
			// long as a short wait where names are looked up slowly.
			$took = microtime( true ) - $asked;
			$held = $w['next'] <= 60 && ( $wait <= 1 || $took > $wait - 1 ); // 30 and 60 are its times for a job (docs/INGEST.md)
			if ( ! $held ) {
				return self::result( self::IDLE, $steps );
			}
			if ( microtime( true ) - $active < $patience && $this->left( $end ) >= $this->room + self::SPARE + 2 ) {
				if ( $wait > 0 && $took < self::PAUSE ) {
					call_user_func( $this->sleep, self::PAUSE - $took );
				}
				continue;
			}
			return $this->under_way() ? $this->go_on( $steps ) : self::result( self::WAITING, $steps );
		}
	}

	/**
	 * Whether this process holds the code that the restore left behind: it
	 * was started after the last step had ended. One that was started while
	 * a step ran may have loaded files of both versions. When a step was
	 * killed, its end is unknown and counts as now.
	 */
	private function fresh(): bool {
		$s   = $this->state->read();
		$now = microtime( true );
		if ( $s['restoring'] ) {
			$this->state->write(
				array(
					'restoring'   => false,
					'restored_at' => $now,
				)
			);
			return false;
		}
		return $this->began >= $s['restored_at'] || $s['restored_at'] > $now; // the last: the clock was set back
	}

	/**
	 * Run a step as the tick route would, and make the answer of what it
	 * would have answered. Never more than $left seconds of budget.
	 *
	 * @param array{id:string,tick_version:int,request:array{job_id:string,kind:string,action:string,budget:int}} $tick
	 * @return array<string,mixed>
	 */
	private function step( array $tick, float $left ): array {
		try {
			call_user_func( $this->seen, $tick['tick_version'] );
		} catch ( Throwable $e ) {
			unset( $e ); // only what wp-admin offers depends on it
		}
		if ( ! $this->tick_lock->acquire() ) {
			return Work::refusal( $tick['id'], Wire::E_BUSY, 'another tick is running', array( 'retry_after' => 5 ) );
		}
		try {
			$req           = $tick['request'];
			$req['budget'] = max( 1, min( $req['budget'], (int) $left ) );
			return Work::answer( $tick['id'], call_user_func( $this->runner )->tick( $req ) );
		} catch ( Refusal $e ) {
			$details = $tick['tick_version'] >= Wire::JOB_ID_TICK_VERSION ? $e->details() : array();
			return Work::refusal( $tick['id'], $e->wire_code(), $e->getMessage(), $details );
		} catch ( Throwable $e ) {
			return Work::refusal( $tick['id'], Wire::E_INTERNAL, 'internal error' );
		} finally {
			$this->tick_lock->release();
		}
	}

	/**
	 * A signed refusal: the seconds after which this process asks again, or
	 * null when it ends (when to ask next is stored).
	 */
	private function refused( Response $r, float $end ): ?int {
		if ( Wire::E_BAD_REQUEST === $r->code() && null !== $this->answer ) {
			// the answer is what it does not take: ask without it, the step
			// is given again
			$this->answer = null;
			$this->state->answer_done();
			return 0;
		}
		if ( Wire::E_INTERNAL === $r->code() ) {
			$this->failed( new TransportError( 'work: ' . $r->code() ) );
			return null;
		}
		$next = self::DAY; // a suspended customer, a disconnected site
		if ( Wire::E_BUSY === $r->code() ) {
			$after = $r->detail( 'retry_after' );
			$after = is_int( $after ) ? max( 1, $after ) : self::PAUSE;
			if ( $after <= 2 * self::PAUSE && $end - microtime( true ) > $after + $this->room ) {
				return $after;
			}
			$next = max( 60, min( self::DAY, $after ) );
		}
		$this->later( $next );
		return null;
	}

	/**
	 * The service was not reached, or something else answered in its place.
	 * A site that asks for its steps tries again after a minute, then two,
	 * four, up to an hour; the daily question of another site waits for the
	 * next day.
	 */
	private function failed( Throwable $e ): void {
		$s = $this->state->read();
		if ( Wire::DRIVE_POLL !== $s['drive'] ) {
			$this->later( self::DAY );
			return;
		}
		$next = min( self::MAX_BACKOFF, 60 * ( 2 ** min( 10, $s['failures'] ) ) );
		if ( self::unknown_route( $e ) ) {
			$next = max( 60, $s['next'] ); // an api of an older version: the usual interval
		}
		$this->later( $next, $s['failures'] + 1 );
	}

	private function later( int $next, int $failures = 0 ): void {
		$now = (int) microtime( true );
		$this->state->write(
			array(
				'next'     => $next,
				'next_at'  => $now + $next,
				'asked_at' => $now,
				'failures' => $failures,
			)
		);
	}

	/**
	 * Whether an api without this route answered: its not_found is unsigned.
	 */
	private static function unknown_route( Throwable $e ): bool {
		return $e instanceof TransportError && 404 === $e->unsigned_status();
	}

	/**
	 * Whether a step ran a short while ago: the job keeps its chain of
	 * processes then, also through a wait of the service or a failure.
	 */
	private function under_way(): bool {
		$ago = (int) microtime( true ) - $this->state->read()['ticked_at'];
		return $ago >= 0 && $ago < self::PATIENCE;
	}

	private function left( float $end ): float {
		return min( $end - microtime( true ), (float) call_user_func( $this->php_left, Wire::MAX_TICK_BUDGET + 2 * self::SPARE ) );
	}

	/**
	 * The next process may ask at once.
	 *
	 * @return array{outcome:string,steps:int,error:string}
	 */
	private function go_on( int $steps, string $error = '' ): array {
		$this->state->write( array( 'next_at' => (int) microtime( true ) ) );
		return self::result( self::GOES_ON, $steps, $error );
	}

	/**
	 * @return array{v:int,drive:string,next:int,tick:array{id:string,tick_version:int,request:array{job_id:string,kind:string,action:string,budget:int}}|null,probe:string,copy:string}
	 * @throws TransportError When the answer is not one to a work request.
	 */
	private static function decode( Response $r ): array {
		try {
			return Work::decode_response( Json::encode( (object) $r->data() ) );
		} catch ( \InvalidArgumentException $e ) {
			throw new TransportError( 'work: malformed answer: ' . $e->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.
		}
	}

	/**
	 * @return array{outcome:string,steps:int,error:string}
	 */
	private static function result( string $outcome, int $steps, string $error = '' ): array {
		return array(
			'outcome' => $outcome,
			'steps'   => $steps,
			'error'   => $error,
		);
	}
}
