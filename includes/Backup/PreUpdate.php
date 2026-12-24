<?php
/**
 * A backup before an automatic update (GitLab #115; reworked for #466–#468,
 * docs/PLUGIN.md "Backup before automatic updates"): asks the service for a
 * backup with the trigger pre-update and waits for it within a short bound.
 * It never stops an update: whatever goes wrong (the service refuses or
 * cannot be reached, the backup fails, the wait runs out, the process is
 * killed), the update goes ahead and the outcome is recorded.
 *
 * Safe under wall-clock killers: the request is recorded as pending (job id,
 * when) before the wait, so a run that finds a pending record (the process
 * that wrote it died) asks the backup's state once and goes on without
 * waiting again.
 *
 * The fence: every backup the update waited for and that has not ended when
 * the wait runs out is fenced, {job_id, from, until, created}. A backup this
 * request (or an earlier, interrupted one) created is a "Before an update"
 * backup: it fails at any tick from `from` on, so it never records the
 * updated site under that name (#473). Any other backup (the site's queued
 * one the service answered with) fails only when its run overlaps the
 * update window, from `from` until the end of the update run (close(), at
 * most CAP): one that starts after the update is consistent and goes on. A
 * backup the service answered with that was already running is neither
 * waited for nor fenced; no backup is asked for when there is no time to
 * wait.
 *
 * WordPress-free: the requests, the clock and the sleep are passed in
 * (PreUpdateHook is the glue); the state is a small file in
 * the state directory (PreUpdateFile), written atomically and read by the
 * runner between steps without touching the SQLite store a tick holds.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Backup;

use Throwable;

/**
 * Pre-update backup.
 */
final class PreUpdate {

	/** The state file's name in the state directory. */
	const FILE = 'pre-update.json';

	/** The update types it runs for (pre_auto_update's $type; not translations). */
	const TYPES = array( 'core', 'plugin', 'theme' );
	/** Seconds a finished pre-update backup covers further updates. */
	const COVERS = 900;
	/** Seconds between two questions about the backup. */
	const POLL = 5;
	/** Seconds one request to the service may take. */
	const REQUEST_TIMEOUT = 15;
	/** Seconds a fence lasts at most (an update run that never completes). */
	const CAP = 3600;
	/** Seconds a fence lasts after one item's upgrade (the run's next item may follow). */
	const AFTER_ITEM = 600;
	/** Seconds beyond the wait after which a pending record is stale (#474). */
	const STALE = 3600;

	const PENDING     = 'pending';     // asked for, being waited for (or the waiting process died)
	const DONE        = 'done';        // the backup finished before the update
	const COVERED     = 'covered';     // a pre-update backup finished just before (or the interrupted one's did)
	const FAILED      = 'failed';      // the backup failed or was canceled
	const TIMEOUT     = 'timeout';     // not done within the wait; the update went ahead (fenced: see 'fenced')
	const RUNNING     = 'running';     // the service answered with a backup already running: not waited for
	const SKIPPED     = 'skipped';     // an earlier wait was interrupted; not waited for again
	const NO_TIME     = 'no_time';     // PHP's time limit left no time: nothing asked for
	const UNAVAILABLE = 'unavailable'; // the service refused or could not be reached

	/** @var PreUpdateFile */
	private $file;
	/** @var callable(int):array{job_id:string,created:bool} */
	private $request;
	/** @var callable(string,int):string */
	private $status;
	/** @var callable():float */
	private $now;
	/** @var callable(float):void */
	private $sleep;

	/**
	 * @param callable(int):array{job_id:string,created:bool} $request asks for the backup, within that many seconds (throws on any error)
	 * @param callable(string,int):string                     $status  the job's service state (queued, running, done, failed, canceled), within that many seconds (throws on any error)
	 * @param callable():float                                $now     the clock (seconds)
	 * @param callable(float):void                            $sleep   waits that many seconds
	 */
	public function __construct( PreUpdateFile $file, callable $request, callable $status, callable $now, callable $sleep ) {
		$this->file    = $file;
		$this->request = $request;
		$this->status  = $status;
		$this->now     = $now;
		$this->sleep   = $sleep;
	}

