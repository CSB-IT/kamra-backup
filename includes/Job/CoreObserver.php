<?php
/**
 * Tests: sees every change of the WordPress core step of a restore
 * (Restore\FileSwapPhase::core), to load a simulated WordPress in between
 * (GitLab #108). A Context's hooks may implement it besides Hooks.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Job;

/**
 * Observer of the core step.
 */
interface CoreObserver {
	/**
	 * Called after each change: $what is maintenance_on, stand_in
	 * (Restore\StandIn put in place), unit (a core
	 * directory swapped), write, settled (its cached copies dropped),
	 * delete, maintenance_off or trash (the old directory removed); $path
	 * the files-area path.
	 */
	public function core_changed( string $what, string $path ): void;
}
