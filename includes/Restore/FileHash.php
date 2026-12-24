<?php
/**
 * The sha256 of a local file within a tick's deadline (GitLab #554): the
 * restore never hashes a whole file past its deadline, where PHP's time
 * limit or the web server's request timeout would cut the tick and every
 * following tick would start the same hash again until the service's
 * 30-minute stall limit. A caller that gets no hash either leaves the file
 * to the next tick or, when it already had a whole tick for it, does
 * without the hash (the plan downloads the file; the download relies on
 * the signed chunks).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.WP.AlternativeFunctions -- reads site and temp files block by block
// phpcs:disable WordPress.PHP.NoSilencedErrors -- failures are reported by return value

use KamraBackup\Job\Deadline;

/**
 * Deadline-bound file hashing.
 */
final class FileHash {

	/** Bytes read per block. */
	const BLOCK = 1048576;

	/** @var callable|null tests: called after each block with the path and the bytes read so far */
	private static $block_hook;

	/**
	 * Tests: a callable run after each block hashed (to slow hashing down).
	 */
	public static function set_block_hook( ?callable $hook ): void {
		self::$block_hook = $hook;
	}

	/**
	 * The hex sha256 of the file at $abs, '' when it cannot be read, or
	 * null when the deadline passed before its end.
	 */
	public static function sha256( string $abs, Deadline $deadline ): ?string {
		$fh = @fopen( $abs, 'rb' );
		if ( false === $fh ) {
			return '';
		}
		try {
			$st   = fstat( $fh );
			$size = false === $st ? 0 : (int) $st['size'];
			$ctx  = hash_init( 'sha256' );
			$read = 0;
			while ( ! feof( $fh ) ) {
				$data = fread( $fh, self::BLOCK );
				if ( false === $data ) {
					return '';
				}
				if ( '' === $data ) {
					break;
				}
				hash_update( $ctx, $data );
				$read += strlen( $data );
				if ( null !== self::$block_hook ) {
					( self::$block_hook )( $abs, $read );
				}
				if ( $read < $size && $deadline->expired() ) {
					return null;
				}
			}
			return hash_final( $ctx );
		} finally {
			fclose( $fh );
		}
	}
}
