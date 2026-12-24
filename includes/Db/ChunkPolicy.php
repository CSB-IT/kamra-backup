<?php
/**
 * How a table is cut into chunk files (PLAN §0):
 *  - RangePolicy: primary-key (or unique-key) ranges, recorded at the first
 *    dump and reused, new rows into the open last range, split at 2× the
 *    target;
 *  - SinglePolicy: a table without a usable key, up to 64 MB: one file, one
 *    query, inside one snapshot;
 *  - OffsetPolicy: a larger key-less table: LIMIT/OFFSET in physical order,
 *    a new file at every target size (boundaries shift; accepted).
 *
 * TableDumper drives the keyset and offset loop, in which the policy answers
 * the questions that differ; the single-file policy has a path of its own
 * there (TableDumper::dump_single).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Db;

use KamraBackup\Store\DbRanges;

/**
 * Chunking strategy of one table.
 */
abstract class ChunkPolicy {

	/** @var int */
	protected $target;

	public function __construct( int $target ) {
		$this->target = $target;
	}

	public static function for_cursor( TableCursor $t, DbRanges $ranges, int $target ): self {
		switch ( $t->policy ) {
			case TableCursor::POLICY_SINGLE:
				return new SinglePolicy( $target );
			case TableCursor::POLICY_OFFSET:
				return new OffsetPolicy( $target );
			default:
				return new RangePolicy( $target, $ranges );
		}
	}

	/** True: one query writes the whole table, no checkpoint inside (TableDumper::dump_single). */
	public function single(): bool {
		return false;
	}

	/**
	 * The recorded upper bound of the current chunk (JSON), null when open.
	 */
	public function upper_bound( TableCursor $t ): ?string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- default: no recorded bounds
		return null;
	}

	/**
	 * The next SELECT batch.
	 */
	abstract public function sql( TableInfo $info, TableCursor $t, ?string $hi, Connection $db ): string;

	/**
	 * Whether to close the file after a row that brought it to $written bytes.
	 */
	abstract public function cut( TableCursor $t, ?string $hi, int $written ): bool;

	/**
	 * A cut closed chunk $t->idx after the row $t->last.
	 */
	public function closed( TableCursor $t ): void {
	}

	/**
	 * After the rows of a bounded chunk are exhausted: whether another
	 * recorded chunk follows.
	 */
	public function more( TableCursor $t, ?string $hi ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- default: no recorded chunks
		return false;
	}

	/**
	 * The table is complete; $t->idx is its last chunk.
	 */
	public function finished( TableCursor $t ): void {
	}
}
