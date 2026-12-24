<?php
/**
 * The URL search-replace over the restored tables (docs/RESTORER.md "URL
 * change"): every text column (CHAR, VARCHAR, *TEXT, JSON; never binary
 * columns, never a generated column, whose value follows its sources) of
 * every restored table, only rows that mention an old host, 200 rows per
 * transaction together with the cursor in the progress table (so a killed
 * step never replaces a row twice: the new URL may contain the old one).
 * Each value goes through Replacer::value() (serialization-safe).
 *
 * A row is told apart from the others (GitLab #129) by, in this order:
 *  - the primary key, one column or several;
 *  - else the unique key with the fewest columns (then by name) that holds
 *    no NULL;
 * walked in key order with the last key in the cursor. A key qualifies
 * when every column is whole (not a prefix), not generated and of a type
 * whose text, written back as a literal, compares and sorts exactly as the
 * stored value (integers, DECIMAL, CHAR, VARCHAR, BINARY, VARBINARY and the
 * temporal types; not FLOAT or DOUBLE, ENUM or SET, TEXT or BLOB). A key
 * column is never changed: the walk follows it; a table whose key text
 * column still mentions an old host when it is done is reported (GitLab
 * #884).
 *  - Else, a table without such a key: when every stored column compares
 *    exactly (not FLOAT, DOUBLE, spatial or another type that cannot), the
 *    rows that mention an old host are first listed in a helper table
 *    kbr<tok>__sr<ord> (a SHA-256 of every column's stored bytes, and the
 *    text columns' values), which is then walked by its own counter; each
 *    listed row is changed by an UPDATE that matches every column of the
 *    original row, LIMIT 1. Identical rows are interchangeable: each of n
 *    identical rows is listed and changed once, as a changed row no longer
 *    matches the original. The helper tables are dropped once every table
 *    is done (a restore's cleanup drops them with its temp tables). Each
 *    UPDATE scans the table from its start, so a table whose rows to
 *    change times its rows exceed BY_ROW_WORK (at most 10,000 rows to
 *    change; GitLab #865) is reported, not changed, as before 1.1.0.
 *  - Else the table, if it mentions an old host, is reported, not changed.
 *
 * A replaced value that no longer fits its column (the new address is
 * longer: MySQL refuses it with 1406 on the strict session) keeps its old
 * value and is reported (GitLab #617); the row's other columns are
 * replaced. A batch that fails is rolled back, never committed half. What
 * is reported (kept values, tables whose rows cannot be told apart) is
 * noted in the progress table with the batch or the table's end
 * ("srk:<ord>", "srn:<ord>") and read into $kept and $warnings once every
 * table is done, so a later failure or a killed step loses none of it.
 *
 * A non-transactional table (MyISAM, Aria, MEMORY: TableImporter::
 * transactional; GitLab #852) keeps every UPDATE at once, so a batch's
 * rollback cannot undo the rows it changed before a failure or a killed
 * step, and the next step would replace them again (wrong whenever the new
 * address contains the old one). Its rows are changed one at a time: the
 * row is noted first ("srp:<ord>": the cursor at the row and the digest
 * each changed column's new value will have), committed, then changed,
 * then the note is cleared with its kept values. A step that finds a note
 * finishes that row before it goes on: a keyed row's columns whose digest
 * is not the noted one yet are replaced (each column is either old or new,
 * an UPDATE of one row being atomic); a row without a key counts as
 * changed when fewer rows than the helper still lists from it on (its
 * identical rows included) have its original digests. What is left, for
 * a row without a key changed by a step that died within its UPDATEs: one
 * whose new values equal, in every column, another listed row's original
 * ones is changed once more; in one with a value too long for its column
 * (changed column by column) the value is not reported as kept, and its
 * columns not reached yet keep the old address.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Db\Connection;
use KamraBackup\Db\SqlError;
use KamraBackup\Db\TableInfo;

/**
 * Stepwise database search-replace.
 */
final class DbReplace {

