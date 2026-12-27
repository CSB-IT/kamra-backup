<?php
/**
 * The snapshot's symlinks on a host that does not let PHP make them
 * (symlink in disable_functions, GitLab #1239): each is left out of the
 * restore with a warning that names it, and what stands in its place stays;
 * a link that is there and right stays as well. The plan decides it, so the
 * administrator sees it before anything changes; the switch only where the
 * plan's process could still make links (WP-CLI beside the web server's
 * PHP). A link that cannot be made for another reason, such as the
 * directory's permissions, fails the restore as a file does.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use KamraBackup\Job\Job;
use KamraBackup\Wire\Paths;

/**
 * Links that are left out.
 */
final class MissingLinks {

	/** The warning's code. */
	const WARNING = 'restore_link_left_out';

	/** The counter of the links left out. */
	const COUNT = 'restore_links_left_out';

	/** How many of them the plan names; the rest is one warning with their number. */
	const NAMED = 20;

	const WHY = 'this server does not let PHP make symbolic links (symlink is switched off)';

	/**
	 * The plan leaves the link $it out.
	 *
	 * @param array<string,mixed> $it
	 */
	public static function plan( Job $job, array $it ): void {
		if ( $job->counter( self::COUNT ) < self::NAMED ) {
			self::leave_out( $job, $it );
			return;
		}
		$job->count( self::COUNT );
	}

	/** Note that the link $rel is left out, when it is WordPress itself (PlanPhase::check_core_link). */
	public static function core( Job $job, string $rel ): void {
		if ( false === strpos( $rel, '/' ) && Compat::kept_by_current_core( $rel ) ) {
			$job->set_run( 'core_link', $rel );
		}
	}

	/** The plan has seen every link: the number of those it did not name. */
	public static function planned( Job $job ): void {
		$more = $job->counter( self::COUNT ) - self::NAMED;
		if ( $more > 0 ) {
			$job->warn( self::WARNING, '', $more . ' more symbolic links: ' . self::WHY );
		}
	}

	/**
	 * Leave the link $it out and name it.
	 *
	 * @param array<string,mixed> $it
	 */
	public static function leave_out( Job $job, array $it ): void {
		$job->count( self::COUNT );
		$job->warn( self::WARNING, $it['path'], 'to ' . Paths::display_path( $it['target'] ) . ': ' . self::WHY );
	}
}
