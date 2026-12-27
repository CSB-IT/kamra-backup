<?php
/**
 * A request that found the stand-in (StandIn) instead of WordPress while a
 * restore switches WordPress core (GitLab #1180).
 *
 * As long as a process holds the tick lock, it is still switching: the
 * request only gets a 503. A free lock with the stand-in in place means
 * that the process died or stopped at an error: this request runs the core
 * step from the recorded state, as the next tick would (Runner, the same
 * phase, the same error rules), and answers 503 too; the next request
 * reaches WordPress. It never goes on into WordPress itself.
 *
 * Nothing of the request is read, so a visitor can cause only what the next
 * tick would do anyway. The answer is always the same text.
 *
 * When the job is not at the core step (finished, canceled, gone), nothing
 * is left to switch, and the site's own wp-settings.php is put back.
 *
 * WordPress-free.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.PHP.NoSilencedErrors -- failures are reported by return value

use KamraBackup\Config;
use KamraBackup\Job\Context;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\Host;
use KamraBackup\Job\Job;
use KamraBackup\Job\PhaseRegistry;
use KamraBackup\Job\Runner;
use KamraBackup\Job\Sapi;
use KamraBackup\Job\TickLock;
use KamraBackup\Job\TimeBudget;
use KamraBackup\Store\Migrations;
use KamraBackup\Store\Store;
use KamraBackup\Wire;

/**
 * A request during the core switch.
 */
final class SwitchRequest {

	/** Seconds between two attempts after an error, so that visitors do not use up the job's attempts at once. */
	const ERROR_PAUSE = 10;

	/**
	 * Answer the request and end it.
	 */
	public static function serve( string $root, string $state_dir ): void {
		if ( ! Sapi::web() ) {
			// WP-CLI, a system cron job, also one that runs php-cgi: often
			// another user or another PHP than the site's, so it only waits
			echo "A restore is switching WordPress to another version; try again in a minute.\n";
			exit( 1 );
		}
		Host::outlive_client();
		self::turn_away( self::run( $root, $state_dir ) );
	}

	/**
	 * End the request with a 503 and the same text each time.
	 *
	 * @param int $retry seconds after which a new request makes sense
	 */
	public static function turn_away( int $retry ): void {
		if ( ! headers_sent() ) {
			http_response_code( 503 );
			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'Cache-Control: no-store' );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'Retry-After: ' . $retry );
		}
		echo "This site is being restored from a backup and is back in a moment. Please try again.\n";
		exit;
	}

	/**
	 * Finish the switch if no other process does. Returns after how many
	 * seconds a new request makes sense.
	 */
	public static function run( string $root, string $state_dir ): int {
		$stand = new StandIn( $root, $state_dir );
		if ( ! $stand->placed() ) {
			return self::stale( $stand );
		}
		$rec = $stand->record();
		if ( null === $rec || ! self::same_dir( (string) $rec['env']['abspath'], $root ) ) {
			// nothing to go by, or a copy of the site made during the
			// switch: its state directory is the original's
			return 60;
		}
		$lock = new TickLock( $state_dir . '/tick.lock' );
		if ( ! $lock->acquire() ) {
			return 5;
		}
		try {
			return $stand->placed() ? self::finish( $stand, $rec, $state_dir ) : self::stale( $stand );
		} catch ( \Throwable $e ) {
			unset( $e ); // the store cannot be opened, or the file not be put back: the next request tries again
			return self::ERROR_PAUSE;
		} finally {
			$lock->release();
		}
	}

	/**
	 * With the lock held: the core step, or the site's own file put back
	 * when there is none.
	 *
	 * @param array{mode:int,mtime:int,excludes:string[],env:array<string,mixed>} $rec
	 */
	private static function finish( StandIn $stand, array $rec, string $state_dir ): int {
		$ctx = new Context(
			Store::open( $state_dir . '/state.sqlite', Migrations::main() ),
			new Config( array( 'excludes' => $rec['excludes'] ) ),
			new RecordedEnv( $rec['env'], $state_dir ),
			static function () {
				throw new \LogicException( 'the core step needs no service' );
			},
			$state_dir . '/tmp'
		);
		$job = $ctx->jobs()->current();
		if ( null === $job || ! FileSwapPhase::at_core_step( $job ) ) {
			$stand->put_back();
			$stand->forget();
			return 1;
		}
		if ( (int) $job->runner( 'errors', 0 ) > 0 && $ctx->now() - $job->updated() < self::ERROR_PAUSE ) {
			return self::ERROR_PAUSE;
		}
		$phases = new PhaseRegistry();
		$phases->add_kind(
			Job::KIND_RESTORE,
			array(
				'files' => static function ( Context $c ) {
					return new FileSwapPhase( $c, true );
				},
			)
		);
		$budget = TimeBudget::fit( (float) Wire::MAX_TICK_BUDGET ); // the step ignores it; this extends PHP's time limit, as a tick does
		( new Runner( $ctx, $phases ) )->run( $job, new Deadline( $budget ) );
		return $stand->placed() ? self::ERROR_PAUSE : 1;
	}

	/**
	 * The file on disk is not the stand-in (any more): PHP ran its cached
	 * copy, so that is dropped.
	 */
	private static function stale( StandIn $stand ): int {
		Opcache::invalidate( $stand->file() );
		return 1;
	}

	private static function same_dir( string $a, string $b ): bool {
		$ra = @realpath( $a );
		$rb = @realpath( $b );
		return rtrim( $a, '/' ) === rtrim( $b, '/' ) || ( false !== $ra && $ra === $rb );
	}
}
