<?php
/**
 * Imports the snapshot's tables into per-job temp tables kbr<tok>_<n>
 * (PLAN §0, §6; ported from the spike's ImportPhase), while the site keeps
 * running on its live tables. The SQL work is TableImporter's, the engine
 * the standalone restorer shares (GitLab #669): the schema file becomes
 * the temp table's CREATE (foreign keys stripped, CHECKs renamed), the data
 * chunks run statement by statement (only the dumper's INSERT shape) on the
 * restore's own connection with the pinned sql_mode and time_zone, exactly
 * once for InnoDB (the byte offset committed with the rows), a
 * non-transactional table cut by a dead tick imported again, rows with a
 * duplicate secondary UNIQUE value skipped and counted. This phase keeps
 * the plan's bookkeeping (RestoreState: tables created and imported,
 * chunks done), the tick's deadline (a commit goes on while the observed
 * rate says the next one fits), the job's counters and warnings, and turns
 * the engine's refusals into the job's failure codes.
 *
 * The set's token is registered (TableSet) before the first table is
 * created, so a failed restore's tables are dropped by the next.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.WP.AlternativeFunctions -- reads the private downloaded chunk files line by line
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use Generator;
use RuntimeException;
use Throwable;
use KamraBackup\Db\Connection;
use KamraBackup\Db\SqlError;
use KamraBackup\Job\Context;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\Failure;
use KamraBackup\Job\Job;
use KamraBackup\Job\Phase;
use KamraBackup\Store\RestoreState;
use KamraBackup\Wire\Paths;

defined( 'ABSPATH' ) || exit;

/**
 * The database import phase.
 */
final class DbImportPhase implements Phase {

	/** Commit (and record progress) after this many bytes of SQL. */
	const COMMIT_BYTES = TableImporter::COMMIT_BYTES;

	/** @var Context */
	private $ctx;
	/** @var RestoreState */
	private $rs;
	/** @var Connection */
	private $db;
	/** @var TableImporter */
	private $imp;
	/** @var string */
	private $tok = '';

	public function __construct( Context $ctx ) {
		$this->ctx = $ctx;
		$this->rs  = $ctx->restore();
	}

	public function step( Job $job, Deadline $deadline ): bool {
		$tables = $this->rs->tables();
		if ( ! RestoreScope::of( $job )->db || ! $tables ) {
			return true; // a snapshot without tables never empties the database
		}
		$this->tok = (string) $job->run( 'tok' );
		$this->db  = Setup::db( $this->ctx );
		try {
			$this->imp = new TableImporter( $this->db, new Progress( $this->db, $this->tok ) );
			TableSet::register( $this->ctx->kv(), $this->tok );
			$this->restart_cut( $job, $tables );
			$this->ctx->checkpoint( $job );
			$this->db->query( 'SET autocommit = 0' );
			foreach ( $tables as $t ) {
				if ( 'imported' === $t['state'] ) {
					continue;
				}
				if ( $deadline->expired() || ! $this->table( $job, $t, $deadline ) ) {
					$this->imp->unmark(); // every statement run is covered by a committed offset
					return false;
				}
			}
			$this->report_duplicates( $job );
			return true;
		} catch ( Failure $e ) {
			// a final refusal before the swap: nothing of the site changed;
			// the temp tables go now
			$this->db->try_query( 'ROLLBACK' );
			$this->drop_set();
			throw $e;
		} catch ( ImportError $e ) {
			$this->db->try_query( 'ROLLBACK' );
			$this->drop_set();
			throw self::failure( $e );
		} catch ( SqlError $e ) {
			$this->db->try_query( 'ROLLBACK' ); // never commit a half-applied chunk
			throw new RuntimeException( $e->getMessage(), 0, $e );
		} catch ( Throwable $e ) {
			$this->db->try_query( 'ROLLBACK' );
			throw $e;
		} finally {
			$this->db->close();
		}
	}

	/**
	 * The job's failure for a refusal of the engine.
	 */
	private static function failure( ImportError $e ): Failure {
		if ( ImportError::PRIMARY_TWICE === $e->kind() ) {
			return new Failure( Failure::RESTORE_DUP_KEY, $e->getMessage() . '; this attempt changed nothing' );
		}
		if ( ImportError::TOO_LARGE === $e->kind() ) {
			return new Failure( Failure::RESTORE_VALUE, $e->getMessage() . '; this attempt changed nothing. Raise max_allowed_packet, or restore without this table' );
		}
		return new Failure( Failure::RESTORE_SQL, $e->getMessage() );
	}

	/**
	 * Import one table (or as much as the deadline allows).
	 *
	 * @param array<string,mixed> $t
	 */
	private function table( Job $job, array $t, Deadline $deadline ): bool {
		$name   = $t['name'];
		$schema = Paths::db_schema_path( $name );
		$files  = $this->rs->db_files( $schema, 'data/' . Paths::encode_table_name( $name ) . '/' );
		if ( 'pending' === $t['state'] ) {
			$file = null;
			foreach ( $files as $f ) {
				$file = $f['path'] === $schema ? $f : $file;
			}
			if ( null === $file ) {
				throw new Failure( Failure::RESTORE_SQL, 'no schema file for table ' . $name );
			}
			$def = $this->imp->create( (string) file_get_contents( DownloadPhase::tmp_file( $this->ctx, $file['id'] ) ), $name, $t['ord'] );
			$this->rs->table_created( $name, $def['engine'], $def['fks'], $def['checks'] );
			$this->ctx->checkpoint( $job );
			$t['engine'] = $def['engine'];
		}
		$tx = TableImporter::transactional( (string) $t['engine'] );
		if ( ! $tx ) {
			$this->imp->mark( $t['ord'] ); // emptied and imported again if a tick dies in it
		}
		$ref = array(
			'name'  => $name,
			'ord'   => (int) $t['ord'],
			'tx'    => $tx,
			'label' => $name,
		);
		foreach ( $files as $f ) {
			if ( $f['path'] === $schema || $f['done'] ) {
				continue;
			}
			if ( $deadline->expired() || ! $this->chunk( $job, $ref, $f, $deadline ) ) {
				return false;
			}
			$this->rs->set_done( $f['id'] );
			$job->count( 'restore_chunks_imported' );
			$this->ctx->checkpoint( $job );
		}
		if ( ! $tx ) {
			$this->imp->unmark();
		}
		$this->rs->set_table_state( $name, 'imported' );
		$job->count( 'restore_tables_imported' );
		$this->ctx->checkpoint( $job );
		return true;
	}

