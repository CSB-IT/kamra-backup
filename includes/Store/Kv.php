<?php
/**
 * Small key/value facts of the main store (audit clock, last full dump).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store;

/**
 * Key/value repository.
 */
final class Kv {

	const LAST_AUDIT   = 'last_audit_at';
	const DB_LAST_FULL = 'db_last_full';
	// The run id of the last commit the service acknowledged (run/start's
	// base, GitLab #505).
	const LAST_COMMIT = 'last_commit';
	// The tick version of the service's last authentic tick (Wire\Tick::
	// service_version; 0 before 1.1.0): what it serves besides the ticks
	// (Wire::ARCHIVE_TICK_VERSION, GitLab #124).
	const SERVICE_TICK_VERSION = 'service_tick_version';

	/** @var \PDO */
	private $pdo;

	/** @var Files\Kv|null the file store's table (GitLab #120) */
	private $f;

	public function __construct( Store $store ) {
		if ( $store->is_files() ) {
			$this->f = $store->tables()->kv();
			return;
		}
		$this->pdo = $store->pdo();
	}

	public function get( string $k ): ?string {
		if ( null !== $this->f ) {
			return $this->f->get( $k );
		}
		$st = $this->pdo->prepare( 'SELECT v FROM kv WHERE k = ?' );
		$st->execute( array( $k ) );
		$v = $st->fetchColumn();
		return false === $v ? null : (string) $v;
	}

	public function int( string $k ): int {
		return (int) $this->get( $k );
	}

	public function set( string $k, string $v ): void {
		if ( null !== $this->f ) {
			$this->f->set( $k, $v );
			return;
		}
		$this->pdo->prepare( 'INSERT OR REPLACE INTO kv (k, v) VALUES (?, ?)' )->execute( array( $k, $v ) );
	}

	public function delete( string $k ): void {
		if ( null !== $this->f ) {
			$this->f->delete( $k );
			return;
		}
		$this->pdo->prepare( 'DELETE FROM kv WHERE k = ?' )->execute( array( $k ) );
	}
}
