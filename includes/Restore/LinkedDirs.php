<?php
/**
 * Directories of the snapshot that are a symbolic link on the site (moved to
 * another disk after the backup, GitLab #1273). What is behind the link
 * looks like the snapshot's files, but nothing is compared, written or
 * deleted there: every file is downloaded, the directory is made complete
 * beside the link (beside; LocalFs::build_at), and only then takes its
 * place (Place). A plugin, theme or core directory that is
 * switched as a whole is made in the temp directory as ever. The plan notes
 * such a directory by the link's target in its item
 * (RestoreState::linked_dirs).
 *
 * The other direction is a directory of the site where the snapshot has a
 * link: it goes, or stays when it holds what no restore deletes; the plan
 * says so (settle).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.WP.AlternativeFunctions -- see LocalFs
// phpcs:disable WordPress.PHP.NoSilencedErrors -- failures are reported by return value
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Job\Context;
use KamraBackup\Job\Failure;
use KamraBackup\Job\Host;
use KamraBackup\Job\Job;
use KamraBackup\State\StateDir;
use KamraBackup\Store\RestoreState as RS;
use KamraBackup\Wire;
use KamraBackup\Wire\Paths;

/**
 * Directories in the place of a link.
 */
final class LinkedDirs {

	/** The warning of a link that a directory replaces. */
	const REPLACED = 'restore_link_replaced';

	/** The warning of a directory that a link replaces. */
	const DIR_REPLACED = 'restore_dir_replaced';

	/** The warning of a directory that stays where the snapshot has a link. */
	const DIR_KEPT = 'restore_link_dir_kept';

	/** The warning of what the snapshot does not have by design, and which only the link's target has now. */
	const BEHIND = 'restore_left_behind';

	/** The warning of a link to a directory that it is in. */
	const AROUND = 'restore_link_around';

	/** The warning of something that appeared in a directory's place while the restore switched it. */
	const FOUND = 'restore_place_taken';

	/** The warning of a link, or a directory made for it, that stays beside its place. */
	const LEFT = 'restore_link_left';

	/**
	 * The job's fact that every directory is in its place (FileSwapPhase,
	 * before its last step, which removes the marks): from then on nothing is
	 * put back, whatever stands beside.
	 */
	const PLACED = 'dirs_placed';

	/** The job's fact that its plan was made by a version that marks the directories it puts in their places (1.4.0; unit_in). */
	const MARKS = 'marks';

	/** How many of each the plan names; the rest is one warning with their number. */
	const NAMED = 20;

	/** The target of a link that PHP cannot read. */
	const UNKNOWN = '?';

	/** Where the link stands while the directory takes its place, after the directory's own name (beside). */
	const ASIDE = '-link';

	/** The job's fact what is behind the linked directories: absolute paths, base64 as any bytes; '' for nothing. */
	const LINKS = 'linked';

	/** What opendir() says of a link that leads nowhere, or out of what PHP may see (where it deletes nothing either). */
	const NOWHERE = '/No such file or directory|Not a directory|Too many levels of symbolic links|Symbolic link loop|open_basedir restriction/';

	/** The target to name for the link at $abs (never empty): where it leads when PHP cannot read links. */
	public static function target( string $abs ): string {
		$real = @realpath( $abs );
		return Host::link_target( $abs ) ?? ( false === $real ? self::UNKNOWN : $real );
	}

	/**
	 * Note what is behind the link $rel for the whole job (targets): once the
	 * link stands aside, or where PHP cannot read links, it cannot be told any
	 * more (GitLab #1284).
	 *
	 * @throws Failure When it cannot be told now.
	 */
	public static function note( Job $job, LocalFs $fs, string $rel ): void {
		$abs = $fs->abs( $rel );
		$to  = @realpath( $abs );
		if ( false === $to ) { // nothing is there, or PHP does not get there
			$to = self::follow( $abs );
		}
		if ( null === $to && 1 !== preg_match( self::NOWHERE, self::why_closed( $abs ) ) ) {
			throw new Failure(
				Failure::RESTORE_FILES,
				'this attempt changed nothing: ' . Paths::display_path( $rel ) . " is a directory in the snapshot and a symbolic link here, and PHP can neither read the link nor reach what it points to; put a directory in the link's place first, or restore other paths"
			);
		}
		$job->set_run( self::LINKS, array_merge( $job->run( self::LINKS, array() ), array( base64_encode( (string) $to ) ) ) );
	}

