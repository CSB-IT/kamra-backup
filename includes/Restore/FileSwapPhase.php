<?php
/**
 * The file swap phase. What it does is described at the class.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- see LocalFs
// phpcs:disable WordPress.PHP.NoSilencedErrors -- failures are reported by return value
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use RuntimeException;
use KamraBackup\Job\Context;
use KamraBackup\Job\CoreObserver;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\Failure;
use KamraBackup\Job\Host;
use KamraBackup\Job\Job;
use KamraBackup\Job\Phase;
use KamraBackup\Job\Runner;
use KamraBackup\State\StateDir;
use KamraBackup\Store\RestoreState as RS;
use KamraBackup\Wire;
use KamraBackup\Wire\Paths;

/**
 * The file swap phase.
 *
 * Moves the downloaded files into place (PLAN §6), after the database was
 * imported into its temp tables, so the destructive steps run close
 * together at the end. Steps (cursor "step"):
 *
 *  0. guard (GitLab #1137): a line of the site's root PHP settings files
 *     (.user.ini, php.ini, the host's user_ini.filename, .htaccess) that
 *     loads by an absolute path a file this restore removes (Wordfence's
 *     firewall, wordfence-waf.php, when the snapshot predates it) is turned
 *     off first, before any file changes, as every later request (the
 *     restore's own ticks too) would stop with a fatal error once the file
 *     is gone; after turning off such a line of a .user.ini or php.ini the
 *     step waits user_ini.cache_ttl (+1 s) under PHP-FPM/CGI, which keeps
 *     a .user.ini that long, before the steps below go on (retry_after).
 *  1. units: a plugin or theme directory with changes is assembled
 *     complete in the temp directory (downloaded files moved in, unchanged
 *     ones copied from the site) and swapped with two renames (the old one
 *     moved aside, the new one into place), so a plugin never runs half
 *     old, half new. Possible only when the temp directory is on the same
 *     file system, nothing untouchable lies inside and every unchanged
 *     file can be read; otherwise the
 *     directory goes through the per-file steps (a probe rename tells). A kill between the two
 *     renames is finished by the next tick (unit state "swapping").
 *  2. items in path order (parents first): directories created, files
 *     placed by rename (LocalFs::place), symlinks created, metadata set.
 *     A file whose temp copy is gone was placed by a tick that died before
 *     its checkpoint: it is accepted when the site's file has the
 *     snapshot's content.
 *     What is below a directory that is a link on the site goes into a new
 *     directory beside the link, which then takes the link's place (step
 *     "links"; in core paths a part of step 4): LinkedDirs, GitLab #1273.
 *  3. deletions, children first (a directory only when nothing
 *     untouchable remains in it).
 *  4. WordPress core (wp-admin, wp-includes, the root PHP files) in one
 *     go, never spread over ticks, so the site never runs a mix of two core
 *     versions: the assembled core directories are swapped and the other
 *     core entries placed and deleted together (steps 1-3 leave them out).
 *     As it ignores the deadline, it begins only with most of a tick left
 *     (Deadline::fresh); reached later in a tick, it waits for the next.
 *     Against requests that load WordPress meanwhile (visitors, a tick the
 *     service sent again after a timeout) a stand-in takes the place of
 *     wp-settings.php while it runs (StandIn, #1180), which answers them,
 *     and finishes the step when its process was killed; WordPress's own
 *     maintenance file stands in the root too, the bootstrap files switch
 *     last and the deletions come after every write (core()); against a
 *     stale opcode cache
 *     (a request right after the step running a cached file of the old
 *     core with files of the new one, GitLab #108) every PHP file that is
 *     written, swapped in or deleted, in any step, has its cached copy
 *     dropped (Opcache, per file; never the whole cache).
 *  5. the site's root PHP settings files (.user.ini, php.ini, the host's
 *     user_ini.filename) and its root .htaccess, which steps 2 and 4 leave
 *     out: placed after every other file, so what they load is in place by
 *     then, and only as far as it exists on this host (GitLab #1132, as the
 *     standalone restorer's finish does, RootIni): one that loads a missing
 *     file by an absolute path (auto_prepend_file: Wordfence's firewall by
 *     the old account's path after a move) would stop every PHP request
 *     with a fatal error, the restore's own ticks included. Run in the same
 *     pass as step 4; then the root settings files left on disk (the site's
 *     own) have their lines that load a missing file turned off (#1137).
 *  6. directory modes and mtimes, after everything below them was written:
 *     a directory is made open to its owner (rwx) and gets its recorded
 *     mode only here, so one recorded as 0555 can be filled (GitLab #782);
 *     an existing one whose mode lacks the owner's rwx is opened before
 *     the steps above write into it, delete below it or move it aside
 *     (LocalFs::open, GitLab #814), only when it is a directory of the
 *     snapshot that this step gives its recorded mode.
 *
 * Before its first change of the site's files the job notes files_changed
 * (checkpointed), so a restore that stops after it says that it changed
 * the site (Partial).
 */
final class FileSwapPhase implements Phase {

	/** The warning, and the counter, of files that PHP can neither read nor replace. */
	const LEFT = 'restore_unreadable_left';

	/** @var Context */
	private $ctx;
	/** @var RS */
	private $rs;
	/** @var LocalFs */
	private $fs;
	/** @var bool only the core step (SwitchRequest) */
	private $core_only;

	public function __construct( Context $ctx, bool $core_only = false ) {
		$this->ctx       = $ctx;
		$this->rs        = $ctx->restore();
		$this->core_only = $core_only;
	}

	/**
	 * Whether the job is an unfinished restore at the core step.
	 */
	public static function at_core_step( Job $job ): bool {
		return Job::KIND_RESTORE === $job->kind() && ! $job->is_finished() && 'files' === $job->phase() && 'core' === $job->cursor( 'step' );
	}

