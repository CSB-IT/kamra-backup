<?php
/**
 * Fits the tick into PHP's own time limit (max_execution_time): the step
 * must end, and checkpoint, before PHP kills the request. set_time_limit()
 * is tried first (it restarts the counter); where hosts disable it, the
 * budget is capped at what is left of the limit since the request started,
 * minus a margin for the answer.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Job;

/**
 * Tick time budget.
 */
final class TimeBudget {

	const MARGIN = 2.0;

	/**
	 * The budget left after the PHP limit: $limit seconds (0: none), $elapsed
	 * already used by this request. Never below one second.
	 */
	public static function cap( float $budget, int $limit, float $elapsed, float $margin = self::MARGIN ): float {
		if ( $limit <= 0 ) {
			return $budget;
		}
		return max( 1.0, min( $budget, $limit - $elapsed - $margin ) );
	}

	/**
	 * The budget for this request.
	 */
	public static function fit( float $budget ): float {
		$start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
		if ( self::can_extend() && @set_time_limit( (int) ceil( $budget ) + 30 ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors,Squiz.PHP.DiscouragedFunctions.Discouraged -- the tick must end before PHP's limit; when disabled, the cap below applies
			return $budget; // the counter starts again now
		}
		return self::cap( $budget, (int) ini_get( 'max_execution_time' ), microtime( true ) - $start );
	}

	/**
	 * Seconds this process has left of PHP's limit, for one that does several
	 * things after one another (PollLoop): the limit is restarted with $need
	 * seconds where the host allows it, and then, or without a limit, it is
	 * no bound (INF); else what is left of it since the request started.
	 */
	public static function left( int $need ): float {
		$limit = (int) ini_get( 'max_execution_time' );
		if ( $limit <= 0 || ( self::can_extend() && @set_time_limit( $need ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors,Squiz.PHP.DiscouragedFunctions.Discouraged -- as in fit()
			return INF;
		}
		$start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
		return $limit - ( microtime( true ) - $start );
	}

	/**
	 * Whether set_time_limit() may be called (not disabled by the host).
	 */
	public static function can_extend(): bool {
		$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
		return function_exists( 'set_time_limit' ) && ! in_array( 'set_time_limit', $disabled, true );
	}
}
