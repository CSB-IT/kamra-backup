<?php
/**
 * The restore's progress in the target database (table kbr<tok>__progress),
 * written in the same transaction as the rows it covers, so a step killed
 * at any point resumes exactly (InnoDB). The token is derived from the
 * session id: a new restore job never resumes from an older job's rows
 * (REVIEW-PHASE0 §3 M2).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use KamraBackup\Db\Connection;

/**
 * Progress rows: key => (integer, blob).
 */
final class Progress {

	/** @var Connection */
	private $db;
	/** @var string */
	public $tok;
	/** @var string */
	private $table;

	public function __construct( Connection $db, string $tok ) {
		$this->db    = $db;
		$this->tok   = $tok;
		$this->table = Connection::ident( Names::progress( $tok ) );
		$db->query( "CREATE TABLE IF NOT EXISTS {$this->table} (k VARBINARY(255) PRIMARY KEY, v BIGINT NOT NULL DEFAULT 0, s MEDIUMBLOB NULL) ENGINE=InnoDB" );
	}

	/** The job's table-name token: 6 hex from the session id. */
	public static function token( string $session ): string {
		return substr( hash( 'sha256', 'wpkamra-restore tok ' . $session ), 0, 6 );
	}

	public function v( string $k ): int {
		return (int) $this->db->scalar( "SELECT v FROM {$this->table} WHERE k = " . $this->db->quote( $k ) );
	}

	public function s( string $k ): ?string {
		$v = $this->db->scalar( "SELECT s FROM {$this->table} WHERE k = " . $this->db->quote( $k ) );
		return null === $v ? null : (string) $v;
	}

	/** Set a row (inside the caller's transaction, if any). */
	public function put( string $k, int $v, ?string $s = null ): void {
		$this->db->query(
			"REPLACE INTO {$this->table} (k, v, s) VALUES (" . $this->db->quote( $k ) . ", {$v}, "
			. ( null === $s ? 'NULL' : $this->db->quote( $s ) ) . ')'
		);
	}

	/**
	 * Add $n to a row's integer (a new row: $n and the blob $s), inside the
	 * caller's transaction.
	 */
	public function add( string $k, int $n, ?string $s = null ): void {
		$this->db->query(
			"INSERT INTO {$this->table} (k, v, s) VALUES (" . $this->db->quote( $k ) . ", {$n}, " . ( null === $s ? 'NULL' : $this->db->quote( $s ) )
			. ") ON DUPLICATE KEY UPDATE v = v + {$n}"
		);
	}

	/**
	 * The rows whose key starts with $prefix, by key.
	 *
	 * @return array<string,array{v:int,s:?string}>
	 */
	public function rows( string $prefix ): array {
		$out = array();
		foreach ( $this->db->all( "SELECT k, v, s FROM {$this->table} WHERE k LIKE " . $this->db->quote( addcslashes( $prefix, '\\%_' ) . '%' ) . ' ORDER BY k' ) as $r ) {
			$out[ (string) $r['k'] ] = array(
				'v' => (int) $r['v'],
				's' => null === $r['s'] ? null : (string) $r['s'],
			);
		}
		return $out;
	}

	/**
	 * Delete the rows of $keys.
	 *
	 * @param string[] $keys
	 */
	public function delete( array $keys ): void {
		if ( $keys ) {
			$this->db->query( "DELETE FROM {$this->table} WHERE k IN (" . implode( ', ', array_map( array( $this->db, 'quote' ), $keys ) ) . ')' );
		}
	}

	public function delete_like( string $prefix ): void {
		$this->db->query( "DELETE FROM {$this->table} WHERE k LIKE " . $this->db->quote( addcslashes( $prefix, '\\%_' ) . '%' ) );
	}

	public function drop(): void {
		$this->db->query( "DROP TABLE IF EXISTS {$this->table}" );
	}
}