	public function step( Job $job, Deadline $deadline ): bool {
		if ( ! RestoreScope::of( $job )->files ) {
			return true;
		}
		$this->fs = Setup::fs( $this->ctx, $job );
		$rs       = $this->rs;
		$this->fs->spare( LinkedDirs::targets( $job ) );
		$this->fs->opens_restored_dirs(
			static function ( string $rel ) use ( $rs ): bool {
				$it = $rs->item( Wire::AREA_FILES, $rel );
				return null !== $it && RS::DIR === $it['action']; // its recorded mode: step 6
			}
		);
		if ( $this->core_only ) {
			if ( self::at_core_step( $job ) ) {
				$this->core_step( $job );
			}
			return false; // the next tick goes on, inside WordPress again
		}
		$first = true;
		while ( ! $deadline->expired() ) {
			$step  = $job->cursor( 'step', 'guard' );
			$late  = ! $first && ! $deadline->fresh();
			$first = false;
			switch ( $step ) {
				case 'guard':
					if ( ! $this->guard( $job ) ) {
						$this->ctx->checkpoint( $job );
						return false; // waiting for PHP to drop its cached settings (retry_after)
					}
					$job->set_cursor( 'step', 'units' );
					break;
				case 'units':
					if ( $this->units( $job, $deadline ) ) {
						$job->set_cursor( 'step', 'items' );
					}
					break;
				case 'items':
					$this->fs->build_at( LinkedDirs::unfinished( $job, $rs, $this->fs ) );
					if ( $this->items( $job, $deadline, false ) ) {
						$job->set_cursor( 'step', 'links' );
					}
					break;
				case 'links':
					$this->replace_links( $job, false );
					$job->set_cursor( 'step', 'deletes' );
					break;
				case 'deletes':
					if ( $this->items( $job, $deadline, true ) ) {
						$job->set_cursor( 'step', 'core' );
					}
					break;
				case 'core':
					if ( $late && $this->core_changes() ) {
						// the core step ignores the deadline: it begins a tick of
						// its own, never in the little that is left of one (GitLab #616)
						return false;
					}
					$this->core_step( $job );
					break;
				case 'root':
					$this->root_settings( $job );
					$this->placed( $job );
					break;
				case 'dirs':
					LinkedDirs::tidy( $this->ctx, $job, $this->fs ); // before the directories get their times
					if ( $this->dirs( $job, $deadline ) ) {
						$job->set_cursor( 'step', 'done' );
					}
					break;
				default:
					return true;
			}
			$this->ctx->checkpoint( $job );
		}
		return false;
	}

	private function core_step( Job $job ): void {
		$this->core( $job );
		$this->stand()->forget();
		$job->set_cursor( 'step', 'root' );
		// the root settings in the same pass, no deadline between (#1137):
		// the core step may have deleted a root file the site's settings
		// loaded, though the guard turned such a line off before
		$this->ctx->checkpoint( $job );
		$this->root_settings( $job );
		$this->placed( $job );
	}

	/** Everything is in its place: from here on nothing is put back (#1282). */
	private function placed( Job $job ): void {
		$job->set_run( LinkedDirs::PLACED, 1 );
		$job->set_cursor( 'step', 'dirs' );
	}

	// -- 1. whole directories ------------------------------------------------------

	private function units( Job $job, Deadline $deadline ): bool {
		foreach ( $this->rs->units() as $u ) {
			if ( 'ready' === $u['state'] ) {
				continue; // a core directory, swapped in the core step
			}
			if ( $deadline->expired() ) {
				return false;
			}
			$this->unit( $job, $u );
			$this->ctx->checkpoint( $job );
		}
		return true;
	}

	/**
	 * Prepare a unit; a plugin or theme directory is swapped at once, a core
	 * directory (wp-admin, wp-includes) waits assembled ("ready") for the
	 * core step.
	 *
	 * @param array{id:int,path:string,state:string} $u
	 */
	private function unit( Job $job, array $u ): void {
		$rel   = $u['path'];
		$abs   = $this->fs->abs( $rel );
		$build = $this->ctx->tmp( 'units' ) . '/' . $u['id'];
		if ( 'new' === $u['state'] ) {
			if ( ! $this->rs->unit_changes( $u['id'] ) && Wire::TYPE_DIR === LocalFs::type_of( LocalFs::lstat( $abs ) ) ) {
				$this->rs->finish_unit( $u['id'] ); // nothing to do (its metadata: step 6)
				return;
			}
			if ( ! $this->new_content( $u['id'] ) ) {
				$this->rs->dissolve_unit( $u['id'] );
				return;
			}
			if ( ! Paths::is_core_path( $rel ) && $this->fs->opens( dirname( $rel ) ) ) {
				// the probe renames into the parent (plugins/, themes/): opened
				// first when it lacks its owner's rwx, such as 0555 (GitLab #814),
				// so the unit is still swapped whole (a core unit's parent is
				// the area root, never opened); only then is this a change of
				// the site before the assembly
				$this->changing( $job );
				$this->fs->open( dirname( $rel ) );
			}
			if ( $this->rs->unit_keeps_links( $u['id'], ! Host::can_link() ) || ! $this->copyable( $u['id'] ) || ! $this->swappable( $rel, $abs ) ) {
				$this->rs->dissolve_unit( $u['id'] ); // core ones: their items go to the core step
				return;
			}
			$this->assemble( $u['id'], $rel, $build );
			$core = Paths::is_core_path( $rel );
			$this->rs->set_unit_state( $u['id'], $core ? 'ready' : 'swapping' );
			$this->ctx->checkpoint( $job );
			if ( $core ) {
				return;
			}
			$u['state'] = 'swapping';
		}
		$this->swap_unit( $job, $u );
	}

	/**
	 * Swap an assembled unit with two renames (old aside, new in); a kill
	 * between them is finished by the next run of this (state "swapping").
	 *
	 * @param array{id:int,path:string,state:string} $u
	 */
	private function swap_unit( Job $job, array $u ): void {
		$this->move_unit( $job, $u );
		$this->settle_unit( $job, $u );
		StateDir::remove( $this->trash( $u ) );
	}

	/** Where a unit's old directory is moved. */
	private function trash( array $u ): string {
		return $this->ctx->tmp( 'trash' ) . '/' . $u['id'];
	}

	/**
	 * The two renames of swap_unit.
	 *
	 * @param array{id:int,path:string,state:string} $u
	 */
	private function move_unit( Job $job, array $u ): void {
		$rel   = $u['path'];
		$abs   = $this->fs->abs( $rel );
		$build = $this->ctx->tmp( 'units' ) . '/' . $u['id'];
		$trash = $this->trash( $u );
		$this->changing( $job );
		if ( 'swapping' !== $u['state'] ) {
			$this->rs->set_unit_state( $u['id'], 'swapping' );
			$this->ctx->checkpoint( $job );
		}
		if ( LinkedDirs::unit_in( $this->ctx, $job, $u, $abs ) ) {
			return; // killed after it
		}
		if ( ! is_dir( $build ) ) {
			throw self::gone( $rel );
		}
		$this->fs->parents( $rel );
		$aside = LinkedDirs::beside( $job, $this->fs, $rel ) . LinkedDirs::ASIDE;
		if ( '' === $this->rs->item( Wire::AREA_FILES, $rel )['target'] ) { // no link here
			$aside = $trash;
			$t     = file_exists( $trash ) ? '' : LocalFs::type_of( LocalFs::lstat( $abs ) );
			if ( Wire::TYPE_SYMLINK === $t ) {
				throw LocalFs::became_link( $rel );
			}
			if ( Wire::TYPE_DIR === $t ) {
				Opcache::invalidate_tree( $abs ); // the old files, while their paths still resolve
				$this->fs->open( $rel ); // moved to another parent: needs write on it (GitLab #814)
				if ( ! @rename( $abs, $trash ) ) {
					throw new RuntimeException( 'restore: cannot move ' . Paths::display_path( $rel ) . ' aside' );
				}
			} elseif ( Wire::TYPE_FILE === $t ) {
				$this->fs->remove_tree( $rel ); // where the directory goes
			}
		}
		$this->put( $job, $build, $rel, $aside );
	}

