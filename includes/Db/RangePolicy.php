<?php
/**
 * Stable key ranges: range idx covers (hi of idx-1, hi]. On the first dump
 * (cut mode) a range is closed whenever the file reaches the target and its
 * last key recorded; later dumps reuse the recorded bounds, so a range whose
 * rows did not change yields a byte-identical file. Rows after the last
 * recorded bound go into the open last range, which is closed and a new one
 * opened when it reaches twice the target.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Db;

use KamraBackup\Store\DbRanges;

defined( 'ABSPATH' ) || exit;

/**
 * Primary-key range chunking.
 */
final class RangePolicy extends ChunkPolicy {

	/** @var DbRanges */
	private $ranges;
	/** @var array<string,array<int,?string>> */
	private $cache = array();

	public function __construct( int $target, DbRanges $ranges ) {
		parent::__construct( $target );
		$this->ranges = $ranges;
	}

	public function upper_bound( TableCursor $t ): ?string {
		if ( $t->cut ) {
			return null;
		}
		if ( ! isset( $this->cache[ $t->name ] ) ) {
			$this->cache[ $t->name ] = $this->ranges->of( $t->name );
		}
		return isset( $this->cache[ $t->name ][ $t->idx ] ) ? $this->cache[ $t->name ][ $t->idx ] : null;
	}

	public function sql( TableInfo $info, TableCursor $t, ?string $hi, Connection $db ): string {
		$kinds = null !== $t->key_kinds ? $t->key_kinds : self::probe_kinds( $info, $db );
		$where = array();
		if ( null !== $t->last ) {
			$where[] = '(' . $info->keyset_gt( self::literals( $t->last, $kinds, $db ) ) . ')';
		}
		if ( null !== $hi ) {
			$where[] = '(' . $info->keyset_le( self::literals( (array) json_decode( $hi, true ), $kinds, $db ) ) . ')';
		}
		return 'SELECT ' . $info->select_list() . ' FROM ' . Connection::ident( $info->name )
			. ( $where ? ' WHERE ' . implode( ' AND ', $where ) : '' )
			. ' ORDER BY ' . $info->order_by() . ' LIMIT ' . (int) $t->limit;
	}

	public function cut( TableCursor $t, ?string $hi, int $written ): bool {
		return $t->cut ? $written >= $this->target : ( null === $hi && $written >= 2 * $this->target );
	}

	public function closed( TableCursor $t ): void {
		$this->ranges->set( $t->name, $t->idx, (string) json_encode( $t->last ) );
		unset( $this->cache[ $t->name ] );
	}

	public function more( TableCursor $t, ?string $hi ): bool {
		return ! $t->cut && null !== $hi;
	}

	public function finished( TableCursor $t ): void {
		$this->ranges->close_at( $t->name, $t->idx );
		unset( $this->cache[ $t->name ] );
	}

	/**
	 * RowFormatter kinds of the key columns, before any row was read.
	 *
	 * @return int[]
	 */
	private static function probe_kinds( TableInfo $info, Connection $db ): array {
		$res   = $db->query( 'SELECT ' . $info->select_list() . ' FROM ' . Connection::ident( $info->name ) . ' LIMIT 0' );
		$kinds = ( new RowFormatter( $db->raw(), $res ) )->kinds();
		$res->free();
		$out = array();
		foreach ( $info->key_positions as $p ) {
			$out[] = $kinds[ $p ];
		}
		return $out;
	}

	/**
	 * @param array<int,?string> $values base64
	 * @param int[]              $kinds
	 * @return string[]
	 */
	private static function literals( array $values, array $kinds, Connection $db ): array {
		$out = array();
		foreach ( array_values( $values ) as $i => $v ) {
			$raw  = null === $v ? null : (string) base64_decode( (string) $v, true );
			$kind = isset( $kinds[ $i ] ) ? (int) $kinds[ $i ] : RowFormatter::STR;
			if ( null === $raw ) {
				$out[] = 'NULL';
			} elseif ( RowFormatter::NUM === $kind && is_numeric( $raw ) ) {
				$out[] = $raw;
			} elseif ( RowFormatter::BIN === $kind ) {
				$out[] = '' === $raw ? "X''" : '0x' . bin2hex( $raw );
			} else {
				$out[] = $db->quote( $raw );
			}
		}
		return $out;
	}
}
