<?php
/**
 * The key-value table of the file store (Store\Kv's API without SQLite,
 * GitLab #120): one document of every key and value, base64-encoded so
 * any bytes are kept. The values are few and small (run ids, times,
 * links kept for a few minutes).
 *
 * Plain PHP, no WordPress dependency.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store\Files;

/**
 * Key-value pairs on files.
 */
final class Kv {

	/** @var FileDb */
	private $db;

	public function __construct( FileDb $db ) {
		$this->db = $db;
	}

	/**
	 * @return array<string,string> 'k' . base64 key => base64 value
	 */
	private function all(): array {
		$d = $this->db->doc( 'kv' );
		return is_array( $d ) ? $d : array();
	}

	public function get( string $k ): ?string {
		$d = $this->all();
		$b = 'k' . FileDb::bin( $k );
		return isset( $d[ $b ] ) ? FileDb::unbin( $d[ $b ] ) : null;
	}

	public function set( string $k, string $v ): void {
		$this->db->atomic(
			function () use ( $k, $v ) {
				$d                            = $this->all();
				$d[ 'k' . FileDb::bin( $k ) ] = FileDb::bin( $v );
				$this->db->put_doc( 'kv', $d );
			}
		);
	}

	public function delete( string $k ): void {
		$this->db->atomic(
			function () use ( $k ) {
				$d = $this->all();
				$b = 'k' . FileDb::bin( $k );
				if ( isset( $d[ $b ] ) ) {
					unset( $d[ $b ] );
					$this->db->put_doc( 'kv', $d );
				}
			}
		);
	}

	/**
	 * The keys that start with $prefix.
	 *
	 * @return string[]
	 */
	public function keys( string $prefix ): array {
		$out = array();
		foreach ( array_keys( $this->all() ) as $b ) {
			$k = FileDb::unbin( substr( (string) $b, 1 ) );
			if ( 0 === strncmp( $k, $prefix, strlen( $prefix ) ) ) {
				$out[] = $k;
			}
		}
		return $out;
	}
}
