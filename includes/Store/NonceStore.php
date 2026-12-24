<?php
/**
 * Single-use nonces of signed requests to this site (ticks), the callback
 * Crypto::verify_request() requires. Persistent, so a replay is refused
 * across requests and restarts; requests signed before the store was
 * created are refused (not_before), which covers a lost store.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store;

/**
 * Nonce repository over its own SQLite file.
 */
final class NonceStore {

	/** Live nonces kept at most; beyond it the oldest are dropped. */
	const MAX_LIVE = 20000;

	/** @var Store */
	private $store;

	public function __construct( Store $store ) {
		$this->store = $store;
	}

	public static function open( string $file ): self {
		return new self( Store::open( $file, Migrations::nonces(), array( 'created' => time() ) ) );
	}

	/**
	 * The file store's nonces (GitLab #120), null for SQLite.
	 */
	private function files(): ?Files\Nonces {
		return $this->store->is_files() ? new Files\Nonces( $this->store->tables()->db() ) : null;
	}

	/**
	 * Record $nonce until $expires. True if it was fresh, false if it was
	 * used before (by any key id).
	 */
	public function use_nonce( string $key_id, string $nonce, int $expires, int $now ): bool {
		$f = $this->files();
		if ( null !== $f ) {
			return $f->use_nonce( $key_id, $nonce, $expires, $now, self::MAX_LIVE );
		}
		$pdo = $this->store->pdo();
		$pdo->prepare( 'DELETE FROM nonces WHERE expires < ?' )->execute( array( $now ) );
		$st = $pdo->prepare( 'INSERT OR IGNORE INTO nonces (n, key_id, expires) VALUES (?, ?, ?)' );
		$st->execute( array( $nonce, $key_id, $expires ) );
		$fresh = 1 === $st->rowCount();
		if ( $fresh && 0 === random_int( 0, 99 ) ) {
			$pdo->exec( 'DELETE FROM nonces WHERE n IN (SELECT n FROM nonces ORDER BY expires DESC LIMIT -1 OFFSET ' . self::MAX_LIVE . ')' );
		}
		return $fresh;
	}

	/**
	 * Unix time the store was created; requests signed at or before it are
	 * refused.
	 */
	public function created(): int {
		$f = $this->files();
		if ( null !== $f ) {
			return $f->created();
		}
		return (int) $this->store->pdo()->query( "SELECT v FROM meta WHERE k = 'created'" )->fetchColumn();
	}
}
