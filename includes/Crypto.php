<?php
/**
 * The signed envelope of the site protocol: the PHP mirror of Go
 * internal/siteproto (sign.go). Canonical strings and signatures are checked
 * byte for byte against internal/siteproto/testdata/vectors.json by
 * tests/vectors-test.php.
 *
 * Requests carry X-Wpk-Key-Id, X-Wpk-Timestamp, X-Wpk-Nonce (exactly 32
 * lowercase hex), X-Wpk-Content-Sha256 and X-Wpk-Signature (base64 Ed25519
 * over canonical_request()). The signed string names the signer's key id and
 * its audience: "server"
 * for requests to the wpKamra server, "<site_id>@<host>" for ticks sent to
 * this site, so a tick captured at one site never verifies at another.
 * The server signs its answers to this site over canonical_bound_response()
 * (WPK3), which names the digest of the whole request (request_digest()):
 * every request to the server asks for it (HEADER_RESPONSE_VERSION), and an
 * answer of any other form is refused, so an answer the server made for
 * another site's request with the same nonce never fits ours (#570). This
 * site signs its own answers to ticks over canonical_response(), bound to
 * the request nonce.
 *
 * Plain PHP 7.4, no WordPress dependency. Uses the sodium_* functions:
 * ext-sodium, or the sodium_compat polyfill WordPress bundles.
 *
 * @package KamraBackup
 */

namespace KamraBackup;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use InvalidArgumentException;
use KamraBackup\Wire\Ids;
use RuntimeException;

/**
 * Ed25519 request/response signatures.
 */
final class Crypto {

	const AUDIENCE_SERVER = 'server';
	const MAX_SKEW        = 300;
	const MAX_FUTURE_SKEW = 30;
	const NONCE_HEX_LEN   = 32;
	const MAX_KEY_ID_LEN  = 128;

	const HEADER_KEY_ID    = 'X-Wpk-Key-Id';
	const HEADER_TIMESTAMP = 'X-Wpk-Timestamp';
	const HEADER_NONCE     = 'X-Wpk-Nonce';
	const HEADER_BODY_SHA  = 'X-Wpk-Content-Sha256';
	const HEADER_SIGNATURE = 'X-Wpk-Signature';

	/** Asks the server for WPK3 answers (value RESPONSE_VERSION_BOUND). */
	const HEADER_RESPONSE_VERSION = 'X-Wpk-Response-Version';
	const RESPONSE_VERSION_BOUND  = '3';

	const PREFIX_REQUEST        = 'WPK2-REQ';
	const PREFIX_RESPONSE       = 'WPK2-RESP';
	const PREFIX_PAIR           = 'WPK2-PAIR';
	const PREFIX_BOUND_RESPONSE = 'WPK3-RESP';

	// ---------------------------------------------------------------------
	// Canonical strings

	/**
	 * Audience of a request sent to a site: site id and lowercased Host.
	 */
	public static function site_audience( string $site_id, string $host ): string {
		return $site_id . '@' . strtolower( $host );
	}

	/**
	 * The string signed for a request by $key_id. $path is the escaped path
	 * as sent, $query the raw query string as sent ('' when there is none).
	 * A receiver takes both from the raw REQUEST_URI split at the first '?',
	 * and the method from REQUEST_METHOD; it must refuse
	 * X-HTTP-Method-Override and similar headers. Ticks are signed for the
	 * literal query "rest_route=/kamra-backup/v1/tick".
	 *
	 * @throws InvalidArgumentException When a field is malformed.
	 */
	public static function canonical_request( string $key_id, string $aud, string $method, string $path, string $query, int $ts, string $nonce, string $body_sha ): string {
		if ( ! self::is_key_id( $key_id ) ) {
			throw new InvalidArgumentException( 'invalid key id' );
		}
		self::check_request( $aud, $method, $path, $query );
		if ( $ts <= 0 || ! Ids::is_nonce( $nonce ) || ! Ids::is_sha256( $body_sha ) ) {
			throw new InvalidArgumentException( 'invalid timestamp, nonce or body hash' );
		}
		return self::PREFIX_REQUEST . "\n{$key_id}\n{$aud}\n{$method}\n{$path}\n{$query}\n{$ts}\n{$nonce}\n{$body_sha}";
	}

