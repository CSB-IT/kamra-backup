<?php
/**
 * A MySQL/MariaDB error with its server error number.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Db;

use RuntimeException;

/**
 * SQL error.
 */
final class SqlError extends RuntimeException {
	const NO_SUCH_TABLE     = 1146;
	const TABLE_DEF_CHANGED = 1412;
	const LOCK_WAIT_TIMEOUT = 1205;
	const DEADLOCK          = 1213;
}