	/** Where the link $abs leads by the links' own words, whether that is there or not; null when PHP cannot read one of them. */
	private static function follow( string $abs ): ?string {
		$left = 40;
		while ( $left-- > 0 && is_link( $abs ) ) {
			$target = Host::link_target( $abs );
			if ( null === $target ) {
				return null;
			}
			$abs = LocalFs::resolved( '/' === ( $target[0] ?? '' ) ? $target : dirname( $abs ) . '/' . $target );
		}
		return $abs;
	}

	/** Why PHP does not open the directory $abs. */
	private static function why_closed( string $abs ): string {
		error_clear_last();
		$d = @opendir( $abs );
		if ( false !== $d ) {
			closedir( $d );
		}
		return error_get_last()['message'] ?? '';
	}

	/** Where the directory $rel is made: beside the link, on its file system. */
	public static function beside( Job $job, LocalFs $fs, string $rel ): string {
		return dirname( $fs->roots()->abs( $rel ) ) . '/.kamra-restore-' . $job->run( 'tok' ) . '-' . substr( hash( 'sha256', $rel ), 0, 12 );
	}

	/** The mark (Place) of the directories that the restore $job puts in their places. */
	public static function mark( Job $job ): string {
		return '.kamra-restore-' . $job->run( 'tok' );
	}

	/**
	 * Whether the unit $u is in its place $abs: it has the mark. A restore
	 * that a version before 1.4.0 began may have put it there without one
	 * (GitLab #1287): the directory that was made is gone then, and the old
	 * one stands aside.
	 *
	 * @param array{id:int,path:string,state:string} $u
	 */
	public static function unit_in( Context $ctx, Job $job, array $u, string $abs ): bool {
		return Place::holds( $abs, self::mark( $job ) )
			|| ( null === $job->run( self::MARKS ) && Wire::TYPE_DIR === LocalFs::type_of( LocalFs::lstat( $abs ) )
				&& ! file_exists( $ctx->tmp( 'units' ) . '/' . $u['id'] ) && is_dir( $ctx->tmp( 'trash' ) . '/' . $u['id'] ) );
	}

	/**
	 * Warns of what appeared in the place of $rel.
	 *
	 * @return callable fn(string $name): void (Place::put)
	 */
	public static function found( Job $job, string $rel ): callable {
		return static function ( string $name ) use ( $job, $rel ): void {
			$job->warn( self::FOUND, $rel, 'it is now at ' . Paths::display_path( $name ) );
		};
	}

	/**
	 * The items of the snapshot's directories that are a link on the site.
	 * The job knows whether there are any (note), as most sites have none and
	 * every step asks (GitLab #1285).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function all( Job $job, RS $rs ): array {
		return $job->run( self::LINKS ) ? $rs->linked_dirs() : array();
	}

	/**
	 * What the links pointed to when the plan met them: the restore deletes
	 * nothing there, also where that is a place of the site itself.
	 *
	 * @return string[] absolute paths
	 */
	public static function targets( Job $job ): array {
		return array_filter( array_map( 'base64_decode', $job->run( self::LINKS, array() ) ) );
	}

	/**
	 * What the plan does with an entry below a linked directory: nothing on
	 * the site counts as unchanged.
	 *
	 * @param array<string,mixed> $it
	 */
	public static function action( array $it ): string {
		$by_type = array(
			Wire::TYPE_DIR     => RS::DIR,
			Wire::TYPE_SYMLINK => RS::LINK,
		);
		return $by_type[ $it['type'] ] ?? RS::FETCH;
	}

	/**
	 * The snapshot has $rel below $link, a directory there and a link here,
	 * which is not restored itself (a selected path).
	 */
	public static function refuse_below( LocalFs $fs, string $rel, string $link ): Failure {
		$link_name = Paths::display_path( $link );
		$advice    = '' === $fs->own_behind( $link ) ? 'restore ' . $link_name . " as a whole, or put a directory in the link's place first" : "put a directory in the link's place first (Kamra Backup's own files are behind it, so it cannot be restored as a whole either)";
		return new Failure(
			Failure::RESTORE_FILES,
			'this attempt changed nothing: ' . Paths::display_path( $rel ) . ' is in ' . $link_name . ', a directory in the snapshot and a symbolic link here (to '
			. Paths::display_path( self::target( $fs->abs( $link ) ) ) . '); ' . $advice
		);
	}