	/** A directory that was made for $rel is not there any more, and not in its place. */
	private static function gone( string $rel ): Failure {
		return new Failure( Failure::RESTORE_FILES, 'the new directory ' . Paths::display_path( $rel ) . ' is gone before it was in its place' );
	}

	/**
	 * @throws RuntimeException When the directory $made does not get into the place of $rel.
	 */
	private function put( Job $job, string $made, string $rel, string $aside ): void {
		$found = LinkedDirs::found( $job, $rel );
		$told  = function ( string $name ) use ( $job, $found ): void {
			$found( $name );
			$this->ctx->checkpoint( $job ); // it is there, whatever comes next
		};
		if ( ! Place::put( $made, $this->fs->roots()->abs( $rel ), $aside, LinkedDirs::mark( $job ), $told ) ) {
			throw new RuntimeException( 'restore: cannot move ' . Paths::display_path( $rel ) . ' into place' );
		}
	}

	/**
	 * Put the directories that were made beside a link (LinkedDirs) in the
	 * link's place, now that they have all they get: those in core paths, or
	 * the others. One that something else removed meanwhile would come back
	 * without its files: the link stays then.
	 *
	 * @throws Failure When a directory that was made is not there any more.
	 */
	private function replace_links( Job $job, bool $core ): void {
		$this->fs->build_at( LinkedDirs::unfinished( $job, $this->rs, $this->fs ) );
		foreach ( LinkedDirs::outside_units( $job, $this->rs ) as $it ) {
			$rel = $it['path'];
			if ( Paths::is_core_path( $rel ) !== $core ) {
				continue;
			}
			$abs  = $this->fs->roots()->abs( $rel );
			$made = LinkedDirs::beside( $job, $this->fs, $rel );
			if ( ! Place::holds( $abs, LinkedDirs::mark( $job ) ) ) { // else killed after it
				if ( ! $it['done'] ) {
					$this->apply( $job, $it ); // wp-admin and wp-includes themselves come after what is in them
				}
				if ( ! is_dir( $made ) ) {
					throw self::gone( $rel );
				}
				$this->put( $job, $made, $rel, $made . LinkedDirs::ASIDE );
			}
			Opcache::invalidate_tree( $abs ); // else PHP may go on with what was behind the link under these paths
			$job->work();
		}
		$this->fs->build_at( array() );
	}

	/**
	 * A moved unit is done: its new files' cached copies are dropped (also
	 * after a kill between the renames).
	 *
	 * @param array{id:int,path:string,state:string} $u
	 */
	private function settle_unit( Job $job, array $u ): void {
		Opcache::invalidate_tree( $this->fs->abs( $u['path'] ) );
		$this->rs->finish_unit( $u['id'] );
		$job->count( 'restore_dirs_swapped' );
	}

	/**
	 * WordPress core changes in one go, never spread over ticks (H2): the
	 * assembled wp-admin and wp-includes are swapped, then the core entries
	 * not in a unit (a dissolved core directory, the root PHP files) are
	 * placed and the core deletions applied, without stopping at the
	 * deadline. A kill in between is redone by the next tick (placed files
	 * are recognised by their content).
	 *
	 * Order (GitLab #108), so a request that loads WordPress meanwhile gets
	 * WordPress's maintenance answer (503, which the service retries)
	 * rather than a core of two versions: WordPress's .maintenance file
	 * first (refreshed while the step runs, expiring by itself three
	 * minutes after the last refresh, as WordPress's own expires after ten,
	 * so a tick killed meanwhile cannot lock the site for long); the units;
	 * the writes below wp-admin and wp-includes' subdirectories, then
	 * wp-includes' top-level files, then the root files (wp-settings.php,
	 * wp-load.php, index.php) last; then the deletions; each write and
	 * deletion drops its file's cached copy (Opcache); then the maintenance
	 * file goes, also when a change throws (the retry is a tick request,
	 * which the maintenance file would turn away). The maintenance window
	 * also covers revalidate_freq for cached files this restore did not
	 * touch.
	 *
	 * While wp-includes is of one version and wp-settings.php of the other,
	 * WordPress may not start at all, .maintenance or not: 7.2's
	 * wp-settings.php loads wp-includes/compat-utf8.php, which 6.6 does not
	 * have, before it looks at .maintenance. Requests then get a fatal
	 * error (an unsigned 500, which the service waits out too), and a kill
	 * at that moment would leave a site that no tick can reach any more
	 * (GitLab #1171). So before the first change the stand-in takes the
	 * place of wp-settings.php (StandIn, #1180): requests get a 503 from it,
	 * and the first one after a kill finishes the step without WordPress
	 * (SwitchRequest). The real wp-settings.php comes last then, after the
	 * deletions.
	 *
	 * Where the stand-in cannot be placed the step runs without it, in the
	 * order above, and nothing slow lies between wp-includes and
	 * wp-settings.php: with the core directories swapped whole only renames
	 * do, the new files' cached copies are dropped after the root files, and
	 * the old directories removed at the very end, when the site runs again.
	 * File by file (a temp directory on another file system) the writes
	 * themselves lie in between.
	 */
	private function core( Job $job ): void {
		$stand = $this->stand();
		if ( ! $this->core_changes() && ! $stand->placed() ) {
			return; // the core does not change
		}
		$units = $this->core_units();
		$keep  = Fresh::KEEP === Fresh::core( $job );
		$this->changing( $job );
		$this->maintenance( true );
		try {
			$standing = $stand->placed() || ( ! $keep && $this->stand_in( $stand, $units ) );
			$last     = $standing ? StandIn::FILE : '';
			foreach ( $units as $u ) { // wp-admin before wp-includes
				$this->move_unit( $job, $u );
				$this->notify( 'unit', $u['path'] );
			}
			$n = 0;
			$this->fs->build_at( LinkedDirs::unfinished( $job, $this->rs, $this->fs ) );
			foreach ( array( 0, 1, 2 ) as $group ) {
				if ( 2 === $group ) {
					$this->replace_links( $job, true );
				}
				while ( true ) {
					$batch = $this->rs->pending_core( false, $group, 500, $last );
					if ( ! $batch ) {
						break;
					}
					foreach ( $batch as $it ) {
						if ( ! $keep || ! $this->own_settings_left_out( $job, $it ) ) {
							$this->apply( $job, $it );
						}
						$this->rs->set_done( $it['id'] );
						$job->work();
						$this->notify( 'write', $it['path'] );
						++$n;
						if ( 0 === $n % 200 ) {
							$this->maintenance( true );
							$this->ctx->checkpoint( $job ); // a process killed again and again gets on (#1180)
						}
					}
				}
			}
			foreach ( $units as $u ) {
				$this->settle_unit( $job, $u );
				$this->notify( 'settled', $u['path'] );
			}
			while ( true ) {
				$batch = $this->rs->pending_core( true, null, 500 );
				if ( ! $batch ) {
					break;
				}
				foreach ( $batch as $it ) {
					$this->delete( $job, $it );
					$this->rs->set_done( $it['id'] );
					$job->work();
					$this->notify( 'delete', $it['path'] );
				}
			}
			if ( $standing ) {
				$this->ctx->checkpoint( $job );
				$this->maintenance( false ); // before the real file: a kill after it leaves nothing that locks the site
				$this->settings_last( $job, $stand );
			}
		} catch ( \Throwable $e ) {
			// the stand-in stays for the retry (a tick or any request runs
			// into it), but not when Runner fails the job for this error
			if ( $stand->placed() && ( $e instanceof Failure || (int) $job->runner( 'errors', 0 ) + 1 >= Runner::MAX_CONSECUTIVE_ERRORS ) ) {
				$this->give_up_stand_in( $stand );
			}
			throw $e;
		} finally {
			// also when a change throws (GitLab #551): the retry is a tick
			// request, which WordPress would answer with its unsigned 503 while
			// the file stands, so the service would fail the restore with a
			// transport error instead of the plugin redoing the step or
			// reporting its own error
			$this->maintenance( false ); // every write and deletion invalidated its cached copy already
		}
		foreach ( $units as $u ) {
			StateDir::remove( $this->trash( $u ) );
			$this->notify( 'trash', $u['path'] );
		}
		$job->set_cursor( 'core_warned', null );
		$job->count( 'restore_core_steps' );
	}

