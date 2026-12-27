<?php
/**
 * Resumable position of one table's dump, persisted in the database
 * phase's cursor at statement boundaries: the chunk being written (index and
 * checkpointed byte size, so a killed tick truncates back to it), the last
 * key or offset, the column signature (a change restarts the table), the
 * snapshot accounting (dumped_at = first snapshot - 1 s) and the chunk
 * indexes placed in this run.
 *
 * Most fields serve every policy; a few belong to one: cut to the range
 * policy (RangePolicy), offset, shifted and order to the offset policy
 * (OffsetPolicy), est_bytes and deferred to the single-file policy
 * (TableDumper::dump_single). They stay flat in the one persisted array,
 * whose form a dump resumed across a plugin update must still read.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Db;

/**
 * Per-table dump cursor.
 */
final class TableCursor {

	const POLICY_RANGE  = 'range';
	const POLICY_SINGLE = 'single';
	const POLICY_OFFSET = 'offset';

	/** Offset pages ordered by TableInfo::exact_order() (GitLab #538). */
	const ORDER_EXACT = 1;

	/** @var string */
	public $name = '';
	/** @var string Wire::TABLE_KEY_* */
	public $key = '';
	/** @var string POLICY_* */
	public $policy = self::POLICY_RANGE;
	/** @var string TableInfo::signature() when the table started */
	public $sig = '';
	/** @var string TableInfo::key_signature() */
	public $key_sig = '';
	/** @var string TableDumper::schema_signature() of the schema file written */
	public $schema_sig = '';
	/** @var string the server's times of the table when its dump began (DbPhase::stamp(); '' in a cursor saved by 1.3.1) */
	public $stamp = '';
	/** @var int current chunk index */
	public $idx = 0;
	/** @var int checkpointed size of the current chunk file */
	public $bytes = 0;
	/** @var int rows written */
	public $rows = 0;
	/** @var array<int,?string>|null base64 key values of the last row written */
	public $last;
	/** @var int[]|null RowFormatter kinds of the key columns */
	public $key_kinds;
	/** @var int rows consumed (offset policy) */
	public $offset = 0;
	/** @var int rows per SELECT batch, adapted to the row size */
	public $limit = 100;
	/** @var bool cutting new ranges (first dump or re-baseline) */
	public $cut = false;
	/** @var int estimated bytes (single policy) */
	public $est_bytes = 0;
	/** @var bool a single-file dump was postponed to a fresh tick */
	public $deferred = false;
	/** @var int unix time of the first snapshot that read the table */
	public $first_snap = 0;
	/** @var int snapshots (ticks) that read the table */
	public $snapshots = 0;
	/** @var int tick number of the last snapshot counted */
	public $tick = -1;
	/** @var int chunk files with rows */
	public $files = 0;
	/** @var int chunk files below a quarter of the target */
	public $small = 0;
	/** @var int[] chunk indexes queued for upload in this run */
	public $placed = array();
	/** @var int[] indexes placed before a restart, to be overwritten */
	public $stale = array();
	/** @var bool an offset-policy table changed between its snapshots (warned) */
	public $shifted = false;
	/** @var int times the table started over because temp files of it were lost (GitLab #1200) */
	public $lost = 0;
	/**
	 * @var int ORDER_* the offset pages are counted in; 0 (the default, and
	 * a cursor saved by 1.0.0) is 1.0.0's order by the columns' collations
	 */
	public $order = 0;

	/**
	 * @param array<string,mixed> $a
	 */
	public static function from_array( array $a ): self {
		$t = new self();
		foreach ( get_object_vars( $t ) as $k => $unused ) {
			if ( array_key_exists( $k, $a ) ) {
				$t->$k = $a[ $k ];
			}
		}
		return $t;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return get_object_vars( $this );
	}

	/**
	 * Count the snapshot of tick $tick, taken at $snap_at, once.
	 */
	public function snapshot( int $tick, int $snap_at ): void {
		if ( $this->tick !== $tick ) {
			$this->tick = $tick;
			++$this->snapshots;
			if ( 0 === $this->first_snap ) {
				$this->first_snap = $snap_at;
			}
		}
	}

	/**
	 * dumped_at of the wire TableInfo: the earliest snapshot that read the
	 * table, minus 1 s (REVIEW-PHASE0 §2 H2). A change committed in the same
	 * second as that snapshot is not provably in it, so the UPDATE_TIME skip
	 * of the next run must still see it as newer.
	 */
	public function dumped_at(): int {
		return max( 0, $this->first_snap - 1 );
	}

	/**
	 * Start the table over (the schema changed, or temp files were lost):
	 * every index placed so far becomes stale.
	 */
	public function restart( string $sig ): void {
		$this->stale      = array_values( array_unique( array_merge( $this->stale, $this->placed ) ) );
		$this->placed     = array();
		$this->sig        = $sig;
		$this->idx        = 0;
		$this->bytes      = 0;
		$this->rows       = 0;
		$this->last       = null;
		$this->key_kinds  = null;
		$this->offset     = 0;
		$this->limit      = 100;
		$this->files      = 0;
		$this->small      = 0;
		$this->deferred   = false;
		$this->first_snap = 0;
		$this->snapshots  = 0;
		$this->tick       = -1;
		$this->shifted    = false;
	}

	/**
	 * Record that chunk $idx holds rows and is queued for upload.
	 */
	public function placed_chunk( int $idx ): void {
		if ( ! in_array( $idx, $this->placed, true ) ) {
			$this->placed[] = $idx;
		}
		$this->stale = array_values( array_diff( $this->stale, array( $idx ) ) );
	}
}
