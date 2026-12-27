<?php
/**
 * The switch of a very large set of tables in batches (SwapBatches, GitLab
 * #1233) inside WordPress: visitors are kept away while the database is
 * mixed (SwapGate), and once a batch is through, the switch is brought to
 * its end, or back to its start where it cannot get there (GitLab #1260),
 * by whoever comes next:
 *  - the restore's own ticks (DbSwapPhase);
 *  - the next backup or restore, before it reads or writes anything
 *    (finish(), StartPhase, PlanPhase), when the job ended in between: a
 *    backup would hold a mixed database, and a restore's cleanup would drop
 *    tables that are nowhere else;
 *  - a visit, when nobody else came for a while (SwapGate,
 *    Plugin::finish_swap).
 *
 * When this plugin's state (its directory, its store) cannot be used, the
 * list in the database is enough to go on (finish_without_state(), GitLab
 * #1262); the jobs hear of it from whoever finds the closed switch later.
 * Which list, the maintenance file says: another one of the same site may be
 * that of a restore given up long ago (GitLab #1267).
 *
 * A maintenance file that cannot be written does not stop the switch: it is
 * over in a minute or two, and a site whose root nobody may write to would
 * never get its restore. The job carries a warning then (UNGUARDED).
 *
 * What the list has to be told apart from is a first batch that failed: then
 * nothing was switched, the job says so, and the list is closed unused.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use KamraBackup\Backup\Environment;
use KamraBackup\Db\Connection;
use KamraBackup\Db\SqlError;
use KamraBackup\Job\Context;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\Job;

/**
 * A switch that is under way.
 */
final class OpenSwap {

	/** Seconds a statement waits for a table that somebody else uses. */
	const LOCK_WAIT = 10;

	/** Warnings: a table that was not switched; visitors were not kept away. */
	const NOT_SWITCHED = 'restore_swap_failed';
	const UNGUARDED    = 'restore_visitors_let_in';

	/** @var Environment */
	private $env;
	/** @var Context|null */
	private $ctx;
	/** @var Connection */
	private $db;
	/** @var SwapGate */
	private $gate;
	/** @var bool a batch went through while visitors came in */
	private $unguarded = false;

	/**
	 * @param Context|null     $ctx null: without this site's state, for $env
	 * @param Environment|null $env
	 */
	public function __construct( ?Context $ctx, Connection $db, ?Environment $env = null ) {
		$this->env  = null === $ctx ? $env : $ctx->env;
		$this->ctx  = $ctx;
		$this->db   = $db;
		$this->gate = new SwapGate( $this->env->abspath(), $this->env->plugin_dir() );
	}

	public function gate(): SwapGate {
		return $this->gate;
	}

	/**
	 * Seconds a tick waits for another connection's RENAME.
	 */
	public static function wait( Deadline $deadline ): int {
		return (int) max( 1, min( self::LOCK_WAIT, $deadline->remaining() - 2 ) );
	}

	/**
	 * Switch the next batches with the visitors kept away; true when nothing
	 * is left to switch. The caller then calls done(), and warns of what
	 * unguarded() says.
	 *
	 * The site is closed before the first batch of all, and again after each
	 * one, which is also how the visits know that the switch gets on. Not
	 * before a later one: a site that is open then has been given up by a
	 * visit (SwapVisit), and is closed for something that gets on only, and
	 * not each time somebody tries (GitLab #1267).
	 *
	 * @param callable(SqlError):bool  $retry
	 * @param (callable(int):void)|null $count told the tables of each batch
	 */
	public function go_on( SwapBatches $open, Deadline $deadline, callable $retry, ?callable $count = null ): bool {
		$tok = $open->token();
		if ( ! $open->begun() ) {
			$this->gate->close( $tok );
		}
		return $open->run(
			static function ( float $seconds ) use ( $deadline ): bool {
				return $deadline->fits( $seconds );
			},
			$retry,
			function ( int $tables ) use ( $count, $tok ): void {
				if ( ! $this->gate->close( $tok ) && ! $this->gate->closed() ) {
					$this->unguarded = true;
				}
				if ( null !== $count ) {
					$count( $tables );
				}
			}
		);
	}

	/**
	 * Whether a batch went through although .maintenance could not be written.
	 */
	public function unguarded(): bool {
		return $this->unguarded;
	}

	/**
	 * Warn $job, once, that visitors were not kept away.
	 */
	public static function warn_unguarded( Job $job ): void {
		if ( 1 !== (int) $job->run( 'db_unguarded', 0 ) ) {
			$job->set_run( 'db_unguarded', 1 );
			$job->warn( self::UNGUARDED, SwapGate::FILE, 'the file could not be written, so visitors were not kept away while the tables of the network were switched, and may have met old and restored sites mixed' );
		}
	}

