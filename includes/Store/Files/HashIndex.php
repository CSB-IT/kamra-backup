<?php
/**
 * A hash index on a paged file of the file store: open addressing with
 * linear probing, 8-byte slots (record id, 32 bits of the key's hash; id
 * 0 is an empty slot). It maps a key to candidate record ids; the owner
 * compares the record's own key. Entries are never removed: the owner
 * skips dead records and builds a new index (a new file) when it grows
 * past half full.
 *
 * Plain PHP, no WordPress dependency.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store\Files;

/**
 * Hash index.
 */
final class HashIndex {

	const SLOT = 8;

	/** The smallest number of slots. */
	const MIN = 1024;

	/** @var Pager */
	private $p;
	/** @var int */
	private $cap;

	public function __construct( Pager $p ) {
		$this->p   = $p;
		$this->cap = intdiv( $p->length(), self::SLOT );
	}

	/**
	 * Size a new, empty index on $p for $entries entries and room to grow.
	 */
	public static function create( Pager $p, int $entries ): self {
		$cap = self::MIN;
		while ( $cap < 4 * $entries ) {
			$cap *= 2;
		}
		$p->truncate( 0 );
		$p->truncate( $cap * self::SLOT );
		return new self( $p );
	}

	/**
	 * Whether $entries entries fit (at most half the slots used).
	 */
	public function fits( int $entries ): bool {
		return 2 * $entries <= $this->cap;
	}

	/**
	 * The first record id for $key that $is accepts, 0 when none does.
	 *
	 * @param callable(int):bool $is
	 */
	public function find( string $key, callable $is ): int {
		if ( 0 === $this->cap ) {
			return 0;
		}
		list( $at, $frag ) = self::hash( $key );
		for ( $i = 0; $i < $this->cap; $i++ ) {
			$slot = ( $at + $i ) % $this->cap;
			$v    = unpack( 'Nid/Nfrag', $this->p->read( $slot * self::SLOT, self::SLOT ) );
			if ( 0 === $v['id'] ) {
				return 0;
			}
			if ( $v['frag'] === $frag && $is( $v['id'] ) ) {
				return $v['id'];
			}
		}
		return 0;
	}

	/**
	 * Add $id under $key. The owner keeps the index within fits().
	 */
	public function insert( string $key, int $id ): void {
		list( $at, $frag ) = self::hash( $key );
		for ( $i = 0; $i < $this->cap; $i++ ) {
			$slot = ( $at + $i ) % $this->cap;
			$v    = unpack( 'Nid', $this->p->read( $slot * self::SLOT, 4 ) );
			if ( 0 === $v['id'] ) {
				$this->p->write( $slot * self::SLOT, pack( 'NN', $id, $frag ) );
				return;
			}
		}
		throw new \RuntimeException( 'the state store index is full' );
	}

	/**
	 * @return array{0:int,1:int} the first slot and the stored fragment
	 */
	private static function hash( string $key ): array {
		$h = unpack( 'N2', md5( $key, true ) );
		return array( $h[1], $h[2] );
	}
}
