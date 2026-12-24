<?php
/**
 * The strict JSON of the site protocol (Go siteproto/strictjson.go): the
 * encoder of wire values and the decoder that refuses what Go's
 * DecodeStrictJSON refuses.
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
 * Wire JSON.
 */
final class Json {

	/**
	 * Encode a wire value. Paths must already be encoded with Paths::encode_path().
	 *
	 * @param mixed $value
	 * @throws InvalidArgumentException When the value cannot be encoded.
	 */
	public static function encode( $value ): string {
		$s = json_encode( $value, Wire::JSON_FLAGS );
		if ( false === $s ) {
			throw new InvalidArgumentException( 'cannot encode wire JSON: ' . json_last_error_msg() );
		}
		return $s;
	}

	/**
	 * Strictly decode a JSON document received from the server (the rules of
	 * Go siteproto.DecodeStrictJSON): valid JSON, at most 64 levels, and no
	 * object with a key twice, exactly or as a case variant ("p" / "P").
	 * Objects come back as associative arrays.
	 *
	 * @return mixed
	 * @throws InvalidArgumentException When the document is not strict JSON.
	 */
	public static function decode( string $json ) {
		$value = json_decode( $json, true, 64 );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			throw new InvalidArgumentException( 'invalid JSON: ' . json_last_error_msg() );
		}
		self::scan_keys( $json );
		return $value;
	}

	/**
	 * Strictly decode a JSON object whose keys must all be in $allowed.
	 *
	 * @param string[] $allowed
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException When the document is not such an object.
	 */
	public static function decode_object( string $json, array $allowed ): array {
		$v = self::decode( $json );
		if ( ! is_array( $v ) || '{' !== substr( ltrim( $json ), 0, 1 ) ) {
			throw new InvalidArgumentException( 'JSON object expected' );
		}
		self::check_keys( $v, $allowed );
		return $v;
	}

	/**
	 * @param array<mixed> $obj decoded object
	 * @param string[]     $allowed
	 * @throws InvalidArgumentException On a key outside $allowed.
	 */
	public static function check_keys( array $obj, array $allowed ): void {
		foreach ( array_keys( $obj ) as $k ) {
			if ( ! is_string( $k ) || ! in_array( $k, $allowed, true ) ) {
				throw new InvalidArgumentException( 'unexpected key ' . var_export( $k, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- quotes an unexpected JSON key in an exception message
			}
		}
	}

	/**
	 * Case-insensitive identity of an object key.
	 */
	private static function fold_key( string $k ): string {
		if ( function_exists( 'mb_strtolower' ) ) {
			return mb_strtolower( mb_strtoupper( $k, 'UTF-8' ), 'UTF-8' );
		}
		return strtolower( $k );
	}

	/**
	 * Reject duplicate and case-variant keys in any object of $json, which
	 * json_decode has already accepted.
	 *
	 * @throws InvalidArgumentException On a repeated key.
	 */
	private static function scan_keys( string $json ): void {
		$n     = strlen( $json );
		$stack = array(); // each: array( is_object, keys, expect_key )
		$i     = 0;
		while ( $i < $n ) {
			$c   = $json[ $i ];
			$top = count( $stack ) - 1;
			if ( false !== strpos( " \t\r\n:,", $c ) ) {
				++$i;
				continue;
			}
			if ( '"' === $c ) {
				$j = $i + 1;
				while ( '"' !== $json[ $j ] ) {
					$j += '\\' === $json[ $j ] ? 2 : 1;
				}
				$token = substr( $json, $i, $j - $i + 1 );
				$i     = $j + 1;
				if ( $top >= 0 && $stack[ $top ][0] && $stack[ $top ][2] ) {
					$key = self::fold_key( (string) json_decode( $token ) );
					if ( isset( $stack[ $top ][1][ $key ] ) ) {
						throw new InvalidArgumentException( 'repeated JSON key' );
					}
					$stack[ $top ][1][ $key ] = true;
					$stack[ $top ][2]         = false;
					continue;
				}
			} elseif ( '{' === $c || '[' === $c ) {
				$stack[] = array( '{' === $c, array(), true );
				++$i;
				continue;
			} elseif ( '}' === $c || ']' === $c ) {
				array_pop( $stack );
				++$i;
			} else {
				$i += strcspn( $json, " \t\r\n,}]", $i );
			}
			// A value completed an object member.
			$top = count( $stack ) - 1;
			if ( $top >= 0 && $stack[ $top ][0] ) {
				$stack[ $top ][2] = true;
			}
		}
	}
}
