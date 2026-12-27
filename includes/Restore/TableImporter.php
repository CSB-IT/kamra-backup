<?php
/**
 * The database import engine the plugin's restore (DbImportPhase) and the
 * standalone restorer (KamraRestore\Importer) share (GitLab #669): the
 * snapshot's tables go into temp tables kbr<tok>_<n> while the site keeps
 * running on its live tables. WordPress-free; its callers keep their own
 * bookkeeping (which tables and chunks are done), deadlines, counters and
 * warnings, and run it with autocommit off.
 *
 *  - create: the schema file becomes the temp table's CREATE, foreign keys
 *    stripped and CHECK constraints renamed (Sql::rewrite_schema; both are
 *    put back after the swap, TableSwapper::restore_constraints);
 *  - chunk: a data chunk's statements, only the dumper's INSERT shape
 *    (Sql::parse_insert), from the byte offset committed for it in the
 *    progress table (Progress) in the same transaction as the rows it
 *    covers, every COMMIT_BYTES, so a step that dies resumes at a statement
 *    boundary, never applying one twice or skipping one (InnoDB);
 *  - a statement refused for a duplicate secondary UNIQUE value (a
 *    cross-tick dump can hold one twice, REVIEW-PHASE0 §2 L4) is run again
 *    row by row (after the rows a non-transactional table kept, GitLab
 *    #552; Sql::insert_rows); the rows skipped are counted per table in the
 *    progress table ("dup:<ord>") in the transaction of the rows, so a step
 *    that fails after an intermediate commit does not lose them (GitLab
 *    #614); a primary key twice is refused (ImportError);
 *  - non-transactional tables (MyISAM, Aria, ...) cannot roll back: the one
 *    being imported is marked in the progress table ("open", mark) and a
 *    step that finds it still marked (it died) empties it and imports it
 *    again from its first chunk (restart).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use Iterator;
use RuntimeException;
use KamraBackup\Db\Connection;
use KamraBackup\Db\SqlError;

/**
 * Imports a snapshot's tables into temp tables.
 */
final class TableImporter {

	/** Commit (and record the offset) after this many bytes of SQL. */
	const COMMIT_BYTES = 1048576;

	/** @var Connection */
	private $db;
	/** @var Progress */
	private $p;

	public function __construct( Connection $db, Progress $p ) {
		$this->db = $db;
		$this->p  = $p;
	}

	/**
	 * Whether a table of $engine rolls a refused statement back (no ENGINE
	 * clause: the server's default, InnoDB).
	 */
	public static function transactional( string $engine ): bool {
		return '' === $engine || 0 === strcasecmp( 'InnoDB', $engine );
	}

	/**
	 * Create the temp table of order $ord for the snapshot's table $name
	 * from its schema file (one that a dead step created is replaced).
	 *
	 * @return array{engine:string,fks:string[],checks:array<int,array{name:string,temp:string,expr:string}>}
	 * @throws ImportError When the schema is not the dumper's.
	 * @throws SqlError When the server refuses it.
	 */
	public function create( string $schema, string $name, int $ord ): array {
		$temp = Names::temp( $this->p->tok, $ord );
		try {
			$def = Sql::rewrite_schema( $schema, $name, $temp, $this->p->tok, $ord );
		} catch ( RuntimeException $e ) {
			throw new ImportError( ImportError::STATEMENT, $e->getMessage() );
		}
		if ( '' !== $def['names'] ) {
			$this->db->query( $def['names'] );
		}
		$this->db->query( 'DROP TABLE IF EXISTS ' . Connection::ident( $temp ) );
		$this->db->query( $def['create'] ); // DDL: commits on its own
		return array(
			'engine' => $def['engine'],
			'fks'    => $def['fks'],
			'checks' => $def['checks'],
		);
	}

	/**
	 * Run a data chunk's statements into the temp table, from the offset
	 * committed for $key. After every commit $committed( $bytes ) gets the
	 * bytes of SQL it covered and says whether to go on (its answer after
	 * the chunk's last commit does not matter); $last runs in the chunk's
	 * last transaction, before its COMMIT (a caller's own "done" mark).
	 *
	 * @param array{name:string,ord:int,tx:bool,label:string} $t the snapshot's table, its order, whether it is transactional, its name in messages
	 * @param string                                          $what the chunk's name in messages
	 * @param callable(int):Iterator<int,string>             $lines the chunk's lines from a byte offset, each with its "\n"; one longer than LargeInsert::PIECE in pieces of at most that size
	 * @param callable(int):bool                              $committed
	 * @param callable():void|null                            $last
	 * @return bool whether the chunk is complete
	 * @throws ImportError When a statement is not the dumper's or holds a primary key twice.
	 * @throws SqlError When the server refuses a statement.
	 */
	public function chunk( array $t, string $key, string $what, callable $lines, callable $committed, ?callable $last = null ): bool {
		$temp    = Names::temp( $this->p->tok, $t['ord'] );
		$off     = $this->p->v( $key );
		$it      = $lines( $off );
		$pending = 0;
		while ( $it->valid() ) {
			$raw = (string) $it->current();
			$it->next();
			while ( "\n" !== substr( $raw, -1 ) && $it->valid() && ! isset( $raw[ LargeInsert::WHOLE - 1 ] ) ) {
				$raw .= $it->current();
				$it->next();
			}
			if ( "\n" !== substr( $raw, -1 ) && $it->valid() ) {
				$n = $this->large( $t, $temp, $what, $raw, $it );
			} else {
				$n = strlen( $raw );
				$this->line( $t, $temp, $what, rtrim( $raw, "\n" ) );
			}
			$pending += $n;
			$off     += $n;
			if ( $pending >= self::COMMIT_BYTES && $it->valid() ) {
				$this->p->put( $key, $off );
				$this->db->query( 'COMMIT' );
				$bytes   = $pending;
				$pending = 0;
				if ( ! $committed( $bytes ) ) {
					return false;
				}
			}
		}
		$this->p->put( $key, $off );
		if ( null !== $last ) {
			$last();
		}
		$this->db->query( 'COMMIT' );
		$committed( $pending );
		return true;
	}

