<?php
/**
 * Database chunk boundaries (PLAN §0): range idx of a table covers the keys
 * (hi of idx-1, hi]; the last range is open (hi NULL). Recorded at a table's
 * first dump and reused afterwards, so an unchanged range yields a
 * byte-identical chunk file. hi is a JSON list of base64 key values.
 *
 * The bounds are only meaningful for the key they were cut by, so the key
 * signature (TableInfo::key_signature) is kept with them, as the kv entry
 * db_ranges_key:<table> (GitLab #524). for_key() hands out a table's ranges
 * only for that key; a table whose key changed between runs is re-cut.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store;

/**
 * Range repository.
 */
final class DbRanges {

	const KEY_PREFIX = 'db_ranges_key:';

	/** @var \PDO */
	private $pdo;

	/** @var Files\DbRanges|null the file store's table (GitLab #120) */
	private $f;
	/** @var Files\Kv|null */
	private $kv;

	public function __construct( Store $store ) {
		if ( $store->is_files() ) {
			$this->f  = $store->tables()->ranges();
			$this->kv = $store->tables()->kv();
			return;
		}
		$this->pdo = $store->pdo();
	}

	/**
	 * Upper bounds by index (null: the open last range).
	 *
	 * @return array<int,?string>
	 */
	public function of( string $table ): array {
		if ( null !== $this->f ) {
			return $this->f->of( $table );
		}
		$st = $this->pdo->prepare( 'SELECT idx, hi FROM db_ranges WHERE tbl = ? ORDER BY idx' );
		$st->execute( array( $table ) );
		$out = array();
		foreach ( $st->fetchAll() as $r ) {
			$out[ (int) $r['idx'] ] = null === $r['hi'] ? null : (string) $r['hi'];
		}
		return $out;
	}

	/**
	 * The ranges of $table if they were cut by the key $key_sig of $columns
	 * columns, else none (they are dropped and the table is cut anew). Ranges
	 * recorded without a key signature (plugin 1.0.0) are kept only when the
	 * table's columns and key are those of its last committed dump
	 * ($same_table) and every bound has one value per key column: a key
	 * changed to other columns of the same number would otherwise keep
	 * bounds that are not ordered by the new key, and the chunks would no
	 * longer follow the ranges (some empty, one with the rest).
	 * Records $key_sig as the key of the table's ranges from now on.
	 *
	 * @return array<int,?string>
	 */
	public function for_key( string $table, string $key_sig, int $columns, bool $same_table ): array {
		$ranges = $this->of( $table );
		$stored = $this->key_of( $table );
		if ( $ranges && $stored !== $key_sig && ( null !== $stored || ! $same_table || ! self::shaped( $ranges, $columns ) ) ) {
			$this->drop( $table );
			$ranges = array();
		}
		if ( null !== $this->kv ) {
			$this->kv->set( self::KEY_PREFIX . $table, $key_sig );
			return $ranges;
		}
		$this->pdo->prepare( 'INSERT OR REPLACE INTO kv (k, v) VALUES (?, ?)' )->execute( array( self::KEY_PREFIX . $table, $key_sig ) );
		return $ranges;
	}

	/**
	 * The key signature $table's ranges were cut by; null when unknown.
	 */
	public function key_of( string $table ): ?string {
		if ( null !== $this->kv ) {
			return $this->kv->get( self::KEY_PREFIX . $table );
		}
		$st = $this->pdo->prepare( 'SELECT v FROM kv WHERE k = ?' );
		$st->execute( array( self::KEY_PREFIX . $table ) );
		$v = $st->fetchColumn();
		return false === $v ? null : (string) $v;
	}

	/**
	 * Whether every recorded bound is a list of $columns key values.
	 *
	 * @param array<int,?string> $ranges
	 */
	private static function shaped( array $ranges, int $columns ): bool {
		foreach ( $ranges as $hi ) {
			if ( null === $hi ) {
				continue;
			}
			$v = json_decode( $hi, true );
			if ( ! is_array( $v ) || count( $v ) !== $columns ) {
				return false;
			}
		}
		return true;
	}

	public function set( string $table, int $idx, ?string $hi ): void {
		if ( null !== $this->f ) {
			$this->f->set( $table, $idx, $hi );
			return;
		}
		$this->pdo->prepare( 'INSERT OR REPLACE INTO db_ranges (tbl, idx, hi) VALUES (?, ?, ?)' )->execute( array( $table, $idx, $hi ) );
	}

	/**
	 * Make $idx the open last range and drop the ranges after it.
	 */
	public function close_at( string $table, int $idx ): void {
		if ( null !== $this->f ) {
			$this->f->close_at( $table, $idx );
			return;
		}
		$this->set( $table, $idx, null );
		$this->pdo->prepare( 'DELETE FROM db_ranges WHERE tbl = ? AND idx > ?' )->execute( array( $table, $idx ) );
	}

	public function drop( string $table ): void {
		if ( null !== $this->f && null !== $this->kv ) {
			$this->f->drop( $table );
			$this->kv->delete( self::KEY_PREFIX . $table );
			return;
		}
		$this->pdo->prepare( 'DELETE FROM db_ranges WHERE tbl = ?' )->execute( array( $table ) );
		$this->pdo->prepare( 'DELETE FROM kv WHERE k = ?' )->execute( array( self::KEY_PREFIX . $table ) );
	}

	/**
	 * Drop the ranges of tables not in $keep (dropped tables).
	 *
	 * @param string[] $keep
	 */
	public function retain( array $keep ): void {
		if ( null !== $this->f && null !== $this->kv ) {
			$k = array_flip( $keep );
			$t = $this->f->table_names();
			foreach ( $this->kv->keys( self::KEY_PREFIX ) as $key ) {
				$t[] = substr( $key, strlen( self::KEY_PREFIX ) );
			}
			foreach ( array_unique( $t ) as $table ) {
				if ( ! isset( $k[ (string) $table ] ) ) {
					$this->drop( (string) $table );
				}
			}
			return;
		}
		$st = $this->pdo->prepare( 'SELECT tbl FROM db_ranges UNION SELECT substr(k, ?) FROM kv WHERE substr(k, 1, ?) = ?' );
		$st->execute( array( strlen( self::KEY_PREFIX ) + 1, strlen( self::KEY_PREFIX ), self::KEY_PREFIX ) );
		$k = array_flip( $keep );
		foreach ( $st->fetchAll( \PDO::FETCH_COLUMN ) as $t ) { // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__PDO -- the plugin's own SQLite state store, not the WordPress database
			if ( ! isset( $k[ (string) $t ] ) ) {
				$this->drop( (string) $t );
			}
		}
	}
}
