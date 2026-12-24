<?php
/**
 * Columns and ordering key of one table, read from information_schema.
 *
 * Key strategy (wire TableInfo.key):
 *  - pk:     a primary key, single or composite: keyset pagination;
 *  - unique: no PK, but a UNIQUE index over NOT NULL columns: the same;
 *  - none:   neither: one file when small, else LIMIT/OFFSET.
 *
 * signature() covers the dumped columns, their types and the key, so a
 * schema change in the middle of a multi-tick dump is noticed
 * (REVIEW-PHASE0 §2 M4) and the table restarts.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Db;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Wire;

/**
 * Table metadata.
 */
final class TableInfo {

	/** @var string */
	public $name;
	/** @var string[] dumped columns (generated columns excluded) */
	public $columns = array();
	/** @var string[] DATA_TYPE per dumped column */
	public $types = array();
	/** @var string[] COLUMN_TYPE per dumped column */
	public $column_types = array();
	/** @var string Wire::TABLE_KEY_* */
	public $key_type = Wire::TABLE_KEY_NONE;
	/** @var string[] */
	public $key_columns = array();
	/** @var int[] positions of the key columns within $columns */
	public $key_positions = array();

	/**
	 * Null when the table does not exist (any more).
	 *
	 * @throws SqlError On an SQL error.
	 */
	public static function load( Connection $db, string $table ): ?self {
		$t       = new self();
		$t->name = $table;
		$q       = $db->quote( $table );
		$cols    = $db->all(
			"SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, EXTRA, GENERATION_EXPRESSION FROM information_schema.COLUMNS
			 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = {$q} ORDER BY ORDINAL_POSITION"
		);
		if ( ! $cols ) {
			return null;
		}
		$nullable = array();
		foreach ( $cols as $c ) {
			$nullable[ $c['COLUMN_NAME'] ] = 'YES' === $c['IS_NULLABLE'];
			if ( self::is_generated( $c ) ) {
				continue; // VIRTUAL/STORED generated columns cannot be inserted
			}
			$t->columns[]      = (string) $c['COLUMN_NAME'];
			$t->types[]        = strtolower( (string) $c['DATA_TYPE'] );
			$t->column_types[] = strtolower( (string) $c['COLUMN_TYPE'] );
		}
		$indexes = array();
		foreach ( $db->all(
			"SELECT INDEX_NAME, COLUMN_NAME, SUB_PART FROM information_schema.STATISTICS
			 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = {$q} AND NON_UNIQUE = 0
			 ORDER BY INDEX_NAME = 'PRIMARY' DESC, INDEX_NAME, SEQ_IN_INDEX"
		) as $i ) {
			$indexes[ $i['INDEX_NAME'] ][] = $i;
		}
		foreach ( $indexes as $name => $parts ) {
			$usable = true;
			foreach ( $parts as $p ) {
				if ( null !== $p['SUB_PART'] || ! in_array( $p['COLUMN_NAME'], $t->columns, true )
					|| ( 'PRIMARY' !== $name && $nullable[ $p['COLUMN_NAME'] ] ) ) {
					$usable = false;
				}
			}
			if ( $usable ) {
				$t->key_type    = 'PRIMARY' === $name ? Wire::TABLE_KEY_PK : Wire::TABLE_KEY_UNIQUE;
				$t->key_columns = array_map( 'strval', array_column( $parts, 'COLUMN_NAME' ) );
				break;
			}
		}
		foreach ( $t->key_columns as $k ) {
			$t->key_positions[] = (int) array_search( $k, $t->columns, true );
		}
		return $t;
	}

	/**
	 * True for VIRTUAL/STORED generated columns only. MySQL 8 also reports
	 * DEFAULT_GENERATED in EXTRA for ordinary columns with an expression
	 * default (DEFAULT CURRENT_TIMESTAMP, DEFAULT (uuid())); those are dumped.
	 *
	 * @param array<string,mixed> $c information_schema.COLUMNS row
	 */
	public static function is_generated( array $c ): bool {
		$extra = (string) $c['EXTRA'];
		if ( 1 === preg_match( '/\b(VIRTUAL|STORED|PERSISTENT) GENERATED\b/i', $extra ) ) {
			return true;
		}
		$expr = isset( $c['GENERATION_EXPRESSION'] ) ? (string) $c['GENERATION_EXPRESSION'] : '';
		return '' !== $expr && false === stripos( $extra, 'DEFAULT_GENERATED' );
	}

	/**
	 * Whether a column cannot be ordered by exactly (sorting uses only a
	 * prefix of TEXT, BLOB, JSON and spatial values).
	 */
	public function has_lob(): bool {
		foreach ( $this->types as $t ) {
			if ( 1 === preg_match( '/(text|blob|json|geometry|point|linestring|polygon|geometrycollection)$/', $t ) ) {
				return true;
			}
		}
		return false;
	}

