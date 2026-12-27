<?php
/**
 * What stands on the site and no backup can take up here (GitLab #1258): a
 * symlink that PHP cannot read (readlink in disable_functions), a file that
 * it cannot read, a socket, pipe or device, an entry whose type open_basedir
 * hides (a link that leads out of it). The backup warns about each and the
 * snapshot lacks it, so that it is not in the snapshot does not mean that
 * the site did not have it: a restore leaves it where it is and names it.
 *
 * What the snapshot's backup reported as failed is known from the service
 * (since 1.4.0, for every snapshot; FAILED, GitLab #1264), also when PHP can
 * read it by now. Everything else is decided by what this PHP can read now:
 * a backup does not report a socket or a device, and an older service does
 * not tell. A directory that the snapshot lacks and that did not fail was
 * not there when the backup ran, whatever is in it: it is deleted as a whole.
 *
 * The standalone restorer is built with it (restorer/build.php).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use KamraBackup\Job\Host;
use KamraBackup\Job\Job;

/**
 * Entries that a restore keeps because no backup can have them.
 */
final class Unbacked {

	/** The warning's code, and the counter of what was kept. */
	const KEPT = 'restore_kept_unreadable';

	/** Why, for what the snapshot's backup reported as failed. */
	const FAILED = 'the backup could not read it';

	/** How many of them are named; the rest is one warning with their number. */
	const NAMED = 20;

	/**
	 * Why a backup cannot take up $abs, which its directory lists; '' when
	 * it can, or when it is gone meanwhile.
	 */
	public static function why( string $abs ): string {
		clearstatcache( true, $abs );
		$st = @lstat( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- open_basedir
		if ( false === $st ) {
			$cut   = (int) strrpos( $abs, '/' ); // not basename(), which drops bytes in some locales
			$names = @scandir( substr( $abs, 0, $cut ), SCANDIR_SORT_NONE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return false === $names || in_array( substr( $abs, $cut + 1 ), $names, true ) ? 'PHP cannot read what it is' : '';
		}
		switch ( $st['mode'] & 0170000 ) {
			case 0040000:
				return '';
			case 0100000:
				return self::readable( $abs ) ? '' : 'PHP cannot read this file';
			case 0120000:
				return null === Host::stored_target( $abs ) ? 'PHP cannot read where this symbolic link points to' : '';
		}
		return 'a socket, pipe or device';
	}

	/**
	 * Whether PHP can read the regular file $abs: by opening it, as a backup
	 * does. is_readable() asks for the user the process was started as,
	 * which is another one where the server changed only the effective user.
	 */
	public static function readable( string $abs ): bool {
		$fh = @fopen( $abs, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		return false !== $fh && fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/** The restore keeps $rel. */
	public static function keep( Job $job, string $rel, string $why ): void {
		$job->count( self::KEPT );
		if ( $job->counter( self::KEPT ) <= self::NAMED ) {
			$job->warn( self::KEPT, $rel, $why );
		}
	}

	/** The plan has seen all of them: the number of those it did not name. */
	public static function planned( Job $job ): void {
		$more = $job->counter( self::KEPT ) - self::NAMED;
		if ( $more > 0 ) {
			$job->warn( self::KEPT, '', $more . ' more' );
		}
	}
}
