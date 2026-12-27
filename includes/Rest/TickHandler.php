<?php
/**
 * The tick endpoint without WordPress (Routes is the glue): verification of
 * the server's signed request and the signed answer (WORKER.md "Ticks").
 *
 *  - The signed path and query are the raw REQUEST_URI split at the first
 *    '?', the method is REQUEST_METHOD; method-override headers are refused
 *    (a proxy or a plugin acting on them would make us run something other
 *    than what was signed). Both /wp-json/... and ?rest_route=... addressing
 *    verify, because whatever the driver sent is what it signed.
 *  - Audience "<site_id>@<Host>", key id "server", timestamp window, and a
 *    single-use nonce recorded in the persistent nonce store, only for a
 *    valid signature. The nonce is consumed before the tick lock is tried,
 *    so a "busy" answer consumes it too (REVIEW-PHASE0 §2 L1).
 *  - Every answer to an authentic request is signed by the site key over
 *    the request nonce: tick responses and errors alike. Failures before the
 *    request is authenticated are answered unsigned, so the site never signs
 *    a nonce of someone it does not know; the driver treats an unsigned
 *    answer as a failure (WORKER.md).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Rest;

use Throwable;
use KamraBackup\Crypto;
use KamraBackup\Job\Refusal;
use KamraBackup\Job\Runner;
use KamraBackup\Job\TickLock;
use KamraBackup\Store\NonceStore;
use KamraBackup\Wire;
use KamraBackup\Wire\Errors;
use KamraBackup\Wire\Json;
use KamraBackup\Wire\Tick;

/**
 * Tick request handling.
 */
final class TickHandler {

	const SERVER_KEY_ID = 'server';
	const MAX_BODY      = 65536;
	const OVERRIDES     = array( 'x-http-method-override', 'x-http-method', 'x-method-override' );

	/** @var callable():(array{site_id:string,secret_key:string,server_pk:string}|null) */
	private $keys;
	/** @var callable():NonceStore */
	private $nonces;
	/** @var TickLock */
	private $lock;
	/** @var callable():Runner */
	private $runner;
	/** @var callable(int,bool):void|null */
	private $seen;

	/**
	 * @param callable():(array{site_id:string,secret_key:string,server_pk:string}|null) $keys   null when not paired
	 * @param callable():NonceStore                                                     $nonces
	 * @param callable():Runner                                                         $runner called with the lock held
	 * @param (callable(int,bool):void)|null                                            $seen   told the tick version of every authentic tick (Tick::service_version; GitLab #124) and whether it says that the site is to ask (Tick::asks); its failure is ignored
	 */
	public function __construct( callable $keys, callable $nonces, TickLock $lock, callable $runner, ?callable $seen = null ) {
		$this->keys   = $keys;
		$this->nonces = $nonces;
		$this->lock   = $lock;
		$this->runner = $runner;
		$this->seen   = $seen;
	}

