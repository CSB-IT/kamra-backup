<?php
/**
 * Wire paths (Go siteproto/path.go): the UTF-8 or base64 encoding of raw
 * paths, the clean relative path rule, WordPress core paths, and the
 * file-name form of table names with the database area's paths (Go
 * siteproto/dbname.go).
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
 * Path and table-name codecs.
 */
final class Paths {

	/**
	 * Wire form of a raw path: the string itself when it is valid UTF-8,
	 * otherwise array('b64' => base64).
	 *
	 * @return string|array{b64:string}
	 */
	public static function encode_path( string $raw ) {
		return Text::is_utf8( $raw ) ? $raw : array( 'b64' => base64_encode( $raw ) );
	}

	/**
	 * Raw path from its decoded JSON form (json_decode(..., true)). Strict:
	 * only the canonical encoding is accepted.
	 *
	 * @param mixed $value
	 * @throws InvalidArgumentException When $value is not a canonical path encoding.
	 */
	public static function decode_path( $value ): string {
		if ( is_string( $value ) ) {
			if ( ! Text::is_utf8( $value ) ) {
				throw new InvalidArgumentException( 'path string is not valid UTF-8' );
			}
			return $value;
		}
		if ( is_array( $value ) && 1 === count( $value ) && isset( $value['b64'] ) && is_string( $value['b64'] ) ) {
			$raw = base64_decode( $value['b64'], true );
			if ( false !== $raw && base64_encode( $raw ) === $value['b64'] && ! Text::is_utf8( $raw ) ) {
				return $raw;
			}
		}
		throw new InvalidArgumentException( 'invalid path encoding' );
	}

	/**
	 * Printable form of a path for logs.
	 */
	public static function display_path( string $raw ): string {
		return Text::is_utf8( $raw ) ? $raw : 'b64:' . base64_encode( $raw );
	}

	/**
	 * Whether $p is a clean relative path: not empty, not absolute, no NUL,
	 * no empty, "." or ".." components, within the length limits.
	 */
	public static function validate_rel( string $p ): bool {
		if ( '' === $p || strlen( $p ) > Wire::MAX_PATH_BYTES || '/' === $p[0] || false !== strpos( $p, "\0" ) ) {
			return false;
		}
		foreach ( explode( '/', $p ) as $c ) {
			if ( '' === $c || '.' === $c || '..' === $c || strlen( $c ) > Wire::MAX_COMPONENT_BYTES ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * File-name form of a table name: bytes outside [A-Za-z0-9_$-] become
	 * %XX (uppercase hex).
	 */
	public static function encode_table_name( string $name ): string {
		return (string) preg_replace_callback(
			'/[^A-Za-z0-9_$\-]/',
			static function ( $m ) {
				return sprintf( '%%%02X', ord( $m[0] ) );
			},
			$name
		);
	}

	/**
	 * Reverse of encode_table_name(); only the canonical encoding is accepted.
	 *
	 * @throws InvalidArgumentException When $enc is not a canonical encoding.
	 */
	public static function decode_table_name( string $enc ): string {
		if ( 1 !== preg_match( '/^(?:[A-Za-z0-9_$\-]|%[0-9A-F]{2})+$/D', $enc ) ) {
			throw new InvalidArgumentException( 'invalid table name encoding' );
		}
		$name = rawurldecode( $enc );
		if ( self::encode_table_name( $name ) !== $enc ) {
			throw new InvalidArgumentException( 'non-canonical table name encoding' );
		}
		return $name;
	}

	/**
	 * Area-relative path of the database's views and triggers (Go
	 * siteproto.DBObjectsPath; Restore\SqlObjects reads and writes it,
	 * #857). Written only for a service of Wire::DB_OBJECTS_TICK_VERSION.
	 */
	const DB_OBJECTS_PATH = 'objects.sql';

	/**
	 * Area-relative path of a table's schema file: schema/<enc>.sql.
	 *
	 * @throws InvalidArgumentException When the name is empty or too long.
	 */
	public static function db_schema_path( string $table ): string {
		return 'schema/' . self::encode_table( $table ) . '.sql';
	}

	/**
	 * Area-relative path of a data chunk: data/<enc>/<NNNN>.sql.
	 *
	 * @throws InvalidArgumentException When the name or index is invalid.
	 */
	public static function db_chunk_path( string $table, int $chunk ): string {
		$enc = self::encode_table( $table );
		if ( $chunk < 0 || $chunk > Wire::MAX_DB_CHUNK ) {
			throw new InvalidArgumentException( 'chunk index out of range' );
		}
		return sprintf( 'data/%s/%04d.sql', $enc, $chunk );
	}

	private static function encode_table( string $table ): string {
		$enc = self::encode_table_name( $table );
		if ( '' === $table || strlen( $enc ) + 4 > Wire::MAX_COMPONENT_BYTES ) {
			throw new InvalidArgumentException( 'invalid table name' );
		}
		return $enc;
	}

	/**
	 * Whether a files-area path is WordPress core (Go siteproto.IsCorePath):
	 * wp-admin and wp-includes with everything below them, and the PHP files
	 * in the root except wp-config.php.
	 */
	public static function is_core_path( string $p ): bool {
		$first = explode( '/', $p, 2 )[0];
		if ( 'wp-admin' === $first || 'wp-includes' === $first ) {
			return true;
		}
		return false === strpos( $p, '/' ) && '.php' === substr( $p, -4 ) && 'wp-config.php' !== $p;
	}

	/**
	 * Refuse an unknown area or a path that is not clean and relative.
	 *
	 * @throws InvalidArgumentException When either is invalid.
	 */
	public static function check_area_path( string $area, string $path ): void {
		if ( ! in_array( $area, Wire::AREAS, true ) ) {
			throw new InvalidArgumentException( 'unknown area' );
		}
		if ( ! self::validate_rel( $path ) ) {
			throw new InvalidArgumentException( 'invalid relative path: ' . self::display_path( $path ) );
		}
	}
}
