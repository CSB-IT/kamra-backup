<?php
/**
 * Per-table dump results: db_run for the current run, db_tables as of the
 * last commit (the UPDATE_TIME skip compares against its dumped_at).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store;

use KamraBackup\Wire\Paths;

/**
 * Table result repository.
 */
final class DbTables {

	/** @var \PDO */
	private $pdo;

	/** @var Files\DbTables|null the file store's tables (GitLab #120) */
	private $f;

	public function __construct( Store $store ) {
		if ( $store->is_files() ) {
			$this->f = $store->tables()->tables();
			return;
		}
		$this->pdo = $store->pdo();
	}

	/**
	 * The committed record of $table, or null.
	 *
	 * @return array{rows:int,chunks:int,key:string,dumped_at:int,sig:string}|null
	 */
	public function committed( string $table ): ?array {
		if ( null !== $this->f ) {
			$rows = $this->f->rows( 'db_tables' );
			if ( ! isset( $rows[ $table ] ) ) {
				return null;
			}
			$r = $rows[ $table ];
			return array(
				'rows'      => (int) $r['rows'],
				'chunks'    => (int) $r['chunks'],
				'key'       => (string) $r['key'],
				'dumped_at' => (int) $r['dumped_at'],
				'sig'       => (string) $r['sig'],
			);
		}
		$st = $this->pdo->prepare( 'SELECT rows, chunks, key, dumped_at, sig FROM db_tables WHERE tbl = ?' );
		$st->execute( array( $table ) );
		$r = $st->fetch();
		if ( ! $r ) {
			return null;
		}
		return array(
			'rows'      => (int) $r['rows'],
			'chunks'    => (int) $r['chunks'],
			'key'       => (string) $r['key'],
			'dumped_at' => (int) $r['dumped_at'],
			'sig'       => (string) $r['sig'],
		);
	}

	/**
	 * The tables of the last commit.
	 *
	 * @return string[]
	 */
	public function names(): array {
		if ( null !== $this->f ) {
			return array_map( 'strval', array_keys( $this->f->rows( 'db_tables' ) ) );
		}
		return array_map( 'strval', array_column( $this->pdo->query( 'SELECT tbl FROM db_tables' )->fetchAll(), 'tbl' ) );
	}

	/**
	 * Forget everything (a new pairing: the server holds nothing yet).
	 */
	public function clear(): void {
		if ( null !== $this->f ) {
			$f = $this->f;
			$f->atomic(
				static function () use ( $f ) {
					$f->put( 'db_tables', array() );
					$f->put( 'db_run', array() );
				}
			);
			return;
		}
		$this->pdo->exec( 'DELETE FROM db_tables; DELETE FROM db_run;' );
	}

	/**
	 * Forget the committed record of $tables (run/start's recheck_tables,
	 * GitLab #770): the service's copy of each is not the committed one any
	 * more, so the next dump must not report it unchanged.
	 *
	 * @param string[] $tables
	 */
	public function forget( array $tables ): void {
		if ( null !== $this->f ) {
			$f = $this->f;
			$f->atomic(
				static function () use ( $f, $tables ) {
					$rows = $f->rows( 'db_tables' );
					foreach ( $tables as $t ) {
						unset( $rows[ $t ] );
					}
					$f->put( 'db_tables', $rows );
				}
			);
			return;
		}
		$st = $this->pdo->prepare( 'DELETE FROM db_tables WHERE tbl = ?' );
		foreach ( $tables as $t ) {
			$st->execute( array( $t ) );
		}
	}

	public function clear_run(): void {
		if ( null !== $this->f ) {
			$this->f->put( 'db_run', array() );
			return;
		}
		$this->pdo->exec( 'DELETE FROM db_run' );
	}

	/**
	 * Record a table's result in the current run.
	 */
	public function record( string $table, int $rows, int $chunks, string $status, string $key, int $dumped_at, int $snapshots, string $sig ): void {
		if ( null !== $this->f ) {
			$f = $this->f;
			$f->atomic(
				static function () use ( $f, $table, $rows, $chunks, $status, $key, $dumped_at, $snapshots, $sig ) {
					$all           = $f->rows( 'db_run' );
					$all[ $table ] = array(
						'rows'      => $rows,
						'chunks'    => $chunks,
						'status'    => $status,
						'key'       => $key,
						'dumped_at' => $dumped_at,
						'snapshots' => $snapshots,
						'sig'       => $sig,
					);
					$f->put( 'db_run', $all );
				}
			);
			return;
		}
		$this->pdo->prepare( 'INSERT OR REPLACE INTO db_run (tbl, rows, chunks, status, key, dumped_at, snapshots, sig) VALUES (?, ?, ?, ?, ?, ?, ?, ?)' )
			->execute( array( $table, $rows, $chunks, $status, $key, $dumped_at, $snapshots, $sig ) );
	}

	/**
	 * The current run's tables as wire TableInfo objects, by name.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function run_infos(): array {
		$out = array();
		if ( null !== $this->f ) {
			$run = array();
			foreach ( $this->f->rows( 'db_run' ) as $t => $r ) {
				$run[] = array_merge( $r, array( 'tbl' => (string) $t ) );
			}
		} else {
			$run = $this->pdo->query( 'SELECT * FROM db_run ORDER BY tbl' )->fetchAll();
		}
		foreach ( $run as $r ) {
			$out[] = array(
				'name'      => Paths::encode_path( (string) $r['tbl'] ),
				'rows'      => (int) $r['rows'],
				'chunks'    => (int) $r['chunks'],
				'status'    => (string) $r['status'],
				'key'       => (string) $r['key'],
				'dumped_at' => (int) $r['dumped_at'],
				'snapshots' => (int) $r['snapshots'],
			);
		}
		return $out;
	}

	/**
	 * After a commit: the run's results become the committed state.
	 */
	public function promote_run(): void {
		if ( null !== $this->f ) {
			$f = $this->f;
			$f->atomic(
				static function () use ( $f ) {
					$tables = array();
					foreach ( $f->rows( 'db_run' ) as $t => $r ) {
						$tables[ $t ] = array(
							'rows'      => $r['rows'],
							'chunks'    => $r['chunks'],
							'key'       => $r['key'],
							'dumped_at' => $r['dumped_at'],
							'sig'       => $r['sig'],
						);
					}
					$f->put( 'db_tables', $tables );
					$f->put( 'db_run', array() );
				}
			);
			return;
		}
		$this->pdo->exec( 'DELETE FROM db_tables' );
		$this->pdo->exec( 'INSERT INTO db_tables (tbl, rows, chunks, key, dumped_at, sig) SELECT tbl, rows, chunks, key, dumped_at, sig FROM db_run' );
		$this->pdo->exec( 'DELETE FROM db_run' );
	}
}