	private function stand(): StandIn {
		return new StandIn( $this->fs->abs( '' ), $this->ctx->env->state_dir() );
	}

	/**
	 * Put the stand-in in place (#1180) before the core step's first change,
	 * when the step writes any core file besides wp-settings.php and the
	 * snapshot has that one. Not when an earlier run of the step without a
	 * stand-in placed the snapshot's wp-settings.php already (its downloaded
	 * copy is gone).
	 *
	 * @param array<int,array{id:int,path:string,state:string}> $units
	 */
	private function stand_in( StandIn $stand, array $units ): bool {
		$it = $this->rs->item( Wire::AREA_FILES, StandIn::FILE );
		if ( null === $it || in_array( $it['action'], array( RS::DELETE, RS::KEEP, RS::DIR ), true ) || $this->fs->untouchable( StandIn::FILE ) ) {
			return false;
		}
		if ( RS::FETCH === $it['action'] && ! $it['done'] && ! file_exists( DownloadPhase::tmp_file( $this->ctx, $it['id'] ) ) ) {
			return false;
		}
		if ( ! $units && ! $this->rs->core_content_pending( StandIn::FILE ) ) {
			return false;
		}
		if ( ! $stand->place( $this->ctx->env, $this->ctx->config->excludes() ) ) {
			return false;
		}
		$this->notify( 'stand_in', StandIn::FILE );
		return true;
	}

	/**
	 * The end of a switch behind the stand-in: the real wp-settings.php, the
	 * snapshot's when it differs from the site's, else the site's own again.
	 */
	private function settings_last( Job $job, StandIn $stand ): void {
		$it   = $this->rs->item( Wire::AREA_FILES, StandIn::FILE );
		$todo = null !== $it && ! $it['done'];
		if ( ! $todo || ! in_array( $it['action'], array( RS::FETCH, RS::LINK ), true ) ) {
			$stand->put_back();
		}
		if ( $todo ) {
			$this->apply( $job, $it ); // nothing for an unchanged file
			$this->rs->set_done( $it['id'] );
			$job->work();
		}
		$this->notify( 'write', StandIn::FILE );
	}

