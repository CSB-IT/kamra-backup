<?php
/**
 * Switches the imported tables live (PLAN §6; ported from the spike's
 * SwapPhase), after the files were placed. Steps (cursor "state"):
 *
 *  rename: the plugin's own options are copied from the live options table
 *          into the imported one by (option_name, option_value, autoload),
 *          never option_id (REVIEW-PHASE0 §2 M2; rows that already match
 *          are left alone), so the site stays paired with the identity it
 *          has now. Then one RENAME TABLE batch: each live table to
 *          kbo<tok>_<n>, each temp table to its name; with a full database
 *          scope, the site's tables the snapshot lacks go to the backup set
 *          too. lock_wait_timeout is 10 s, retried a few times (L5),
 *          counted across ticks. The batch is all or nothing, so the
 *          presence of the temp tables tells whether it happened (a tick
 *          that died after it resumes). Right after it the job notes the
 *          switch (Partial) and WordPress's object cache is flushed.
 *  fixup:  foreign keys of other tables that followed a replaced parent
 *          into the backup set are pointed at the restored table again;
 *          the backup set's own foreign keys and CHECKs are dropped (their
 *          names are unique per database); the restored tables' CHECKs get
 *          their names back and their foreign keys are added (H1). Every
 *          change is checked against information_schema first, so the step
 *          can repeat; a constraint dropped to be added again (a repointed
 *          foreign key, a CHECK under its temp name) is noted in the cursor
 *          and checkpointed before the DROP, and the noted ones that are
 *          missing are added on every pass (GitLab #553). One that cannot
 *          be added fails the job (restore_foreign_keys).
 *  drop:   the backup set (only now), the progress table, and backup sets
 *          older restores kept.
 *
 * The RENAME batch, its detection and the restored tables' constraints are
 * TableSwapper's, the engine the standalone restorer shares (GitLab #669);
 * this phase keeps the plugin's own steps around them (the options copy,
 * the active plugins, other tables' foreign keys, the backup set's
 * constraints), its retry policy across ticks, counters and failures.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Db\Connection;
use KamraBackup\Db\SqlError;
use KamraBackup\Db\TableLister;
use KamraBackup\Job\Context;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\Failure;
use KamraBackup\Job\Job;
use KamraBackup\Job\Phase;

/**
 * The database swap phase.
 */
final class DbSwapPhase implements Phase {

	/** The plugin's own options (Plugin::OPTIONS share the prefix). */
	const OPTION_LIKE = 'kamra\\_backup\\_%';

	/** RENAME attempts (counted across ticks) and the lock wait of each (seconds). */
	const RENAME_TRIES = 5;
	const LOCK_WAIT    = 10;

	/** @var Context */
	private $ctx;
	/** @var Connection */
	private $db;
	/** @var string */
	private $tok = '';
	/** @var RestoreTarget */
	private $target;
	/** @var TableSwapper */
	private $sw;
	/** @var int the lock wait in seconds (tests shorten it) */
	private static $lock_wait = self::LOCK_WAIT;

	public function __construct( Context $ctx ) {
		$this->ctx = $ctx;
	}

	/**
	 * Tests: the lock wait of a RENAME (seconds, at least 1).
	 */
	public static function set_lock_wait( int $seconds ): void {
		self::$lock_wait = max( 1, $seconds );
	}

	public function step( Job $job, Deadline $deadline ): bool {
		if ( ! RestoreScope::of( $job )->db || ! $this->ctx->restore()->tables() ) {
			return true; // a snapshot without tables never empties the database
		}
		$this->tok    = (string) $job->run( 'tok' );
		$this->target = RestoreTarget::of( $job );
		$this->db     = Setup::db( $this->ctx );
		$this->sw     = new TableSwapper( $this->db );
		try {
			$this->db->query( 'SET SESSION lock_wait_timeout = ' . self::$lock_wait );
			while ( ! $deadline->expired() ) {
				switch ( $job->cursor( 'state', 'rename' ) ) {
					case 'rename':
						if ( ! $this->rename( $job, $deadline ) ) {
							return false;
						}
						$job->set_cursor( 'state', 'fixup' );
						break;
					case 'fixup':
						$this->fixup( $job );
						$job->set_cursor( 'state', 'drop' );
						break;
					default:
						$this->drop( $job );
						return true;
				}
				$this->ctx->checkpoint( $job );
			}
			return false;
		} finally {
			$this->db->close();
		}
	}

