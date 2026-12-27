<?php
/**
 * The wire contract with the wpKamra server: the PHP mirror of Go
 * internal/siteproto. This class holds the protocol's constants and limits;
 * the codecs are split by concern like the Go files, in Wire\Json (strict
 * JSON), Wire\Text (UTF-8), Wire\Ids (identifiers), Wire\Paths (paths and
 * table names), Wire\Entries (FileMeta, delta entries, restore items, pack
 * frames), Wire\Queries, Wire\Scope, Wire\Requests, Wire\Responses,
 * Wire\Tick, Wire\Work and Wire\Errors. Every constant and encoding is checked against
 * internal/siteproto/testdata/vectors.json by tests/vectors-test.php; change
 * the Go side first, regenerate the vectors, then follow here.
 *
 * Plain PHP 7.4, no WordPress dependency. Requires 64-bit integers: the
 * plugin bootstrap must check PHP_INT_SIZE before loading this file (and
 * show an admin notice); loading it on 32-bit PHP throws.
 *
 * @package KamraBackup
 */

namespace KamraBackup;

defined( 'ABSPATH' ) || exit; // loaded by the plugin (tests define ABSPATH)

if ( PHP_INT_SIZE < 8 ) {
	throw new \RuntimeException( 'wpKamra requires 64-bit PHP' );
}

/**
 * Constants of the site protocol.
 */
final class Wire {

	// Areas of the logical snapshot; wire paths are relative to their area.
	const AREA_FILES    = 'files';
	const AREA_DATABASE = 'database';
	const AREAS         = array( self::AREA_FILES, self::AREA_DATABASE );

	// The restore listing of what the snapshot's backup could not take up
	// (Go siteproto.ListFailed, GitLab #1264): a list, no area.
	const LIST_FAILED = 'failed';

	// Tree entry types.
	const TYPE_FILE    = 'f';
	const TYPE_DIR     = 'd';
	const TYPE_SYMLINK = 'l';
	const ENTRY_TYPES  = array( self::TYPE_FILE, self::TYPE_DIR, self::TYPE_SYMLINK );

	// Delta ops (see Go siteproto.DeltaOp for their semantics).
	const OP_PUT    = 'put';
	const OP_DEL    = 'del';
	const OP_META   = 'meta';
	const DELTA_OPS = array( self::OP_PUT, self::OP_DEL, self::OP_META );

	// Table dump status and key strategy (commit TableInfo).
	const TABLE_DUMPED     = 'dumped';
	const TABLE_UNCHANGED  = 'unchanged';
	const TABLE_STATUS     = array( self::TABLE_DUMPED, self::TABLE_UNCHANGED );
	const TABLE_KEY_PK     = 'pk';
	const TABLE_KEY_UNIQUE = 'unique';
	const TABLE_KEY_NONE   = 'none';
	const TABLE_KEYS       = array( self::TABLE_KEY_PK, self::TABLE_KEY_UNIQUE, self::TABLE_KEY_NONE );

	// Error codes of the JSON error body {code, message, details}.
	const E_BAD_REQUEST     = 'bad_request';
	const E_UNAUTHORIZED    = 'unauthorized';
	const E_FORBIDDEN       = 'forbidden';
	const E_NOT_FOUND       = 'not_found';
	const E_NO_SESSION      = 'no_session';
	const E_OFFSET_MISMATCH = 'offset_mismatch';
	const E_CONTENT_CHANGED = 'content_changed';
	const E_RUN_CONFLICT    = 'run_conflict';
	const E_RUN_COMMITTED   = 'run_committed';
	const E_LIMIT_EXCEEDED  = 'limit_exceeded';
	const E_QUOTA_EXCEEDED  = 'quota_exceeded';
	const E_RESET_REQUIRED  = 'reset_required';
	const E_BUSY            = 'busy';
	const E_INTERNAL        = 'internal';

