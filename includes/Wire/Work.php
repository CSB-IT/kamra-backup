<?php
/**
 * Work requests (Go siteproto/work.go, GitLab #122): a site that the
 * service cannot reach asks for its ticks and brings their answers.
 *
 * The service decodes a request strictly and knows the versions up to its
 * own (the v of its answers): a later member of the request goes only to a
 * service that has named the version it came with. Members of the answer
 * that this plugin does not know are ignored.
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
 * Work request codec.
 */
final class Work {

	/**
	 * Body of a work request (Go siteproto.WorkRequest) in wire key order.
	 * $wait: the seconds the service may hold the request while a job of
	 * this site is live. $last: this process ends and can start no other, so
	 * it takes no tick (then $wait is 0). $answer: what answer() or refusal()
	 * made for the last tick, null without one.
	 *
	 * @param array<string,mixed>|null $answer
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException When a field violates the protocol.
	 */
	public static function request( string $instance, string $via, int $wait = 0, bool $last = false, ?array $answer = null ): array {
		if ( ! Ids::is_hex32( $instance ) ) {
			throw new InvalidArgumentException( 'invalid instance' );
		}
		if ( ! in_array( $via, Wire::WORK_VIAS, true ) ) {
			throw new InvalidArgumentException( 'unknown via' );
		}
		if ( $wait < 0 || $wait > Wire::MAX_WORK_WAIT || ( $last && 0 !== $wait ) ) {
			throw new InvalidArgumentException( 'wait must be 0..' . Wire::MAX_WORK_WAIT . ' seconds, and 0 with last' );
		}
		$r = array(
			'v'        => Wire::WORK_VERSION,
			'instance' => $instance,
			'via'      => $via,
			'wait'     => $wait,
			'last'     => $last,
		);
		if ( null !== $answer ) {
			$r['answer'] = $answer;
		}
		return $r;
	}

	/**
	 * The answer to tick $tick (Go siteproto.WorkAnswer): what the tick
	 * route would have answered with 200, made by Tick::response().
	 *
	 * @param array<string,mixed> $response
	 * @return array{tick:string,response:array<string,mixed>}
	 * @throws InvalidArgumentException When a field violates the protocol.
	 */
	public static function answer( string $tick, array $response ): array {
		self::check_tick_id( $tick );
		Json::check_keys( $response, array( 'job_id', 'state', 'phase', 'progress', 'error_code', 'message', 'retry_after' ) );
		$f = $response + array(
			'job_id'      => '',
			'state'       => '',
			'phase'       => '',
			'progress'    => null,
			'error_code'  => '',
			'message'     => '',
			'retry_after' => 0,
		);
		foreach ( array( 'job_id', 'state', 'phase', 'error_code', 'message' ) as $k ) {
			if ( ! is_string( $f[ $k ] ) ) {
				throw new InvalidArgumentException( "{$k} must be a string" );
			}
		}
		if ( ! is_int( $f['retry_after'] ) ) {
			throw new InvalidArgumentException( 'retry_after must be an integer' );
		}
		return array(
			'tick'     => $tick,
			'response' => Tick::response( $f['job_id'], $f['state'], $f['phase'], $f['progress'], $f['error_code'], $f['message'], $f['retry_after'] ),
		);
	}

	/**
	 * The refusal of tick $tick (Go siteproto.WorkAnswer.Error): what the
	 * tick route would have answered with an error status. Of $details only
	 * retry_after and job_id belong to a tick; job_id only for a tick_version
	 * from Wire::JOB_ID_TICK_VERSION on. The message is for people and comes
	 * from anywhere, so it is made to fit instead of refused.
	 *
	 * @param array<string,mixed> $details
	 * @return array{tick:string,error:array<string,mixed>}
	 * @throws InvalidArgumentException When a field violates the protocol.
	 */
	public static function refusal( string $tick, string $code, string $message, array $details = array() ): array {
		self::check_tick_id( $tick );
		if ( ! Ids::is_code( $code ) ) {
			throw new InvalidArgumentException( 'invalid error code' );
		}
		Json::check_keys( $details, array( 'retry_after', 'job_id' ) );
		if ( isset( $details['retry_after'] ) && ( ! is_int( $details['retry_after'] ) || $details['retry_after'] < 0 || $details['retry_after'] > Wire::MAX_TICK_RETRY_AFTER ) ) {
			throw new InvalidArgumentException( 'retry_after must be 0..' . Wire::MAX_TICK_RETRY_AFTER );
		}
		if ( isset( $details['job_id'] ) && ( ! is_string( $details['job_id'] ) || ! Ids::is_run_id( $details['job_id'] ) ) ) {
			throw new InvalidArgumentException( 'invalid job_id' );
		}
		return array(
			'tick'  => $tick,
			'error' => Errors::body( $code, self::message( $message ), $details ),
		);
	}