	/**
	 * Restored tables and the extras (live tables the snapshot lacks) with
	 * their ordinals, as a list: two entries of one name are never merged
	 * (TableSwapper::pairs refuses them, GitLab #850). The extras are
	 * numbered after the highest planned ordinal, not after the count: a
	 * table the plan left out (RestoreState::remove_table, #850) leaves a
	 * gap, and an extra numbered by the count would share the backup name
	 * of the last restored table (GitLab #863).
	 *
	 * @return array<int,array{0:string,1:int}> [name, ordinal]
	 */
	private function set( Job $job ): array {
		$out  = array();
		$next = 0;
		foreach ( $this->ctx->restore()->tables() as $t ) {
			$out[] = array( $this->target->final_name( $t['name'] ), (int) $t['ord'] );
			$next  = max( $next, (int) $t['ord'] );
		}
		foreach ( (array) $job->cursor( 'extras', array() ) as $b64 ) {
			$out[] = array( (string) base64_decode( $b64 ), ++$next );
		}
		return $out;
	}

	private function rename( Job $job, Deadline $deadline ): bool {
		$scope  = RestoreScope::of( $job );
		$tables = $this->ctx->restore()->tables();
		$live   = $this->sw->live();
		$ci     = $this->sw->ci();
		if ( null === $job->cursor( 'extras' ) ) {
			$extras = array();
			if ( ! $scope->tables ) {
				$names = array_values( $live );
				// only this install's tables (its prefix; the plan checked it is the
				// snapshot's): tables of other installs or apps are never touched (H1)
				$prefix = $this->ctx->env->table_prefix();
				$have   = array();
				foreach ( $tables as $t ) {
					$have[ TableSwapper::key( $this->target->final_name( $t['name'] ), $ci ) ] = true;
				}
				// a subsite with a users table of its own is this install's only when
				// the snapshot has it: one made before #1176 left its tables out, and
				// they must not be removed for that
				$own  = array_filter(
					TableLister::subsites( $this->db, $names, $prefix, $ci ),
					static function ( string $p ) use ( $have, $ci ): bool {
						return isset( $have[ TableSwapper::key( $p . 'options', $ci ) ] );
					}
				);
				$mine = TableLister::filter( $names, $prefix, false, $ci, $own )['tables'];
				foreach ( $mine as $n ) {
					if ( ! isset( $have[ TableSwapper::key( $n, $ci ) ] ) ) {
						$extras[] = base64_encode( $n );
					}
				}
			}
			$job->set_cursor( 'extras', $extras );
			$this->ctx->checkpoint( $job );
		}
		$set = $this->set( $job );
		try {
			$pairs = TableSwapper::pairs( $this->tok, $set, array_column( $tables, 'ord' ), $live, $ci );
		} catch ( ImportError $e ) {
			throw new Failure( Failure::RESTORE_SWAP, $e->getMessage() );
		}
		if ( null === $pairs ) {
			$job->count( 'restore_swap_resumed' ); // renamed by a tick that died before its checkpoint
			$this->swapped( $job );
			return true;
		}
		$there = array(); // the set's names that are live, as the set spells them
		foreach ( array_column( $set, 0 ) as $n ) {
			if ( isset( $live[ TableSwapper::key( $n, $ci ) ] ) ) {
				$there[ $n ] = true;
			}
		}
		$this->target->check_replace( array_column( $set, 0 ), $there );
		$this->copy_options( $job, $there );
		if ( ! $this->rename_batch( $job, $pairs, $deadline ) ) {
			return false;
		}
		$this->swapped( $job );
		return true;
	}

	/**
	 * The restored tables are live: noted in the job (Partial), and
	 * WordPress's object cache flushed at once (GitLab #548), as a step
	 * after this one may fail and leave a persistent cache serving the
	 * previous rows (alloptions does not expire).
	 */
	private function swapped( Job $job ): void {
		$job->set_run( 'db_swapped', 1 );
		$this->ctx->env->flush_object_cache();
	}

	/**
	 * One RENAME TABLE batch with the bounded lock wait, retried. The
	 * attempts are counted in the cursor, across ticks (GitLab #547): with a
	 * tick budget of 15 or 20 s most ticks have room for one attempt only,
	 * and the bound must still be reached.
	 *
	 * @param string[] $pairs
	 */
	private function rename_batch( Job $job, array $pairs, Deadline $deadline ): bool {
		$done = $this->sw->rename(
			$pairs,
			static function ( SqlError $e ) use ( $job, $deadline ): bool {
				$job->count( 'restore_rename_retries' );
				$try = (int) $job->cursor( 'rename_tries', 0 ) + 1;
				$job->set_cursor( 'rename_tries', $try );
				if ( $try >= self::RENAME_TRIES ) {
					throw new Failure( Failure::RESTORE_SWAP, 'the tables stayed locked: ' . $e->getMessage() );
				}
				if ( ! $deadline->fits( self::$lock_wait + 2 ) ) {
					return false; // the next tick tries again
				}
				sleep( 1 );
				return true;
			}
		);
		if ( $done ) {
			$job->count( 'restore_rename_ms', $this->sw->rename_ms );
		}
		return $done;
	}