	// HTTP status of each error code.
	const ERROR_STATUS = array(
		self::E_BAD_REQUEST     => 400,
		self::E_BUSY            => 503,
		self::E_CONTENT_CHANGED => 409,
		self::E_FORBIDDEN       => 403,
		self::E_INTERNAL        => 500,
		self::E_LIMIT_EXCEEDED  => 413,
		self::E_NO_SESSION      => 404,
		self::E_NOT_FOUND       => 404,
		self::E_OFFSET_MISMATCH => 409,
		self::E_QUOTA_EXCEEDED  => 507,
		self::E_RESET_REQUIRED  => 409,
		self::E_RUN_COMMITTED   => 409,
		self::E_RUN_CONFLICT    => 409,
		self::E_UNAUTHORIZED    => 401,
	);

	/**
	 * Start of a tick start's run_conflict message; the rest is the id of
	 * the unfinished job (the service resets a job it has ended, #531). A
	 * tick of TICK_VERSION gets that id in details.job_id too (#771).
	 */
	const RUN_CONFLICT_PREFIX = 'another job is running: ';

	// Fixed protocol rules.
	const SESSION_ID_HEX_LEN   = 32;
	const MAX_PATH_BYTES       = 4095;
	const MAX_COMPONENT_BYTES  = 255;
	const MAX_RUN_ID_LEN       = 64;
	const MAX_CURSOR_LEN       = 512;
	const MAX_DB_CHUNK         = 9999999;
	const MAX_MODE             = 07777;
	const PACK_FRAME_LEN_BYTES = 4;

	/** Go siteproto.MaxRecheck: run/start's recheck and recheck_tables together (#770). */
	const MAX_RECHECK = 5000;

	// Server limits (Go siteproto.DefaultLimits); the plugin stays within them.
	const MAX_JSON_BODY_BYTES    = 8388608;
	const MAX_DELTA_ENTRIES      = 5000;
	const MAX_PACK_BODY_BYTES    = 10485760;
	const MAX_PACK_CONTENT_BYTES = 8388608;
	const MAX_PACK_FILES         = 4000;
	const MAX_PACK_HEADER_BYTES  = 32768;
	const MAX_CHUNK_BYTES        = 8388608;
	const MAX_FILE_SIZE          = 68719476736;
	const MAX_COMMIT_TABLES      = 50000;
	const MAX_COMMIT_FAILED      = 10000;

	// Site requests and restore reads (Go siteproto/request.go, query.go).
	const MAX_RESTORE_CHUNK = 8388608;
	const MAX_SNAPSHOT_PAGE = 100;
	const MAX_SCOPE_TABLES  = 1000;
	const MAX_SCOPE_PATHS   = 1000;
	const SCOPE_ALL         = 'all';
	const SCOPE_FILES       = 'files';
	const SCOPE_DB          = 'db';
	const SCOPE_SELECTED    = 'selected';
	const SCOPE_KINDS       = array( self::SCOPE_ALL, self::SCOPE_FILES, self::SCOPE_DB, self::SCOPE_SELECTED );
	const JOB_STATES        = array( 'queued', 'running', 'done', 'failed', 'canceled' );

	// Archive requests (Go siteproto.ArchiveRequest, ArchiveIssued; GitLab
	// #124): served by a service whose ticks carry TICK_VERSION 2 or later.
	const ARCHIVE_PACKAGE  = 'package';
	const ARCHIVE_DOWNLOAD = 'download';
	const ARCHIVE_KINDS    = array( self::ARCHIVE_PACKAGE, self::ARCHIVE_DOWNLOAD );
	const ARCHIVE_ZIP      = 'zip';
	const ARCHIVE_TAR_GZ   = 'tar.gz';
	const ARCHIVE_FORMATS  = array( self::ARCHIVE_ZIP, self::ARCHIVE_TAR_GZ );
	const MAX_ARCHIVE_URL  = 2048;
	/** The first tick version of a service that serves archive/request. */
	const ARCHIVE_TICK_VERSION = 2;

