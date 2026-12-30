<?php
/**
 * A table without a usable key, small enough for one file: one query
 * inside one snapshot, restarted from scratch after a killed tick
 * (TableDumper::dump_single, which never cuts).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Whole-table chunking.
 */
final class SinglePolicy extends ChunkPolicy {

	public function single(): bool {
		return true;
	}

	public function sql( TableInfo $info, TableCursor $t, ?string $hi, Connection $db ): string {
		return 'SELECT ' . $info->select_list() . ' FROM ' . Connection::ident( $info->name );
	}

	public function cut( TableCursor $t, ?string $hi, int $written ): bool {
		return false;
	}
}
