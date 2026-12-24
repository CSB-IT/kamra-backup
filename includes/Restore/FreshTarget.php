<?php
/**
 * A restore onto a fresh WordPress (WP 2.2, Restore\Fresh): the snapshot's
 * tables under this site's table prefix, adapted before the swap
 * (DbAdaptPhase), with the snapshot's extensions set aside at the swap and
 * switched on again, checked, after it (RecoverPhase); the plan adds the
 * compatibility listing and the administrator's choice of the core mode
 * (RestoreTarget).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Job\Context;
use KamraBackup\Job\Failure;
use KamraBackup\Job\Job;
use KamraBackup\Wire;

/**
 * The fresh WordPress target.
 */
final class FreshTarget extends RestoreTarget {

	/**
	 * Restores everything under this site's prefix (the prefixes go into
	 * the run block here) and decides the core later (the plan's decide
	 * step); refuses any scope but everything, a multisite network on
	 * either side (its per-site tables and network options are not
	 * carried to another install) and a snapshot without a usable prefix.
	 *
	 * @param array<string,mixed> $info decoded RestoreInfo
	 * @throws Failure When the restore must not run.
	 */
	public function check( Context $ctx, Job $job, array $info ): void {
		$snap = $info['snapshot'];
		if ( Wire::SCOPE_ALL !== $info['scope']['kind'] ) {
			throw new Failure( Failure::RESTORE_FRESH, 'a restore onto a fresh WordPress restores the whole snapshot' );
		}
		if ( $ctx->env->is_multisite() ) {
			// the restore runs with the network's base prefix: the swap would
			// replace every site's tables and the walk delete every site's files
			throw new Failure( Failure::RESTORE_FRESH, 'this WordPress is a multisite network; a restore onto a fresh WordPress needs a single site' );
		}
		if ( ! empty( $snap['multisite'] ) ) {
			throw new Failure( Failure::RESTORE_FRESH, 'the snapshot is of a multisite network; restoring it onto a fresh WordPress is not supported' );
		}
		if ( '' === $snap['table_prefix'] || 1 !== preg_match( '/^[A-Za-z0-9_]{1,32}$/D', $snap['table_prefix'] ) ) {
			throw new Failure( Failure::RESTORE_FRESH, 'the snapshot does not name a usable table prefix' );
		}
		$this->from = $snap['table_prefix'];
		$this->to   = $ctx->env->table_prefix();
		$job->set_run( 'prefix_from', $this->from );
		$job->set_run( 'prefix_to', $this->to );
	}

	/**
	 * Only the tables of the snapshot's prefix: the others are left out
	 * unless the administrator includes them at decide.
	 */
	public function takes( string $table ): bool {
		return 0 === strpos( $table, $this->from );
	}

	public function check_tables( array $names ): void {
		if ( ! $names ) {
			throw new Failure( Failure::RESTORE_FRESH, 'the snapshot holds no database' );
		}
	}

	public function core_prefix( string $site ): string {
		return $this->from;
	}

	public function after_db(): string {
		return 'compat';
	}

	/**
	 * A restore onto a fresh WordPress never replaces a table that is not
	 * this site's.
	 */
	public function check_replace( array $names, array $live ): void {
		foreach ( $names as $name ) {
			if ( isset( $live[ $name ] ) && 0 !== strpos( (string) $name, $this->to ) ) {
				throw new Failure( Failure::RESTORE_SWAP, 'table ' . $name . ' exists in this database without the site\'s table prefix; it is not replaced' );
			}
		}
	}

	/**
	 * No extension of the snapshot runs before it was checked
	 * (ActivePlugins::sandbox).
	 */
	public function adapt_plugins( ActivePlugins $plugins, Job $job, string $dst ): void {
		$plugins->sandbox( $job, $dst );
	}

	public function adapts(): bool {
		return true;
	}

	public function recovers(): bool {
		return true;
	}
}