	// The site's own disconnect (Go siteproto.DisconnectRequest,
	// SiteDisconnected; GitLab #750): served by a service whose ticks carry
	// TICK_VERSION 2 or later (1.1.0).
	const DISCONNECT_TICK_VERSION = 2;
	const SITE_DISCONNECTED       = 'disconnected';

	// Ticks (Go siteproto/tick.go).
	const TICK_QUERY             = 'rest_route=/kamra-backup/v1/tick';
	const MAX_TICK_BUDGET        = 20;
	const MAX_TICK_MESSAGE_BYTES = 512;
	/** Go siteproto.MaxTickRetryAfter (seconds). */
	const MAX_TICK_RETRY_AFTER = 60;
	const TICK_KIND_BACKUP     = 'backup';
	const TICK_KIND_RESTORE    = 'restore';
	const TICK_KINDS           = array( self::TICK_KIND_BACKUP, self::TICK_KIND_RESTORE );
	const TICK_START           = 'start';
	const TICK_CONTINUE        = 'continue';
	const TICK_STATUS          = 'status';
	const TICK_RESET           = 'reset';
	const TICK_ACTIONS         = array( self::TICK_START, self::TICK_CONTINUE, self::TICK_STATUS, self::TICK_RESET );
	const TICK_IDLE            = 'idle';
	const TICK_RUNNING         = 'running';
	const TICK_DONE            = 'done';
	const TICK_FAILED          = 'failed';
	const TICK_STATES          = array( self::TICK_IDLE, self::TICK_RUNNING, self::TICK_DONE, self::TICK_FAILED );

	/*
	 * The service's tick version, in the signed query's tick_version
	 * (Go siteproto.TickVersionParam, TickVersion, TickQueryV2, TickQueryV3;
	 * #771). 2 (JOB_ID_TICK_VERSION): the service decodes a run_conflict
	 * refusal's details.job_id. 3 (DB_OBJECTS_TICK_VERSION): it takes the
	 * views and triggers (Paths::DB_OBJECTS_PATH) in a snapshot's database
	 * area (1.2.0, #857); an older service refuses that file.
	 */
	const TICK_VERSION_PARAM      = 'tick_version';
	const TICK_VERSION            = 3;
	const TICK_ASK_PARAM          = 'ask';
	const JOB_ID_TICK_VERSION     = 2;
	const DB_OBJECTS_TICK_VERSION = 3;
	const TICK_QUERY_V2           = self::TICK_QUERY . '&' . self::TICK_VERSION_PARAM . '=2';
	const TICK_QUERY_V3           = self::TICK_QUERY . '&' . self::TICK_VERSION_PARAM . '=3';

	/*
	 * Work requests: a site the service cannot reach asks for its ticks
	 * (Go siteproto/work.go, GitLab #122).
	 */
	const ENDPOINT_WORK      = 'work';
	const ENDPOINT_PAIR_POLL = 'pair/poll';
	const WORK_VERSION       = 1;
	const MAX_VERSION        = 999;
	const MAX_WORK_WAIT      = 20;
	const MAX_WORK_NEXT      = 86400;
	const DRIVE_PUSH         = 'push';
	const DRIVE_POLL         = 'poll';
	const DRIVES             = array( self::DRIVE_PUSH, self::DRIVE_POLL );
	const WORK_VIA_CRON      = 'cron';
	const WORK_VIA_LOOPBACK  = 'loopback';
	const WORK_VIA_CLI       = 'cli';
	const WORK_VIA_ADMIN     = 'admin';
	const WORK_VIAS          = array( self::WORK_VIA_CRON, self::WORK_VIA_LOOPBACK, self::WORK_VIA_CLI, self::WORK_VIA_ADMIN );

	/** Two copies of the site ask: this one gets the steps, or the other one. */
	const COPY_DRIVEN = 'driven';
	const COPY_OTHER  = 'other';

	const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

	/** Trigger of a backup before an automatic update (Go siteproto.BackupPreUpdate). */
	const BACKUP_PRE_UPDATE = 'pre-update';
}
