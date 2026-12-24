<?php
/**
 * The database tables of the last commit and of the current run, in the
 * file store (Store\DbTables's storage without SQLite, GitLab #120): one
 * document each, keyed by the table name.
 *
 * Plain PHP, no WordPress dependency.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store\Files;

/**
 * Table state on files.
 */
final class DbTables {

	/** @var FileDb */
	private $db;

	public function __construct( FileDb $db ) {
		$this->db = $db;
	}

	/**
	 * The rows of 'db_tables' or 'db_run', by table name in byte order.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function rows( string $doc ): array {
		$d   = $this->db->doc( $doc );
		$out = array();
		foreach ( is_array( $d ) ? $d : array() as $k => $r ) {
			foreach ( array( 'key', 'sig', 'status' ) as $f ) {
				if ( isset( $r[ $f ] ) ) {
					$r[ $f ] = FileDb::unbin( $r[ $f ] );
				}
			}
			$out[ FileDb::unbin( substr( (string) $k, 1 ) ) ] = $r;
		}
		ksort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * @param array<string,array<string,mixed>> $rows
	 */
	public function put( string $doc, array $rows ): void {
		$this->db->atomic(
			function () use ( $doc, $rows ) {
				$d = array();
				foreach ( $rows as $t => $r ) {
					foreach ( array( 'key', 'sig', 'status' ) as $f ) {
						if ( isset( $r[ $f ] ) ) {
							$r[ $f ] = FileDb::bin( (string) $r[ $f ] );
						}
					}
					$d[ 't' . FileDb::bin( (string) $t ) ] = $r;
				}
				$this->db->put_doc( $doc, $d ? $d : null );
			}
		);
	}

	/**
	 * Run $work in one transaction.
	 *
	 * @param callable():void $work
	 */
	public function atomic( callable $work ): void {
		$this->db->atomic( $work );
	}
}
