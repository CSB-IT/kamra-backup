<?php
/**
 * A visit that found a switch in batches stopped (SwapGate, GitLab #1233)
 * goes on with it, before WordPress loads the site's plugins
 * (Plugin::finish_swap). It does what the next backup or restore would do
 * first (OpenSwap::finish), as far as a step's time goes.
 *
 * What the site must never be is closed for good, and it should not show a
 * half switched database if that can be helped. So, from the usual case to
 * the last resort (GitLab #1262):
 *  - this plugin's state works: the switch goes on, or back, and the jobs are
 *    told;
 *  - the state directory, its lock file or its store fails (moved, no
 *    rights, a full disk), or does not know the restore any more: the list and
 *    the lock in the database are enough to go on, for the one restore that
 *    the maintenance file names (GitLab #1267);
 *  - a part of the list cannot be read: SwapBatches takes the switch back;
 *  - nothing helps (the progress table is damaged, the server refuses every
 *    statement), or somebody holds the lock and does nothing: the next visits
 *    try again, one each SwapGate::PATIENCE seconds. When no batch got through
 *    for GIVE_UP seconds, whoever tried, a visit that could not switch a
 *    single table either opens the site; and when that visit dies before its
 *    end, the next one does without a try. Its sites are then partly the old
 *    ones and partly the snapshot's. The tables that give rights are switched
 *    together, so no account gets those of another. The list stays, and the
 *    next backup or restore tries again; the site is closed again only once
 *    it switched tables (OpenSwap::go_on()).
 *
 * The time counts from the last batch, not from the first: a switch that gets
 * on is never opened in the middle, however long it takes in all. It is kept
 * in the maintenance file (SwapGate::idle()), as a damaged database is one of
 * the cases. A statement that runs for GIVE_UP seconds hangs: a batch is made
 * for SwapBatches::SECONDS, and a lock is waited for OpenSwap::LOCK_WAIT. A
 * tick that hangs in one is overruled then; if it does get on after all, it
 * closes the site again.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use KamraBackup\Backup\Environment;
use KamraBackup\Job\Context;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\TickLock;

/**
 * The visit that finishes a switch.
 */
final class SwapVisit {

	/** Seconds without a batch after which the site opens although the switch is not through. */
	const GIVE_UP = 1800;

	/** @var Environment */
	private $env;

	public function __construct( Environment $env ) {
		$this->env = $env;
	}

	/**
	 * @param callable():string  $dir the state directory; throws when it cannot be used
	 * @param callable():Context $ctx throws as well
	 */
	public function run( callable $dir, callable $ctx, Deadline $deadline ): void {
		$gate = new SwapGate( $this->env->abspath(), $this->env->plugin_dir() );
		$done = false;
		if ( $gate->idle() <= self::GIVE_UP || $gate->last_try() ) {
			try {
				$done = $this->go_on( $dir, $ctx, $deadline, $gate->token() );
			} catch ( \Throwable $e ) {
				unset( $e ); // the next visit tries again
			}
		}
		if ( $done || $gate->idle() > self::GIVE_UP ) {
			$gate->open();
		}
	}

	/** @param string|null $tok the restore that the maintenance file names */
	private function go_on( callable $dir, callable $ctx, Deadline $deadline, ?string $tok ): bool {
		$lock  = null;
		$state = null;
		try {
			$lock = new TickLock( $dir() . '/tick.lock' );
			if ( $lock->acquire() ) {
				$state = $ctx();
				TableSet::tokens( $state->kv() ); // the store can be read
			} elseif ( $lock->busy() ) {
				return false; // a tick is at work
			}
		} catch ( \Throwable $e ) {
			$state = null;
		}
		try {
			return ( null === $state || OpenSwap::finish( $state, $deadline ) )
				&& OpenSwap::finish_without_state( $this->env, $deadline, $tok );
		} finally {
			if ( null !== $lock ) {
				$lock->release();
			}
		}
	}
}
