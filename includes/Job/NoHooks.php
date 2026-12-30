<?php
/**
 * The production Hooks: nothing.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Job;

defined( 'ABSPATH' ) || exit;

/**
 * No-op hooks.
 */
final class NoHooks implements Hooks {
	public function checkpointed( Job $job, string $phase ): void {
	}
}
