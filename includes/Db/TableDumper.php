<?php
/**
 * Writes one table's chunk files within a tick, driven by its ChunkPolicy.
 *
 * File format (PLAN §4): database/data/<table>/<NNNN>.sql, a header that
 * pins the session (charset, sql_mode, time zone), then multi-row INSERTs
 * in key order, one statement per line. A statement ends only at the
 * statement cap or a file boundary, never at a SELECT batch boundary, so a
 * chunk's bytes depend only on the rows of its range; the cursor is
 * therefore checkpointed only at statement boundaries, and a killed tick
 * truncates the file back to the checkpointed size.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Db;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Job\Deadline;
use KamraBackup\Wire\Paths;
use KamraBackup\Restore\SqlObjects;

/**
 * Table dump loop.
 */
final class TableDumper {

	const DONE   = 'done';
	const PAUSED = 'paused';
	const FLUSH  = 'flush';
	/** The chunk begun is gone or shorter than the cursor says: nothing was dumped (GitLab #1200). */
	const LOST = 'lost';

	/** Bytes per second a single-file dump is assumed to write (dump_single). */
	const SINGLE_RATE = 4e6;

	/** @var string */
	private $dir;
	/** @var int */
	private $target;
	/** @var int */
	private $stmt_max;
	/** @var int */
	private $batch_bytes;
	/** @var int */
	private $flush_bytes;
	/** @var string */
	private $charset = 'utf8mb4';

	public function __construct( string $tmp_dir, int $target, int $stmt_max, int $batch_bytes, int $flush_bytes ) {
		$this->dir         = rtrim( $tmp_dir, '/' );
		$this->target      = $target;
		$this->stmt_max    = $stmt_max;
		$this->batch_bytes = $batch_bytes;
		$this->flush_bytes = $flush_bytes;
	}

	public static function header( string $table, int $idx, string $charset = 'utf8mb4' ): string {
		return '-- wpKamra dump v1: table ' . Paths::encode_table_name( $table ) . ", chunk {$idx}\n"
			. "SET NAMES {$charset};\n"
			. "SET SESSION sql_mode = '" . Connection::SQL_MODE . "';\n"
			. "SET SESSION time_zone = '" . Connection::TIME_ZONE . "';\n";
	}

	public static function schema( string $table, string $create, string $charset = 'utf8mb4' ): string {
		return '-- wpKamra schema v1: table ' . Paths::encode_table_name( $table ) . "\n"
			. "SET NAMES {$charset};\n"
			. "SET SESSION sql_mode = '" . Connection::SQL_MODE . "';\n"
			. $create . ";\n";
	}

	public function set_charset( string $charset ): void {
		$this->charset = $charset;
	}