	/**
	 * Run one line of a chunk: a header line or an INSERT.
	 *
	 * @param array{name:string,ord:int,tx:bool,label:string} $t
	 * @throws ImportError When it is neither.
	 */
	private function line( array $t, string $temp, string $what, string $line ): void {
		$header = Sql::header_line( $line );
		if ( null !== $header ) {
			if ( '' !== $header ) {
				$this->db->query( $header );
			}
			return;
		}
		$ins = Sql::parse_insert( $line, $t['name'], $temp );
		if ( null === $ins ) {
			throw self::unexpected( $what, $line );
		}
		$this->skipped( $t, Sql::insert_rows( $this->db, $temp, $ins, $t['tx'] ) );
	}

	/**
	 * Run one INSERT too large to be held whole (GitLab #539), of which
	 * $first is read; returns the bytes of its line.
	 *
	 * @param array{name:string,ord:int,tx:bool,label:string} $t
	 * @param Iterator<int,string>                            $it
	 * @throws ImportError When it is no INSERT, or the server does not take a value of its size.
	 */
	private function large( array $t, string $temp, string $what, string $first, Iterator $it ): int {
		$ins     = new LargeInsert(
			$this->db,
			$t['name'],
			$temp,
			static function () use ( $it ): string {
				if ( ! $it->valid() ) {
					return '';
				}
				$piece = (string) $it->current();
				$it->next();
				return $piece;
			}
		);
		$skipped = $ins->run( $first );
		if ( null === $skipped ) {
			throw self::unexpected( $what, $first );
		}
		$this->skipped( $t, $skipped );
		return $ins->bytes();
	}

	private static function unexpected( string $what, string $line ): ImportError {
		return new ImportError( ImportError::STATEMENT, 'unexpected statement in ' . $what . ': ' . substr( $line, 0, 60 ) );
	}

	/**
	 * Count the rows an INSERT skipped for a duplicate UNIQUE value.
	 *
	 * @param array{name:string,ord:int,tx:bool,label:string} $t
	 * @throws ImportError When the snapshot holds a primary key twice.
	 */
	private function skipped( array $t, int $skipped ): void {
		if ( Sql::PRIMARY_TWICE === $skipped ) {
			throw new ImportError( ImportError::PRIMARY_TWICE, 'table ' . $t['label'] . ': the snapshot holds a primary key twice' );
		}
		if ( $skipped > 0 ) {
			$this->p->add( 'dup:' . (int) $t['ord'], $skipped, $t['label'] );
		}
	}

	/**
	 * The rows skipped per table (insert), in table order.
	 *
	 * @return array<int,array{label:string,rows:int}> order => the table's name in messages, rows
	 */
	public function duplicates(): array {
		$out = array();
		foreach ( $this->p->rows( 'dup:' ) as $k => $r ) {
			if ( $r['v'] > 0 ) {
				$out[ (int) substr( $k, 4 ) ] = array(
					'label' => (string) $r['s'],
					'rows'  => $r['v'],
				);
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Mark the non-transactional table of order $ord as being imported
	 * (committed at once): a step that dies before unmark() leaves it to
	 * restart().
	 */
	public function mark( int $ord ): void {
		$this->p->put( 'open', $ord );
		$this->db->query( 'COMMIT' );
	}

	/**
	 * Nothing is being imported: every statement run is covered by the
	 * offsets committed (with whatever else the caller put in the
	 * transaction).
	 */
	public function unmark(): void {
		$this->p->put( 'open', 0 );
		$this->db->query( 'COMMIT' );
	}

	/**
	 * The order of the table a dead step left marked, or 0.
	 */
	public function marked(): int {
		return $this->p->v( 'open' );
	}

	/**
	 * Empty the temp table of order $ord to import it again from its first
	 * chunk: the offsets committed for its chunks ($keys, with any other
	 * progress rows of its own the caller names) and its skipped rows
	 * (counted again with the rows) are deleted.
	 *
	 * @param string[] $keys
	 */
	public function restart( int $ord, array $keys ): void {
		$this->db->query( 'TRUNCATE TABLE ' . Connection::ident( Names::temp( $this->p->tok, $ord ) ) );
		$keys[] = 'dup:' . $ord;
		$this->p->delete( $keys );
		$this->db->query( 'COMMIT' );
	}
}