	/**
	 * Back up before the update of $name (a $type), waiting at most $wait
	 * seconds; the recorded outcome.
	 *
	 * @return array<string,mixed> at, type, name, outcome, job_id, created, fenced, waited, error, done_at
	 */
	public function run( string $type, string $name, float $wait ): array {
		$start = (float) call_user_func( $this->now );
		$last  = $this->file->last();
		$rec   = array(
			'at'      => (int) $start,
			'type'    => $type,
			'name'    => substr( $name, 0, 200 ),
			'outcome' => '',
			'job_id'  => '',
			'created' => false,
			'fenced'  => false,
			'waited'  => 0,
			'error'   => '',
			'done_at' => null === $last ? 0 : (int) $last['done_at'],
		);
		if ( null !== $last && self::PENDING === $last['outcome'] ) {
			// the process that waited died (a wall-clock killer): ask once,
			// never block again. The update goes ahead now, so the backup
			// the dead run waited for, if it has not ended, is fenced (#479:
			// created or not; stops() limits a not-created one to the
			// window). A record older than the wait and STALE is stale
			// (#474): its finished backup covers nothing, and an ordinary
			// run follows.
			$stale          = $start - (int) $last['at'] > $wait + self::STALE;
			$rec['job_id']  = (string) $last['job_id'];
			$rec['created'] = ! empty( $last['created'] );
			$state          = $this->state( $rec, $this->timeout( $wait ) );
			$active         = 'queued' === $state || 'running' === $state || '' === $state; // '': unknown, fenced to be safe
			if ( $active ) {
				$this->fence( $rec, $start );
			}
			if ( ! $stale ) {
				if ( 'done' === $state ) {
					$rec['done_at'] = (int) $start;
					return $this->record( $rec, self::COVERED, $start );
				}
				return $this->record( $rec, self::SKIPPED, $start );
			}
			if ( $rec['fenced'] ) {
				return $this->record( $rec, self::SKIPPED, $start ); // fenced: no new request beside it
			}
			$rec['job_id']  = '';
			$rec['created'] = false;
			$rec['error']   = '';
		}
		if ( $rec['done_at'] > 0 && $start - $rec['done_at'] < self::COVERS ) {
			return $this->record( $rec, self::COVERED, $start );
		}
		if ( $wait < 1 ) {
			return $this->record( $rec, self::NO_TIME, $start ); // nothing asked for: no backup would be waited for
		}
		try {
			$acc            = call_user_func( $this->request, $this->timeout( $wait ) );
			$rec['job_id']  = (string) $acc['job_id'];
			$rec['created'] = ! empty( $acc['created'] );
		} catch ( Throwable $e ) {
			$rec['error'] = self::reason( $e );
			return $this->record( $rec, self::UNAVAILABLE, $start );
		}
		if ( ! $rec['created'] ) {
			// the service answered with the site's own backup: one already
			// running is not this update's to wait for or to stop; a state
			// that could not be asked counts as running (#479: never wait
			// for, or fence, a backup that may be someone else's run)
			$state = $this->state( $rec, $this->timeout( $wait - ( (float) call_user_func( $this->now ) - $start ) ) );
			if ( 'running' === $state || '' === $state ) {
				return $this->record( $rec, self::RUNNING, $start );
			}
		}
		$this->record( $rec, self::PENDING, $start ); // before the wait: a killed wait is recognised
		$now = $start;
		while ( $now - $start < $wait ) {
			call_user_func( $this->sleep, min( (float) self::POLL, $wait - ( $now - $start ) ) );
			$now   = (float) call_user_func( $this->now );
			$state = $this->state( $rec, $this->timeout( $wait - ( $now - $start ) ) );
			if ( 'done' === $state ) {
				$rec['error']   = '';
				$rec['done_at'] = (int) $now;
				return $this->record( $rec, self::DONE, $now );
			}
			if ( 'failed' === $state || 'canceled' === $state ) {
				$rec['error'] = $state;
				return $this->record( $rec, self::FAILED, $now );
			}
		}
		// every backup the update waited for (#474): the update goes ahead
		// now and the backup has not ended
		$this->fence( $rec, $now );
		return $this->record( $rec, self::TIMEOUT, $now );
	}

	/**
	 * Fence $rec's job from $now (created: a "Before an update" backup). A
	 * fence of the same job (an earlier run's; this run's request merged
	 * into that still queued job) is widened, never weakened (#478): created
	 * stays created, `from` is the earlier one, `until` the later one, and
	 * the window is open again.
	 *
	 * @param array<string,mixed> $rec
	 */
	private function fence( array &$rec, float $now ): void {
		$rec['fenced'] = true;
		$f             = array(
			'job_id'  => $rec['job_id'],
			'from'    => (int) floor( $now ),
			'until'   => (int) $now + self::CAP,
			'created' => (bool) $rec['created'],
		);
		$old           = $this->file->fence();
		if ( null !== $old && $old['job_id'] === $f['job_id'] ) {
			$f['created'] = $f['created'] || ! empty( $old['created'] );
			$f['from']    = min( $f['from'], (int) $old['from'] );
			$f['until']   = max( $f['until'], (int) $old['until'] );
		}
		$this->file->put_fence( $f );
	}

