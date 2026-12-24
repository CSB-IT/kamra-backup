<?php
/**
 * The database chunk ranges of the file store (Store\DbRanges's storage
 * without SQLite, GitLab #120): a document per table with its ranges, and
 * a document of the tables that have any. The key signatures stay in the
 * key-value table, as with SQLite.
 *
 * Plain PHP, no WordPress dependency.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store\Files;

/**
 * Chunk ranges on files.
 */
final class DbRanges {

	/** @var FileDb */
	private $db;

	public function __construct( FileDb $db ) {
		$this->db = $db;
	}

	private static function doc( string $table ): string {
		return 'rng.' . md5( $table );
	}

	/**
	 * @return array<int,?string> idx => hi, by idx
	 */
	public function of( string $table ): array {
		$d   = $this->db->doc( self::doc( $table ) );
		$out = array();
		foreach ( is_array( $d ) ? $d : array() as $r ) {
			$out[ (int) $r[0] ] = null === $r[1] ? null : FileDb::unbin( $r[1] );
		}
		ksort( $out );
		return $out;
	}

	/**
	 * @param array<int,?string> $ranges
	 */
	private function put( string $table, array $ranges ): void {
		$rows = array();
		foreach ( $ranges as $idx => $hi ) {
			$rows[] = array( $idx, null === $hi ? null : FileDb::bin( $hi ) );
		}
		$this->db->put_doc( self::doc( $table ), $rows ? $rows : null );
		$tables = $this->tables();
		$b      = FileDb::bin( $table );
		$has    = in_array( $b, $tables, true );
		if ( $rows && ! $has ) {
			$tables[] = $b;
			$this->db->put_doc( 'rng_tables', $tables );
		} elseif ( ! $rows && $has ) {
			$this->db->put_doc( 'rng_tables', array_values( array_diff( $tables, array( $b ) ) ) );
		}
	}

	/**
	 * @return string[] base64 names of the tables with ranges
	 */
	private function tables(): array {
		$d = $this->db->doc( 'rng_tables' );
		return is_array( $d ) ? $d : array();
	}

	/**
	 * @return string[]
	 */
	public function table_names(): array {
		return array_map( array( FileDb::class, 'unbin' ), $this->tables() );
	}

	public function set( string $table, int $idx, ?string $hi ): void {
		$this->db->atomic(
			function () use ( $table, $idx, $hi ) {
				$r         = $this->of( $table );
				$r[ $idx ] = $hi;
				ksort( $r );
				$this->put( $table, $r );
			}
		);
	}

	public function close_at( string $table, int $idx ): void {
		$this->db->atomic(
			function () use ( $table, $idx ) {
				$r = array();
				foreach ( $this->of( $table ) as $i => $hi ) {
					if ( $i < $idx ) {
						$r[ $i ] = $hi;
					}
				}
				$r[ $idx ] = null;
				$this->put( $table, $r );
			}
		);
	}

	public function drop( string $table ): void {
		$this->db->atomic(
			function () use ( $table ) {
				$this->put( $table, array() );
			}
		);
	}
}
