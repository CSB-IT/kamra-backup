<?php
/**
 * The state of the backup before automatic updates (PreUpdate): the last
 * outcome and the fence, in one small JSON file in the state directory,
 * replaced atomically (written beside it, then renamed). A file rather than
 * the SQLite store: a tick holds the store's write lock for a whole step,
 * so the update's request could not record the fence in time, and the
 * runner reads it between steps without a lock (#468).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Backup;

use RuntimeException;
use KamraBackup\State\StateDir;

/**
 * Pre-update state file.
 */
final class PreUpdateFile {

	/** @var string */
	private $path;

	public function __construct( string $path ) {
		$this->path = $path;
	}

	/**
	 * The last outcome, or null.
	 *
	 * @return array<string,mixed>|null
	 */
	public function last(): ?array {
		$d = $this->read();
		$l = isset( $d['last'] ) && is_array( $d['last'] ) ? $d['last'] : null;
		if ( null === $l || ! isset( $l['at'], $l['outcome'] ) ) {
			return null;
		}
		return $l + array(
			'type'    => '',
			'name'    => '',
			'job_id'  => '',
			'created' => false,
			'fenced'  => false,
			'waited'  => 0,
			'error'   => '',
			'done_at' => 0,
		);
	}

	/**
	 * The fence {job_id, from, until[, closed]}, or null.
	 *
	 * @return array<string,mixed>|null
	 */
	public function fence(): ?array {
		$d = $this->read();
		$f = isset( $d['fence'] ) && is_array( $d['fence'] ) ? $d['fence'] : null;
		return null !== $f && isset( $f['job_id'], $f['from'], $f['until'] ) ? $f : null;
	}

	/**
	 * @param array<string,mixed> $last
	 * @throws RuntimeException When the file cannot be written.
	 */
	public function put_last( array $last ): void {
		$d         = $this->read();
		$d['last'] = $last;
		$this->write( $d );
	}

	/**
	 * @param array<string,mixed> $fence
	 * @throws RuntimeException When the file cannot be written.
	 */
	public function put_fence( array $fence ): void {
		$d          = $this->read();
		$d['fence'] = $fence;
		$this->write( $d );
	}

	/**
	 * Forget the last outcome and the fence: after a (new) pairing (#477),
	 * where a record of the earlier pairing's jobs (a pending one, its
	 * done_at) must not mark a new pre-update backup covered or skipped.
	 *
	 * @throws RuntimeException When the file can be neither removed nor emptied.
	 */
	public function forget(): void {
		if ( ! file_exists( $this->path ) ) {
			return;
		}
		@unlink( $this->path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions -- WordPress-free; a file left behind is emptied below
		clearstatcache( true, $this->path );
		if ( file_exists( $this->path ) ) {
			$this->write( array() );
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private function read(): array {
		$s = is_file( $this->path ) ? @file_get_contents( $this->path ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$d = false === $s ? null : json_decode( $s, true );
		return is_array( $d ) ? $d : array();
	}

	/**
	 * @param array<string,mixed> $d
	 * @throws RuntimeException When the file cannot be written.
	 */
	private function write( array $d ): void {
		StateDir::write_private( $this->path, (string) json_encode( $d, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) );
	}
}
