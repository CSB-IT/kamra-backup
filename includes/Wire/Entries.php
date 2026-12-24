<?php
/**
 * Tree entries (Go siteproto/wire.go, pack.go): FileMeta, the delta
 * entries the plugin sends, the restore items it receives, pack frames.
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
 * Entry builders and decoders.
 */
final class Entries {

	/**
	 * FileMeta (pack frame header, upload start body) in wire key order.
	 * $sha256 may be '' only for an upload session the plugin cannot hash.
	 *
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException When a field violates the protocol.
	 */
	public static function file_meta( string $area, string $path, int $size, int $mtime, int $mode, string $sha256 ): array {
		self::check_meta( $area, $path, $size, $mode, $sha256 );
		return array(
			'a' => $area,
			'p' => Paths::encode_path( $path ),
			's' => $size,
			'm' => $mtime,
			'o' => $mode,
			'h' => $sha256,
		);
	}

	/**
	 * Delta "put". $sha256 may be '' for a file the plugin did not hash;
	 * directories and symlinks have size 0 and no hash; only symlinks have a
	 * target.
	 *
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException When a field violates the protocol.
	 */
	public static function delta_put( string $area, string $path, string $type, int $size, int $mtime, int $mode, string $sha256, string $target = '' ): array {
		self::check_meta( $area, $path, $size, $mode, $sha256 );
		self::check_shape( $type, $size, $sha256, $target );
		return self::compact_entry( Wire::OP_PUT, $area, $path, $type, $size, $mtime, $mode, $sha256, $target );
	}

	/**
	 * Delta "meta": the file's content is unchanged (same size and sha256),
	 * only mtime and mode changed.
	 *
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException When a field violates the protocol.
	 */
	public static function delta_meta( string $area, string $path, int $size, int $mtime, int $mode, string $sha256 ): array {
		self::check_meta( $area, $path, $size, $mode, $sha256 );
		if ( '' === $sha256 ) {
			throw new InvalidArgumentException( 'meta requires the sha256 of the unchanged content' );
		}
		return self::compact_entry( Wire::OP_META, $area, $path, Wire::TYPE_FILE, $size, $mtime, $mode, $sha256, '' );
	}

	/**
	 * Delta "del".
	 *
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException When a field violates the protocol.
	 */
	public static function delta_del( string $area, string $path ): array {
		Paths::check_area_path( $area, $path );
		return array(
			'op' => Wire::OP_DEL,
			'a'  => $area,
			'p'  => Paths::encode_path( $path ),
		);
	}

	/**
	 * A delta entry with zero fields omitted (as Go's omitempty).
	 *
	 * @return array<string,mixed>
	 */
	private static function compact_entry( string $op, string $area, string $path, string $type, int $size, int $mtime, int $mode, string $sha256, string $target ): array {
		$e = array(
			'op' => $op,
			'a'  => $area,
			'p'  => Paths::encode_path( $path ),
			't'  => $type,
		);
		if ( 0 !== $size ) {
			$e['s'] = $size;
		}
		if ( 0 !== $mtime ) {
			$e['m'] = $mtime;
		}
		if ( 0 !== $mode ) {
			$e['o'] = $mode;
		}
		if ( '' !== $sha256 ) {
			$e['h'] = $sha256;
		}
		if ( '' !== $target ) {
			$e['l'] = Paths::encode_path( $target );
		}
		return $e;
	}

	private static function check_meta( string $area, string $path, int $size, int $mode, string $sha256 ): void {
		Paths::check_area_path( $area, $path );
		self::check_fields( $size, $mode, $sha256 );
	}

	/**
	 * The ranges of a FileMeta's numbers and the form of its sha256 ('' or
	 * a hash).
	 *
	 * @throws InvalidArgumentException When a field is out of range.
	 */
	private static function check_fields( int $size, int $mode, string $sha256 ): void {
		if ( $size < 0 || $size > Wire::MAX_FILE_SIZE ) {
			throw new InvalidArgumentException( 'size out of range' );
		}
		if ( $mode < 0 || $mode > Wire::MAX_MODE ) {
			throw new InvalidArgumentException( 'mode has bits outside 07777' );
		}
		if ( '' !== $sha256 && ! Ids::is_sha256( $sha256 ) ) {
			throw new InvalidArgumentException( 'sha256 must be 64 lowercase hex characters' );
		}
	}

