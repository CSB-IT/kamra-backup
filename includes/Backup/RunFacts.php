<?php
/**
 * The facts of a backup run that one phase records and later phases read,
 * typed, over the job's run block (Job::run / set_run). Each fact has one
 * key, written here once, so a phase cannot read under a name another
 * phase never writes and silently fall back to a default. An unknown fact
 * reads null; the reader says what that means. The keys are persisted
 * with the job and must not change: a run resumed after a plugin update
 * reads what the older code wrote.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Backup;

use KamraBackup\Job\Job;

/**
 * Typed run block of a backup job.
 */
final class RunFacts {

	/** At most this many views, and as many triggers, go into the commit's metadata (GitLab #123). */
	const NOT_DUMPED = 200;

	/** @var Job */
	private $job;

	public function __construct( Job $job ) {
		$this->job = $job;
	}

	/** The service answered reset to this run's start (StartPhase, #483). */
	public function reset(): bool {
		return true === $this->job->run( 'reset' );
	}

	public function set_reset(): void {
		$this->job->set_run( 'reset', true );
	}

	/** Unix time the collection started (StartPhase); null before. */
	public function collected_at(): ?int {
		$v = $this->job->run( 'collected_at' );
		return null === $v ? null : (int) $v;
	}

	public function set_collected_at( int $t ): void {
		$this->job->set_run( 'collected_at', $t );
	}

	/** The run names every entry and commits as a full listing (StartPhase); null before. */
	public function full_listing(): ?bool {
		$v = $this->job->run( 'full_listing' );
		return null === $v ? null : true === $v;
	}

	public function set_full_listing( bool $full ): void {
		$this->job->set_run( 'full_listing', $full );
	}

	/** Unix time the scan started (ScanPhase); null before. */
	public function scan_started(): ?int {
		$v = $this->job->run( 'scan_started' );
		return null === $v ? null : (int) $v;
	}

	/**
	 * The backed-up directories (ScanPhase, Roots::layout), for the
	 * commit's metadata.
	 *
	 * @return array<string,mixed>
	 */
	public function layout(): array {
		return (array) $this->job->run( 'layout', array() );
	}

	/**
	 * The scan's start and layout, recorded together.
	 *
	 * @param array<string,mixed> $layout
	 */
	public function set_scan( int $started, array $layout ): void {
		$this->job->set_run( 'scan_started', $started );
		$this->job->set_run( 'layout', $layout );
	}

	/**
	 * The views and triggers the dump left out (DbPhase, GitLab #123), for
	 * the commit's metadata: the first NOT_DUMPED of each.
	 *
	 * @param string[]                                  $views
	 * @param array<int,array{name:string,table:string}> $triggers
	 */
	public function set_not_dumped( array $views, array $triggers ): void {
		$this->job->set_run( 'db_views', array_slice( $views, 0, self::NOT_DUMPED ) );
		$this->job->set_run( 'db_triggers', array_slice( $triggers, 0, self::NOT_DUMPED ) );
	}

	/**
	 * What set_not_dumped() recorded; empty lists before the dump began.
	 *
	 * @return array{views:string[],triggers:array<int,array{name:string,table:string}>}
	 */
	public function not_dumped(): array {
		return array(
			'views'    => array_map( 'strval', (array) $this->job->run( 'db_views', array() ) ),
			'triggers' => (array) $this->job->run( 'db_triggers', array() ),
		);
	}

	/** Every table is dumped in this run (DbPhase); null before the dump began. */
	public function db_full(): ?bool {
		$v = $this->job->run( 'db_full' );
		return null === $v ? null : (bool) $v;
	}

	/** Whether UPDATE_TIME passed the run's self-check (DbPhase::times_hold); null while no table needed it. */
	public function db_times_hold(): ?bool {
		$v = $this->job->run( 'db_skip_verified' );
		return null === $v ? null : (bool) $v;
	}

	public function set_db_times_hold( bool $holds ): void {
		$this->job->set_run( 'db_skip_verified', $holds );
	}

	/** The run turned out to dump every table. */
	public function set_db_full(): void {
		$this->job->set_run( 'db_full', true );
	}

	/** The database server's version string (DbPhase); null before the dump began. */
	public function db_server(): ?string {
		$v = $this->job->run( 'db_server' );
		return null === $v ? null : (string) $v;
	}

	/**
	 * What the database dump decided when it began; $times_hold null: the
	 * self-check waits for a table that needs it.
	 */
	public function set_db( bool $full, ?bool $times_hold, string $server ): void {
		$this->job->set_run( 'db_full', $full );
		$this->job->set_run( 'db_skip_verified', $times_hold );
		$this->job->set_run( 'db_server', $server );
	}

	/** The observed upload rate in bytes per second (Protocol\Uploader); null before the first measure. */
	public function up_rate(): ?float {
		$v = $this->job->run( 'up_rate' );
		return null === $v ? null : (float) $v;
	}

	public function set_up_rate( float $rate ): void {
		$this->job->set_run( 'up_rate', $rate );
	}

	/**
	 * A total of the service's commit answer (files, file_bytes, db_files,
	 * db_bytes, removed), kept with the job.
	 */
	public function set_committed( string $k, int $v ): void {
		$this->job->set_run( 'committed_' . $k, $v );
	}
}
