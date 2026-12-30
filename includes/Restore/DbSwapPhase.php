<?php
/**
 * The database swap phase. What it does is described at the class.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Db\Connection;
use KamraBackup\Db\SqlError;
use KamraBackup\Db\TableLister;
use KamraBackup\Job\Context;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\Failure;
use KamraBackup\Job\Host;
use KamraBackup\Job\Job;
use KamraBackup\Job\Phase;

/**
 * The database swap phase.
 *
 * Switches the imported tables live (PLAN §6; ported from the spike's
 * SwapPhase), after the files were placed. Steps (cursor "state"):
 *
 *  rename: the plugin's own options are copied from the live options table
 *          into the imported one by (option_name, option_value, autoload),
 *          never option_id (REVIEW-PHASE0 §2 M2; rows that already match
 *          are left alone), so the site stays paired with the identity it
 *          has now, and the plugin stays active, on a network in its list
 *          too (ActivePlugins), and a site that asks for its steps goes on
 *          asking (PollEvent). Then one RENAME TABLE batch: each live table to
 *          kbo<tok>_<n>, each temp table to its name; with a full database
 *          scope, the site's tables the snapshot lacks go to the backup set
 *          too. lock_wait_timeout is 10 s, retried a few times (L5),
 *          counted across ticks. The batch is all or nothing, so the
 *          presence of the temp tables tells whether it happened (a tick
 *          that died after it resumes; one that finds the server still at
 *          the statement waits for it, TableSwapper::lock). A set of more
 *          than SwapBatches::SINGLE tables, a network of hundreds of sites,
 *          takes minutes: it is switched in batches over several ticks,
 *          behind WordPress's maintenance page (OpenSwap, SwapGate, GitLab
 *          #1233). Right after it the job notes the
 *          switch (Partial) and WordPress's object cache is flushed.
 *  fixup:  foreign keys of other tables that followed a replaced parent
 *          into the backup set are pointed at the restored table again;
 *          the backup set's own foreign keys and CHECKs are dropped (their
 *          names are unique per database), and those of the sets that
 *          restores before this one left; the restored tables' CHECKs get
 *          their names back and their foreign keys are added (H1). Every
 *          change is checked against information_schema first, so the step
 *          can repeat; a constraint dropped to be added again (a repointed
 *          foreign key, a CHECK under its temp name) is noted in the cursor
 *          and checkpointed before the DROP, and the noted ones that are
 *          missing are added on every pass (GitLab #553). One that cannot
 *          be added fails the job (restore_foreign_keys). Table by table,
 *          as far as the tick's time goes (cursor "fix", "fix_at").
 *  drop:   the backup set (only now), the progress table, and backup sets
 *          older restores kept; also over several ticks.
 *
 * The RENAME batch, its detection, the restored tables' constraints and
 * the other tables' foreign keys are TableSwapper's, the engine the
 * standalone restorer shares (GitLab #669); this phase keeps the plugin's
 * own steps around them (the options copy, the active plugins, the backup
 * set's constraints), its notes, its retry policy across ticks, counters
 * and failures.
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
	/** @var array<int,array<string,mixed>> the restored tables with constraints, by ordinal (fix_list) */
	private $constrained = array();
	/** @var string[] constraints that could not be added in this tick */
	private $failed = array();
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
						if ( ! $this->fixup( $job, $deadline ) ) {
							return false;
						}
						$job->set_cursor( 'state', 'drop' );
						break;
					default:
						return $this->drop( $job, $deadline );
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
		if ( ! $this->sw->lock( $this->tok, OpenSwap::wait( $deadline ) ) ) {
			$job->count( 'restore_swap_waits' ); // a killed tick's RENAME still runs in the server
			return false;
		}
		$open = SwapBatches::of( $this->db, $this->tok, $this->sw );
		if ( null !== $open && $open->begun() ) {
			return $this->batches( $job, $open, $deadline );
		}
		if ( null === $open ) {
			$this->refuse_problems( $job ); // the switch was ended meanwhile, by this job or by a visit
		}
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
		$plugins = new ActivePlugins( $this->ctx, $this->db );
		if ( $this->ctx->env->is_multisite() ) {
			$meta = $this->ctx->env->table_prefix() . 'sitemeta';
			$this->target->adapt_network_plugins( $plugins, $job, Connection::ident( $meta ), isset( $there[ $meta ] ) ? $this->imported( $meta ) : null );
		}
		$this->copy_options( $job, $there, $plugins );
		$blogs = $this->ctx->env->is_multisite() ? $this->imported( $this->ctx->env->table_prefix() . 'blogs' ) : null;
		if ( $this->target->switching( $this->ctx, $this->db, $this->tok, $blogs, array_column( $set, 0 ) ) ) {
			$this->ctx->checkpoint( $job );
		}
		$open = new SwapBatches( $this->db, new Progress( $this->db, $this->tok ), $this->sw );
		$list = array( $set, array_column( $tables, 'ord' ), $live, $ci, $this->ctx->env->table_prefix() );
		if ( SwapBatches::needed( count( $set ) ) ) {
			$open->write( ...$list );
			return $this->batches( $job, $open, $deadline );
		}
		$open->note( ...$list ); // for the restore after this one, should it end before its fixup
		if ( ! $this->rename_batch( $job, $pairs, $deadline ) ) {
			return false;
		}
		$this->swapped( $job );
		return true;
	}

	/**
	 * Switch a very large set's next batches (OpenSwap). As long as none is
	 * through, a lock is tried as often as for the single statement, and a
	 * failure leaves the site as it was, open to visitors; after that a lock
	 * is waited for. A switch that was taken back (GitLab #1260) fails the
	 * job as if nothing had been switched.
	 */
	private function batches( Job $job, SwapBatches $open, Deadline $deadline ): bool {
		$swap = new OpenSwap( $this->ctx, $this->db );
		$did  = false;
		$note = function () use ( $job ): void {
			if ( 1 !== (int) $job->run( 'db_switching', 0 ) ) {
				$job->set_run( 'db_switching', 1 ); // Partial
				$this->ctx->checkpoint( $job );
			}
		};
		if ( $open->begun() ) {
			$note();
		}
		try {
			$did = $swap->go_on(
				$open,
				$deadline,
				function ( SqlError $e ) use ( $job, $deadline, $open ): bool {
					return $open->begun() ? $this->try_later( $job, $deadline ) : $this->try_again( $e, $job, $deadline );
				},
				static function ( int $tables ) use ( $job, $note, $swap ): void {
					$job->work( $tables );
					$job->count( 'restore_swap_batches' );
					if ( $swap->unguarded() ) {
						OpenSwap::warn_unguarded( $job );
					}
					$note();
				}
			);
		} finally {
			if ( ! $did && ! $open->begun() ) {
				$swap->gate()->open();
			}
		}
		if ( $did ) {
			if ( null === $open->went_back() ) {
				$this->swapped( $job );
			} else {
				$swap->undone( $this->tok, $job );
			}
			$this->ctx->checkpoint( $job );
			$swap->done( $open );
			$this->refuse_problems( $job );
		}
		return $did;
	}

	/**
	 * A switch in batches that left tables out went on to its end, or it was
	 * taken back, and the site is open again; the job fails with the tables'
	 * names (GitLab #1251), or with why nothing was switched (#1260).
	 *
	 * @throws Failure When one of them is so.
	 */
	private function refuse_problems( Job $job ): void {
		$problems = SwapBatches::problems( $this->db, $this->tok );
		$undone   = SwapBatches::undone( $this->db, $this->tok );
		if ( ! $problems && null === $undone ) {
			return;
		}
		if ( null === $undone ) {
			$this->swapped( $job );
		} else {
			( new OpenSwap( $this->ctx, $this->db ) )->undone( $this->tok, $job );
		}
		$this->ctx->checkpoint( $job );
		throw new Failure( Failure::RESTORE_SWAP, SwapBatches::report( $undone, $problems ) );
	}

	/**
	 * The restored tables are live: noted in the job (Partial), and
	 * WordPress's object cache flushed at once (GitLab #548), as a step
	 * after this one may fail and leave a persistent cache serving the
	 * previous rows (alloptions does not expire).
	 */
	private function swapped( Job $job ): void {
		$job->set_run( 'db_swapped', 1 );
		$this->target->switched( $this->ctx, $this->tok );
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
			function ( SqlError $e ) use ( $job, $deadline ): bool {
				return $this->try_again( $e, $job, $deadline );
			}
		);
		if ( $done ) {
			$job->count( 'restore_rename_ms', $this->sw->rename_ms );
		}
		return $done;
	}

	/**
	 * After a RENAME that met a lock: whether to try again in this tick.
	 *
	 * @throws Failure After RENAME_TRIES attempts.
	 */
	private function try_again( SqlError $e, Job $job, Deadline $deadline ): bool {
		$try = (int) $job->cursor( 'rename_tries', 0 ) + 1;
		$job->set_cursor( 'rename_tries', $try );
		if ( $try >= self::RENAME_TRIES ) {
			$job->count( 'restore_rename_retries' );
			throw new Failure( Failure::RESTORE_SWAP, 'the tables stayed locked: ' . $e->getMessage() );
		}
		return $this->try_later( $job, $deadline );
	}

	/**
	 * The same without a bound of its own: the site is switched in part, and
	 * the service's no-progress limit ends a job that gets no further.
	 */
	private function try_later( Job $job, Deadline $deadline ): bool {
		$job->count( 'restore_rename_retries' );
		if ( ! $deadline->fits( self::$lock_wait + 2 ) ) {
			return false; // the next tick tries again
		}
		Host::pause( 1 );
		return true;
	}

	/**
	 * The imported table (quoted) that becomes $name; null when the restore
	 * does not replace it.
	 */
	private function imported( string $name ): ?string {
		$ord = null;
		foreach ( $this->ctx->restore()->tables() as $t ) {
			if ( $this->target->final_name( $t['name'] ) === $name ) {
				$ord = $t['ord'];
			}
		}
		return null === $ord ? null : Connection::ident( Names::temp( $this->tok, $ord ) );
	}

	/**
	 * Copy the plugin's own options from the live options table into the
	 * imported one by (option_name, option_value, autoload).
	 *
	 * @param array<string,bool> $live
	 */
	private function copy_options( Job $job, array $live, ActivePlugins $plugins ): void {
		$options = $this->ctx->env->table_prefix() . 'options';
		$dst     = $this->imported( $options );
		if ( null === $dst || ! isset( $live[ $options ] ) ) {
			return;
		}
		$src  = Connection::ident( $options );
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
		PollEvent::keep( $this->db, $src, $dst );
		$this->target->adapt_plugins( $plugins, $job, $dst );
	}

	/**
	 * Table by table (TableSwapper::repoint), as far as the time goes; at
	 * least one table each time.
	 */
	private function fixup( Job $job, Deadline $deadline ): bool {
		$set     = $this->set( $job );
		$backups = array();
		foreach ( $set as $e ) {
			$backups[ Names::backup( $this->tok, $e[1] ) ] = $e[0];
		}
		$aside = array( new TableSet( $this->db, $this->tok ) );
		foreach ( TableSet::tokens( $this->ctx->kv() ) as $tok ) {
			if ( $tok !== $this->tok ) { // a restore that ended after its switch, before it came to this
				$aside[]  = new TableSet( $this->db, $tok );
				$backups += SwapBatches::names( $this->db, $tok );
			}
		}
		$steps = array(
			'others'   => function ( string $table ) use ( $job, $backups ): void {
				$this->repoint_table( $job, $table, $backups );
			},
			'backups'  => function ( string $table ): void {
				$this->strip( $table );
			},
			'restored' => function ( string $ord ) use ( $job ): void {
				$this->constrain( $job, (int) $ord );
			},
		);
		$names = array_keys( $steps );
		while ( $backups ) {
			$step = (string) $job->cursor( 'fix', 'others' );
			$list = $this->fix_list( $step, $set, $aside );
			$at   = array_search( (string) $job->cursor( 'fix_at', '' ), $list, true ); // none: from the start, as every fix can repeat
			$n    = count( $list );
			for ( $i = false === $at ? 0 : $at + 1; $i < $n; $i++ ) {
				$steps[ $step ]( $list[ $i ] );
				$job->set_cursor( 'fix_at', $list[ $i ] );
				$job->work();
				if ( $deadline->expired() ) {
					$this->finish_fixes( $job );
					return false; // also after the last one: the next tick finds nothing left
				}
			}
			$job->set_cursor( 'fix_at', null );
			$next = $names[ (int) array_search( $step, $names, true ) + 1 ] ?? null;
			if ( null === $next ) {
				$this->finish_fixes( $job );
				break;
			}
			$job->set_cursor( 'fix', $next );
		}
		return true;
	}

	/**
	 * What a step of the fixup goes through, always in the same order.
	 *
	 * @param array<int,array{0:string,1:int}> $set
	 * @param TableSet[]                       $aside this restore's tables, and those of the ones before it
	 * @return string[]
	 */
	private function fix_list( string $step, array $set, array $aside ): array {
		if ( 'restored' === $step ) {
			$this->constrained = array();
			foreach ( $this->ctx->restore()->tables() as $t ) {
				if ( $t['checks'] || $t['fks'] ) {
					$this->constrained[ (int) $t['ord'] ] = $t;
				}
			}
			return array_map( 'strval', array_keys( $this->constrained ) );
		}
		if ( 'backups' === $step ) {
			$out = array();
			foreach ( $aside as $tables ) {
				$out = array_merge( $out, $tables->backups() );
			}
			return $out;
		}
		return $this->sw->others( array_column( $set, 0 ) ); // the restored ones' foreign keys come last
	}

	/**
	 * 1. another live table's foreign keys that followed a parent into the
	 * backup set.
	 *
	 * @param array<string,string> $backups
	 */
	private function repoint_table( Job $job, string $table, array $backups ): void {
		$this->sw->repoint(
			$table,
			$backups,
			function ( string $name, string $def ) use ( $job, $table ): void {
				$this->pend( $job, $table, $name, 'FOREIGN KEY', $def );
			}
		);
	}

	/**
	 * 2. a backup table's own constraints (their names must be free).
	 */
	private function strip( string $table ): void {
		$rows = $this->db->all(
			'SELECT CONSTRAINT_NAME AS c, CONSTRAINT_TYPE AS k FROM information_schema.TABLE_CONSTRAINTS'
			. ' WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ' . $this->db->quote( $table ) . " AND CONSTRAINT_TYPE IN ('FOREIGN KEY', 'CHECK')"
		);
		foreach ( $rows as $r ) {
			$this->sw->drop_constraint( $table, (string) $r['c'], (string) $r['k'] );
		}
	}

	/**
	 * 3. a restored table: CHECK names back (noted before the DROP), foreign
	 * keys added (a restore under another prefix, WP 2.2, moves the
	 * referenced table with it).
	 */
	private function constrain( Job $job, int $ord ): void {
		list( $src, $dst ) = $this->target->prefixes();
		$added             = static function ( string $kind ) use ( $job ): void {
			$job->count( 'check' === $kind ? 'restore_checks_renamed' : 'restore_foreign_keys_added' );
		};
		$t                 = $this->constrained[ $ord ];
		$name              = $this->target->final_name( $t['name'] );
		$dropping          = function ( string $check, string $def ) use ( $job, $name ): void {
			$this->pend( $job, $name, $check, 'CHECK', $def );
		};
		$this->failed      = array_merge( $this->failed, $this->sw->restore_constraints( $name, $t['checks'], $t['fks'], $src, $dst, $dropping, $added ) );
	}

	/**
	 * Before the fixup ends or pauses: every constraint noted and dropped is
	 * back, and what could not be added fails the job.
	 */
	private function finish_fixes( Job $job ): void {
		$this->add_pending( $job, $this->failed );
		if ( $this->failed ) {
			// loud (L3): the job fails with what is missing; the tables are
			// switched, the previous ones stay in the backup set
			throw new Failure( Failure::RESTORE_FKS, 'constraints could not be restored: ' . implode( '; ', array_slice( $this->failed, 0, 5 ) ) );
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
			try {
				if ( $this->sw->add_again( $table, (string) $p['c'], (string) $p['k'], (string) $p['def'] ) ) {
					$job->count( 'FOREIGN KEY' === $p['k'] ? 'restore_foreign_keys_repointed' : 'restore_checks_renamed' );
				}
			} catch ( SqlError $e ) {
				$failed[] = 'table ' . $table . ', ' . ( 'CHECK' === $p['k'] ? 'CHECK ' : '' ) . $p['c'] . ': ' . $e->getMessage();
			}
		}
	}

	private function drop( Job $job, Deadline $deadline ): bool {
		$kv    = $this->ctx->kv();
		$set   = new TableSet( $this->db, $this->tok );
		$go_on = static function () use ( $job, $deadline ): bool {
			$job->work();
			return ! $deadline->expired();
		};
		if ( ! $set->drop_backups( $go_on ) || ! TableSet::drop_swapped( $this->db, $kv, $this->tok, $go_on ) ) {
			return false;
		}
		$set->drop_progress();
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
		return true;
	}
}