	/**
	 * The plugin or its state directory ($state) is behind the link $rel. The
	 * state directory can be moved: the site stays connected when the option
	 * names its new place (docs/PLUGIN.md "State directory").
	 */
	public static function refuse_own( LocalFs $fs, string $rel, string $state ): Failure {
		$own  = $fs->own_behind( $rel );
		$move = $own !== $state ? '' : ', or move ' . basename( $own ) . ' out of there under the same name and set the WordPress option ' . StateDir::OPTION . ' to its new path';
		return new Failure(
			Failure::RESTORE_FILES,
			'this attempt changed nothing: ' . Paths::display_path( $rel ) . ' is a directory in the snapshot and a symbolic link here (to '
			. Paths::display_path( self::target( $fs->abs( $rel ) ) ) . "), and Kamra Backup's " . ( '' === $move ? 'own files are' : 'state directory is' ) . " behind it; put a directory in the link's place first" . $move . ', or restore other paths'
		);
	}

	/**
	 * The bytes that directories made beside a link need on another file
	 * system than $tmp, where the downloads are: file system => {directory,
	 * bytes}.
	 *
	 * @return array<int,array{dir:string,bytes:int}>
	 */
	public static function bytes_elsewhere( Job $job, RS $rs, LocalFs $fs, string $tmp ): array {
		$out  = array();
		$here = LocalFs::lstat( $tmp )['dev'] ?? null;
		foreach ( self::all( $job, $rs ) as $it ) {
			$dir = dirname( $fs->abs( $it['path'] ) );
			$st  = @stat( $dir );
			if ( RS::DIR === $it['action'] && false !== $st && $st['dev'] !== $here ) {
				$out[ $st['dev'] ] = array(
					'dir'   => $dir,
					'bytes' => ( $out[ $st['dev'] ]['bytes'] ?? 0 ) + $rs->bytes_below( $it['path'] . '/' ),
				);
			}
		}
		return $out;
	}

	/**
	 * The end of the plan, once it is known what is restored. A link of the
	 * snapshot is left out where a directory stands that holds what no
	 * restore deletes (LocalFs::holds_untouchable; the targets of the links
	 * that go are among it). Then every link that a directory replaces is
	 * named, with what stays behind it (behind), and every directory with
	 * something in it that a link replaces.
	 */
	public static function settle( Job $job, RS $rs, LocalFs $fs ): void {
		$fs->spare( self::targets( $job ) );
		$said = array(
			self::REPLACED     => array(),
			self::BEHIND       => array(),
			self::AROUND       => array(),
			self::DIR_KEPT     => array(),
			self::DIR_REPLACED => array(),
		);
		foreach ( self::all( $job, $rs ) as $it ) {
			if ( RS::DIR === $it['action'] ) {
				$said[ self::REPLACED ][ $it['path'] ] = 'it was a link to ' . Paths::display_path( $it['target'] );

				$said[ self::BEHIND ] += self::behind( $rs, $fs, $it['path'] );

				$real = @realpath( $fs->abs( $it['path'] ) );
				if ( false !== $real && StateDir::inside( dirname( $fs->abs( $it['path'] ) ), $real ) ) {
					$said[ self::AROUND ][ $it['path'] ] = 'it was a link to ' . Paths::display_path( $real );
				}
			}
		}
		foreach ( $rs->links_to_make() as $it ) {
			$abs = $fs->abs( $it['path'] );
			if ( Wire::TYPE_DIR !== LocalFs::type_of( LocalFs::lstat( $abs ) ) || '' !== $fs->link_above( $it['path'] ) ) {
				continue; // behind a link, nothing is replaced
			}
			if ( $fs->holds_untouchable( $it['path'] ) ) {
				$rs->set_action( $it['id'], RS::KEEP );
				MissingLinks::core( $job, $it['path'] );
				$said[ self::DIR_KEPT ][ $it['path'] ] = 'to ' . Paths::display_path( $it['target'] );
				continue;
			}
			$names = @scandir( $abs );
			if ( false === $names || count( $names ) > 2 ) {
				$said[ self::DIR_REPLACED ][ $it['path'] ] = 'by a link to ' . Paths::display_path( $it['target'] );
			}
		}
		foreach ( $said as $code => $list ) {
			foreach ( array_slice( $list, 0, self::NAMED, true ) as $rel => $detail ) {
				$job->warn( $code, (string) $rel, $detail );
			}
			if ( count( $list ) > self::NAMED ) {
				$job->warn( $code, '', ( count( $list ) - self::NAMED ) . ' more' );
			}
		}
	}