	public function local( string $rel ): string {
		$path = $this->dir . '/' . $rel;
		$dir  = dirname( $path );
		if ( ! is_dir( $dir ) ) {
			$old = umask( 0077 );
			@mkdir( $dir, 0700, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- private 0700 state directory, see above
			umask( $old );
		}
		return $path;
	}

	/**
	 * SHOW CREATE TABLE of $table.
	 *
	 * @throws SqlError On an SQL error.
	 */
	public static function create_table( Connection $db, string $table ): string {
		$row = $db->query( 'SHOW CREATE TABLE ' . Connection::ident( $table ) )->fetch_row();
		return (string) $row[1];
	}

	/**
	 * Identity of a schema file's CREATE TABLE: every index, default and
	 * table option, but not the AUTO_INCREMENT counter, which rows move
	 * (GitLab #597).
	 */
	public static function schema_signature( string $create ): string {
		return sha1( (string) preg_replace( '/ AUTO_INCREMENT=[0-9]+\b/', '', $create ) );
	}

	/**
	 * Write the schema file of $table with its CREATE TABLE $create and
	 * return its local path.
	 */
	public function write_schema( string $table, string $create ): string {
		$local = $this->local( Paths::db_schema_path( $table ) );
		$this->put( $local, self::schema( $table, $create, $this->charset ) );
		return $local;
	}

	/**
	 * Write the views and triggers (Paths::DB_OBJECTS_PATH, canonical
	 * statements without their ";") and return the file's local path.
	 *
	 * @param string[] $stmts
	 */
	public function write_objects( array $stmts ): string {
		$local = $this->local( Paths::DB_OBJECTS_PATH );
		$this->put( $local, SqlObjects::format_file( $this->charset, $stmts ) );
		return $local;
	}

	/**
	 * Write a header-only chunk over a stale index (left from before a
	 * restart in this run) and return its local path.
	 */
	public function write_placeholder( string $table, int $idx ): string {
		$local = $this->local( Paths::db_chunk_path( $table, $idx ) );
		$this->put( $local, self::header( $table, $idx, $this->charset ) );
		return $local;
	}

	/**
	 * Dump rows of $t until the table is done, the deadline passes, or the
	 * pending upload batch is full.
	 *
	 * @param callable():void $checkpoint persists $t and $batch with the job
	 * @return string DONE, PAUSED, FLUSH or LOST
	 * @throws SqlError On an SQL error (also mid-result).
	 */
	public function dump( Connection $db, TableInfo $info, TableCursor $t, ChunkPolicy $p, BatchUploader $batch, Deadline $deadline, callable $checkpoint ): string {
		if ( $p->single() ) {
			return $this->dump_single( $db, $info, $t, $p, $batch, $deadline );
		}
		$fh = $this->open_chunk( $t );
		if ( null === $fh ) {
			return self::LOST;
		}
		$prefix = self::insert_prefix( $info );
		$stmt   = '';
		while ( true ) {
			$hi   = $p->upper_bound( $t );
			$res  = $db->query( $p->sql( $info, $t, $hi, $db ), MYSQLI_USE_RESULT );
			$fmt  = new RowFormatter( $db->raw(), $res );
			$n    = 0;
			$got  = 0;
			$lits = 0;
			$last = null;
			$stop = false;
			$row  = $res->fetch_row();
			while ( $row ) {
				$last = $row;
				++$n;
				++$got;
				$lits += $this->append_row( $fh, $fmt, $row, $prefix, $stmt, $t );
				$cut   = $p->cut( $t, $hi, $t->bytes + strlen( $stmt ) );
				if ( '' !== $stmt && ( $cut || strlen( $stmt ) >= $this->stmt_max ) ) {
					$this->end_statement( $fh, $stmt );
					$stmt     = '';
					$t->bytes = (int) ftell( $fh );
				}
				if ( $cut ) {
					$this->advance( $t, $n, $last, $info, $fmt );
					$n = 0;
					$p->closed( $t );
					fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
					$this->close_chunk( $t, $batch );
					++$t->idx;
					$hi = null; // the next range is new, hence open
					$fh = $this->open_chunk( $t );
				}
				// At a statement boundary a big batch may stop early: for time,
				// or to upload the finished files first.
				if ( '' === $stmt && ( $deadline->expired() || ( $cut && $batch->pending_bytes() >= $this->flush_bytes ) ) ) {
					$stop = true;
					break;
				}
				$row = $res->fetch_row();
			}
			$this->end_result( $db, $res, $fh, $info );
			$this->advance( $t, $n, $last, $info, $fmt );
			$exhausted = ! $stop && $got < $t->limit;
			if ( $got > 0 ) {
				$t->limit = (int) max( 100, min( 50000, min( $this->batch_bytes, $this->target ) / max( 1, $lits / $got ) ) );
			}
			$full = $batch->pending_bytes() >= $this->flush_bytes;
			if ( $exhausted || $deadline->expired() || $full ) {
				$this->end_file_statement( $fh, $stmt, $t );
			}
			if ( $exhausted && $p->more( $t, $hi ) ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				$this->close_chunk( $t, $batch );
				++$t->idx;
				$checkpoint();
				if ( $deadline->expired() ) {
					return self::PAUSED;
				}
				if ( $batch->pending_bytes() >= $this->flush_bytes ) {
					return self::FLUSH;
				}
				$fh = $this->open_chunk( $t );
				continue;
			}
			if ( $exhausted ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				$this->close_chunk( $t, $batch );
				$p->finished( $t );
				return self::DONE;
			}
			if ( '' === $stmt ) {
				$checkpoint();
			}
			if ( $deadline->expired() ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				return self::PAUSED;
			}
			if ( $full ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				return self::FLUSH;
			}
		}
	}

	/**
	 * The single-file policy: the whole table in one query, one file and one
	 * snapshot, with no checkpoint inside. It starts only with enough of the
	 * tick left for its estimated size at SINGLE_RATE (or after it was
	 * postponed once, in a fresh tick), and starts over from scratch after
	 * a killed tick.
	 *
	 * @return string DONE, or PAUSED when postponed
	 * @throws SqlError On an SQL error (also mid-result).
	 */
	private function dump_single( Connection $db, TableInfo $info, TableCursor $t, ChunkPolicy $p, BatchUploader $batch, Deadline $deadline ): string {
		if ( ! $t->deferred && ! $deadline->fits( 1 + $t->est_bytes / self::SINGLE_RATE ) ) {
			$t->deferred = true;
			return self::PAUSED;
		}
		$t->bytes  = 0;
		$t->rows   = 0;
		$t->offset = 0;
		$fh        = $this->open_chunk( $t );
		$prefix    = self::insert_prefix( $info );
		$stmt      = '';
		$res       = $db->query( $p->sql( $info, $t, null, $db ), MYSQLI_USE_RESULT );
		$fmt       = new RowFormatter( $db->raw(), $res );
		$n         = 0;
		$last      = null;
		$row       = $res->fetch_row();
		while ( $row ) {
			$last = $row;
			++$n;
			$this->append_row( $fh, $fmt, $row, $prefix, $stmt, $t );
			if ( strlen( $stmt ) >= $this->stmt_max ) {
				$this->end_statement( $fh, $stmt );
				$stmt     = '';
				$t->bytes = (int) ftell( $fh );
			}
			$row = $res->fetch_row();
		}
		$this->end_result( $db, $res, $fh, $info );
		$this->advance( $t, $n, $last, $info, $fmt );
		$this->end_file_statement( $fh, $stmt, $t );
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->close_chunk( $t, $batch );
		$p->finished( $t );
		return self::DONE;
	}

	private static function insert_prefix( TableInfo $info ): string {
		return 'INSERT INTO ' . Connection::ident( $info->name ) . ' (' . $info->column_list() . ') VALUES ';
	}

	/**
	 * Add one row to the open statement $stmt, or write it as a statement of
	 * its own: a large row (a big BLOB or serialized option) is written
	 * piece by piece, its literal never held in memory whole (GitLab #539),
	 * after the open statement is ended. Returns the bytes of the row's
	 * literal (the SELECT batch size adapts to it).
	 *
	 * @param resource               $fh
	 * @param array<int,string|null> $row
	 */
	private function append_row( $fh, RowFormatter $fmt, array $row, string $prefix, string &$stmt, TableCursor $t ): int {
		if ( self::raw_size( $row ) >= $this->stmt_max ) {
			if ( '' !== $stmt ) {
				$this->end_statement( $fh, $stmt );
				$stmt = '';
			}
			$this->write( $fh, $prefix );
			$lits = $fmt->stream(
				$row,
				function ( string $piece ) use ( $fh ) {
					$this->write( $fh, $piece );
				}
			) + 1;
			$this->write( $fh, ";\n" );
			$t->bytes = (int) ftell( $fh );
			return $lits;
		}
		$lit  = $fmt->row( $row );
		$stmt = '' === $stmt ? $prefix . $lit : $stmt . ',' . $lit;
		return strlen( $lit ) + 1;
	}

	/**
	 * Free an unbuffered result (which drains it) and throw the error that
	 * ended it early, if any.
	 *
	 * @param \mysqli_result $res
	 * @param resource       $fh
	 * @throws SqlError When the read failed.
	 */
	private function end_result( Connection $db, $res, $fh, TableInfo $info ): void {
		$errno = $db->raw()->errno;
		$res->free(); // an unbuffered result is drained here
		if ( 0 !== $errno ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			throw new SqlError( 'SQL error while reading ' . $info->name . ': ' . $db->raw()->error, $errno );
		}
	}

	/**
	 * End the open statement, if any, and record the file's size: the
	 * position the cursor checkpoints.
	 *
	 * @param resource $fh
	 */
	private function end_file_statement( $fh, string &$stmt, TableCursor $t ): void {
		if ( '' !== $stmt ) {
			$this->end_statement( $fh, $stmt );
			$stmt = '';
		}
		fflush( $fh );
		$t->bytes = (int) ftell( $fh );
	}

	/**
	 * The bytes of a fetched row's values.
	 *
	 * @param array<int,string|null> $row
	 */
	private static function raw_size( array $row ): int {
		$n = 0;
		foreach ( $row as $v ) {
			$n += null === $v ? 0 : strlen( $v );
		}
		return $n;
	}

	/**
	 * Write a statement and its end without copying it once more.
	 *
	 * @param resource $fh
	 */
	private function end_statement( $fh, string $stmt ): void {
		$this->write( $fh, $stmt );
		$this->write( $fh, ";\n" );
	}

	/**
	 * Account rows written since the last call and remember the last key.
	 *
	 * @param array<int,?string>|null $last
	 */
	private function advance( TableCursor $t, int $n, ?array $last, TableInfo $info, RowFormatter $fmt ): void {
		$t->rows   += $n;
		$t->offset += $n;
		if ( null !== $last && $info->key_positions ) {
			$kinds = $fmt->kinds();
			$key   = array();
			$kk    = array();
			foreach ( $info->key_positions as $pos ) {
				$key[] = null === $last[ $pos ] ? null : base64_encode( (string) $last[ $pos ] );
				$kk[]  = $kinds[ $pos ];
			}
			$t->last      = $key;
			$t->key_kinds = $kk;
		}
	}

	/**
	 * Open the current chunk, dropping anything after the checkpointed size.
	 * A file shorter than that has lost rows, which ftruncate() would make
	 * up for with NUL bytes.
	 *
	 * @return resource|null null for such a file (never for a chunk not begun: 0 bytes)
	 */
	private function open_chunk( TableCursor $t ) {
		$local = $this->local( Paths::db_chunk_path( $t->name, $t->idx ) );
		$old   = umask( 0077 );
		$fh    = fopen( $local, 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		umask( $old );
		if ( false === $fh ) {
			throw new \RuntimeException( 'cannot write a database temp file' );
		}
		if ( fstat( $fh )['size'] < $t->bytes ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return null;
		}
		ftruncate( $fh, $t->bytes );
		fseek( $fh, $t->bytes );
		if ( 0 === $t->bytes ) {
			$this->write( $fh, self::header( $t->name, $t->idx, $this->charset ) );
			$t->bytes = (int) ftell( $fh );
		}
		return $fh;
	}

	/**
	 * Queue a finished chunk for upload; an empty range yields no file.
	 */
	private function close_chunk( TableCursor $t, BatchUploader $batch ): void {
		$rel   = Paths::db_chunk_path( $t->name, $t->idx );
		$local = $this->local( $rel );
		if ( $t->bytes > strlen( self::header( $t->name, $t->idx, $this->charset ) ) ) {
			$batch->add( $local, $rel );
			$t->placed_chunk( $t->idx );
			++$t->files;
			if ( $t->bytes < $this->target / 4 ) {
				++$t->small;
			}
		} else {
			@unlink( $local ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		}
		$t->bytes = 0;
	}

	/**
	 * @param resource $fh
	 */
	private function write( $fh, string $s ): void {
		if ( fwrite( $fh, $s ) !== strlen( $s ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			throw new \RuntimeException( 'short write to a database temp file (disk full?)' );
		}
	}

	private function put( string $local, string $data ): void {
		$old = umask( 0077 );
		$ok  = file_put_contents( $local, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		umask( $old );
		if ( strlen( $data ) !== $ok ) {
			throw new \RuntimeException( 'cannot write a database temp file' );
		}
	}
}