	/**
	 * Run one chunk file from the offset committed for it, while the
	 * observed rate says that the next commit fits before the deadline.
	 *
	 * @param array{name:string,ord:int,tx:bool,label:string} $ref
	 * @param array<string,mixed>                             $f
	 */
	private function chunk( Job $job, array $ref, array $f, Deadline $deadline ): bool {
		$path = DownloadPhase::tmp_file( $this->ctx, $f['id'] );
		$what = Paths::display_path( $f['path'] );
		$t0   = microtime( true );
		$done = $this->imp->chunk(
			$ref,
			(string) $f['id'],
			$what,
			static function ( int $offset ) use ( $path, $what ): Generator {
				return self::lines( $path, $offset, $what );
			},
			static function ( int $bytes ) use ( $job, $deadline, &$t0 ): bool {
				$job->count( 'restore_sql_bytes', $bytes );
				$rate = $bytes / max( 0.001, microtime( true ) - $t0 );
				$t0   = microtime( true );
				return $deadline->fits( 1.5 * TableImporter::COMMIT_BYTES / $rate );
			}
		);
		if ( $done ) {
			$job->work();
		}
		return $done;
	}

	/**
	 * A downloaded chunk's lines from a byte offset, each with its "\n", a
	 * long one in pieces (TableImporter::chunk).
	 *
	 * @return Generator<int,string>
	 * @throws RuntimeException When the file cannot be read.
	 */
	private static function lines( string $path, int $offset, string $what ): Generator {
		$fh = fopen( $path, 'rb' );
		if ( false === $fh ) {
			throw new RuntimeException( 'restore: cannot read the chunk ' . $what );
		}
		try {
			if ( -1 === fseek( $fh, $offset ) ) {
				throw new RuntimeException( 'restore: cannot read the chunk ' . $what );
			}
			while ( true ) {
				$line = fgets( $fh, LargeInsert::PIECE + 1 );
				if ( false === $line ) {
					return;
				}
				yield $line;
			}
		} finally {
			fclose( $fh );
		}
	}

	/**
	 * The import is complete: the rows skipped per table go into the job
	 * (run "duplicates", the restore_duplicate_rows counter and warning),
	 * read for the admin notice and the tick's final message.
	 */
	private function report_duplicates( Job $job ): void {
		$dups = array();
		foreach ( $this->imp->duplicates() as $d ) {
			$dups[ $d['label'] ] = $d['rows'];
			$job->count( 'restore_duplicate_rows', $d['rows'] );
			$job->warn( 'restore_duplicate_rows', '', sprintf( 'table %s: %d rows with a duplicate UNIQUE value were skipped', $d['label'], $d['rows'] ) );
		}
		if ( $dups ) {
			$job->set_run( 'duplicates', $dups );
		}
	}

	/**
	 * Drop the set's temp and progress tables after a final refusal (best
	 * effort: what cannot be dropped stays registered for the next
	 * restore's cleanup).
	 */
	private function drop_set(): void {
		$set = new TableSet( $this->db, $this->tok );
		try {
			$set->drop_temps();
			$set->drop_progress();
		} catch ( SqlError $e ) {
			return;
		}
		TableSet::forget( $this->ctx->kv(), $this->tok );
	}

	/**
	 * After a dead tick: empty the non-transactional table that was being
	 * imported (TableImporter::mark) and import it again from its first
	 * chunk. The mark stays until the table is marked again, so a tick that
	 * dies before the job's checkpoint restarts it again. A tick of an
	 * earlier version that died left the cursor "open" instead: the
	 * non-transactional table begun then is imported again.
	 *
	 * @param array<int,array<string,mixed>> $tables
	 */
	private function restart_cut( Job $job, array $tables ): void {
		$legacy = (bool) $job->cursor( 'open' );
		$cut    = $this->imp->marked();
		$job->set_cursor( 'open', null );
		foreach ( $tables as $t ) {
			if ( 'created' !== $t['state'] || TableImporter::transactional( (string) $t['engine'] ) || ( ! $legacy && (int) $t['ord'] !== $cut ) ) {
				continue;
			}
			$keys = array();
			$fs   = $this->rs->db_files( Paths::db_schema_path( $t['name'] ), 'data/' . Paths::encode_table_name( $t['name'] ) . '/' );
			foreach ( $fs as $f ) {
				$keys[] = (string) $f['id'];
			}
			$this->imp->restart( (int) $t['ord'], $keys );
			foreach ( $fs as $f ) {
				$this->rs->set_not_done( $f['id'] );
			}
			$job->count( 'restore_nontx_restarts' );
			$job->warn( 'restore_table_restarted', '', 'table ' . $t['name'] . ': non-transactional engine, imported again after a dead tick' );
		}
	}
}