	/**
	 * What is behind the link $link and would stay in a directory, although
	 * the snapshot does not have it: excluded paths, and what the backup could
	 * not read (GitLab #1283). The directory that replaces the link lacks it.
	 *
	 * @return array<string,string> area path => why, and where it is
	 */
	private static function behind( RS $rs, LocalFs $fs, string $link ): array {
		$why = array_fill_keys( $rs->failed_below( $link . '/' ), Unbacked::FAILED );
		foreach ( $fs->excludes() as $rel ) {
			if ( 0 === strpos( $rel, $link . '/' ) ) {
				$why[ $rel ] = 'excluded from the backups';
			}
		}
		ksort( $why, SORT_STRING ); // a directory before what is in it
		$out = array();
		foreach ( $why as $rel => $text ) {
			$rel = (string) $rel;
			$abs = $fs->abs( $rel );
			$it  = $rs->item( Wire::AREA_FILES, $rel );
			for ( $dir = dirname( $rel ); $dir !== $link && ! isset( $out[ $dir ] ); ) {
				$dir = dirname( $dir );
			}
			if ( $dir !== $link || null === LocalFs::lstat( $abs ) || ( null !== $it && Wire::TYPE_DIR !== $it['type'] && RS::KEEP !== $it['action'] ) ) {
				continue; // named with its directory, not there, or restored (an older version of it)
			}
			$at          = @realpath( dirname( $abs ) );
			$out[ $rel ] = $text . '; it is now only at ' . Paths::display_path( ( false === $at ? dirname( $abs ) : $at ) . substr( $abs, (int) strrpos( $abs, '/' ) ) );
		}
		return $out;
	}

	/**
	 * The links that a directory replaces by itself, not with a unit.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function outside_units( Job $job, RS $rs ): array {
		return array_filter(
			self::all( $job, $rs ),
			static function ( array $it ): bool {
				return RS::DIR === $it['action'] && null === $it['unit'];
			}
		);
	}

	/**
	 * Where the switch makes the directories that are not in their place
	 * yet: area path => absolute path.
	 *
	 * @return array<string,string>
	 */
	public static function unfinished( Job $job, RS $rs, LocalFs $fs ): array {
		$out = array();
		foreach ( self::outside_units( $job, $rs ) as $it ) {
			if ( ! Place::holds( $fs->roots()->abs( $it['path'] ), self::mark( $job ) ) ) {
				$out[ $it['path'] ] = self::beside( $job, $fs, $it['path'] );
			}
		}
		return $out;
	}

	/** For the directories that are in their place: the marks go, and the links that stood aside. */
	public static function tidy( Context $ctx, Job $job, LocalFs $fs ): void {
		foreach ( array_merge( $ctx->restore()->units( true ), self::all( $job, $ctx->restore() ) ) as $it ) {
			$abs = $fs->roots()->abs( $it['path'] );
			if ( Place::holds( $abs, self::mark( $job ) ) ) {
				Place::settle( $abs, self::beside( $job, $fs, $it['path'] ) . self::ASIDE, self::mark( $job ) );
			}
		}
	}

	/**
	 * The restore $job ended, however: a link, or the old directory of a
	 * unit, that stands aside for a directory which did not get in is back in
	 * its place, and what was made for that place goes. Where that cannot be
	 * done all stays, with a warning.
	 */
	public static function clean( Context $ctx, Job $job ): void {
		if ( Job::KIND_RESTORE !== $job->kind() || 1 !== (int) $job->run( 'files_changed', 0 ) ) {
			return; // nothing was made yet
		}
		try {
			$fs = Setup::fs( $ctx, $job );
			if ( 1 === (int) $job->run( self::PLACED, 0 ) ) {
				self::tidy( $ctx, $job, $fs );
				return;
			}
			$mark = self::mark( $job );
			foreach ( $ctx->restore()->units() as $u ) {
				$abs = $fs->abs( $u['path'] );
				if ( 'swapping' === $u['state'] && ! self::unit_in( $ctx, $job, $u, $abs ) ) {
					Place::back( $abs, $ctx->tmp( 'trash' ) . '/' . $u['id'], self::found( $job, $u['path'] ) );
				}
			}
			$ctx->end_tmp( $job ); // from here on things are removed: a restore that is killed in it does not go on
			foreach ( self::all( $job, $ctx->restore() ) as $it ) {
				$abs   = $fs->abs( $it['path'] );
				$made  = self::beside( $job, $fs, $it['path'] );
				$aside = $made . self::ASIDE;
				if ( Place::holds( $abs, $mark ) ) {
					continue; // in its place
				}
				if ( Place::back( $abs, $aside, self::found( $job, $it['path'] ) ) && is_link( $abs ) ) {
					StateDir::remove( $made );
				} elseif ( null !== LocalFs::lstat( $aside ) || null !== LocalFs::lstat( $made ) ) {
					$job->warn( self::LEFT, $it['path'], 'see ' . Paths::display_path( $made ) . '*' );
				}
			}
			self::tidy( $ctx, $job, $fs );
		} catch ( \Throwable $e ) {
			unset( $e ); // the job's end is recorded all the same
		}
	}
}
