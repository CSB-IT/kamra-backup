<?php
/**
 * A large table without a usable key: LIMIT/OFFSET ordered by every column,
 * strings by their bytes (TableInfo::exact_order: rows that compare equal
 * are identical, also under case- and accent-insensitive or PAD SPACE
 * collations, so a page boundary between equal rows loses or doubles
 * nothing; GitLab #538), a new file at every target size. Boundaries shift
 * when rows change (accepted for this rare case, with a warning). The
 * offset only holds within one snapshot: a table read over several ticks
 * that changed in between may have rows missing or doubled, and DbPhase
 * warns db_table_offset_inconsistent. The cursor records this order
 * (TableCursor::ORDER_EXACT); an offset counted in another order (a dump
 * begun by 1.0.0) starts the table over. Tables with TEXT/BLOB/JSON/spatial
 * columns cannot be ordered exactly and are not dumped this way (DbPhase
 * skips them with a warning).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Offset chunking.
 */
final class OffsetPolicy extends ChunkPolicy {

	public function sql( TableInfo $info, TableCursor $t, ?string $hi, Connection $db ): string {
		return 'SELECT ' . $info->select_list() . ' FROM ' . Connection::ident( $info->name ) . ' ORDER BY ' . $info->exact_order() . ' LIMIT ' . (int) $t->limit . ' OFFSET ' . (int) $t->offset;
	}

	public function cut( TableCursor $t, ?string $hi, int $written ): bool {
		return $written >= $this->target;
	}
}