	/**
	 * The restore fails in the core step: no stand-in may stay. The site
	 * gets the wp-settings.php that goes with its wp-includes: the
	 * snapshot's when version.php is the snapshot's already, else its own.
	 * When even that fails, the next request tries again (SwitchRequest).
	 */
	private function give_up_stand_in( StandIn $stand ): void {
		$this->fs->build_at( array() ); // what WordPress loads, not what was made beside it
		try {
			$it  = $this->rs->item( Wire::AREA_FILES, StandIn::FILE );
			$ver = $this->rs->item( Wire::AREA_FILES, 'wp-includes/version.php' );
			$src = null === $it ? '' : DownloadPhase::tmp_file( $this->ctx, $it['id'] );
			if ( null !== $it && null !== $ver && RS::FETCH === $it['action'] && file_exists( $src ) && $this->fs->same_content( 'wp-includes/version.php', $ver['size'], $ver['sha256'] ) ) {
				$this->fs->place( $src, StandIn::FILE, $it['mode'], $it['mtime'] );
				Opcache::invalidate( $stand->file() );
			} else {
				$stand->put_back();
			}
			$stand->forget();
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Keep current core: whether the core step leaves out $it, the site's
	 * own PHP settings file below wp-admin or wp-includes that the plan
	 * left to the restore (PlanPhase::keep_current_core, #1091), because
	 * it makes PHP load or run other files (Compat::settings_loads, read
	 * from the downloaded copy that would be placed) or is not a regular
	 * file of at most Compat::SETTINGS_MAX bytes (#1124, as the standalone
	 * restorer does): warning restore_core_conf_skipped with what it
	 * holds, counted as restore_core_conf_skipped instead of
	 * restore_core_own. A copy that a tick which died before its
	 * checkpoint placed already was checked before. The warning is
	 * checkpointed at once with the path in the cursor (core_warned), as
	 * the core step's items are marked done at once (#1137): a tick that
	 * dies after it neither loses nor repeats it.
	 *
	 * @param array<string,mixed> $it
	 */
	private function own_settings_left_out( Job $job, array $it ): bool {
		$rel = (string) $it['path'];
		if ( ! Compat::kept_by_current_core( $rel ) || ! Compat::is_settings_name( $rel ) || ( RS::FETCH !== $it['action'] && RS::LINK !== $it['action'] ) ) {
			return false;
		}
		$warned = (array) $job->cursor( 'core_warned', array() );
		if ( in_array( $rel, $warned, true ) ) {
			return true; // warned by a tick that died after the warning
		}
		$why = 'not a regular file of at most ' . Compat::SETTINGS_MAX . ' bytes';
		if ( RS::FETCH === $it['action'] && (int) $it['size'] <= Compat::SETTINGS_MAX ) {
			$src = DownloadPhase::tmp_file( $this->ctx, (int) $it['id'] );
			if ( ! file_exists( $src ) ) {
				return false;
			}
			$loads = Compat::settings_loads( $rel, (string) file_get_contents( $src ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the restore's own downloaded copy
			if ( ! $loads ) {
				return false;
			}
			$why = 'it makes PHP load or run other files: ' . implode( '; ', $loads );
		}
		$job->warn( 'restore_core_conf_skipped', $rel, $why );
		$job->count( 'restore_core_conf_skipped' );
		$job->count( 'restore_core_own', -1 );
		$warned[] = $rel;
		$job->set_cursor( 'core_warned', $warned );
		$this->ctx->checkpoint( $job );
		return true;
	}

	/**
	 * Note in the job, before the first change of the site's files, that the
	 * site is changing (checkpointed at once, so a step that then fails or
	 * rolls back keeps the note): a restore that does not finish after this
	 * point says so (Partial).
	 */
	private function changing( Job $job ): void {
		if ( 1 !== (int) $job->run( 'files_changed', 0 ) ) {
			$job->set_run( 'files_changed', 1 );
			$this->ctx->checkpoint( $job );
		}
	}

	/**
	 * Whether the core step has anything to do: an assembled core unit, or
	 * a core entry to write or delete.
	 */
	private function core_changes(): bool {
		return $this->core_units() || $this->rs->pending_core( false, null, 1 ) || $this->rs->pending_core( true, null, 1 );
	}

	/**
	 * The assembled core units waiting for the core step.
	 *
	 * @return array<int,array{id:int,path:string,state:string}>
	 */
	private function core_units(): array {
		$out = array();
		foreach ( $this->rs->units() as $u ) {
			if ( 'ready' === $u['state'] || ( 'swapping' === $u['state'] && Paths::is_core_path( $u['path'] ) ) ) {
				$out[] = $u;
			}
		}
		usort(
			$out,
			static function ( array $a, array $b ): int {
				return strcmp( $a['path'], $b['path'] );
			}
		);
		return $out;
	}

	/**
	 * Put WordPress's maintenance file into the root, or remove it again
	 * (only this plugin's own). Its timestamp lies seven minutes back:
	 * WordPress ignores it ten minutes after that, three minutes after the
	 * last refresh.
	 */
	private function maintenance( bool $on ): void {
		$abs = $this->fs->abs( '.maintenance' );
		if ( $on ) {
			$data = "<?php\n// Kamra Backup is switching WordPress core (a restore); it removes this file when done.\n\$upgrading = " . ( time() - 420 ) . ";\n";
			if ( false === @file_put_contents( $abs . '.kbtmp', $data ) || ! @rename( $abs . '.kbtmp', $abs ) ) {
				@unlink( $abs . '.kbtmp' );
				return; // not fatal: the ordering still holds
			}
			$this->notify( 'maintenance_on', '.maintenance' );
			return;
		}
		if ( is_file( $abs ) && false !== strpos( (string) @file_get_contents( $abs, false, null, 0, 200 ), 'Kamra Backup' ) ) {
			@unlink( $abs );
		}
		$this->notify( 'maintenance_off', '.maintenance' );
	}

	/**
	 * Tell a test observer about a change of the core step.
	 */
	private function notify( string $what, string $path ): void {
		if ( $this->ctx->hooks instanceof CoreObserver ) {
			$this->ctx->hooks->core_changed( $what, $path );
		}
	}

	/**
	 * Build the unit's new directory: downloaded files moved in, unchanged
	 * ones copied from the site, links created (unchanged ones too, from the
	 * snapshot's target); repeatable (a tick that died while assembling is
	 * redone).
	 */
	private function assemble( int $id, string $rel, string $build ): void {
		foreach ( $this->rs->unit_items( $id ) as $it ) {
			$sub    = (string) substr( $it['path'], strlen( $rel ) );
			$dest   = $build . $sub;
			$action = $it['action'];
			if ( Wire::TYPE_SYMLINK === $it['type'] && in_array( $action, array( RS::SAME, RS::META ), true ) ) {
				// an unchanged link is made again, never copied: copy() follows it
				// (a directory or a dangling link fails, a file's content would
				// replace the link with the link's 0777 mode, GitLab #550)
				$action = RS::LINK;
			}
			switch ( $action ) {
				case RS::DIR:
					if ( ! is_dir( $dest ) && ! @mkdir( $dest, 0700 ) ) {
						throw new RuntimeException( 'restore: cannot assemble ' . Paths::display_path( $it['path'] ) );
					}
					break;
				case RS::FETCH:
					$src = DownloadPhase::tmp_file( $this->ctx, $it['id'] );
					if ( file_exists( $src ) && ! @rename( $src, $dest ) ) {
						throw new RuntimeException( 'restore: cannot assemble ' . Paths::display_path( $it['path'] ) );
					}
					break;
				case RS::SAME:
				case RS::META:
					if ( ! @copy( $this->fs->abs( $it['path'] ), $dest ) ) {
						throw new RuntimeException( 'restore: cannot copy ' . Paths::display_path( $it['path'] ) );
					}
					break;
				case RS::LINK:
					@unlink( $dest );
					if ( ! Host::link( $it['target'], $dest ) ) {
						throw new RuntimeException( 'restore: cannot assemble the link ' . Paths::display_path( $it['path'] ) );
					}
					break;
				default:
					continue 2; // deletions are simply not carried over
			}
			if ( RS::DIR === $action ) {
				// open to the owner while its children are written (and for
				// the rename into place); its recorded mode and mtime: step 6
				// (GitLab #782)
				@chmod( $dest, LocalFs::fill_mode( $it['mode'] ) );
			} elseif ( RS::LINK !== $action ) {
				@chmod( $dest, LocalFs::file_mode( $it['mode'] ) );
				@touch( $dest, $it['mtime'] );
			}
		}
	}

	/**
	 * Whether this process can read every file of the unit that stays as it
	 * is and so is copied: the plan downloads what it cannot read, but the
	 * rights may have changed since, or the plan ran as another user (WP-CLI
	 * beside the web server's PHP). File by file such a file is left alone
	 * (GitLab #1265).
	 */
	private function copyable( int $id ): bool {
		foreach ( $this->rs->unit_items( $id ) as $it ) {
			if ( Wire::TYPE_FILE !== $it['type'] || ! in_array( $it['action'], array( RS::SAME, RS::META ), true ) ) {
				continue;
			}
			$abs = $this->fs->abs( $it['path'] );
			if ( ! Unbacked::readable( $abs ) && null !== LocalFs::lstat( $abs ) ) {
				return false; // (one that is gone fails the assembly: the restore would miss it)
			}
		}
		return true;
	}

	/**
	 * A unit is swapped whole only when a directory can be renamed between
	 * the temp directory and the unit's parent (the same file system and the
	 * same mount: a probe directory is moved there and back), with nothing
	 * untouchable inside.
	 */
	private function swappable( string $rel, string $abs ): bool {
		if ( $this->fs->untouchable( $rel ) || $this->fs->holds_untouchable( $rel ) ) {
			return false;
		}
		$parent = dirname( $abs );
		if ( ! is_dir( $parent ) || is_link( $parent ) ) {
			return false;
		}
		$probe = $this->ctx->tmp( 'units' ) . '/probe-' . bin2hex( random_bytes( 4 ) );
		$there = $parent . '/.kamra-restore-probe-' . bin2hex( random_bytes( 4 ) );
		if ( ! @mkdir( $probe, 0700 ) ) {
			return false;
		}
		$ok = @rename( $probe, $there );
		if ( $ok && ! @rename( $there, $probe ) ) {
			@rmdir( $there );
		}
		@rmdir( $probe );
		return $ok;
	}

	// -- 2./3. items -----------------------------------------------------------------

	private function items( Job $job, Deadline $deadline, bool $deletes ): bool {
		while ( ! $deadline->expired() ) {
			$batch = $this->rs->pending_files( $deletes, 200, false );
			if ( ! $batch ) {
				return true;
			}
			foreach ( $batch as $it ) {
				$this->changing( $job );
				$deletes ? $this->delete( $job, $it ) : $this->apply( $job, $it );
				$this->rs->set_done( $it['id'] );
				$job->work();
				if ( $deadline->expired() ) {
					break;
				}
			}
			$this->ctx->checkpoint( $job );
		}
		return false;
	}

	/**
	 * @param array<string,mixed> $it
	 */
	private function apply( Job $job, array $it ): void {
		$rel = $it['path'];
		switch ( $it['action'] ) {
			case RS::DIR:
				$this->fs->parents( $rel );
				$this->fs->dir( $rel, $it['mode'] );
				return;
			case RS::LINK:
				if ( ! Host::can_link() ) {
					if ( Host::link_target( $this->fs->abs( $rel ) ) !== $it['target'] ) {
						MissingLinks::leave_out( $job, $it );
					}
					return;
				}
				Opcache::invalidate_tree( $this->fs->abs( $rel ) );
				$this->fs->link( $rel, $it['target'] );
				Opcache::invalidate( $this->fs->abs( $rel ) );
				$job->count( 'restore_links' );
				return;
			case RS::META:
				$this->fs->meta( $rel, $it['mode'], $it['mtime'] );
				return;
			case RS::FETCH:
				if ( self::root_settings_file( $rel ) ) {
					return; // step 5 (root_settings)
				}
				$src = DownloadPhase::tmp_file( $this->ctx, $it['id'] );
				if ( ! file_exists( $src ) ) {
					if ( $this->fs->same_content( $rel, $it['size'], $it['sha256'] ) ) {
						$this->fs->meta( $rel, $it['mode'], $it['mtime'] );
						Opcache::invalidate( $this->fs->abs( $rel ) );
						return; // placed by a tick that died before its checkpoint
					}
					throw new Failure( Failure::RESTORE_FILES, 'the downloaded copy of ' . Paths::display_path( $rel ) . ' is gone' );
				}
				$this->place( $job, $it, $src );
				Opcache::invalidate( $this->fs->abs( $rel ) );
				return;
		}
	}

	/**
	 * Put the downloaded file $src in its place. When that cannot be done and
	 * the site's file was downloaded only for its rights (as_recorded), that
	 * one stays: with its mode put back when PHP may do that and the content
	 * is the snapshot's, else with a warning (GitLab #1270).
	 *
	 * @param array<string,mixed> $it
	 */
	private function place( Job $job, array $it, string $src ): void {
		$rel  = $it['path'];
		$same = $this->as_recorded( $it );
		try {
			$this->fs->place( $src, $rel, $it['mode'], $it['mtime'] );
			$job->count( 'restore_files_written' );
		} catch ( RuntimeException $e ) {
			if ( ! $same ) {
				throw $e;
			}
			$this->fs->meta( $rel, $it['mode'], $it['mtime'] );
			if ( ! $this->fs->same_content( $rel, $it['size'], $it['sha256'] ) ) {
				$job->count( self::LEFT );
				$job->warn( self::LEFT, $rel );
			}
		}
	}

	/**
	 * Whether the site's file has $it's size and time: the plan then
	 * downloaded it only because PHP could not read it (GitLab #1265).
	 *
	 * @param array<string,mixed> $it
	 */
	private function as_recorded( array $it ): bool {
		$st = LocalFs::lstat( $this->fs->abs( $it['path'] ) );
		return Wire::TYPE_FILE === LocalFs::type_of( $st ) && $st['size'] === $it['size'] && $st['mtime'] === $it['mtime'];
	}

	/**
	 * Whether anything of a unit gets other content or goes. Files that only
	 * lack their recorded mode or time, or that PHP cannot read, are seen to
	 * one by one: the directory may be another user's, which PHP cannot move
	 * aside, and then they stay as they are (GitLab #1270).
	 */
	private function new_content( int $id ): bool {
		foreach ( $this->rs->unit_items( $id ) as $it ) {
			if ( in_array( $it['action'], array( RS::LINK, RS::DELETE ), true )
				|| ( RS::FETCH === $it['action'] && ! $this->as_recorded( $it ) )
				|| ( RS::DIR === $it['action'] && Wire::TYPE_DIR !== LocalFs::type_of( LocalFs::lstat( $this->fs->abs( $it['path'] ) ) ) ) // a link: what is behind it looks unchanged
			) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<string,mixed> $it
	 */
	private function delete( Job $job, array $it ): void {
		Opcache::invalidate_tree( $this->fs->abs( $it['path'] ) ); // before: a removed path no longer resolves
		if ( $this->fs->remove_tree( $it['path'] ) ) {
			$job->count( 'restore_deleted' );
		} elseif ( ! $this->fs->untouchable( $it['path'] ) ) {
			$job->warn( 'restore_not_deleted', $it['path'] );
		}
	}

	// -- 0. and 5. the root's PHP settings files ------------------------------------

	/** The largest root settings file that is checked and placed (as the restorer's MAX_STAGED). */
	const ROOT_SETTINGS_MAX = 16777216;

	/** The longest wait of the guard for PHP's cached .user.ini (seconds; the service's no-progress limit is 30 minutes). */
	const GUARD_WAIT_MAX = 900;

	/** The marker's author of a settings line the restore turned off. */
	const OFF_BY = 'Kamra Backup restore';

	/** Why the guard turned a line off. */
	const OFF_GUARD = 'this restore removes this file';

	/** @var int|null the guard's wait in tests (null: user_ini_ttl's rule) */
	private static $guard_wait = null;

	/** Tests: the guard's wait in seconds (null: the host's rule). */
	public static function set_guard_wait( ?int $seconds ): void {
		self::$guard_wait = $seconds;
	}

	/** Whether $rel is a root settings file that step 5 places (RootSettings). */
	private static function root_settings_file( string $rel ): bool {
		return '.htaccess' === $rel || RootSettings::is_ini( $rel );
	}

	/**
	 * The root settings files' names: .htaccess, .user.ini, php.ini, the
	 * host's user_ini.filename.
	 *
	 * @return string[]
	 */
	private static function root_settings_names(): array {
		$names = array_merge( array( '.htaccess' ), RootSettings::INI_FILES, array( (string) ini_get( 'user_ini.filename' ) ) );
		return array_values(
			array_filter(
				array_unique( $names ),
				static function ( string $rel ): bool {
					return '' !== $rel && self::root_settings_file( $rel );
				}
			)
		);
	}

	/**
	 * How long PHP may keep using a root .user.ini after it changed: under
	 * PHP-FPM or CGI (and LiteSpeed's) each process keeps it for
	 * user_ini.cache_ttl seconds (300 by default) and reads it again only
	 * after that (one more second, as PHP compares whole seconds); other
	 * SAPIs (mod_php) never read it. At most GUARD_WAIT_MAX.
	 */
	private static function user_ini_wait(): int {
		if ( null !== self::$guard_wait ) {
			return self::$guard_wait;
		}
		if ( 1 !== preg_match( '/cgi|fpm|litespeed/', PHP_SAPI ) ) {
			return 0;
		}
		$ttl = ini_get( 'user_ini.cache_ttl' );
		return min( self::GUARD_WAIT_MAX, max( 0, false === $ttl || '' === $ttl ? 300 : (int) $ttl ) + 1 );
	}

	/**
	 * Step 0 (#1137): before any file changes, turn off every line of the
	 * site's root settings files that loads by an absolute path a file this
	 * restore removes (restore_removes): once the file is gone, every
	 * request under such a line (the restore's own ticks too) would stop
	 * with a fatal error. Warning restore_root_conf_line_off, checkpointed
	 * before the change (root_warn), with the moment the guard's wait ends
	 * (cursor guard_until): after a .user.ini or php.ini changed, PHP may
	 * keep using the old one for user_ini.cache_ttl (user_ini_wait), so the
	 * steps that delete only begin after it. While it waits, the tick ends
	 * at once and asks the service to come back later (run retry_after).
	 * Returns whether the steps may go on.
	 */
	private function guard( Job $job ): bool {
		if ( 1 !== (int) $job->cursor( 'guarded', 0 ) ) {
			$removes = function ( string $f ): bool {
				return $this->restore_removes( $f );
			};
			foreach ( self::root_settings_names() as $rel ) {
				$this->settings_off( $job, $rel, 'guard', $removes, self::OFF_GUARD );
			}
			$job->set_cursor( 'guarded', 1 );
			$this->ctx->checkpoint( $job );
		}
		$left = (int) $job->cursor( 'guard_until', 0 ) - time();
		if ( $left > 0 ) {
			$job->set_run( 'retry_after', min( Wire::MAX_TICK_RETRY_AFTER, $left ) );
			return false;
		}
		$job->set_run( 'retry_after', null );
		$job->set_cursor( 'guard_until', null );
		$job->set_cursor( 'guarded', null );
		return true;
	}

	/**
	 * Turn off the lines of the site's root settings file $rel (a regular
	 * file of at most ROOT_SETTINGS_MAX bytes) that load by an absolute
	 * path a file for which $gone says so: warned once per $key and file
	 * (root_warn, before the change); a .user.ini's or php.ini's change
	 * sets the guard's wait (guard_until) with the warning. The file is
	 * written anew (its mode kept, its mtime now: LiteSpeed reads an
	 * .htaccess again when its mtime changes).
	 *
	 * @param callable(string):bool $gone
	 */
	private function settings_off( Job $job, string $rel, string $key, callable $gone, string $why ): void {
		$abs = $this->fs->abs( $rel );
		$st  = LocalFs::lstat( $abs );
		if ( Wire::TYPE_FILE !== LocalFs::type_of( $st ) || (int) $st['size'] > self::ROOT_SETTINGS_MAX ) {
			return;
		}
		$body = @file_get_contents( $abs );
		if ( false === $body ) {
			return;
		}
		$off = array();
		$ini = '.htaccess' !== $rel;
		$new = $ini ? RootSettings::ini_off( $body, $off, self::OFF_BY, $gone, $why ) : RootSettings::htaccess_off( $body, $off, self::OFF_BY, $gone, $why );
		if ( ! $off ) {
			return;
		}
		$this->changing( $job );
		$wait = $ini && 'guard' === $key ? self::user_ini_wait() : 0;
		if ( $wait > 0 ) {
			$job->set_cursor( 'guard_until', max( (int) $job->cursor( 'guard_until', 0 ), time() + $wait ) );
		}
		if ( 'guard' === $key ) {
			$job->set_cursor( 'guard_off', array( $rel => $off ) + (array) $job->cursor( 'guard_off', array() ) );
		}
		$this->root_warn( $job, $key . ':' . $rel, $rel, 'restore_root_conf_line_off', implode( ', ', $off ) );
		$this->write_settings( $rel, $new, (int) $st['mode'] );
	}

	/** A root settings file written anew. */
	private function write_settings( string $rel, string $body, int $mode ): void {
		$abs = $this->fs->abs( $rel );
		$tmp = $abs . '.kbtmp';
		if ( false === @file_put_contents( $tmp, $body ) || ! @chmod( $tmp, $mode & 07777 ) || ! @rename( $tmp, $abs ) ) {
			@unlink( $tmp );
			throw new RuntimeException( 'restore: cannot write ' . Paths::display_path( $rel ) );
		}
	}

	/**
	 * Turn the lines of the root settings file $rel that this restore's
	 * guard turned off on again when the file they load is there after all
	 * (GitLab #1293): the snapshot has a file where the site had a link to
	 * one that this restore removed. Not those of an earlier restore
	 * (cursor guard_off: file => what its lines loaded). Warned before the
	 * change.
	 */
	private function settings_on( Job $job, string $rel ): void {
		$off = ( (array) $job->cursor( 'guard_off', array() ) )[ $rel ] ?? array();
		$abs = $this->fs->abs( $rel );
		$st  = LocalFs::lstat( $abs );
		if ( ! $off || Wire::TYPE_FILE !== LocalFs::type_of( $st ) || (int) $st['size'] > self::ROOT_SETTINGS_MAX ) {
			return;
		}
		$on   = array();
		$body = (string) @file_get_contents( $abs );
		$new  = RootSettings::back_on( $body, '.htaccess' === $rel, $off, $on, self::OFF_BY, self::OFF_GUARD );
		if ( ! $on ) {
			return;
		}
		$this->changing( $job );
		$this->root_warn( $job, 'on:' . $rel, $rel, 'restore_root_conf_line_on', implode( ', ', $on ) );
		$this->write_settings( $rel, $new, (int) $st['mode'] );
	}


	/**
	 * Whether this restore removes the file $f (an absolute path, as a
	 * settings file names it) of the site: its entry, or one of its parent
	 * directories', is deleted or becomes something other than what it is
	 * (a file a directory or a link; a directory a file or a link), or the
	 * snapshot lacks it and it is behind a link that a directory replaces
	 * (LinkedDirs). Where links lead to $f, the same for each path below
	 * the site's roots by which it is reached (RootSettings::below). A path
	 * outside the roots is never removed by it.
	 */
	private function restore_removes( string $f ): bool {
		$roots = array( '' => $this->fs->abs( '' ) );
		foreach ( $this->fs->roots()->extra_names() as $name ) {
			$roots[ $name ] = $this->fs->abs( $name );
		}
		foreach ( RootSettings::below( $f, $roots ) as list( $name, $rest ) ) {
			if ( $this->entry_goes( '' === $name ? $rest : $name . '/' . $rest ) ) {
				return true;
			}
		}
		return false;
	}

	/** restore_removes() for the file at the files-area path $rel. */
	private function entry_goes( string $rel ): bool {
		$type = Wire::TYPE_FILE;
		for ( $p = $rel; '' !== $p && '.' !== $p; $p = dirname( $p ) ) {
			$it = $this->rs->item( Wire::AREA_FILES, $p );
			if ( null !== $it && ( RS::DELETE === $it['action'] || ( $type !== $it['type'] && ! in_array( $it['action'], array( RS::SAME, RS::KEEP, RS::META ), true ) ) ) ) {
				return true;
			}
			if ( null !== $it && Wire::TYPE_DIR === $it['type'] && '' !== $it['target'] && RS::DIR === $it['action'] ) {
				$own = $this->rs->item( Wire::AREA_FILES, $rel );
				return null === $own || RS::KEEP === $own['action'];
			}
			$type = Wire::TYPE_DIR;
		}
		return false;
	}

	/**
	 * Place the snapshot's root settings files that the items step left
	 * out (a downloaded copy), now that every other file is in place: a
	 * .user.ini, php.ini or the host's user_ini.filename that loads a file
	 * by an absolute path that does not exist here is not placed (the
	 * site's own stays; warning restore_root_conf_skipped with the files),
	 * an .htaccess has such lines turned off (warning
	 * restore_htaccess_line_off), one larger than ROOT_SETTINGS_MAX is not
	 * placed (restore_root_conf_skipped). The warning is checkpointed
	 * before the change, with the file's name in the cursor (root_warned),
	 * so a tick that dies after it neither warns twice nor loses it; a
	 * copy that is gone was placed or removed by such a tick (a placed one
	 * without a warning has the snapshot's content; otherwise the restore
	 * fails, as the items step does). Then the root settings files left on
	 * disk, the site's own ones among them, have the lines that the guard
	 * turned off turned on again when their file is there (settings_on),
	 * and their lines that load a missing file by an absolute path turned
	 * off (#1137; warning restore_root_conf_line_off), so no request runs
	 * under one.
	 */
	private function root_settings( Job $job ): void {
		foreach ( self::root_settings_names() as $rel ) {
			$it = $this->rs->item( Wire::AREA_FILES, $rel );
			if ( null === $it || RS::FETCH !== $it['action'] ) {
				continue;
			}
			$src = DownloadPhase::tmp_file( $this->ctx, (int) $it['id'] );
			if ( ! file_exists( $src ) ) {
				if ( in_array( $rel, (array) $job->cursor( 'root_warned', array() ), true ) || $this->fs->same_content( $rel, $it['size'], $it['sha256'] ) ) {
					continue; // placed or left out by a tick that died before its checkpoint
				}
				throw new Failure( Failure::RESTORE_FILES, 'the downloaded copy of ' . Paths::display_path( $rel ) . ' is gone' );
			}
			$this->changing( $job );
			if ( (int) $it['size'] > self::ROOT_SETTINGS_MAX ) {
				$this->root_settings_skipped( $job, $rel, 'larger than ' . self::ROOT_SETTINGS_MAX . ' bytes', $src );
				continue;
			}
			$body = (string) @file_get_contents( $src );
			if ( '.htaccess' === $rel ) {
				$off = array();
				$new = RootSettings::htaccess_off( $body, $off, self::OFF_BY );
				if ( $off ) {
					$this->root_warn( $job, $rel, $rel, 'restore_htaccess_line_off', implode( ', ', $off ) );
					if ( false === @file_put_contents( $src, $new ) ) {
						throw new RuntimeException( 'restore: cannot write ' . Paths::display_path( $rel ) );
					}
				}
			} else {
				$missing = RootSettings::ini_missing( $body );
				if ( $missing ) {
					$this->root_settings_skipped( $job, $rel, implode( ', ', $missing ), $src );
					continue;
				}
			}
			$this->place( $job, $it, $src );
		}
		foreach ( self::root_settings_names() as $rel ) {
			$this->settings_on( $job, $rel );
			$this->settings_off( $job, $rel, 'left', array( RootSettings::class, 'missing' ), RootSettings::MISSING );
		}
		$job->set_cursor( 'root_warned', null );
		$job->set_cursor( 'guard_off', null );
	}

	/** A root settings file left out: warned and counted, then its downloaded copy removed. */
	private function root_settings_skipped( Job $job, string $rel, string $why, string $src ): void {
		$this->root_warn( $job, $rel, $rel, 'restore_root_conf_skipped', $why );
		@unlink( $src );
	}

	/**
	 * Warn (and count restore_root_conf_skipped) once per $key (a root
	 * settings file's name, with a prefix for the guard's and the left
	 * file's check), checkpointed before the change it announces.
	 */
	private function root_warn( Job $job, string $key, string $rel, string $code, string $detail ): void {
		$warned = (array) $job->cursor( 'root_warned', array() );
		if ( in_array( $key, $warned, true ) ) {
			return;
		}
		$job->warn( $code, $rel, $detail );
		if ( 'restore_root_conf_skipped' === $code ) {
			$job->count( 'restore_root_conf_skipped' );
		}
		$warned[] = $key;
		$job->set_cursor( 'root_warned', $warned );
		$this->ctx->checkpoint( $job );
	}

	// -- 6. directory metadata -------------------------------------------------------

	private function dirs( Job $job, Deadline $deadline ): bool {
		while ( ! $deadline->expired() ) {
			$batch = $this->rs->dirs_after( (int) $job->cursor( 'dir_id', 0 ), 500 );
			if ( ! $batch ) {
				return true;
			}
			foreach ( $batch as $it ) {
				$this->fs->meta( $it['path'], $it['mode'], $it['mtime'] );
				$job->set_cursor( 'dir_id', $it['id'] );
			}
			$this->ctx->checkpoint( $job );
		}
		return false;
	}
}
