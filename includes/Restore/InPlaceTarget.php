<?php
/**
 * An in-place restore (WP 2.1): the site's own snapshot, its tables under
 * their own names (RestoreTarget).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Db\Connection;
use KamraBackup\Job\Context;
use KamraBackup\Job\Failure;
use KamraBackup\Job\Job;
use KamraBackup\Wire;
use KamraBackup\Wire\Scope;

defined( 'ABSPATH' ) || exit;

/**
 * The in-place target.
 */
final class InPlaceTarget extends RestoreTarget {

	/**
	 * Refuse what an in-place restore cannot do safely:
	 *  - a single site's snapshot on a multisite network and the reverse,
	 *    where the site would be left broken or the network's other sites
	 *    removed (Scope::crosses_network, GitLab #1173);
	 *  - a database restore under another table prefix: the site would keep
	 *    using its own tables, or be left without any (H1); restoring onto
	 *    a fresh WordPress (WP 2.2) handles a different prefix;
	 *  - core files of another WordPress version without the request's
	 *    confirmation (H2), or of a version the host's PHP cannot run.
	 *
	 * @param array<string,mixed> $info decoded RestoreInfo
	 * @throws Failure When the restore must not run.
	 */
	public function check( Context $ctx, Job $job, array $info ): void {
		$scope = $info['scope'];
		$snap  = $info['snapshot'];
		$db    = Wire::SCOPE_ALL === $scope['kind'] || Wire::SCOPE_DB === $scope['kind'] || $scope['tables'];
		$mine  = $ctx->env->table_prefix();
		$net   = ! empty( $snap['multisite'] );
		if ( Scope::crosses_network( $scope, $net, $ctx->env->is_multisite(), $snap['table_prefix'], Setup::content_rel( Setup::fs( $ctx, $job )->roots() ) ) ) {
			throw new Failure(
				Failure::RESTORE_NETWORK,
				$net ? 'the snapshot is of a multisite network, this site is a single site' : 'the snapshot is of a single site, this site is a multisite network'
			);
		}
		if ( $db && $snap['table_prefix'] !== $mine ) {
			throw new Failure(
				Failure::RESTORE_PREFIX,
				sprintf( 'the snapshot uses the table prefix "%s", this site "%s"; restore it onto a fresh WordPress instead', $snap['table_prefix'], $mine )
			);
		}
		$wp = $ctx->env->wp_version();
		if ( ! Scope::touches_core( $scope ) || '' === $snap['wp_version'] || $snap['wp_version'] === $wp ) {
			return;
		}
		if ( ! $info['allow_core_change'] ) {
			throw new Failure( Failure::RESTORE_CORE, sprintf( 'the snapshot holds WordPress %s, the site runs %s; the restore needs the confirmation to change the core', $snap['wp_version'], $wp ) );
		}
		$problem = Compat::problem( $snap['wp_version'], PHP_VERSION );
		if ( '' !== $problem ) {
			throw new Failure( Failure::RESTORE_CORE_PHP, $problem . '; restore without the core files (keep the current core)' );
		}
	}

	public function takes( string $table ): bool {
		return true;
	}

	public function check_tables( array $names ): void {
	}

	public function core_prefix( string $site ): string {
		return $site; // the plan checked that the snapshot's is the same
	}

	public function after_db(): string {
		return 'done';
	}

	public function check_replace( array $names, array $live ): void {
	}

	/**
	 * The running Kamra Backup stays active (ActivePlugins::keep_active).
	 */
	public function adapt_plugins( ActivePlugins $plugins, Job $job, string $dst ): void {
		$plugins->keep_active( $job, $dst );
	}

	public function adapt_network_plugins( ActivePlugins $plugins, Job $job, string $live, ?string $dst ): void {
		$plugins->keep_network_active( $job, $live, $dst );
	}

	public function switching( Context $ctx, Connection $db, string $tok, ?string $blogs, array $names ): bool {
		return false;
	}

	/**
	 * What a fresh restore left here is no longer what it brought (GitLab #1232).
	 */
	public function switched( Context $ctx, string $tok ): void {
		FreshSwitch::forget( $ctx->kv() );
	}

	public function adapts(): bool {
		return false;
	}

	public function recovers(): bool {
		return false;
	}
}
