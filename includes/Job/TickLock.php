<?php
/**
 * At most one tick runs at a time. flock() is released by the kernel when
 * the PHP process dies, so a killed request never leaves a stale lock.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Job;

/**
 * Exclusive, non-blocking tick lock on a file.
 */
final class TickLock {

	/** @var string */
	private $file;
	/** @var resource|null */
	private $fh;

	public function __construct( string $file ) {
		$this->file = $file;
	}

	public function acquire(): bool {
		$old = umask( 0077 );
		$fh  = @fopen( $this->file, 'c' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		umask( $old );
		if ( false === $fh ) {
			return false;
		}
		if ( ! flock( $fh, LOCK_EX | LOCK_NB ) ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return false;
		}
		$this->fh = $fh;
		return true;
	}

	public function release(): void {
		if ( null !== $this->fh ) {
			flock( $this->fh, LOCK_UN );
			fclose( $this->fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$this->fh = null;
		}
	}
}
