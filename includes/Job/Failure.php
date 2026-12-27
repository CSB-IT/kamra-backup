<?php
/**
 * A fatal job error with a stable error code (the tick's error_code). Phases
 * throw it for conditions retrying cannot fix; anything else is transient
 * and retried by the next tick (Runner counts consecutive errors).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Job;

use RuntimeException;

/**
 * Typed job failure.
 */
final class Failure extends RuntimeException {

	const INTERNAL          = 'internal';
	const TOO_MANY_ERRORS   = 'too_many_errors';
	const SCAN_ROOT         = 'scan_root_unreadable';
	const TOO_MANY_FAILED   = 'too_many_unreadable';
	const SERVER_REFUSED    = 'server_refused';
	const QUOTA_EXCEEDED    = 'quota_exceeded';
	const RUN_CONFLICT      = 'run_conflict';
	const FORBIDDEN         = 'forbidden';
	const DB_UNAVAILABLE    = 'db_unavailable';
	const STATE_UNAVAILABLE = 'state_unavailable';
	const NOT_PAIRED        = 'not_paired';
	const RESTORE_NO_SPACE  = 'restore_no_space';
	const RESTORE_CORRUPT   = 'restore_corrupt';
	const RESTORE_SQL       = 'restore_sql_invalid';
	const RESTORE_FILES     = 'restore_files_failed';
	const RESTORE_SWAP      = 'restore_swap_failed';
	const RESTORE_PREFIX    = 'restore_prefix_mismatch';
	const RESTORE_NETWORK   = 'restore_network_mismatch';
	const RESTORE_SUBSITE   = 'restore_subsite_missing';
	const RESTORE_CORE      = 'restore_core_change';
	const RESTORE_CORE_PHP  = 'restore_core_incompatible';
	const RESTORE_DUP_KEY   = 'restore_duplicate_key';
	const RESTORE_VALUE     = 'restore_value_too_large';
	const RESTORE_FKS       = 'restore_foreign_keys';
	const RESTORE_FRESH     = 'restore_fresh_unsupported';
	const RESTORE_UNDECIDED = 'restore_mode_not_chosen';
	const UPDATE_STARTED    = 'update_started';

	/** @var string */
	private $error_code;

	public function __construct( string $code, string $message ) {
		parent::__construct( $message );
		$this->error_code = $code;
	}

	public function error_code(): string {
		return $this->error_code;
	}
}
