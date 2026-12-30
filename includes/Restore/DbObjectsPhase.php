<?php
/**
 * Recreates the snapshot's views and triggers (GitLab #857) once its
 * tables are live (after db_swap), for a restore of the whole database:
 * the plan fetched the database area's objects.sql (Paths::DB_OBJECTS_PATH)
 * only then. A snapshot without the file (no views or triggers, or a
 * backup before 1.2.0) has nothing to do here.
 *
 *  - The file is read by SqlObjects::parse_file (a newer format, a cut or
 *    foreign file: nothing runs, the restore says so) and planned by
 *    SqlObjects::plan against the tables this restore brought, with the
 *    names moved to this site's prefix; what the plan refuses is named in
 *    a warning (restore_db_object_skipped) with its reason.
 *  - ObjectApplier runs the planned statements one by one, in the file's
 *    order (views after the views they read, a table's triggers in their
 *    order); cursor "oi" is the next one, checkpointed after each, so a
 *    tick that dies repeats at most one (a view is CREATE OR REPLACE, a
 *    trigger of its own name on its table is dropped first).
 *  - A server that writes a binary log and refuses triggers to a user
 *    without SUPER (log_bin_trust_function_creators off, MySQL 8's
 *    default) is named once before the first trigger
 *    (restore_db_triggers_binlog, ObjectApplier::trigger_warning; #1081).
 *  - Nothing here fails the restore: the tables are restored already.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use KamraBackup\Db\SqlError;
use KamraBackup\Job\Context;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\Job;
use KamraBackup\Job\Phase;
use KamraBackup\Store\RestoreState;
use KamraBackup\Wire;
use KamraBackup\Wire\Paths;

defined( 'ABSPATH' ) || exit;

/**
 * The views and triggers phase.
 */
final class DbObjectsPhase implements Phase {

	const WARNING = 'restore_db_object_skipped';

	/** The server writes a binary log and refuses triggers to a user without SUPER (#1081). */
	const WARNING_BINLOG = 'restore_db_triggers_binlog';

	/** @var Context */
	private $ctx;

	public function __construct( Context $ctx ) {
		$this->ctx = $ctx;
	}

	public function step( Job $job, Deadline $deadline ): bool {
		$rs   = $this->ctx->restore();
		$item = $rs->item( Wire::AREA_DATABASE, Paths::DB_OBJECTS_PATH );
		if ( null === $item || ! RestoreScope::of( $job )->db || RestoreScope::of( $job )->tables || ! $rs->tables() ) {
			return true;
		}
		list( $src, $dst ) = RestoreTarget::of( $job )->prefixes();
		$first             = null === $job->cursor( 'oi' );
		try {
			$file = SqlObjects::parse_file( (string) file_get_contents( DownloadPhase::tmp_file( $this->ctx, (int) $item['id'] ) ) );
		} catch ( \RuntimeException $e ) {
			$job->warn( self::WARNING, '', 'the views and triggers: ' . $e->getMessage() . '; none was recreated' );
			return true;
		}
		$plan = SqlObjects::plan( $file['stmts'], self::tables( $rs ), $src, $dst );
		$db   = Setup::db( $this->ctx );
		try {
			if ( $first ) {
				foreach ( $plan['refused'] as $r ) {
					$job->warn( self::WARNING, $r['name'], self::what( $r['kind'] ) . ': ' . $r['reason'] );
				}
				// a server that refuses triggers to this user: said once, before them (#1081)
				$w = ObjectApplier::trigger_warning( $db, $plan['ok'] );
				if ( '' !== $w ) {
					$job->warn( self::WARNING_BINLOG, '', $w );
				}
				$job->set_cursor( 'oi', 0 );
				$this->ctx->checkpoint( $job );
			}
			ObjectApplier::session( $db, $file['charset'] );
			$n = count( $plan['ok'] );
			for ( $i = (int) $job->cursor( 'oi', 0 ); $i < $n; $i++ ) {
				if ( $deadline->expired() ) {
					return false;
				}
				$o      = $plan['ok'][ $i ];
				$reason = ObjectApplier::apply( $db, $o, $src, $dst );
				if ( '' === $reason ) {
					$job->count( SqlObjects::VIEW === $o['kind'] ? 'restore_views' : 'restore_triggers' );
				} else {
					$job->warn( self::WARNING, $o['name'], self::what( $o['kind'] ) . ' ' . $o['final'] . ': ' . $reason );
				}
				$job->work();
				$job->set_cursor( 'oi', $i + 1 );
				$this->ctx->checkpoint( $job );
			}
			return true;
		} catch ( SqlError $e ) {
			$job->warn( self::WARNING, '', 'the views and triggers: ' . $e->getMessage() . '; the rest was not recreated' );
			return true;
		} finally {
			$db->close();
		}
	}

	/**
	 * The snapshot's names of the tables this restore brought.
	 *
	 * @return string[]
	 */
	private static function tables( RestoreState $rs ): array {
		return array_map( 'strval', array_column( $rs->tables(), 'name' ) );
	}

	private static function what( string $kind ): string {
		return SqlObjects::VIEW === $kind ? 'view' : ( SqlObjects::TRIGGER === $kind ? 'trigger' : 'statement' );
	}
}
