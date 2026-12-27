<?php
/**
 * Identifier formats of the site protocol (Go siteproto/validate.go), the
 * one place of each rule: Crypto checks nonces and body hashes with them,
 * the codecs session ids, run and job ids, hashes, cursors and error codes.
 *
 * Plain PHP 7.4, no WordPress dependency; checked against Go's vectors by
 * tests/vectors-test.php.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Wire;

use KamraBackup\Wire;

/**
 * Identifier predicates.
 */
final class Ids {

	/** A request nonce: 32 lowercase hex characters (Go ValidNonce). */
	public static function is_nonce( string $s ): bool {
		return self::is_lower_hex( $s, 32 );
	}

	/** An upload session id (Go ValidSessionID). */
	public static function is_session_id( string $s ): bool {
		return self::is_lower_hex( $s, Wire::SESSION_ID_HEX_LEN );
	}

	/** A sha256 in lowercase hex (Go ValidSHA256). */
	public static function is_sha256( string $s ): bool {
		return self::is_lower_hex( $s, 64 );
	}

	/** A work tick's id or a site's instance: 32 lowercase hex characters (Go siteproto/work.go). */
	public static function is_hex32( string $s ): bool {
		return self::is_lower_hex( $s, 32 );
	}

	/** A pairing challenge (Go PairChallengeHexLen). */
	public static function is_challenge( string $s ): bool {
		return self::is_lower_hex( $s, 64 );
	}

	/** A run, job, request or snapshot id (Go ValidRunID). */
	public static function is_run_id( string $s ): bool {
		return self::is_token( $s, Wire::MAX_RUN_ID_LEN );
	}

	/**
	 * A key id, such as the site id (Go ValidKeyID): visible ASCII, at most
	 * 128 bytes (Crypto::MAX_KEY_ID_LEN, Go MaxKeyIDLen); Crypto::is_key_id
	 * is this rule.
	 */
	public static function is_key_id( string $s ): bool {
		return '' !== $s && strlen( $s ) <= 128 && 1 === preg_match( '/^[\x21-\x7e]+$/D', $s );
	}

	/** A listing cursor (Go siteproto.MaxCursorLen). */
	public static function is_cursor( string $s ): bool {
		return self::is_token( $s, Wire::MAX_CURSOR_LEN );
	}

	/** An error or failure code: 1..64 of [a-z0-9_]. */
	public static function is_code( string $s ): bool {
		return 1 === preg_match( '/^[a-z0-9_]{1,64}$/D', $s );
	}

	private static function is_lower_hex( string $s, int $n ): bool {
		return 1 === preg_match( '/^[0-9a-f]{' . $n . '}$/D', $s );
	}

	private static function is_token( string $s, int $max ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_-]{1,' . $max . '}$/D', $s );
	}
}
