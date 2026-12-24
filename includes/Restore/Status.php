<?php
/**
 * The state of the restore this site asked for (Requests::status), decided
 * in one place: the Restore screen, its REST route (and so restore.js) and
 * the e2e read it from here; Admin\RestoreText words it for people.
 *
 * The plugin's own job tells first; the service's state counts when the
 * job has not ended here (a restore the service failed or canceled before
 * or while the site ran it), and a job the service no longer knows (GitLab
 * #658) counts as finished, not ok.
 *
 * Immutable, WordPress-free.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use KamraBackup\Job\Job;

/**
 * Restore status.
 */
final class Status {

	/** The states, as the REST route answers them (Admin\RestoreText::rest). */
	const QUEUED  = 'queued';
	const RUNNING = 'running';
	const DONE    = 'done';
	const FAILED  = 'failed';

	/** @var string */
	private $job_id;
	/** @var int */
	private $at;
	/** @var Job|null */
	private $local;
	/** @var array<string,mixed>|null */
	private $service;
	/** @var bool */
	private $unknown;
	/** @var string */
	private $decision;

	/**
	 * @param Job|null                 $local    the plugin's job, null before its first tick
	 * @param array<string,mixed>|null $service  the service's job status (Client::job), null when not asked or unreachable
	 * @param bool                     $unknown  the service answered that it knows no such job
	 * @param string                   $decision the administrator's core mode for a fresh restore ('' while undecided, Fresh::decision)
	 */
	public function __construct( string $job_id, int $at, ?Job $local, ?array $service, bool $unknown, string $decision = '' ) {
		$this->job_id   = $job_id;
		$this->at       = $at;
		$this->local    = $local;
		$this->service  = $service;
		$this->unknown  = $unknown;
		$this->decision = $decision;
	}

	public function job_id(): string {
		return $this->job_id;
	}

	/** When the restore was asked for. */
	public function at(): int {
		return $this->at;
	}

	public function local(): ?Job {
		return $this->local;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function service(): ?array {
		return $this->service;
	}

	public function unknown(): bool {
		return $this->unknown;
	}

	/**
	 * Whether nothing drives the restore any more: its job ended here, the
	 * service ended it (done counts only once the job here is done too), or
	 * the service no longer knows it.
	 */
	public function finished(): bool {
		$svc_end = null !== $this->service && in_array( $this->service['state'], array( 'done', 'failed', 'canceled' ), true );
		return ( null !== $this->local && $this->local->is_finished() ) || ( $svc_end && ( null === $this->local || 'done' !== $this->service['state'] ) ) || $this->unknown;
	}

	/** Whether the job here completed and the service did not fail it. */
	public function ok(): bool {
		return null !== $this->local && Job::DONE === $this->local->state() && ( null === $this->service || 'failed' !== $this->service['state'] );
	}

	/**
	 * QUEUED (the job has not run here yet), RUNNING, DONE or FAILED.
	 */
	public function state(): string {
		if ( $this->finished() ) {
			return $this->ok() ? self::DONE : self::FAILED;
		}
		return null !== $this->local && Job::RUNNING === $this->local->state() ? self::RUNNING : self::QUEUED;
	}

	/**
	 * Whether the job of a restore onto a fresh WordPress waits for the
	 * administrator's choice of the core mode and none was made yet.
	 */
	public function awaits_decision(): bool {
		return $this->waiting() && '' === $this->decision;
	}

	/**
	 * Whether the choice was made and the waiting job takes it up (within
	 * seconds, at its next tick).
	 */
	public function decision_received(): bool {
		return $this->waiting() && '' !== $this->decision;
	}

	private function waiting(): bool {
		return ! $this->finished() && null !== $this->local && Fresh::waiting( $this->local );
	}
}