	/**
	 * Copy the plugin's own options from the live options table into the
	 * imported one by (option_name, option_value, autoload).
	 *
	 * @param array<string,bool> $live
	 */
	private function copy_options( Job $job, array $live ): void {
		$options = $this->ctx->env->table_prefix() . 'options';
		$ord     = null;
		foreach ( $this->ctx->restore()->tables() as $t ) {
			if ( $this->target->final_name( $t['name'] ) === $options ) {
				$ord = $t['ord'];
			}
		}
		if ( null === $ord || ! isset( $live[ $options ] ) ) {
			return;
		}
		$src  = Connection::ident( $options );
		$dst  = Connection::ident( Names::temp( $this->tok, $ord ) );
		$like = "option_name LIKE '" . self::OPTION_LIKE . "'";
		$want = array();
		foreach ( $this->db->all( "SELECT option_name, option_value, autoload FROM {$src} WHERE {$like}" ) as $r ) {
			$want[ (string) $r['option_name'] ] = $r;
		}
		$have = array();
		foreach ( $this->db->all( "SELECT option_name, option_value, autoload FROM {$dst} WHERE {$like}" ) as $r ) {
			$have[ (string) $r['option_name'] ] = $r;
		}
		$n = 0;
		foreach ( $have as $name => $r ) {
			if ( ! isset( $want[ $name ] ) ) {
				$this->db->query( "DELETE FROM {$dst} WHERE option_name = " . $this->db->quote( $name ) );
				++$n;
			}
		}
		foreach ( $want as $name => $r ) {
			if ( isset( $have[ $name ] ) && $have[ $name ]['option_value'] === $r['option_value'] && $have[ $name ]['autoload'] === $r['autoload'] ) {
				continue;
			}
			$q = $this->db->quote( $name );
			$this->db->query( "DELETE FROM {$dst} WHERE option_name = {$q}" );
			$this->db->query(
				"INSERT INTO {$dst} (option_name, option_value, autoload) VALUES ({$q}, "
				. $this->db->quote( (string) $r['option_value'] ) . ', ' . $this->db->quote( (string) $r['autoload'] ) . ')'
			);
			++$n;
		}
		$job->count( 'restore_options_copied', $n );
		$this->target->adapt_plugins( new ActivePlugins( $this->ctx, $this->db ), $job, $dst );
	}

	private function fixup( Job $job ): void {
		$set     = $this->set( $job );
		$backups = array();
		foreach ( $set as $e ) {
			$backups[ Names::backup( $this->tok, $e[1] ) ] = $e[0];
		}
		if ( ! $backups ) {
			return;
		}
		$in = implode( ', ', array_map( array( $this->db, 'quote' ), array_map( 'strval', array_keys( $backups ) ) ) );
		// 1. other live tables' foreign keys that followed a parent into the backup set
		$rows = $this->db->all(
			'SELECT TABLE_NAME AS t, CONSTRAINT_NAME AS c, REFERENCED_TABLE_NAME AS r FROM information_schema.REFERENTIAL_CONSTRAINTS'
			. " WHERE CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IN ({$in}) AND TABLE_NAME NOT IN ({$in})"
		);
		foreach ( $rows as $r ) {
			$this->repoint( $job, (string) $r['t'], (string) $r['c'], (string) $r['r'], $backups[ (string) $r['r'] ] );
		}
		// 2. the backup set's own constraints (their names must be free)
		$rows = $this->db->all(
			'SELECT TABLE_NAME AS t, CONSTRAINT_NAME AS c, CONSTRAINT_TYPE AS k FROM information_schema.TABLE_CONSTRAINTS'
			. " WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME IN ({$in}) AND CONSTRAINT_TYPE IN ('FOREIGN KEY', 'CHECK')"
		);
		foreach ( $rows as $r ) {
			$this->sw->drop_constraint( (string) $r['t'], (string) $r['c'], (string) $r['k'] );
		}
		// 3. the restored tables: CHECK names back (noted before the DROP),
		// foreign keys added (a restore under another prefix, WP 2.2, moves
		// the referenced table with it)
		$failed            = array();
		list( $src, $dst ) = $this->target->prefixes();
		$added             = static function ( string $kind ) use ( $job ): void {
			$job->count( 'check' === $kind ? 'restore_checks_renamed' : 'restore_foreign_keys_added' );
		};
		foreach ( $this->ctx->restore()->tables() as $t ) {
			$name     = $this->target->final_name( $t['name'] );
			$dropping = function ( string $check, string $def ) use ( $job, $name ): void {
				$this->pend( $job, $name, $check, 'CHECK', $def );
			};
			$failed   = array_merge( $failed, $this->sw->restore_constraints( $name, $t['checks'], $t['fks'], $src, $dst, $dropping, $added ) );
		}
		$this->add_pending( $job, $failed );
		if ( $failed ) {
			// loud (L3): the job fails with what is missing; the tables are
			// switched, the previous ones stay in the backup set
			throw new Failure( Failure::RESTORE_FKS, 'constraints could not be restored: ' . implode( '; ', array_slice( $failed, 0, 5 ) ) );
		}
	}