	public function signature(): string {
		return sha1( (string) json_encode( array( $this->columns, $this->column_types, $this->key_type, $this->key_columns ) ) );
	}

	public function key_signature(): string {
		return sha1( (string) json_encode( array( $this->key_type, $this->key_columns ) ) );
	}

	/**
	 * SELECT expressions. Two types do not survive the text protocol as is:
	 *  - FLOAT prints with 6 significant digits; widened to DOUBLE it prints
	 *    the exact value, which rounds back to the same FLOAT (by "* 1e0",
	 *    which keeps a -0 negative, where "+ 0e0" made it 0: GitLab #853);
	 *  - BIT arrives as raw bytes from libmysqlclient but as a decimal string
	 *    from mysqlnd; "+ 0" makes it an integer for both.
	 */
	public function select_list(): string {
		$out = array();
		foreach ( $this->columns as $i => $c ) {
			$q = Connection::ident( $c );
			if ( 'float' === $this->types[ $i ] ) {
				$out[] = "({$q} * 1e0)";
			} elseif ( 'bit' === $this->types[ $i ] ) {
				$out[] = "({$q} + 0)";
			} else {
				$out[] = $q;
			}
		}
		return implode( ',', $out );
	}

	public function column_list(): string {
		return implode( ',', array_map( array( Connection::class, 'ident' ), $this->columns ) );
	}

	/**
	 * ORDER BY over every column in which only identical rows tie: strings
	 * by their bytes (a collation may call 'a' and 'A', or 'x' and 'x ',
	 * equal), FLOAT and DOUBLE also by their text (-0 and 0); GitLab #538.
	 */
	public function exact_order(): string {
		$out = array();
		foreach ( $this->columns as $i => $c ) {
			$q = Connection::ident( $c );
			if ( in_array( $this->types[ $i ], array( 'char', 'varchar' ), true ) ) {
				$out[] = "CAST({$q} AS BINARY)";
			} elseif ( in_array( $this->types[ $i ], array( 'float', 'double', 'real' ), true ) ) {
				$out[] = "{$q},CAST({$q} AS BINARY)";
			} else {
				$out[] = $q;
			}
		}
		return implode( ',', $out );
	}

	public function order_by(): string {
		return implode( ',', array_map( array( Connection::class, 'ident' ), $this->key_columns ) );
	}

	/**
	 * "key > last" for single or composite keys, expanded to
	 * (a > ?) OR (a = ? AND b > ?) ..., which MariaDB and MySQL both turn into
	 * range scans (row constructors are not optimised everywhere).
	 *
	 * @param string[] $lit SQL literals of the key values
	 */
	public function keyset_gt( array $lit ): string {
		$or = array();
		$n  = $this->key_arity( $lit );
		for ( $i = 0; $i < $n; $i++ ) {
			$and = array();
			for ( $j = 0; $j < $i; $j++ ) {
				$and[] = Connection::ident( $this->key_columns[ $j ] ) . ' = ' . $lit[ $j ];
			}
			$and[] = Connection::ident( $this->key_columns[ $i ] ) . ' > ' . $lit[ $i ];
			$or[]  = '(' . implode( ' AND ', $and ) . ')';
		}
		return implode( ' OR ', $or );
	}

	/**
	 * "key <= hi" (the inclusive upper bound of a range).
	 *
	 * @param string[] $lit
	 */
	public function keyset_le( array $lit ): string {
		$or = array();
		$n  = $this->key_arity( $lit );
		for ( $i = 0; $i <= $n; $i++ ) {
			$and = array();
			$eq  = min( $i, $n );
			for ( $j = 0; $j < $eq; $j++ ) {
				$and[] = Connection::ident( $this->key_columns[ $j ] ) . ' = ' . $lit[ $j ];
			}
			if ( $i < $n ) {
				$and[] = Connection::ident( $this->key_columns[ $i ] ) . ' < ' . $lit[ $i ];
			}
			$or[] = '(' . implode( ' AND ', $and ) . ')';
		}
		return implode( ' OR ', $or );
	}

	/**
	 * The number of key columns, checked against the key values given: a
	 * bound of another key (GitLab #524) must not become broken SQL.
	 *
	 * @param string[] $lit
	 * @throws \LogicException When the counts differ.
	 */
	private function key_arity( array $lit ): int {
		$n = count( $this->key_columns );
		if ( count( $lit ) !== $n || array_values( $lit ) !== $lit ) {
			throw new \LogicException( 'a key bound of ' . $this->name . ' has ' . count( $lit ) . ' values for ' . $n . ' key columns' );
		}
		return $n;
	}
}