	const BATCH = 200;
	const TEXT  = array( 'char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'json' );

	/** Integer and fixed-point types: their text is an exact unquoted literal. */
	const NUMERIC = array( 'tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal' );

	/** Binary strings: written as X'...' (their bytes, whatever the connection's charset). */
	const BINARY = array( 'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob' );

	/**
	 * The types a key column may have: the value read back, written as a
	 * literal, equals the stored one only, and compares as ORDER BY sorts
	 * (not FLOAT or DOUBLE, whose text is rounded; not ENUM or SET, which
	 * ORDER BY sorts by their number; not TEXT or BLOB, keyed by a prefix).
	 */
	const KEY_TYPES = array( 'tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'char', 'varchar', 'binary', 'varbinary', 'date', 'time', 'datetime', 'timestamp', 'year' );

	/**
	 * The types a row without a key is matched by: CAST(column AS BINARY)
	 * is the stored value exactly (FLOAT and DOUBLE give rounded text;
	 * spatial and other types are not listed, so not trusted).
	 */
	const EXACT_TYPES = array(
		'tinyint',
		'smallint',
		'mediumint',
		'int',
		'bigint',
		'decimal',
		'bit',
		'char',
		'varchar',
		'tinytext',
		'text',
		'mediumtext',
		'longtext',
		'json',
		'enum',
		'set',
		'binary',
		'varbinary',
		'tinyblob',
		'blob',
		'mediumblob',
		'longblob',
		'date',
		'time',
		'datetime',
		'timestamp',
		'year',
	);

	/** MySQL error: data too long for column (strict session). */
	const ER_DATA_TOO_LONG = 1406;

	/**
	 * A table without a usable key is changed row by row only while the
	 * rows to change times the table's rows stay within this (GitLab #865):
	 * each change finds its row by a scan that hashes every column, about
	 * a microsecond a row, so this bounds the table's work near 100 s of
	 * database time (10,000 rows to change in a table of 10,000; 100 in a
	 * table of a million). A larger one is reported, not changed.
	 */
	const BY_ROW_WORK = 100000000;

	/** Kept values named per table; the others are only counted. */
	const NOTED = 100;

	/** @var Connection */
	private $db;
	/** @var Progress */
	private $p;
	/** @var Replacer */
	private $r;
	/** @var string[] */
	public $warnings = array();
	/** @var int rows changed */
	public $rows = 0;
	/** @var int rows examined in committed batches, and tables finished (progress) */
	public $scanned = 0;
	/** @var string[] values left with the old address: the new one does not fit the column (read when every table is done) */
	public $kept = array();
	/** @var int values left with the old address (also those not named in $kept) */
	public $kept_count = 0;
	/** @var bool the current table rolls a batch back (GitLab #852) */
	private $tx = true;

	public function __construct( Connection $db, Progress $p, Replacer $r ) {
		$this->db = $db;
		$this->p  = $p;
		$this->r  = $r;
	}

	/**
	 * Work through $tables (ord => name) until the deadline; $labels
	 * (ord => name) names a table in the warnings when it differs (the
	 * plugin replaces in the temp tables, under their final names).
	 *
	 * @param array<int,string> $tables
	 * @param array<int,string> $labels
	 * @return bool whether every table is done ($warnings and $kept are
	 *              filled then)
	 */
	public function run( array $tables, float $deadline, array $labels = array() ): bool {
		if ( ! $this->r->active() ) {
			return true;
		}
		$worked = false; // every call makes progress, even past its deadline
		foreach ( $tables as $ord => $table ) {
			if ( 1 === $this->p->v( 'sr:' . $ord ) ) {
				continue;
			}
			if ( ( $worked && microtime( true ) >= $deadline ) || ! $this->table( (int) $ord, $table, isset( $labels[ $ord ] ) ? (string) $labels[ $ord ] : $table, $deadline ) ) {
				return false;
			}
			++$this->scanned;
			$worked = true;
		}
		foreach ( array_keys( $tables ) as $ord ) {
			if ( 1 === $this->p->v( 'srh:' . $ord ) ) { // a helper table listing a key-less table's rows
				$this->db->query( 'DROP TABLE IF EXISTS ' . Connection::ident( Names::replace_rows( $this->p->tok, (int) $ord ) ) );
				$this->p->put( 'srh:' . $ord, 0 );
			}
		}
		$this->report( $tables, $labels );
		return true;
	}

	/**
	 * Every table is done: read what the replace noted for the report
	 * (GitLab #617), also what earlier calls or failed steps committed.
	 *
	 * @param array<int,string> $tables
	 * @param array<int,string> $labels
	 */
	private function report( array $tables, array $labels ): void {
		foreach ( $tables as $ord => $table ) {
			$w = $this->p->s( 'srn:' . $ord );
			if ( null !== $w ) {
				$this->warnings[] = $w;
			}
			$n = $this->p->v( 'srk:' . $ord );
			if ( $n < 1 ) {
				continue;
			}
			$named             = (array) json_decode( (string) $this->p->s( 'srk:' . $ord ), true );
			$this->kept        = array_merge( $this->kept, $named );
			$this->kept_count += $n;
			if ( $n > count( $named ) ) {
				$this->kept[] = sprintf( 'table %s: %d more values with the new address too long for their column; the old values were kept', isset( $labels[ $ord ] ) ? (string) $labels[ $ord ] : $table, $n - count( $named ) );
			}
		}
	}

	/**
	 * Note a batch's kept values in the progress table, in the batch's
	 * transaction: counted, the first NOTED of the table named.
	 *
	 * @param string[] $kept
	 */
	private function note_kept( int $ord, array $kept ): void {
		$k     = 'srk:' . $ord;
		$named = (array) json_decode( (string) $this->p->s( $k ), true );
		$named = array_merge( $named, array_slice( $kept, 0, max( 0, self::NOTED - count( $named ) ) ) );
		$this->p->put( $k, $this->p->v( $k ) + count( $kept ), (string) json_encode( $named, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) );
	}

	private function table( int $ord, string $table, string $label, float $deadline ): bool {
		$columns = $this->columns( $table );
		$cols    = array();
		foreach ( $columns as $name => $c ) {
			if ( ! $c['generated'] && in_array( $c['type'], self::TEXT, true ) ) {
				$cols[] = (string) $name;
			}
		}
		$id    = Connection::ident( $table );
		$where = $this->mentions( $cols );
		if ( '' === $where ) {
			$this->p->put( 'sr:' . $ord, 1 );
			return true;
		}
		$key      = $this->row_key( $id, $table, $columns );
		$this->tx = TableImporter::transactional( (string) $this->db->scalar( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $this->db->quote( $table ) ) );
		if ( $key ) {
			return $this->by_key( $ord, $id, $label, $key, $columns, $cols, $where, $deadline );
		}
		if ( $this->exact( $columns ) ) {
			// listed already (a later step), or few enough rows to change one by one (GitLab #865)
			$over = 1 === $this->p->v( 'srh:' . $ord ) ? null : $this->by_row_over( $id, $where );
			if ( null === $over ) {
				return $this->by_row( $ord, $id, $label, $columns, $cols, $where, $deadline );
			}
			$this->p->put( 'srn:' . $ord, 1, "table {$label}: mentions the old address in {$over[0]} of its {$over[1]} rows, too many to change one by one without a usable primary or unique key (each change scans the table); not changed" );
			$this->p->put( 'sr:' . $ord, 1 );
			return true;
		}
		if ( null !== $this->db->scalar( "SELECT 1 FROM {$id} WHERE {$where} LIMIT 1" ) ) {
			$this->p->put( 'srn:' . $ord, 1, "table {$label}: mentions the old address but its rows cannot be told apart (no usable primary or unique key, and a column that does not compare exactly, such as FLOAT, DOUBLE or spatial); not changed" );
		}
		$this->p->put( 'sr:' . $ord, 1 );
		return true;
	}

	/**
	 * The condition of the rows whose columns $cols mention an old host
	 * (plain or URL-encoded); '' when there is nothing to match.
	 *
	 * @param string[] $cols
	 */
	private function mentions( array $cols ): string {
		$match = array();
		foreach ( $cols as $c ) {
			foreach ( $this->r->hosts() as $h ) {
				$match[] = Connection::ident( $c ) . ' LIKE ' . $this->db->quote( '%' . addcslashes( $h, '\\%_' ) . '%' );
				$match[] = Connection::ident( $c ) . ' LIKE ' . $this->db->quote( '%' . addcslashes( rawurlencode( $h ), '\\%_' ) . '%' );
			}
		}
		return $match ? '(' . implode( ' OR ', $match ) . ')' : '';
	}

	/**
	 * The table's columns in their order: name => type (DATA_TYPE, lower
	 * case), whether NULL is allowed, whether it is generated, its charset.
	 *
	 * @return array<string,array{type:string,nullable:bool,generated:bool,charset:string}>
	 */
	private function columns( string $table ): array {
		$out = array();
		foreach ( $this->db->all(
			'SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE, EXTRA, GENERATION_EXPRESSION, CHARACTER_SET_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '
			. $this->db->quote( $table ) . ' ORDER BY ORDINAL_POSITION'
		) as $c ) {
			$out[ (string) $c['COLUMN_NAME'] ] = array(
				'type'      => strtolower( (string) $c['DATA_TYPE'] ),
				'nullable'  => 'YES' === $c['IS_NULLABLE'],
				'generated' => TableInfo::is_generated( $c ),
				'charset'   => (string) $c['CHARACTER_SET_NAME'],
			);
		}
		return $out;
	}

	/**
	 * The key that tells the rows apart (see the file comment): column =>
	 * type, in the key's order; none when the table has no such key.
	 *
	 * @param array<string,array{type:string,nullable:bool,generated:bool,charset:string}> $columns
	 * @return array<string,string>
	 */
	private function row_key( string $id, string $table, array $columns ): array {
		$keys = array();
		foreach ( $this->db->all(
			'SELECT INDEX_NAME AS i, COLUMN_NAME AS c, SUB_PART AS p FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '
			. $this->db->quote( $table ) . ' AND NON_UNIQUE = 0 ORDER BY INDEX_NAME, SEQ_IN_INDEX'
		) as $r ) {
			$keys[ 'k' . $r['i'] ][] = $r; // prefixed: a numeric name stays a string key
		}
		uksort(
			$keys,
			static function ( $a, $b ) use ( $keys ): int {
				return array( 'kPRIMARY' !== $a, count( $keys[ $a ] ), $a ) <=> array( 'kPRIMARY' !== $b, count( $keys[ $b ] ), $b );
			}
		);
		foreach ( $keys as $parts ) {
			$key   = array();
			$nulls = array();
			foreach ( $parts as $p ) {
				$c = null === $p['c'] || ! isset( $columns[ (string) $p['c'] ] ) ? null : $columns[ (string) $p['c'] ]; // no name: a functional key part
				if ( null === $c || null !== $p['p'] || $c['generated'] || ! in_array( $c['type'], self::KEY_TYPES, true ) ) {
					continue 2;
				}
				$key[ (string) $p['c'] ] = $c['type'];
				if ( $c['nullable'] ) {
					$nulls[] = Connection::ident( (string) $p['c'] ) . ' IS NULL';
				}
			}
			if ( $nulls && null !== $this->db->scalar( "SELECT 1 FROM {$id} WHERE " . implode( ' OR ', $nulls ) . ' LIMIT 1' ) ) {
				continue; // a NULL does not tell rows apart
			}
			return $key;
		}
		return array();
	}

	/**
	 * Whether every stored column compares exactly by its bytes.
	 *
	 * @param array<string,array{type:string,nullable:bool,generated:bool,charset:string}> $columns
	 */
	private function exact( array $columns ): bool {
		foreach ( $columns as $c ) {
			if ( ! $c['generated'] && ! in_array( $c['type'], self::EXACT_TYPES, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The replace of a table with a key, in key order from the cursor: the
	 * last row's key (one column: its value as it was always kept; more:
	 * a JSON list of the values in base64).
	 *
	 * @param array<string,string>                                                          $key     column => type
	 * @param array<string,array{type:string,nullable:bool,generated:bool,charset:string}> $columns
	 * @param string[]                                                                      $cols    the text columns
	 */
	private function by_key( int $ord, string $id, string $label, array $key, array $columns, array $cols, string $where, float $deadline ): bool {
		$names  = array_map( 'strval', array_keys( $key ) );
		$order  = implode( ', ', array_map( array( Connection::class, 'ident' ), $names ) );
		$select = implode( ', ', array_map( array( Connection::class, 'ident' ), array_values( array_unique( array_merge( $names, $cols ) ) ) ) );
		$change = array_values( array_diff( $cols, $names ) ); // a key column is never changed
		$this->db->query( 'SET SESSION max_sort_length = 65536' ); // ORDER BY compares whole values, as the key's > does
		$this->db->query( 'SET autocommit = 0' );
		try {
			if ( 1 === $this->p->v( 'srp:' . $ord ) ) { // a non-transactional row a dead step began (GitLab #852)
				$vals  = self::cursor_values( (string) $this->p->s( 'sr:' . $ord ), count( $names ) );
				$row   = $this->db->all( "SELECT {$select} FROM {$id} WHERE " . $this->equal( $key, $vals ) );
				$noted = $this->noted( $ord );
				$kept  = array();
				$todo  = array();
				foreach ( $row ? $noted : array() as $c => $digest ) {
					if ( in_array( $c, $change, true ) && $digest !== $this->db->scalar( 'SELECT SHA2(CAST(' . Connection::ident( $c ) . " AS BINARY), 256) FROM {$id} WHERE " . $this->equal( $key, $vals ) ) ) {
						$todo[] = $c;
					}
				}
				$new = $todo ? $this->replaced( $row[0], $todo ) : array();
				if ( $new ) {
					$this->update( $label, $id, array( $this->equal( $key, $vals ) ), '', 'key ' . self::shown( $vals ), $new, array(), $kept );
				}
				$this->noted_done( $ord, $kept );
			}
			do {
				$kept   = array();
				$cursor = $this->p->s( 'sr:' . $ord );
				$after  = null === $cursor ? '' : ' AND ' . $this->after( $key, self::cursor_values( $cursor, count( $names ) ) );
				$rows   = $this->db->all( "SELECT {$select} FROM {$id} WHERE {$where}{$after} ORDER BY {$order} LIMIT " . self::BATCH );
				foreach ( $rows as $row ) {
					$new = $this->replaced( $row, $change );
					if ( ! $new ) {
						continue;
					}
					$vals = self::key_values( $row, $names );
					if ( ! $this->tx ) {
						$this->note( $ord, self::cursor_text( $vals ), $new, $columns );
					}
					$this->update( $label, $id, array( $this->equal( $key, $vals ) ), '', 'key ' . self::shown( $vals ), $new, array(), $kept );
					if ( ! $this->tx ) {
						$this->noted_done( $ord, $kept );
						$kept = array();
					}
				}
				$done = count( $rows ) < self::BATCH;
				$last = $rows ? self::cursor_text( self::key_values( $rows[ count( $rows ) - 1 ], $names ) ) : $cursor;
				if ( $done ) {
					$this->note_key_kept( $ord, $id, $label, array_values( array_intersect( $names, $cols ) ) );
				}
				$this->commit( $ord, $done, $last, $kept );
				$this->scanned += count( $rows );
				if ( $done ) {
					return true;
				}
			} while ( microtime( true ) < $deadline );
			return false;
		} catch ( \Throwable $e ) {
			// switching autocommit on would commit the batch so far without its cursor
			$this->db->try_query( 'ROLLBACK' );
			throw $e;
		} finally {
			$this->db->query( 'SET autocommit = 1' );
		}
	}

	/**
	 * A key column is never changed (the walk follows the key): the key's
	 * text columns ($keyed) that still mention an old host once the table
	 * is done are reported (GitLab #884), in the transaction of its last
	 * batch.
	 *
	 * @param string[] $keyed the key's text columns
	 */
	private function note_key_kept( int $ord, string $id, string $label, array $keyed ): void {
		$found = array();
		foreach ( $keyed as $c ) {
			$where = $this->mentions( array( $c ) );
			if ( '' !== $where && null !== $this->db->scalar( "SELECT 1 FROM {$id} WHERE {$where} LIMIT 1" ) ) {
				$found[] = $c;
			}
		}
		if ( ! $found ) {
			return;
		}
		$cols = implode( ', ', $found );
		$this->p->put( 'srn:' . $ord, 1, "table {$label}: " . ( count( $found ) > 1 ? "its key columns {$cols} mention" : "its key column {$cols} mentions" ) . ' the old address, which the replace does not change in a key (the key tells the rows apart)' );
	}

	/**
	 * Whether a table without a usable key holds too many rows to change
	 * one by one (GitLab #865): each listed row's UPDATE … LIMIT 1 scans the
	 * table from its start, hashing every column of each row it passes, so
	 * the work grows with the rows listed times the table's rows. Above
	 * BY_ROW_WORK the table is reported, not changed, as before 1.1.0.
	 *
	 * @return array{0:int,1:int}|null null when the rows fit; else [the rows to change, the table's rows]
	 */
	private function by_row_over( string $id, string $where ): ?array {
		$total = (int) $this->db->scalar( "SELECT COUNT(*) FROM {$id}" );
		if ( $total < 1 ) {
			return null;
		}
		$n = (int) $this->db->scalar( "SELECT COUNT(*) FROM {$id} WHERE {$where}" );
		return $n > intdiv( self::BY_ROW_WORK, $total ) ? array( $n, $total ) : null;
	}

	/**
	 * The replace of a table without a usable key whose columns all compare
	 * exactly: the matching rows listed once in the helper table (each
	 * column's digest, the text columns' values), then changed one by one
	 * by a full-row match, LIMIT 1, walked by the helper's counter.
	 *
	 * @param array<string,array{type:string,nullable:bool,generated:bool,charset:string}> $columns
	 * @param string[]                                                                       $cols the text columns
	 */
	private function by_row( int $ord, string $id, string $label, array $columns, array $cols, string $where, float $deadline ): bool {
		$rows_table = Connection::ident( Names::replace_rows( $this->p->tok, $ord ) );
		$digests    = array(); // column => the digest of its stored bytes
		foreach ( $columns as $name => $c ) {
			if ( ! $c['generated'] ) {
				$digests[ (string) $name ] = 'SHA2(CAST(' . Connection::ident( (string) $name ) . ' AS BINARY), 256)';
			}
		}
		if ( 1 !== $this->p->v( 'srh:' . $ord ) ) {
			// listed again from the start when a step died before it was noted
			$charset = $this->db->charset();
			if ( 1 !== preg_match( '/^[a-z0-9_]+$/D', $charset ) ) {
				throw new \RuntimeException( "unexpected connection charset {$charset}" );
			}
			$defs = array( 'n BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' );
			$into = array();
			$from = array();
			foreach ( array_values( $digests ) as $i => $d ) {
				$defs[] = "h{$i} CHAR(64) CHARACTER SET ascii NULL";
				$into[] = "h{$i}";
				$from[] = $d;
			}
			foreach ( $cols as $j => $c ) {
				$defs[] = "v{$j} LONGTEXT CHARACTER SET {$charset} NULL";
				$into[] = "v{$j}";
				$from[] = Connection::ident( $c );
			}
			$this->db->query( "DROP TABLE IF EXISTS {$rows_table}" );
			$this->db->query( "CREATE TABLE {$rows_table} (" . implode( ', ', $defs ) . ') ENGINE=InnoDB' );
			$this->db->query( "INSERT INTO {$rows_table} (" . implode( ', ', $into ) . ') SELECT ' . implode( ', ', $from ) . " FROM {$id} WHERE {$where}" );
			$this->p->put( 'srh:' . $ord, 1 );
		}
		$this->db->query( 'SET autocommit = 0' );
		try {
			if ( 1 === $this->p->v( 'srp:' . $ord ) ) { // a non-transactional row a dead step began (GitLab #852)
				$kept = array();
				$n    = (string) (int) $this->p->s( 'sr:' . $ord );
				$row  = $this->db->all( "SELECT * FROM {$rows_table} WHERE n = {$n}" );

				list( $new, $where_row, $now ) = $row ? $this->row_change( $row[0], $columns, $cols, $digests ) : array( array(), array(), array() );
				if ( $new ) {
					$same = array();
					foreach ( array_keys( $digests ) as $i => $c ) {
						$h      = $row[0][ 'h' . $i ];
						$same[] = "h{$i}" . ( null === $h ? ' IS NULL' : ' = ' . $this->db->quote( (string) $h ) );
					}
					// changed: fewer rows have its original digests than the helper lists from it on
					$left = (int) $this->db->scalar( "SELECT COUNT(*) FROM {$id} WHERE " . implode( ' AND ', $where_row ) );
					$todo = (int) $this->db->scalar( "SELECT COUNT(*) FROM {$rows_table} WHERE n >= {$n} AND " . implode( ' AND ', $same ) );
					if ( $left >= $todo ) {
						$this->update( $label, $id, $where_row, ' LIMIT 1', 'a row without a key', $new, $now, $kept );
					}
				}
				$this->noted_done( $ord, $kept );
			}
			do {
				$kept  = array();
				$after = (string) (int) $this->p->s( 'sr:' . $ord );
				$rows  = $this->db->all( "SELECT * FROM {$rows_table} WHERE n > {$after} ORDER BY n LIMIT " . self::BATCH );
				foreach ( $rows as $row ) {
					list( $new, $where_row, $now ) = $this->row_change( $row, $columns, $cols, $digests );
					if ( ! $new ) {
						continue;
					}
					if ( ! $this->tx ) {
						$this->note( $ord, (string) $row['n'], $new, $columns );
					}
					$this->update( $label, $id, $where_row, ' LIMIT 1', 'a row without a key', $new, $now, $kept );
					if ( ! $this->tx ) {
						$this->noted_done( $ord, $kept );
						$kept = array();
					}
				}
				$done = count( $rows ) < self::BATCH;
				$last = $rows ? (string) $rows[ count( $rows ) - 1 ]['n'] : $after;
				$this->commit( $ord, $done, $last, $kept );
				$this->scanned += count( $rows );
				if ( $done ) {
					return true;
				}
			} while ( microtime( true ) < $deadline );
			return false;
		} catch ( \Throwable $e ) {
			$this->db->try_query( 'ROLLBACK' );
			throw $e;
		} finally {
			$this->db->query( 'SET autocommit = 1' );
		}
	}

	/**
	 * Commit a batch with its cursor ($done: the table is finished) and its
	 * kept values (reported when every table is done).
	 *
	 * @param string[] $kept
	 */
	private function commit( int $ord, bool $done, ?string $last, array $kept ): void {
		if ( $kept ) {
			$this->note_kept( $ord, $kept );
		}
		$this->p->put( 'sr:' . $ord, $done ? 1 : 0, $last );
		$this->db->query( 'COMMIT' );
	}

	/**
	 * A helper row's change (by_row): the changed values (column => the
	 * new value's literal), the conditions of the original row (column =>
	 * its digest's match) and each changed column's match once it holds its
	 * new value.
	 *
	 * @param array<string,mixed>                                                          $row     a row of the helper table
	 * @param array<string,array{type:string,nullable:bool,generated:bool,charset:string}> $columns
	 * @param string[]                                                                      $cols    the text columns
	 * @param array<string,string>                                                          $digests column => the digest of its stored bytes
	 * @return array{0:array<string,string>,1:array<string,string>,2:array<string,string>}
	 */
	private function row_change( array $row, array $columns, array $cols, array $digests ): array {
		$values = array();
		foreach ( $cols as $j => $c ) {
			$values[ $c ] = $row[ 'v' . $j ];
		}
		$new = $this->replaced( $values, $cols );
		if ( ! $new ) {
			return array( array(), array(), array() );
		}
		$where_row = array();
		foreach ( array_keys( $digests ) as $i => $c ) {
			$h               = $row[ 'h' . $i ];
			$where_row[ $c ] = $digests[ $c ] . ( null === $h ? ' IS NULL' : ' = ' . $this->db->quote( (string) $h ) );
		}
		$now = array(); // a column's match once it holds its new value
		foreach ( $new as $c => $lit ) {
			$now[ $c ] = $digests[ $c ] . ' = SHA2(CAST(' . self::stored( $lit, $columns[ $c ] ) . ' AS BINARY), 256)';
		}
		return array( $new, $where_row, $now );
	}

	/**
	 * A new value's literal as its column stores it (its charset; a MySQL
	 * JSON column's normal form), for a digest of its bytes.
	 *
	 * @param array{type:string,nullable:bool,generated:bool,charset:string} $column
	 */
	private static function stored( string $lit, array $column ): string {
		return 'json' === $column['type'] ? "CAST({$lit} AS JSON)" : "CONVERT({$lit} USING " . self::charset( $column['charset'] ) . ')';
	}

	/**
	 * Note a non-transactional table's row before it is changed (GitLab
	 * #852): the cursor at the row, and the digest each changed column's
	 * new value will have, committed.
	 *
	 * @param array<string,string>                                                          $values  column => the new value's literal
	 * @param array<string,array{type:string,nullable:bool,generated:bool,charset:string}> $columns
	 */
	private function note( int $ord, string $cursor, array $values, array $columns ): void {
		$sums = array();
		foreach ( $values as $c => $lit ) {
			$sums[] = 'SHA2(CAST(' . self::stored( $lit, $columns[ $c ] ) . ' AS BINARY), 256) AS d' . count( $sums );
		}
		$got   = $this->db->all( 'SELECT ' . implode( ', ', $sums ) );
		$noted = array_combine( array_map( 'strval', array_keys( $values ) ), array_map( 'strval', array_values( $got[0] ) ) );
		$this->p->put( 'srp:' . $ord, 1, (string) json_encode( $noted ) );
		$this->p->put( 'sr:' . $ord, 0, $cursor );
		$this->db->query( 'COMMIT' );
	}

	/**
	 * The noted row's digests (note()): column => digest.
	 *
	 * @return array<string,string>
	 */
	private function noted( int $ord ): array {
		$noted = json_decode( (string) $this->p->s( 'srp:' . $ord ), true );
		return is_array( $noted ) ? array_map( 'strval', $noted ) : array();
	}

	/**
	 * The noted row is changed: its note cleared and its kept values noted,
	 * committed.
	 *
	 * @param string[] $kept
	 */
	private function noted_done( int $ord, array $kept ): void {
		if ( $kept ) {
			$this->note_kept( $ord, $kept );
		}
		$this->p->put( 'srp:' . $ord, 0 );
		$this->db->query( 'COMMIT' );
	}

	/**
	 * The changed values of a row's columns $cols: column => the new
	 * value's literal.
	 *
	 * @param array<string,mixed> $row
	 * @param string[]            $cols
	 * @return array<string,string>
	 */
	private function replaced( array $row, array $cols ): array {
		$out = array();
		foreach ( $cols as $c ) {
			if ( null === $row[ $c ] ) {
				continue;
			}
			$new = $this->r->value( (string) $row[ $c ] );
			if ( $new !== $row[ $c ] ) {
				$out[ $c ] = $this->db->quote( $new );
			}
		}
		return $out;
	}

	/**
	 * A key value as a literal of its column's type.
	 */
	private function literal( string $type, string $v ): string {
		if ( in_array( $type, self::NUMERIC, true ) && 1 === preg_match( '/^-?[0-9]+(\.[0-9]+)?$/D', $v ) ) {
			return $v;
		}
		if ( in_array( $type, self::BINARY, true ) ) {
			return "X'" . bin2hex( $v ) . "'";
		}
		return $this->db->quote( $v );
	}

	/**
	 * The condition of the row with key values $vals.
	 *
	 * @param array<string,string> $key
	 * @param string[]             $vals
	 */
	private function equal( array $key, array $vals ): string {
		$out = array();
		$i   = 0;
		foreach ( $key as $c => $t ) {
			$out[] = Connection::ident( (string) $c ) . ' = ' . $this->literal( $t, $vals[ $i++ ] );
		}
		return implode( ' AND ', $out );
	}

	/**
	 * The condition of the rows after key values $vals in key order. A key
	 * of several columns is written out column by column, "(a > x OR (a = x
	 * AND b > y))", not as the row comparison "(a, b) > (x, y)": the same
	 * rows (a key column holds no NULL), but MariaDB and MySQL 8.0 read the
	 * row comparison as a walk of the whole index from its start, so each
	 * batch passed every row before the cursor again (GitLab #882).
	 *
	 * @param array<string,string> $key
	 * @param string[]             $vals
	 */
	private function after( array $key, array $vals ): string {
		$or = array();
		$eq = array();
		$i  = 0;
		foreach ( $key as $c => $t ) {
			$col  = Connection::ident( (string) $c );
			$lit  = $this->literal( $t, $vals[ $i++ ] );
			$or[] = implode( ' AND ', array_merge( $eq, array( "{$col} > {$lit}" ) ) );
			$eq[] = "{$col} = {$lit}";
		}
		return 1 === count( $or ) ? $or[0] : '((' . implode( ') OR (', $or ) . '))';
	}

	/**
	 * A row's key values.
	 *
	 * @param array<string,mixed> $row
	 * @param string[]            $names
	 * @return string[]
	 */
	private static function key_values( array $row, array $names ): array {
		$out = array();
		foreach ( $names as $n ) {
			$out[] = (string) $row[ $n ];
		}
		return $out;
	}

	/**
	 * Key values as the cursor keeps them: one value as it is (as 1.0
	 * kept it), several as a JSON list of base64 strings.
	 *
	 * @param string[] $vals
	 */
	private static function cursor_text( array $vals ): string {
		return 1 === count( $vals ) ? $vals[0] : (string) json_encode( array_map( 'base64_encode', $vals ) );
	}

	/**
	 * The key values of a cursor of $n columns.
	 *
	 * @return string[]
	 */
	private static function cursor_values( string $cursor, int $n ): array {
		if ( 1 === $n ) {
			return array( $cursor );
		}
		$list = json_decode( $cursor, true );
		$out  = array();
		foreach ( is_array( $list ) && count( $list ) === $n ? $list : array() as $v ) {
			$b = is_string( $v ) ? base64_decode( $v, true ) : false;
			if ( false !== $b ) {
				$out[] = $b;
			}
		}
		if ( count( $out ) !== $n ) {
			throw new \RuntimeException( 'the search-replace cursor does not fit the table key' );
		}
		return $out;
	}

	/**
	 * Key values as a report names them.
	 *
	 * @param string[] $vals
	 */
	private static function shown( array $vals ): string {
		$s = 1 === count( $vals ) ? $vals[0] : '(' . implode( ', ', $vals ) . ')';
		return strlen( $s ) > 64 ? substr( $s, 0, 64 ) . '...' : $s;
	}

	/**
	 * A charset name from information_schema as a CONVERT target.
	 */
	private static function charset( string $name ): string {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/D', $name ) ) {
			throw new \RuntimeException( "unexpected column charset {$name}" );
		}
		return $name;
	}

	/**
	 * Replace one row's values ($values: column => the new value's
	 * literal) where $where (its conditions, by column for a row without a
	 * key) holds; $at names the row in a report. A value the column refuses
	 * as too long is left as it was and noted in $kept; the row's other
	 * columns are replaced, and a column that was changed is matched by
	 * $now's condition from then on. A full-row match ($limit) must change
	 * exactly one row.
	 *
	 * @param string[]             $where
	 * @param array<string,string> $values
	 * @param array<string,string> $now
	 * @param string[]             $kept
	 */
	private function update( string $table, string $id, array $where, string $limit, string $at, array $values, array $now, array &$kept ): void {
		$set = array();
		foreach ( $values as $c => $lit ) {
			$set[ $c ] = Connection::ident( (string) $c ) . ' = ' . $lit;
		}
		if ( $this->fits( "UPDATE {$id} SET " . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $where ) . $limit, $table, '' !== $limit ) ) {
			++$this->rows;
			return;
		}
		$changed = false;
		foreach ( $set as $c => $assign ) {
			if ( count( $set ) > 1 && $this->fits( "UPDATE {$id} SET {$assign} WHERE " . implode( ' AND ', $where ) . $limit, $table, '' !== $limit ) ) {
				$changed = true;
				if ( isset( $now[ $c ] ) ) {
					$where[ $c ] = $now[ $c ];
				}
				continue;
			}
			$kept[] = sprintf( 'table %s, column %s, %s: the value with the new address is too long for the column; the old value was kept', $table, $c, $at );
		}
		if ( $changed ) {
			++$this->rows;
		}
	}

	/**
	 * Run an UPDATE: false when a value is too long for its column (the
	 * statement changed nothing). $one: it must change exactly one row (a
	 * full-row match that found no row would leave it unreplaced).
	 *
	 * @throws SqlError On any other error.
	 * @throws \RuntimeException When $one and not one row changed.
	 */
	private function fits( string $sql, string $table, bool $one ): bool {
		try {
			$this->db->query( $sql );
		} catch ( SqlError $e ) {
			if ( self::ER_DATA_TOO_LONG !== $e->getCode() ) {
				throw $e;
			}
			return false;
		}
		if ( $one && 1 !== $this->db->raw()->affected_rows ) {
			throw new \RuntimeException( "table {$table}: a row listed for the search-replace was not found again" );
		}
		return true;
	}
}
