<?php
/**
 * A SQLite database in the state directory, opened through PDO and brought
 * to its schema by an ordered migration chain (Migrations). The plugin keeps
 * two: the main store (jobs, manifest, scan, database ranges) and a small
 * nonce store, separate so verifying a tick never waits for the write lock a
 * running tick holds on the main store.
 *
 * Without pdo_sqlite a store is a file store instead (Files\FileDb, GitLab
 * #120): the directory <name>.files next to where <name>.sqlite would be,
 * with the same transactions and the repositories' same results, except
 * the restore's tables (RestoreState), which need SQLite. The SQLite file
 * wins when both exist, and a host that loses pdo_sqlite cannot open its
 * SQLite store (the admin notice); a file store moves to SQLite once
 * pdo_sqlite is there (ToSqlite, GitLab #1070), and a file store whose
 * SQLite file exists takes no more writes (FileDb's retired check).
 *
 * Plain PHP, no WordPress dependency.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Store\Files\FileDb;
use KamraBackup\Store\Files\Tables;
use PDO;
use RuntimeException;

/**
 * PDO handle, transactions and migrations.
 */
final class Store {

	/** @var PDO|null */
	private $pdo;
	/** @var FileDb|null */
	private $files;
	/** @var Tables|null */
	private $tables;
	/** @var bool */
	private $in_tx = false;

	private function __construct( ?PDO $pdo, ?FileDb $files = null ) {
		$this->pdo   = $pdo;
		$this->files = $files;
	}

	/**
	 * Whether pdo_sqlite is there.
	 */
	public static function available(): bool {
		return class_exists( 'PDO' ) && in_array( 'sqlite', PDO::getAvailableDrivers(), true );
	}

	/**
	 * Whether new stores are SQLite stores here: pdo_sqlite is there and the
	 * constant KAMRA_BACKUP_FILE_STORE (tests) does not ask for file stores.
	 */
	public static function makes_sqlite(): bool {
		return self::available() && ! ( defined( 'KAMRA_BACKUP_FILE_STORE' ) && KAMRA_BACKUP_FILE_STORE );
	}

	/**
	 * The file store directory that stands for the SQLite file $file.
	 */
	public static function files_dir( string $file ): string {
		return (string) preg_replace( '/\.sqlite$/', '', $file ) . '.files';
	}

	/**
	 * Whether the store $file exists, of either kind.
	 */
	public static function exists( string $file ): bool {
		return is_file( $file ) || is_dir( self::files_dir( $file ) );
	}

	/**
	 * Whether open() would open $file as a file store: when no SQLite file
	 * exists and a file store does, or pdo_sqlite is missing, or the
	 * constant KAMRA_BACKUP_FILE_STORE asks for one (tests).
	 */
	public static function uses_files( string $file ): bool {
		if ( is_file( $file ) ) {
			return false;
		}
		return is_dir( self::files_dir( $file ) ) || ! self::makes_sqlite();
	}

	/**
	 * Whether $file can be opened here: only a SQLite store needs pdo_sqlite.
	 */
	public static function openable( string $file ): bool {
		return self::available() || ! is_file( $file );
	}