	/**
	 * Decode the answer to a work request (Go siteproto.WorkResponse). Keys
	 * it does not know are ignored; the tick's request is decoded as a pushed
	 * tick's body. tick is null, probe and copy '' when absent, and copy '' for
	 * a value of a later service.
	 *
	 * @return array{v:int,drive:string,next:int,tick:array{id:string,tick_version:int,request:array{job_id:string,kind:string,action:string,budget:int}}|null,probe:string,copy:string}
	 * @throws InvalidArgumentException When the answer violates the protocol.
	 */
	public static function decode_response( string $json ): array {
		$v = Json::decode( $json );
		if ( ! is_array( $v ) || '{' !== substr( ltrim( $json ), 0, 1 ) ) {
			throw new InvalidArgumentException( 'JSON object expected' );
		}
		self::check_int( $v, 'v', Wire::MAX_VERSION );
		self::check_int( $v, 'next', Wire::MAX_WORK_NEXT );
		if ( ! isset( $v['drive'] ) || ! in_array( $v['drive'], Wire::DRIVES, true ) ) {
			throw new InvalidArgumentException( 'unknown drive' );
		}
		$probe = array_key_exists( 'probe', $v ) ? $v['probe'] : '';
		if ( ! is_string( $probe ) || ( '' !== $probe && ! Ids::is_challenge( $probe ) ) ) {
			throw new InvalidArgumentException( 'invalid probe' );
		}
		return array(
			'v'     => $v['v'],
			'drive' => $v['drive'],
			'next'  => $v['next'],
			'tick'  => array_key_exists( 'tick', $v ) ? self::decode_tick( $v['tick'] ) : null,
			'probe' => $probe,
			'copy'  => isset( $v['copy'] ) && in_array( $v['copy'], array( Wire::COPY_DRIVEN, Wire::COPY_OTHER ), true ) ? $v['copy'] : '',
		);
	}

	/**
	 * The tick of an answer (Go siteproto.WorkTick).
	 *
	 * @param mixed $t
	 * @return array{id:string,tick_version:int,request:array{job_id:string,kind:string,action:string,budget:int}}
	 * @throws InvalidArgumentException When the tick violates the protocol.
	 */
	private static function decode_tick( $t ): array {
		if ( ! is_array( $t ) || ! isset( $t['id'], $t['request'] ) || ! is_string( $t['id'] ) || ! is_array( $t['request'] ) ) {
			throw new InvalidArgumentException( 'a tick needs an id and a request' );
		}
		self::check_tick_id( $t['id'] );
		self::check_int( $t, 'tick_version', Wire::MAX_VERSION );
		return array(
			'id'           => $t['id'],
			'tick_version' => $t['tick_version'],
			'request'      => Tick::decode_request( Json::encode( (object) $t['request'] ) ),
		);
	}

	private static function check_tick_id( string $id ): void {
		if ( ! Ids::is_hex32( $id ) ) {
			throw new InvalidArgumentException( 'invalid tick id' );
		}
	}

	/**
	 * @param array<mixed> $v
	 * @throws InvalidArgumentException Unless $v[$k] is an integer 1..$max.
	 */
	private static function check_int( array $v, string $k, int $max ): void {
		if ( ! isset( $v[ $k ] ) || ! is_int( $v[ $k ] ) || $v[ $k ] < 1 || $v[ $k ] > $max ) {
			throw new InvalidArgumentException( "{$k} must be an integer 1..{$max}" );
		}
	}

	/**
	 * A message under the rules of a tick's (Go tickText): UTF-8 without
	 * control characters, cut at MAX_TICK_MESSAGE_BYTES.
	 */
	private static function message( string $s ): string {
		if ( ! Text::is_utf8( $s ) ) {
			$s = (string) preg_replace( '/[^\x20-\x7e]/', '?', $s );
		}
		return Text::cut_utf8( (string) preg_replace( '/[\x00-\x1f\x7f]|\xc2[\x80-\x9f]/', ' ', $s ), Wire::MAX_TICK_MESSAGE_BYTES );
	}
}
