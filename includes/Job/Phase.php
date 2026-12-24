<?php
/**
 * One resumable step type of a job. step() works until the deadline,
 * checkpointing through the Context as it goes, and returns true once the
 * phase is complete. State lives in the job's cursor block.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Job;

/**
 * A job phase.
 */
interface Phase {
	public function step( Job $job, Deadline $deadline ): bool;
}