	/**
	 * The seconds one request may take: REQUEST_TIMEOUT, or less when the
	 * wait has less left (plus 2 s), at least 1 (#476).
	 */
	private function timeout( float $left ): int {
		return max( 1, min( self::REQUEST_TIMEOUT, (int) ceil( $left ) + 2 ) );
	}

	/**
	 * The update run went on (an item was upgraded: the window lasts
	 * AFTER_ITEM more) or completed ($done: the window ends now).
	 */
	public static function close( PreUpdateFile $file, int $now, bool $done ): void {
		$f = $file->fence();
		if ( null === $f || ! empty( $f['closed'] ) || $now < $f['from'] ) {
			return;
		}
		$f['until'] = $done ? min( $f['until'], $now ) : min( $f['from'] + self::CAP, $now + self::AFTER_ITEM );
		if ( $done ) {
			$f['closed'] = true;
		}
		$file->put_fence( $f );
	}

	/**
	 * Whether the fence stops a run of its job ticking at $now: a backup a
	 * pre-update request created at any tick from `from` on (it would record
	 * the updated site as "Before an update", #473); any other backup only
	 * when it also started locally ($job_created) before the window ended
	 * (one that started after the update is consistent and goes on).
	 *
	 * @param array<string,mixed>|null $fence
	 */
	public static function stops( ?array $fence, string $job_id, int $job_created, int $now ): bool {
		if ( null === $fence || '' === $job_id || $fence['job_id'] !== $job_id || $now < (int) $fence['from'] ) {
			return false;
		}
		return ! empty( $fence['created'] ) || $job_created <= (int) $fence['until'];
	}

	/**
	 * The seconds to wait: $wait, within PHP's time limit ($limit seconds,
	 * 0: none; $elapsed of it used). When the limit can be raised
	 * ($can_extend) the caller raises it and the whole wait is allowed;
	 * otherwise at most what leaves the update half of the limit (at least
	 * 10 s).
	 */
	public static function budget( float $wait, int $limit, float $elapsed, bool $can_extend ): float {
		if ( $wait <= 0 ) {
			return 0.0;
		}
		if ( $limit <= 0 || $can_extend ) {
			return $wait;
		}
		return max( 0.0, min( $wait, $limit - $elapsed - max( 10.0, $limit / 2 ) ) );
	}

	/**
	 * The seconds to wait for $want: budget()'s answer, with PHP's time
	 * limit ($limit seconds, 0: none) raised through $raise when it can be
	 * ($can_extend) to the wait and then at least the time the update had
	 * (at least 300 s); when the host refuses the raise, only what fits the
	 * limit. $elapsed answers the seconds of the limit used so far.
	 *
	 * @param callable():float   $elapsed
	 * @param callable(int):bool $raise   set_time_limit()
	 */
	public static function wait( float $want, int $limit, bool $can_extend, callable $elapsed, callable $raise ): float {
		$wait = self::budget( $want, $limit, $elapsed(), $can_extend );
		if ( $limit > 0 && $can_extend && $wait > 0 && ! $raise( (int) ceil( $wait ) + max( $limit, 300 ) ) ) {
			$wait = self::budget( $want, $limit, $elapsed(), false );
		}
		return $wait;
	}

	/**
	 * The job's service state, or '' when it could not be asked (recorded).
	 *
	 * @param array<string,mixed> $rec
	 */
	private function state( array &$rec, int $timeout ): string {
		try {
			return (string) call_user_func( $this->status, $rec['job_id'], $timeout );
		} catch ( Throwable $e ) {
			$rec['error'] = self::reason( $e ); // asked again at the next poll
			return '';
		}
	}

	/**
	 * @param array<string,mixed> $rec
	 * @return array<string,mixed>
	 */
	private function record( array $rec, string $outcome, float $now ): array {
		$rec['outcome'] = $outcome;
		$rec['waited']  = max( 0, (int) round( $now - $rec['at'] ) );
		$this->file->put_last( $rec );
		return $rec;
	}

	private static function reason( Throwable $e ): string {
		return substr( get_class( $e ) . ': ' . $e->getMessage(), 0, 300 );
	}
}