	/**
	 * Point a live table's foreign key at the restored table again: the
	 * definition is noted (pend) before the key is dropped, and added back
	 * by add_pending.
	 */
	private function repoint( Job $job, string $table, string $name, string $backup, string $orig ): void {
		$row = $this->db->query( 'SHOW CREATE TABLE ' . Connection::ident( $table ) )->fetch_row();
		foreach ( explode( "\n", (string) $row[1] ) as $line ) {
			$def = rtrim( trim( $line ), ',' );
			if ( 0 !== strpos( $def, 'CONSTRAINT ' . Connection::ident( $name ) . ' FOREIGN KEY ' ) ) {
				continue;
			}
			$def = str_replace( 'REFERENCES ' . Connection::ident( $backup ) . ' ', 'REFERENCES ' . Connection::ident( $orig ) . ' ', $def );
			$this->pend( $job, $table, $name, 'FOREIGN KEY', $def );
			$this->db->query( 'ALTER TABLE ' . Connection::ident( $table ) . ' DROP FOREIGN KEY ' . Connection::ident( $name ) );
			return;
		}
	}

	/**
	 * Note a constraint about to be dropped to be added again (a repointed
	 * foreign key, a CHECK getting its name back), checkpointed before the
	 * DROP: DDL commits at once, so a tick that fails or dies between the
	 * DROP and the ADD would otherwise lose it without a trace, as nothing
	 * then points at the backup set or carries the temp name (GitLab #553).
	 */
	private function pend( Job $job, string $table, string $name, string $type, string $def ): void {
		$pending = (array) $job->cursor( 'pending', array() );
		$key     = $type . ' ' . $table . ' ' . $name;
		if ( isset( $pending[ $key ] ) ) {
			return;
		}
		$pending[ $key ] = array(
			't'   => $table,
			'c'   => $name,
			'k'   => $type,
			'def' => $def,
		);
		$job->set_cursor( 'pending', $pending );
		$this->ctx->checkpoint( $job );
	}

	/**
	 * Add every noted constraint that is missing; one that cannot be added
	 * goes into $failed (the job fails with restore_foreign_keys).
	 *
	 * @param string[] $failed
	 */
	private function add_pending( Job $job, array &$failed ): void {
		foreach ( (array) $job->cursor( 'pending', array() ) as $p ) {
			$table = (string) $p['t'];
			if ( $this->sw->constraint( $table, (string) $p['c'], (string) $p['k'] ) ) {
				continue;
			}
			try {
				$this->db->query( 'ALTER TABLE ' . Connection::ident( $table ) . ' ADD ' . $p['def'] );
				$job->count( 'FOREIGN KEY' === $p['k'] ? 'restore_foreign_keys_repointed' : 'restore_checks_renamed' );
			} catch ( SqlError $e ) {
				$failed[] = 'table ' . $table . ', ' . ( 'CHECK' === $p['k'] ? 'CHECK ' : '' ) . $p['c'] . ': ' . $e->getMessage();
			}
		}
	}

	private function drop( Job $job ): void {
		$kv  = $this->ctx->kv();
		$set = new TableSet( $this->db, $this->tok );
		$set->drop_backups();
		$set->drop_progress();
		TableSet::drop_swapped( $this->db, $kv, $this->tok );
		TableSet::forget( $kv, $this->tok );
		$this->ctx->env->flush_object_cache(); // again: the fixup changed the tables after the swap
		$job->count( 'restore_tables_swapped', count( $this->ctx->restore()->tables() ) );
		$dups = (array) $job->run( 'duplicates', array() );
		if ( $dups ) {
			$list = array();
			foreach ( $dups as $t => $n ) {
				$list[] = $t . ' (' . (int) $n . ')';
			}
			$job->set_run( 'notice', 'rows with a duplicate UNIQUE value were skipped: ' . implode( ', ', $list ) );
		}
	}
}