	/**
	 * What a switch that its own job did not end has to say, for the people
	 * who look at that job; also in the backup that ended it, as it saves the
	 * site as it is now. Nothing here may keep the site closed.
	 *
	 * @param string|null                                       $undone   why it was taken back
	 * @param array<int,array{ord:int,table:string,why:string}> $problems
	 */
	private function tell( string $tok, ?string $undone, array $problems, ?Job $job ): void {
		if ( null === $this->ctx || ( null === $undone && ! $problems && ! $this->unguarded ) ) {
			return;
		}
		$jobs = $this->ctx->jobs();
		$tell = null !== $job && Job::KIND_BACKUP === $job->kind() ? array( $job ) : array();
		foreach ( $jobs->recent( Job::KIND_RESTORE, $jobs::KEEP + 1 ) as $old ) {
			if ( $old->run( 'tok' ) === $tok ) {
				$tell[] = $old;
			}
		}
		foreach ( $tell as $j ) {
			if ( $this->unguarded ) {
				self::warn_unguarded( $j );
			}
			if ( null !== $undone && Job::KIND_RESTORE === $j->kind() ) {
				$j->set_run( 'db_switching', 0 );
			}
			if ( ( null !== $undone || $problems ) && $j->run( 'db_not_switched' ) !== $tok ) {
				$j->set_run( 'db_not_switched', $tok );
				if ( null !== $undone ) {
					$j->warn( self::NOT_SWITCHED, '', SwapBatches::report( $undone, $problems ) );
				}
				foreach ( $problems as $p ) {
					$j->warn( self::NOT_SWITCHED, $p['table'], $p['why'] );
				}
			}
			$jobs->save( $j );
		}
	}

	/**
	 * The switch was taken back (GitLab #1260): $job, if it is the one that
	 * switched, has not changed the database (Partial), and no restart may
	 * count on the snapshot's sites being there (FreshSwitch).
	 */
	public function undone( string $tok, ?Job $job ): void {
		if ( null !== $job ) {
			$job->set_run( 'db_switching', 0 );
		}
		if ( null !== $this->ctx ) {
			FreshSwitch::undone( $this->ctx->kv(), $tok );
		}
		$this->env->flush_object_cache();
	}

	/**
	 * Everything is switched and WordPress's object cache is flushed: let the
	 * visitors in, then forget the list (a process that dies in between
	 * leaves a list with nothing left to do).
	 */
	public function done( SwapBatches $open ): void {
		$this->gate->open();
		$open->close();
	}

	/**
	 * Finish the switches that ended jobs left half done, as far as the time
	 * goes. True when there is none (any more). The one that keeps the site
	 * closed is among them although the state has forgotten it.
	 */
	public static function finish( Context $ctx, Deadline $deadline, ?Job $job = null ): bool {
		$tokens = TableSet::tokens( $ctx->kv() );
		$tok    = ( new SwapGate( $ctx->env->abspath(), $ctx->env->plugin_dir() ) )->token();
		if ( ! $tokens && null === $tok ) {
			return true;
		}
		$db = Setup::db( $ctx );
		try {
			if ( null !== $tok && ! in_array( $tok, $tokens, true ) ) {
				$tokens = array_merge( $tokens, SwapBatches::tokens( $db, $ctx->env->table_prefix(), $tok ) );
			}
			return ( new self( $ctx, $db ) )->finish_all( $tokens, $deadline, $job );
		} finally {
			$db->close();
		}
	}

	/**
	 * finish() by the database alone, when this site's state cannot be used or
	 * does not know the restore any more (SwapVisit): the list of $tok, if it
	 * is one for the site's table prefix. The lock is the database's
	 * (TableSwapper::lock).
	 *
	 * @param string|null $tok what the maintenance file says (SwapGate::token()); null, a file of an earlier version: the only list there is, and false when nobody can tell which one it is
	 */
	public static function finish_without_state( Environment $env, Deadline $deadline, ?string $tok ): bool {
		$db = Setup::connect( $env );
		try {
			$tokens = SwapBatches::tokens( $db, $env->table_prefix(), $tok );
			return ( null !== $tok || count( $tokens ) < 2 ) && ( new self( null, $db, $env ) )->finish_all( $tokens, $deadline, null );
		} finally {
			$db->close();
		}
	}

	/**
	 * @param string[] $tokens
	 */
	private function finish_all( array $tokens, Deadline $deadline, ?Job $job ): bool {
		$this->db->query( 'SET SESSION lock_wait_timeout = ' . self::LOCK_WAIT );
		$sw = new TableSwapper( $this->db );
		foreach ( $tokens as $tok ) {
			if ( null === SwapBatches::of( $this->db, $tok, $sw ) ) {
				continue;
			}
			if ( ! $sw->lock( $tok, self::wait( $deadline ) ) ) {
				return false;
			}
			$open = SwapBatches::of( $this->db, $tok, $sw );
			if ( null === $open || ! $open->begun() ) {
				continue; // nothing was switched: the set's cleanup takes it
			}
			if ( ! $this->finish_one( $tok, $open, $deadline, $job ) ) {
				return false;
			}
		}
		$this->gate->open(); // left by a job that ended before its first batch
		return true;
	}

	/** Go on with the switch of $tok; true when it is through. */
	private function finish_one( string $tok, SwapBatches $open, Deadline $deadline, ?Job $job ): bool {
		$later   = static function () use ( $deadline ): bool {
			return $deadline->fits( self::LOCK_WAIT + 2 );
		};
		$did     = static function ( int $tables ) use ( $job ): void {
			if ( null !== $job ) {
				$job->work( $tables );
				$job->count( 'restore_swap_finished_tables', $tables );
			}
		};
		$through = $this->go_on( $open, $deadline, $later, $did );
		$undone  = $through ? $open->went_back() : null;
		try {
			if ( null !== $undone ) {
				$this->undone( $tok, null );
			} elseif ( $through ) {
				$this->env->flush_object_cache();
			}
			$this->tell( $tok, $undone, $through ? SwapBatches::problems( $this->db, $tok ) : array(), $job );
		} catch ( \Throwable $e ) {
			unset( $e ); // the site opens all the same
		}
		if ( $through && null === $this->ctx ) {
			$this->gate->open(); // the list stays open, with nothing left to do: who has the state again tells the jobs and closes it
		} elseif ( $through ) {
			$this->done( $open );
		}
		return $through;
	}
}