	/**
	 * The string signed for a response to the request that carried $req_nonce.
	 *
	 * @throws InvalidArgumentException When a field is malformed.
	 */
	public static function canonical_response( string $req_nonce, int $status, string $body_sha ): string {
		if ( ! Ids::is_nonce( $req_nonce ) || ! Ids::is_sha256( $body_sha ) || $status < 100 || $status > 999 ) {
			throw new InvalidArgumentException( 'invalid response nonce, status or body hash' );
		}
		return self::PREFIX_RESPONSE . "\n{$req_nonce}\n{$status}\n{$body_sha}";
	}

	/**
	 * Lowercase hex sha256 of a request's canonical string, which a WPK3
	 * answer names.
	 *
	 * @throws InvalidArgumentException When a field is malformed.
	 */
	public static function request_digest( string $key_id, string $aud, string $method, string $path, string $query, int $ts, string $nonce, string $body_sha ): string {
		return hash( 'sha256', self::canonical_request( $key_id, $aud, $method, $path, $query, $ts, $nonce, $body_sha ) );
	}

	/**
	 * The string signed for a WPK3 answer to the request whose
	 * request_digest() is $req_digest.
	 *
	 * @throws InvalidArgumentException When a field is malformed.
	 */
	public static function canonical_bound_response( string $req_digest, int $status, string $body_sha ): string {
		if ( ! Ids::is_sha256( $req_digest ) || ! Ids::is_sha256( $body_sha ) || $status < 100 || $status > 999 ) {
			throw new InvalidArgumentException( 'invalid request digest, status or body hash' );
		}
		return self::PREFIX_BOUND_RESPONSE . "\n{$req_digest}\n{$status}\n{$body_sha}";
	}

