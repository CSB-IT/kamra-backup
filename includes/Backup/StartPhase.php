<?php
/**
 * Opens the run on the server (run/start, idempotent: the run id is the job
 * id, so a repeated start after a killed tick resumes it).
 *
 * When the service answers reset (it lost its copy of the site, GitLab
 * #483), the plugin forgets what it believed the service held: the run then
 * names every entry, dumps every table and commits as a full listing. The
 * start names the last commit the service acknowledged (base, #505), so a
 * service whose copy was rolled back to an earlier commit resets too. The
 * service answers the same for every start of the run, so a repeated start
 * forgets again before anything of the run was collected.
 *
 * An answer may also name paths and tables whose copy on the service a
 * backup that never finished replaced (recheck, recheck_tables; GitLab
 * #770): the site may hold the committed version again (a restore after a
 * failed backup), which a run that names only what changed since the last
 * commit would leave out, and the service would refuse the commit. Their
 * manifest rows are marked changed and their table records forgotten, so
 * the run names them again; a repeated start marks them again.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Backup;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Job\Context;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\Job;
use KamraBackup\Job\Phase;
use KamraBackup\Job\Transient;
use KamraBackup\Restore\OpenSwap;
use KamraBackup\Store\Kv;
use KamraBackup\Store\RemoteState;

defined( 'ABSPATH' ) || exit;

/**
 * The start phase.
 */
final class StartPhase implements Phase {

	/** @var Context */
	private $ctx;

	public function __construct( Context $ctx ) {
		$this->ctx = $ctx;
	}

	public function step( Job $job, Deadline $deadline ): bool {
		if ( ! OpenSwap::finish( $this->ctx, $deadline, $job ) ) {
			return false; // a restore ended between two batches of its switch: the database is mixed until it is through (GitLab #1233)
		}
		$r = $this->ctx->client()->run_start( $job->id(), (string) $this->ctx->kv()->get( Kv::LAST_COMMIT ) );
		if ( $r['run_id'] !== $job->id() ) {
			throw new Transient( 'run/start: answer for another run' );
		}
		$facts = new RunFacts( $job );
		if ( $r['reset'] ) {
			RemoteState::forget( $this->ctx->store );
			if ( ! $facts->reset() ) {
				$facts->set_reset();
				$job->count( 'run_reset' );
			}
		}
		if ( ! $r['reset'] && ( array() !== $r['recheck'] || array() !== $r['recheck_tables'] ) ) {
			$this->ctx->manifest()->recheck( $r['recheck'] );
			$this->ctx->tables()->forget( $r['recheck_tables'] );
			if ( 0 === $job->counter( 'run_recheck' ) ) {
				$job->count( 'run_recheck', count( $r['recheck'] ) + count( $r['recheck_tables'] ) );
			}
		}
		if ( null === $facts->collected_at() ) {
			$facts->set_collected_at( $this->ctx->now() );
		}
		// nothing committed yet (the first run after a pairing, or the
		// service lost its copy): the run names every entry, and the commit
		// says so, so the service drops what this site does not have
		// (another installation's files after a re-pair, WP 2.2)
		if ( null === $facts->full_listing() || $r['reset'] ) {
			$facts->set_full_listing( $r['reset'] || 0 === $this->ctx->manifest()->count() );
		}
		if ( $r['resumed'] ) {
			$job->count( 'run_resumed' );
		}
		return true;
	}
}