	/**
	 * Open (creating if needed) $file and migrate it, or its file store
	 * (uses_files), created with the counters $meta. A file store refuses
	 * to begin a transaction once $file exists (it moved to SQLite).
	 *
	 * @param array<int,callable(PDO):void> $migrations version => step, see Migrations
	 * @param array<string,int|string>      $meta a new file store's counters
	 * @throws RuntimeException When pdo_sqlite is missing for a SQLite store, the store cannot be opened, or its schema is newer than this code.
	 */
	public static function open( string $file, array $migrations, array $meta = array() ): self {
		if ( self::uses_files( $file ) ) {
			return new self( null, FileDb::open( self::files_dir( $file ), $meta, $file ) );
		}
		if ( ! self::available() ) {
			throw new RuntimeException( 'pdo_sqlite is not available' );
		}
		$old = umask( 0077 );
		try {
			$pdo = new PDO( 'sqlite:' . $file, null, null, array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
		} finally {
			umask( $old );
		}
		@chmod( $file, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- private state must be 0600/0700 under the PHP user; WP_Filesystem may write via FTP as another owner
		$pdo->setAttribute( PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC );
		$pdo->exec( 'PRAGMA journal_mode=TRUNCATE' ); // WAL is unsafe on network file systems common on shared hosting
		$pdo->exec( 'PRAGMA synchronous=FULL' );
		$pdo->exec( 'PRAGMA busy_timeout=5000' );
		$pdo->exec( 'PRAGMA foreign_keys=OFF' );
		$store = new self( $pdo );
		$store->migrate( $migrations );
		return $store;
	}

	/**
	 * Apply every migration above the stored user_version, in order, each in
	 * its own transaction with the version bump.
	 *
	 * @param array<int,callable(PDO):void> $migrations
	 * @throws RuntimeException When the database is newer than the code or the chain has a gap.
	 */
	private function migrate( array $migrations ): void {
		ksort( $migrations );
		$versions = array_keys( $migrations );
		if ( array() !== $versions && range( 1, count( $versions ) ) !== $versions ) {
			throw new RuntimeException( 'migration chain must be numbered 1..n without gaps' );
		}
		$have = $this->version();
		$want = count( $migrations );
		if ( $have > $want ) {
			throw new RuntimeException( "state database schema v{$have} is newer than this plugin (v{$want})" );
		}
		for ( $v = $have + 1; $v <= $want; $v++ ) {
			$this->pdo->exec( 'BEGIN IMMEDIATE' );
			try {
				call_user_func( $migrations[ $v ], $this->pdo );
				$this->pdo->exec( 'PRAGMA user_version=' . (int) $v );
				$this->pdo->exec( 'COMMIT' );
			} catch ( \Throwable $e ) {
				$this->pdo->exec( 'ROLLBACK' );
				throw $e;
			}
		}
	}

	public function version(): int {
		if ( null === $this->pdo ) {
			return 0;
		}
		return (int) $this->pdo->query( 'PRAGMA user_version' )->fetchColumn();
	}

	/**
	 * @throws RuntimeException When this is a file store.
	 */
	public function pdo(): PDO {
		if ( null === $this->pdo ) {
			throw new RuntimeException( 'the state store is a file store: this needs pdo_sqlite' );
		}
		return $this->pdo;
	}

	public function is_files(): bool {
		return null !== $this->files;
	}

	/**
	 * 'sqlite' or 'files'.
	 */
	public function kind(): string {
		return null === $this->files ? 'sqlite' : 'files';
	}

	/**
	 * The tables of a file store.
	 *
	 * @throws RuntimeException When this is a SQLite store.
	 */
	public function tables(): Tables {
		if ( null === $this->files ) {
			throw new RuntimeException( 'the state store is a SQLite store' );
		}
		if ( null === $this->tables ) {
			$this->tables = new Tables( $this->files );
		}
		return $this->tables;
	}

	public function begin(): void {
		if ( null !== $this->files ) {
			$this->files->begin();
			return;
		}
		if ( ! $this->in_tx ) {
			$this->pdo->exec( 'BEGIN IMMEDIATE' );
			$this->in_tx = true;
		}
	}

	public function commit(): void {
		if ( null !== $this->files ) {
			$this->files->commit();
			return;
		}
		if ( $this->in_tx ) {
			$this->pdo->exec( 'COMMIT' );
			$this->in_tx = false;
		}
	}

	public function rollback(): void {
		if ( null !== $this->files ) {
			$this->files->rollback();
			return;
		}
		if ( $this->in_tx ) {
			$this->pdo->exec( 'ROLLBACK' );
			$this->in_tx = false;
		}
	}

	public function in_transaction(): bool {
		return null !== $this->files ? $this->files->in_transaction() : $this->in_tx;
	}
}
