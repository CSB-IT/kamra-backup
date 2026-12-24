<?php
/**
 * The nonce store on files (Store\NonceStore's storage without SQLite,
 * GitLab #120): a store directory of its own, as the SQLite nonce store
 * is a database of its own, so verifying a tick never waits for the lock
 * a running tick holds; one document of the live nonces.
 *
 * Plain PHP, no WordPress dependency.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store\Files;

/**
 * Nonces on files.
 */
final class Nonces {

	/** @var FileDb */
	private $db;

	public function __construct( FileDb $db ) {
		$this->db = $db;
	}

	/**
	 * Record $nonce unless it is known; whether it was new. Expired nonces
	 * go first; now and then only the $max_live latest are kept.
	 */
	public function use_nonce( string $key_id, string $nonce, int $expires, int $now, int $max_live ): bool {
		return $this->db->atomic(
			function () use ( $key_id, $nonce, $expires, $now, $max_live ) {
				$d    = $this->db->doc( 'nonces' );
				$d    = is_array( $d ) ? $d : array();
				$live = array();
				foreach ( $d as $n => $v ) {
					if ( (int) $v[1] >= $now ) {
						$live[ $n ] = $v;
					}
				}
				$k     = 'n' . FileDb::bin( $nonce );
				$fresh = ! isset( $live[ $k ] );
				if ( $fresh ) {
					$live[ $k ] = array( $key_id, $expires );
					if ( 0 === random_int( 0, 99 ) && count( $live ) > $max_live ) {
						uasort(
							$live,
							static function ( array $a, array $b ): int {
								return $b[1] <=> $a[1];
							}
						);
						$live = array_slice( $live, 0, $max_live, true );
					}
				}
				if ( $live !== $d ) {
					$this->db->put_doc( 'nonces', $live ? $live : null );
				}
				return $fresh;
			}
		);
	}

	public function created(): int {
		return (int) $this->db->meta( 'created' );
	}
}