	/**
	 * The string a site signs to prove, during pairing, that it serves the
	 * endpoint the server fetched the proof from.
	 *
	 * @throws InvalidArgumentException When a field is malformed.
	 */
	public static function canonical_pair( string $challenge, string $endpoint, string $public_key_b64 ): string {
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/D', $challenge ) || ! self::is_visible( $endpoint, 8192 ) || ! self::is_visible( $public_key_b64, 64 ) ) {
			throw new InvalidArgumentException( 'invalid pairing challenge, endpoint or key' );
		}
		return self::PREFIX_PAIR . "\n{$challenge}\n{$endpoint}\n{$public_key_b64}";
	}

	// ---------------------------------------------------------------------
	// Formats

	public static function is_key_id( string $s ): bool {
		return Ids::is_key_id( $s );
	}

	public static function body_sha256( string $body ): string {
		return hash( 'sha256', $body );
	}

	public static function new_nonce(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Printable ASCII without space, 1..$max bytes.
	 */
	private static function is_visible( string $s, int $max ): bool {
		return '' !== $s && strlen( $s ) <= $max && 1 === preg_match( '/^[\x21-\x7e]+$/D', $s );
	}

	private static function check_request( string $aud, string $method, string $path, string $query ): void {
		if ( ! self::is_visible( $aud, 512 )
			|| 1 !== preg_match( '/^[A-Z]{1,16}$/D', $method )
			|| ! self::is_visible( $path, 8192 ) || '/' !== $path[0] || false !== strpbrk( $path, '?#' )
			|| ( '' !== $query && ( ! self::is_visible( $query, 8192 ) || false !== strpos( $query, '#' ) ) ) ) {
			throw new InvalidArgumentException( 'invalid audience, method, path or query' );
		}
	}

	// ---------------------------------------------------------------------
	// Keys and raw signatures

	/**
	 * @return array{0:string,1:string} [secret_key, public_key], raw bytes
	 */
	public static function keypair(): array {
		$kp = sodium_crypto_sign_keypair();
		return array( sodium_crypto_sign_secretkey( $kp ), sodium_crypto_sign_publickey( $kp ) );
	}

	/**
	 * @return array{0:string,1:string} [secret_key, public_key], raw bytes
	 */
	public static function keypair_from_seed( string $seed ): array {
		$kp = sodium_crypto_sign_seed_keypair( $seed );
		return array( sodium_crypto_sign_secretkey( $kp ), sodium_crypto_sign_publickey( $kp ) );
	}

	public static function sign( string $message, string $secret_key ): string {
		return sodium_crypto_sign_detached( $message, $secret_key );
	}

	public static function verify( string $signature, string $message, string $public_key ): bool {
		if ( 64 !== strlen( $signature ) || 32 !== strlen( $public_key ) ) {
			return false;
		}
		return sodium_crypto_sign_verify_detached( $signature, $message, $public_key );
	}

	// ---------------------------------------------------------------------
	// Requests

	/**
	 * Signature headers for a request with $body.
	 *
	 * @return array{0:array<string,string>,1:string} [headers, nonce]
	 * @throws InvalidArgumentException When a field is malformed.
	 */
	public static function request_headers( string $key_id, string $secret_key, string $aud, string $method, string $path, string $query, string $body ): array {
		return self::request_headers_digest( $key_id, $secret_key, $aud, $method, $path, $query, self::body_sha256( $body ) );
	}

	/**
	 * Signature headers for a request whose body hash the caller computed
	 * (streamed uploads). The nonce is needed to verify the response.
	 *
	 * @return array{0:array<string,string>,1:string} [headers, nonce]
	 * @throws InvalidArgumentException When a field is malformed.
	 */
	public static function request_headers_digest( string $key_id, string $secret_key, string $aud, string $method, string $path, string $query, string $body_sha ): array {
		list( $headers, $nonce ) = self::signed_request( $key_id, $secret_key, $aud, $method, $path, $query, $body_sha );
		return array( $headers, $nonce );
	}

	/**
	 * Signature headers for a request to the server that asks for a WPK3
	 * answer (HEADER_RESPONSE_VERSION), and the request's digest, which
	 * verify_bound_response() checks the answer against.
	 *
	 * @return array{0:array<string,string>,1:string} [headers, request digest]
	 * @throws InvalidArgumentException When a field is malformed.
	 */
	public static function bound_request_headers( string $key_id, string $secret_key, string $aud, string $method, string $path, string $query, string $body ): array {
		list( $headers, , $canonical )            = self::signed_request( $key_id, $secret_key, $aud, $method, $path, $query, self::body_sha256( $body ) );
		$headers[ self::HEADER_RESPONSE_VERSION ] = self::RESPONSE_VERSION_BOUND;
		return array( $headers, hash( 'sha256', $canonical ) );
	}

	/**
	 * @return array{0:array<string,string>,1:string,2:string} [headers, nonce, canonical request]
	 * @throws InvalidArgumentException When a field is malformed.
	 */
	private static function signed_request( string $key_id, string $secret_key, string $aud, string $method, string $path, string $query, string $body_sha ): array {
		$ts        = time();
		$nonce     = self::new_nonce();
		$canonical = self::canonical_request( $key_id, $aud, $method, $path, $query, $ts, $nonce, $body_sha );
		return array(
			array(
				self::HEADER_KEY_ID    => $key_id,
				self::HEADER_TIMESTAMP => (string) $ts,
				self::HEADER_NONCE     => $nonce,
				self::HEADER_BODY_SHA  => $body_sha,
				self::HEADER_SIGNATURE => base64_encode( self::sign( $canonical, $secret_key ) ),
			),
			$nonce,
			$canonical,
		);
	}

	/**
	 * Read and strictly validate request signature headers. Header names are
	 * matched case-insensitively, '_' standing for '-' (WP_REST_Request
	 * style); a value given as a list must have exactly one element.
	 *
	 * @param array<string,string|string[]> $headers
	 * @return array{key_id:string,timestamp:int,nonce:string,body_sha256:string,signature:string}
	 * @throws RuntimeException When a header is missing or malformed.
	 */
	public static function parse_request_envelope( array $headers ): array {
		$h  = self::normalize_headers( $headers );
		$ts = self::header( $h, self::HEADER_TIMESTAMP );
		$n  = self::header( $h, self::HEADER_NONCE );
		$c  = self::parse_common( $h );
		if ( 1 !== preg_match( '/^(?:0|[1-9][0-9]{0,18})$/D', $ts )
			|| ( 19 === strlen( $ts ) && strcmp( $ts, (string) PHP_INT_MAX ) > 0 )
			|| ! Ids::is_nonce( $n ) ) {
			throw new RuntimeException( 'malformed signature header' );
		}
		return array(
			'key_id'      => $c['key_id'],
			'timestamp'   => (int) $ts,
			'nonce'       => $n,
			'body_sha256' => $c['body_sha256'],
			'signature'   => $c['signature'],
		);
	}

	/**
	 * Verify a parsed request envelope from the headers alone: timestamp
	 * window (MAX_SKEW in the past, MAX_FUTURE_SKEW in the future),
	 * $not_before (unix seconds; requests not signed after it are refused),
	 * the signature over the declared body hash, and finally the nonce:
	 * $use_nonce($key_id, $nonce, $expires) must record the nonce until the
	 * unix time $expires and return true if it was fresh, false if it was
	 * already used (by any key id). It is called only for a valid signature.
	 * The caller then checks the body with check_body() before acting on it.
	 *
	 * @param array{key_id:string,timestamp:int,nonce:string,body_sha256:string,signature:string} $env
	 * @param callable(string,string,int):bool $use_nonce
	 * @throws RuntimeException When the request is not authentic or replayed.
	 */
	public static function verify_request( array $env, string $aud, string $method, string $path, string $query, string $public_key, callable $use_nonce, int $now, int $not_before = 0 ): void {
		if ( $now - $env['timestamp'] > self::MAX_SKEW || $env['timestamp'] - $now > self::MAX_FUTURE_SKEW ) {
			throw new RuntimeException( 'timestamp outside the accepted window' );
		}
		if ( $not_before > 0 && $env['timestamp'] <= $not_before ) {
			throw new RuntimeException( 'request signed before the verifier started' );
		}
		try {
			$msg = self::canonical_request( $env['key_id'], $aud, $method, $path, $query, $env['timestamp'], $env['nonce'], $env['body_sha256'] );
		} catch ( InvalidArgumentException $e ) {
			throw new RuntimeException( 'malformed request: ' . $e->getMessage() );
		}
		if ( ! self::verify( $env['signature'], $msg, $public_key ) ) {
			throw new RuntimeException( 'bad signature' );
		}
		if ( true !== $use_nonce( $env['key_id'], $env['nonce'], $env['timestamp'] + self::MAX_SKEW + 1 ) ) {
			throw new RuntimeException( 'nonce already used' );
		}
	}

	/**
	 * Whether a fully read body matches its declared hash.
	 */
	public static function check_body( string $body, string $body_sha ): bool {
		return hash_equals( $body_sha, self::body_sha256( $body ) );
	}

	// ---------------------------------------------------------------------
	// Responses

	/**
	 * Signature headers for a response to the request that carried $req_nonce.
	 *
	 * @return array<string,string>
	 * @throws InvalidArgumentException When a field is malformed.
	 */
	public static function response_headers( string $key_id, string $secret_key, string $req_nonce, int $status, string $body_sha ): array {
		if ( ! self::is_key_id( $key_id ) ) {
			throw new InvalidArgumentException( 'invalid key id' );
		}
		$sig = self::sign( self::canonical_response( $req_nonce, $status, $body_sha ), $secret_key );
		return array(
			self::HEADER_KEY_ID    => $key_id,
			self::HEADER_BODY_SHA  => $body_sha,
			self::HEADER_SIGNATURE => base64_encode( $sig ),
		);
	}

	/**
	 * Signature headers for a WPK3 answer to the request whose
	 * request_digest() is $req_digest (what the server sends; tests).
	 *
	 * @return array<string,string>
	 * @throws InvalidArgumentException When a field is malformed.
	 */
	public static function bound_response_headers( string $key_id, string $secret_key, string $req_digest, int $status, string $body_sha ): array {
		if ( ! self::is_key_id( $key_id ) ) {
			throw new InvalidArgumentException( 'invalid key id' );
		}
		$sig = self::sign( self::canonical_bound_response( $req_digest, $status, $body_sha ), $secret_key );
		return array(
			self::HEADER_KEY_ID    => $key_id,
			self::HEADER_BODY_SHA  => $body_sha,
			self::HEADER_SIGNATURE => base64_encode( $sig ),
		);
	}

	/**
	 * Read and strictly validate response signature headers.
	 *
	 * @param array<string,string|string[]> $headers
	 * @return array{key_id:string,body_sha256:string,signature:string}
	 * @throws RuntimeException When a header is missing or malformed.
	 */
	public static function parse_response_envelope( array $headers ): array {
		return self::parse_common( self::normalize_headers( $headers ) );
	}

	/**
	 * Verify a parsed response envelope against the request nonce and status.
	 * The caller checks the body with check_body().
	 *
	 * @param array{key_id:string,body_sha256:string,signature:string} $env
	 */
	public static function verify_response( array $env, string $req_nonce, int $status, string $public_key ): bool {
		try {
			$msg = self::canonical_response( $req_nonce, $status, $env['body_sha256'] );
		} catch ( InvalidArgumentException $e ) {
			return false;
		}
		return self::verify( $env['signature'], $msg, $public_key );
	}

	/**
	 * Verify a parsed WPK3 response envelope against the digest of the
	 * request it answers (bound_request_headers()) and its status. The
	 * caller checks the body with check_body().
	 *
	 * @param array{key_id:string,body_sha256:string,signature:string} $env
	 */
	public static function verify_bound_response( array $env, string $req_digest, int $status, string $public_key ): bool {
		try {
			$msg = self::canonical_bound_response( $req_digest, $status, $env['body_sha256'] );
		} catch ( InvalidArgumentException $e ) {
			return false;
		}
		return self::verify( $env['signature'], $msg, $public_key );
	}

	// ---------------------------------------------------------------------
	// Pairing

	/**
	 * Base64 pairing proof.
	 *
	 * @throws InvalidArgumentException When a field is malformed.
	 */
	public static function sign_pair( string $secret_key, string $challenge, string $endpoint, string $public_key_b64 ): string {
		return base64_encode( self::sign( self::canonical_pair( $challenge, $endpoint, $public_key_b64 ), $secret_key ) );
	}

	public static function verify_pair( string $proof_b64, string $challenge, string $endpoint, string $public_key_b64 ): bool {
		$pk  = self::strict_b64( $public_key_b64, 32 );
		$sig = self::strict_b64( $proof_b64, 64 );
		if ( null === $pk || null === $sig ) {
			return false;
		}
		try {
			$msg = self::canonical_pair( $challenge, $endpoint, $public_key_b64 );
		} catch ( InvalidArgumentException $e ) {
			return false;
		}
		return self::verify( $sig, $msg, $pk );
	}

	// ---------------------------------------------------------------------
	// Header helpers

	/**
	 * Lowercase names, '_' as '-'. Two spellings of one X-Wpk-* header
	 * ("X-Wpk-Nonce" and "x_wpk_nonce") are a repeated header and refused.
	 *
	 * @param array<string,string|string[]> $headers
	 * @return array<string,string|string[]>
	 * @throws RuntimeException When a signature header is given twice.
	 */
	private static function normalize_headers( array $headers ): array {
		$out = array();
		foreach ( $headers as $k => $v ) {
			$name = str_replace( '_', '-', strtolower( (string) $k ) );
			if ( isset( $out[ $name ] ) && 0 === strpos( $name, 'x-wpk-' ) ) {
				throw new RuntimeException( 'malformed signature header' );
			}
			$out[ $name ] = $v;
		}
		return $out;
	}

	/**
	 * @param array<string,string|string[]> $h normalized headers
	 * @throws RuntimeException When the header is missing or repeated.
	 */
	private static function header( array $h, string $name ): string {
		$k = strtolower( $name );
		$v = isset( $h[ $k ] ) ? $h[ $k ] : '';
		if ( is_array( $v ) ) {
			if ( count( $v ) > 1 ) {
				throw new RuntimeException( 'malformed signature header' );
			}
			$v = count( $v ) ? (string) reset( $v ) : '';
		}
		if ( '' === $v ) {
			throw new RuntimeException( 'missing signature header' );
		}
		return (string) $v;
	}

	/**
	 * @param array<string,string|string[]> $h normalized headers
	 * @return array{key_id:string,body_sha256:string,signature:string}
	 * @throws RuntimeException When a header is missing or malformed.
	 */
	private static function parse_common( array $h ): array {
		$key = self::header( $h, self::HEADER_KEY_ID );
		$sha = self::header( $h, self::HEADER_BODY_SHA );
		$sig = self::strict_b64( self::header( $h, self::HEADER_SIGNATURE ), 64 );
		if ( ! self::is_key_id( $key ) || ! Ids::is_sha256( $sha ) || null === $sig ) {
			throw new RuntimeException( 'malformed signature header' );
		}
		return array(
			'key_id'      => $key,
			'body_sha256' => $sha,
			'signature'   => $sig,
		);
	}

	/**
	 * Decode canonical standard base64 of exactly $len bytes, or null.
	 */
	private static function strict_b64( string $s, int $len ): ?string {
		$raw = base64_decode( $s, true );
		if ( false === $raw || strlen( $raw ) !== $len || base64_encode( $raw ) !== $s ) {
			return null;
		}
		return $raw;
	}
}
