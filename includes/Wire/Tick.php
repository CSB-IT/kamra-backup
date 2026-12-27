<?php
/**
 * Ticks (Go siteproto/tick.go): the request the service sends and the
 * answer this site gives.
 *
 * Plain PHP 7.4, no WordPress dependency; checked against Go's vectors by
 * tests/vectors-test.php.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Wire;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use InvalidArgumentException;
use KamraBackup\Wire;

/**
 * Tick codec.
 */
final class Tick {

	/**
	 * Decode and validate a tick request body (Go siteproto.TickRequest):
	 * exactly the keys job_id, kind, action and budget; job_id a run id,
	 * kind "backup" or "restore", a known action, budget an integer 1..MAX_TICK_BUDGET.
	 * The caller has verified the request signature and the body hash.
	 *
	 * @return array{job_id:string,kind:string,action:string,budget:int}
	 * @throws InvalidArgumentException When the request violates the protocol.
	 */
	public static function decode_request( string $json ): array {
		$v = Json::decode_object( $json, array( 'job_id', 'kind', 'action', 'budget' ) );
		foreach ( array( 'job_id', 'kind', 'action', 'budget' ) as $k ) {
			if ( ! array_key_exists( $k, $v ) ) {
				throw new InvalidArgumentException( "tick request needs {$k}" );
			}
		}
		if ( ! is_string( $v['job_id'] ) || ! Ids::is_run_id( $v['job_id'] ) ) {
			throw new InvalidArgumentException( 'invalid job_id' );
		}
		if ( ! is_string( $v['kind'] ) || ! in_array( $v['kind'], Wire::TICK_KINDS, true ) ) {
			throw new InvalidArgumentException( 'unknown job kind' );
		}
		if ( ! is_string( $v['action'] ) || ! in_array( $v['action'], Wire::TICK_ACTIONS, true ) ) {
			throw new InvalidArgumentException( 'unknown action' );
		}
		if ( ! is_int( $v['budget'] ) || $v['budget'] < 1 || $v['budget'] > Wire::MAX_TICK_BUDGET ) {
			throw new InvalidArgumentException( 'budget must be an integer 1..' . Wire::MAX_TICK_BUDGET );
		}
		return array(
			'job_id' => $v['job_id'],
			'kind'   => $v['kind'],
			'action' => $v['action'],
			'budget' => $v['budget'],
		);
	}

	/**
	 * The tick version a raw (signed) tick query names (Go
	 * siteproto.TickServiceVersion): the value of the first tick_version
	 * parameter when it is 1..3 decimal digits, else 0 (a service before
	 * 1.1.0, which sends TICK_QUERY). It says which additions to the tick
	 * answers the service decodes (Wire::TICK_VERSION).
	 */
	public static function service_version( string $query ): int {
		$prefix = Wire::TICK_VERSION_PARAM . '=';
		foreach ( explode( '&', $query ) as $kv ) {
			if ( 0 !== strncmp( $kv, $prefix, strlen( $prefix ) ) ) {
				continue;
			}
			$v = (string) substr( $kv, strlen( $prefix ) );
			return 1 === preg_match( '/^[0-9]{1,3}$/D', $v ) ? (int) $v : 0;
		}
		return 0;
	}

	/**
	 * Whether a raw (signed) tick query says that the site is to ask for its
	 * steps from now on (Go siteproto.TickAskParam, GitLab #122).
	 */
	public static function asks( string $query ): bool {
		return in_array( Wire::TICK_ASK_PARAM . '=1', explode( '&', $query ), true );
	}

	/**
	 * Tick response body (Go siteproto.TickResponse) in wire key order;
	 * empty optional fields are omitted. $progress is null or
	 * array('done' => int, 'total' => int) with total 0 meaning unknown.
	 * $error_code is required with state failed and allowed only then.
	 * $retry_after (seconds, only with state running) asks the driver to
	 * wait before the next tick (a restore waiting for the administrator).
	 *
	 * @param array{done:int,total:int}|null $progress
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException When a field violates the protocol.
	 */
	public static function response( string $job_id, string $state, string $phase = '', $progress = null, string $error_code = '', string $message = '', int $retry_after = 0 ): array {
		if ( ! Ids::is_run_id( $job_id ) ) {
			throw new InvalidArgumentException( 'invalid job_id' );
		}
		if ( ! in_array( $state, Wire::TICK_STATES, true ) ) {
			throw new InvalidArgumentException( 'unknown tick state' );
		}
		if ( '' !== $phase && 1 !== preg_match( '/^[a-z0-9_]{1,32}$/D', $phase ) ) {
			throw new InvalidArgumentException( 'invalid phase' );
		}
		if ( ( Wire::TICK_FAILED === $state ) !== ( '' !== $error_code )
			|| ( '' !== $error_code && ! Ids::is_code( $error_code ) ) ) {
			throw new InvalidArgumentException( 'error_code is required with state failed (1..64 of [a-z0-9_]) and allowed only then' );
		}
		if ( strlen( $message ) > Wire::MAX_TICK_MESSAGE_BYTES || ! Text::is_utf8( $message )
			|| 1 === preg_match( '/[\x00-\x1f\x7f]|\xc2[\x80-\x9f]/', $message ) ) {
			throw new InvalidArgumentException( 'invalid message' );
		}
		$r = array(
			'job_id' => $job_id,
			'state'  => $state,
		);
		if ( '' !== $phase ) {
			$r['phase'] = $phase;
		}
		if ( null !== $progress ) {
			if ( ! is_array( $progress ) || array( 'done', 'total' ) !== array_keys( $progress )
				|| ! is_int( $progress['done'] ) || ! is_int( $progress['total'] ) || $progress['done'] < 0 || $progress['total'] < 0
				|| ( $progress['total'] > 0 && $progress['done'] > $progress['total'] ) ) {
				throw new InvalidArgumentException( 'progress must be array(done, total) with 0 <= done <= total (total 0: unknown)' );
			}
			$r['progress'] = $progress;
		}
		if ( '' !== $error_code ) {
			$r['error_code'] = $error_code;
		}
		if ( '' !== $message ) {
			$r['message'] = $message;
		}
		if ( 0 !== $retry_after ) {
			if ( Wire::TICK_RUNNING !== $state || $retry_after < 1 || $retry_after > Wire::MAX_TICK_RETRY_AFTER ) {
				throw new InvalidArgumentException( 'retry_after must be 1..' . Wire::MAX_TICK_RETRY_AFTER . ' and only with state running' );
			}
			$r['retry_after'] = $retry_after;
		}
		return $r;
	}
}