	/**
	 * @param array<string,string|string[]> $headers
	 * @param string[]                      $changed which of method, request target and Host WordPress's sanitizers changed (Routes::signed_request); named in a signature failure, GitLab #1020
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	public function handle( string $method, string $request_uri, string $host, array $headers, string $body, array $changed = array() ): array {
		try {
			$keys = call_user_func( $this->keys );
		} catch ( Throwable $e ) {
			return self::unsigned( 503, Wire::E_INTERNAL, 'state unavailable' );
		}
		if ( null === $keys ) {
			return self::unsigned( 404, Wire::E_NOT_FOUND, 'site is not paired' );
		}
		$fail = static function ( string $code, string $msg ) {
			return self::unsigned( Errors::status( $code ), $code, $msg );
		};
		foreach ( array_keys( $headers ) as $h ) {
			if ( in_array( str_replace( '_', '-', strtolower( (string) $h ) ), self::OVERRIDES, true ) ) {
				return $fail( Wire::E_BAD_REQUEST, 'method override headers are not accepted' );
			}
		}
		try {
			$env = Crypto::parse_request_envelope( $headers );
		} catch ( \RuntimeException $e ) {
			return $fail( Wire::E_UNAUTHORIZED, 'missing or malformed signature' );
		}
		if ( 'POST' !== $method ) {
			return $fail( Wire::E_BAD_REQUEST, 'POST required' );
		}
		if ( self::SERVER_KEY_ID !== $env['key_id'] ) {
			return $fail( Wire::E_UNAUTHORIZED, 'unknown key id' );
		}
		if ( strlen( $body ) > self::MAX_BODY ) {
			return $fail( Wire::E_LIMIT_EXCEEDED, 'body too large' );
		}
		$q     = strpos( $request_uri, '?' );
		$path  = false === $q ? $request_uri : substr( $request_uri, 0, $q );
		$query = false === $q ? '' : substr( $request_uri, $q + 1 );
		try {
			$store = call_user_func( $this->nonces );
		} catch ( Throwable $e ) {
			return self::unsigned( 503, Wire::E_INTERNAL, 'state unavailable' );
		}
		try {
			Crypto::verify_request(
				$env,
				Crypto::site_audience( $keys['site_id'], $host ),
				$method,
				$path,
				$query,
				$keys['server_pk'],
				static function ( string $key_id, string $n, int $expires ) use ( $store ): bool {
					return $store->use_nonce( $key_id, $n, $expires, time() );
				},
				time(),
				$store->created()
			);
		} catch ( \RuntimeException $e ) {
			// the answer is unsigned, so the service shows only its status;
			// the message is for whoever reads the answer (curl, a proxy log)
			return $fail( Wire::E_UNAUTHORIZED, array() === $changed ? 'request not authentic' : 'request not authentic: ' . implode( ', ', $changed ) . ' changed by sanitizing (a clean_url or sanitize_text_field filter?)' );
		} catch ( Throwable $e ) {
			return self::unsigned( 503, Wire::E_INTERNAL, 'nonce store unavailable' );
		}
		// Authentic from here on: every answer is signed over the nonce.
		$nonce = $env['nonce'];
		if ( ! Crypto::check_body( $body, $env['body_sha256'] ) ) {
			return self::signed( $keys, $nonce, 400, Errors::body( Wire::E_BAD_REQUEST, 'body does not match its hash' ) );
		}
		try {
			$req = Tick::decode_request( $body );
		} catch ( \InvalidArgumentException $e ) {
			return self::signed( $keys, $nonce, 400, Errors::body( Wire::E_BAD_REQUEST, $e->getMessage() ) );
		}
		if ( null !== $this->seen ) {
			try {
				call_user_func( $this->seen, Tick::service_version( $query ), Tick::asks( $query ) );
			} catch ( Throwable $e ) {
				unset( $e ); // only what wp-admin offers depends on it
			}
		}
		if ( ! $this->lock->acquire() ) {
			// Another tick still runs (one the driver stopped waiting for).
			$reply                           = self::signed( $keys, $nonce, 503, Errors::body( Wire::E_BUSY, 'another tick is running', array( 'retry_after' => 5 ) ) );
			$reply['headers']['Retry-After'] = '5';
			return $reply;
		}
		try {
			$res = call_user_func( $this->runner )->tick( $req );
			return self::signed( $keys, $nonce, 200, $res );
		} catch ( Refusal $e ) {
			// details only for a service that decodes them (Refusal)
			$details = Tick::service_version( $query ) >= Wire::JOB_ID_TICK_VERSION ? $e->details() : array();
			return self::signed( $keys, $nonce, Errors::status( $e->wire_code() ), Errors::body( $e->wire_code(), $e->getMessage(), $details ) );
		} catch ( Throwable $e ) {
			return self::signed( $keys, $nonce, 500, Errors::body( Wire::E_INTERNAL, 'internal error' ) );
		} finally {
			$this->lock->release();
		}
	}

	/**
	 * @param array{site_id:string,secret_key:string,server_pk:string} $keys
	 * @param array<string,mixed>                                      $value
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	private static function signed( array $keys, string $nonce, int $status, array $value ): array {
		$body    = Json::encode( $value );
		$headers = Crypto::response_headers( $keys['site_id'], $keys['secret_key'], $nonce, $status, Crypto::body_sha256( $body ) );
		return array(
			'status'  => $status,
			'headers' => array_merge( $headers, self::base_headers() ),
			'body'    => $body,
		);
	}

	/**
	 * @return array{status:int,headers:array<string,string>,body:string}
	 */
	private static function unsigned( int $status, string $code, string $msg ): array {
		return array(
			'status'  => $status,
			'headers' => self::base_headers(),
			'body'    => Json::encode( Errors::body( $code, $msg ) ),
		);
	}

	/**
	 * @return array<string,string>
	 */
	private static function base_headers(): array {
		return array(
			'Content-Type'           => 'application/json',
			'Cache-Control'          => 'no-store',
			'X-Content-Type-Options' => 'nosniff',
		);
	}
}
