<?php
/**
 * Observation points for tests (simulated kills between a step and its
 * checkpoint). Production injects NoHooks.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Job;

/**
 * Hook interface.
 */
interface Hooks {
	/**
	 * Called after every checkpoint of $phase.
	 */
	public function checkpointed( Job $job, string $phase ): void;
}
