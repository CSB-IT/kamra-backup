<?php
/**
 * Identity of an open file's content as far as fstat can tell: size,
 * mtime, ctime and inode, taken before and after every read. Any difference
 * means the file changed or was replaced while it was read, and the bytes
 * must not be trusted.
 *
 * PHP exposes whole seconds only, so a write in the same second as both
 * fstat calls is invisible ("racily clean"); Manifest::promote() makes the
 * next scan re-hash such files.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Backup;

/**
 * fstat snapshots and stable reads.
 */
final class FileStat {

	/**
	 * @param resource $fh
	 * @return array{size:int,mtime:int,ctime:int,ino:int}
	 */
	public static function of( $fh ): array {
		clearstatcache();
		$st = fstat( $fh );
		return array(
			'size'  => (int) $st['size'],
			'mtime' => (int) $st['mtime'],
			'ctime' => (int) $st['ctime'],
			'ino'   => (int) $st['ino'],
		);
	}

	/**
	 * @param array<string,int> $a
	 * @param array<string,int> $b
	 */
	public static function same( array $a, array $b ): bool {
		return $a['size'] === $b['size'] && $a['mtime'] === $b['mtime'] && $a['ctime'] === $b['ctime'] && $a['ino'] === $b['ino'];
	}

	/**
	 * fread() may return short reads; loop until $len bytes or EOF.
	 *
	 * @param resource $fh
	 */
	public static function read_exact( $fh, int $len ): string {
		$out = '';
		$got = 0;
		while ( $got < $len && ! feof( $fh ) ) {
			$part = fread( $fh, $len - $got ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- streaming reads of large files with fstat checks; WP_Filesystem reads whole files
			if ( false === $part || '' === $part ) {
				break;
			}
			$out .= $part;
			$got += strlen( $part );
		}
		return $out;
	}

	/**
	 * Read a small file whole, with fstat before and after; retry when it
	 * changed meanwhile. Returns [data, stat], a problem code (unreadable,
	 * vanished, unstable), or the current size (int) when it grew past $max.
	 *
	 * @return array{0:string,1:array<string,int>}|string|int
	 */
	public static function read_stable( string $abs, int $max, int $tries = 3 ) {
		for ( $i = 0; $i < $tries; $i++ ) {
			$fh = @fopen( $abs, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
			if ( false === $fh ) {
				return file_exists( $abs ) ? 'unreadable' : 'vanished';
			}
			$pre = self::of( $fh );
			if ( $pre['size'] > $max ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				return $pre['size'];
			}
			$data = $pre['size'] > 0 ? self::read_exact( $fh, $pre['size'] ) : '';
			$more = '' !== fread( $fh, 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$post = self::of( $fh );
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( ! $more && strlen( $data ) === $pre['size'] && self::same( $pre, $post ) ) {
				return array( $data, $pre );
			}
		}
		return 'unstable';
	}
}