	/**
	 * The per-type shape of a tree entry, one rule for the delta entries
	 * this site sends and the restore items it receives (Go
	 * DeltaEntry.Validate, RestoreItem.Validate): directories and symlinks
	 * have no size or sha256, and only symlinks a target, of 1 to
	 * MAX_PATH_BYTES bytes without NUL.
	 *
	 * @throws InvalidArgumentException When the entry has another shape.
	 */
	private static function check_shape( string $type, int $size, string $sha256, string $target ): void {
		if ( ! in_array( $type, Wire::ENTRY_TYPES, true ) ) {
			throw new InvalidArgumentException( 'unknown entry type' );
		}
		if ( Wire::TYPE_FILE !== $type && ( 0 !== $size || '' !== $sha256 ) ) {
			throw new InvalidArgumentException( 'directories and symlinks have no size or sha256' );
		}
		if ( Wire::TYPE_SYMLINK !== $type ) {
			if ( '' !== $target ) {
				throw new InvalidArgumentException( 'only symlinks have a target' );
			}
		} elseif ( '' === $target || strlen( $target ) > Wire::MAX_PATH_BYTES || false !== strpos( $target, "\0" ) ) {
			throw new InvalidArgumentException( 'invalid symlink target' );
		}
	}

	/**
	 * Decode and validate one restore item (Go siteproto.RestoreItem): keys
	 * p, t, s, m, o, h, l only; p and t required; integers must be JSON
	 * integers; path relative and clean; files carry a sha256 and no target,
	 * directories and symlinks no size or sha256, only symlinks a target.
	 *
	 * @param mixed $j decoded JSON value
	 * @return array{path:string,type:string,size:int,mtime:int,mode:int,sha256:string,target:string}
	 * @throws InvalidArgumentException When the item violates the protocol.
	 */
	public static function decode_restore_item( $j ): array {
		if ( ! is_array( $j ) ) {
			throw new InvalidArgumentException( 'restore item must be an object' );
		}
		Json::check_keys( $j, array( 'p', 't', 's', 'm', 'o', 'h', 'l' ) );
		if ( ! array_key_exists( 'p', $j ) || ! isset( $j['t'] ) || ! is_string( $j['t'] ) ) {
			throw new InvalidArgumentException( 'restore item needs p and t' );
		}
		$int  = static function ( string $k ) use ( $j ): int {
			if ( ! array_key_exists( $k, $j ) ) {
				return 0;
			}
			if ( ! is_int( $j[ $k ] ) ) {
				throw new InvalidArgumentException( "restore item field {$k} must be an integer" );
			}
			return $j[ $k ];
		};
		$item = array(
			'path'   => Paths::decode_path( $j['p'] ),
			'type'   => $j['t'],
			'size'   => $int( 's' ),
			'mtime'  => $int( 'm' ),
			'mode'   => $int( 'o' ),
			'sha256' => '',
			'target' => array_key_exists( 'l', $j ) ? Paths::decode_path( $j['l'] ) : '',
		);
		if ( array_key_exists( 'h', $j ) ) {
			if ( ! is_string( $j['h'] ) ) {
				throw new InvalidArgumentException( 'restore item field h must be a string' );
			}
			$item['sha256'] = $j['h'];
		}
		if ( ! Paths::validate_rel( $item['path'] ) ) {
			throw new InvalidArgumentException( 'invalid relative path: ' . Paths::display_path( $item['path'] ) );
		}
		self::check_fields( $item['size'], $item['mode'], $item['sha256'] );
		self::check_shape( $item['type'], $item['size'], $item['sha256'], $item['target'] );
		if ( Wire::TYPE_FILE === $item['type'] && '' === $item['sha256'] ) {
			throw new InvalidArgumentException( 'files need a sha256' ); // the service always holds one
		}
		return $item;
	}

	/**
	 * One pack frame: uint32 big-endian header length, the JSON FileMeta,
	 * the content. Limits are enforced by PackWriter.
	 *
	 * @throws InvalidArgumentException When a field violates the protocol.
	 */
	public static function pack_frame( string $area, string $path, int $mtime, int $mode, string $data ): string {
		$header = Json::encode( self::file_meta( $area, $path, strlen( $data ), $mtime, $mode, hash( 'sha256', $data ) ) );
		return pack( 'N', strlen( $header ) ) . $header . $data;
	}
}
