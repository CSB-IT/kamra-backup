<?php
/**
 * Walks the files area (Roots) with lstat, never following symlinks, and
 * records every entry in the scan table, classified against the committed
 * manifest as unchanged, new or changed.
 *
 * Cursor: a stack of pending directories plus, for the directory being
 * listed, the last name processed. Names are sorted bytewise, so "resume
 * after X" is deterministic even if the directory changes in between.
 *
 * A directory that cannot be listed is recorded as failed: nothing below it
 * is reported deleted (REVIEW-PHASE0 §2). So is one that can be listed but
 * not searched (read without execute permission, GitLab #537): its names
 * come back, but none of them can be lstat-ed. An entry that cannot be
 * lstat-ed although its directory still lists it is recorded as failed
 * itself; only an entry gone from the listing has vanished. When the root
 * of the area or of a mapped root fails to list or to be searched, the run
 * aborts (M3): otherwise every file would look deleted.
 *
 * Symlinks are stored as symlinks (their target verbatim) and never
 * followed: following one could leave the site, loop, or back a tree up
 * twice. A symlink to a directory, or to anything outside the backed-up
 * area, gets a "symlink_not_followed" warning saying whether its target is
 * backed up anyway (it lies inside the site, so the scan meets it at its
 * real place) or not (e.g. uploads/ on another volume: add that location to
 * the site or back it up separately).
 *
 * Rolling audit (PLAN §0): size and mtime miss changes that keep both (npm's
 * 1985 mtimes, rsync -a, touch -r). Files with an mtime before 1990 or in
 * the future are always re-hashed; on top, once the walk is complete, the
 * least recently audited unchanged files are re-hashed within a byte budget
 * that grows with the time since the last audit, aiming at every file at
 * least every audit_period.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Backup;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Job\Context;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\Failure;
use KamraBackup\Job\Host;
use KamraBackup\Job\Job;
use KamraBackup\Job\Phase;
use KamraBackup\Store\Kv;
use KamraBackup\Store\Manifest;
use KamraBackup\Store\ScanTable;
use KamraBackup\Wire;
use KamraBackup\Wire\Paths;

/**
 * The scan phase.
 */
final class ScanPhase implements Phase {

	const S_IFMT  = 0170000;
	const S_IFDIR = 0040000;
	const S_IFREG = 0100000;
	const S_IFLNK = 0120000;

	/** 1990-01-01: earlier mtimes are not trusted. */
	const MTIME_FLOOR = 631152000;

	/** The server accepts mtimes in 1900..2500 (INGEST.md); others are clamped. */
	const MTIME_MIN = -2208988800;
	const MTIME_MAX = 16725225600;

	/** @var Context */
	private $ctx;
	/** @var Roots */
	private $roots;
	/** @var ScanTable */
	private $scan;
	/** @var Manifest */
	private $manifest;
	/** @var int */
	private $now = 0;

	public function __construct( Context $ctx ) {
		$this->ctx      = $ctx;
		$this->roots    = Roots::from_env( $ctx->env, $ctx->config->excludes() );
		$this->scan     = $ctx->scan();
		$this->manifest = $ctx->manifest();
	}

	public function step( Job $job, Deadline $deadline ): bool {
		$this->now = $this->ctx->now();
		if ( ! $job->cursor( 'init' ) ) {
			$this->scan->reset();
			$job->set_cursor( 'init', true );
			( new RunFacts( $job ) )->set_scan( $this->now, $this->roots->layout() );
			foreach ( $this->roots->left_out() as $label => $dir ) {
				$job->warn( 'left_out', $dir, $label . ' is outside the backed-up directories' );
			}
		}
		$every = max( 1, $this->ctx->config->int( 'scan_commit' ) );
		$n     = 0;
		while ( true ) {
			$cur = $job->cursor( 'cur' );
			if ( null === $cur ) {
				$dir = $this->scan->pop_dir();
				if ( null === $dir ) {
					break;
				}
				$cur = array(
					'dir'   => base64_encode( $dir ),
					'after' => null,
				);
				$job->set_cursor( 'cur', $cur );
			}
			$dir   = (string) base64_decode( $cur['dir'] );
			$after = null === $cur['after'] ? null : (string) base64_decode( $cur['after'] );
			$names = $this->list_dir( $dir );
			if ( null === $names ) {
				if ( $this->roots->is_root( $dir ) ) {
					throw new Failure( Failure::SCAN_ROOT, 'cannot list ' . ( '' === $dir ? 'the site root' : Paths::display_path( $dir ) ) );
				}
				$job->warn( 'unreadable_dir', $dir );
				$this->scan->add_failed( $dir );
				$job->set_cursor( 'cur', null );
				continue;
			}
			foreach ( $names as $name ) {
				if ( null !== $after && strcmp( $name, $after ) <= 0 ) {
					continue;
				}
				if ( ! $this->visit( $job, $dir, $name ) ) {
					break; // the directory cannot be searched: recorded as failed
				}
				++$n;
				if ( 0 === $n % $every ) {
					$job->set_cursor(
						'cur',
						array(
							'dir'   => $cur['dir'],
							'after' => base64_encode( $name ),
						)
					);
					$this->ctx->checkpoint( $job );
					if ( $deadline->expired() ) {
						return false;
					}
				}
			}
			$job->set_cursor( 'cur', null );
			$job->count( 'scan_dirs' );
			if ( $deadline->expired() ) {
				return false;
			}
		}
		$this->audit( $job );
		return true;
	}

	/**
	 * Pick the rolling audit's files for this run.
	 */
	private function audit( Job $job ): void {
		$c       = $this->ctx->config;
		$period  = max( 3600, $c->int( 'audit_period' ) );
		$last    = $this->ctx->kv()->int( Kv::LAST_AUDIT );
		$elapsed = $last > 0 ? max( 0, $this->now - $last ) : $period;
		$share   = min( 1.0, $elapsed / $period );
		$budget  = max( $c->int( 'audit_min_bytes' ), (int) ceil( $this->manifest->total_bytes() * $share ) );
		$picked  = $this->scan->pick_audit( $budget );
		$job->count( 'audit_files', $picked['files'] );
		$job->count( 'audit_bytes', $picked['bytes'] );
	}

	/**
	 * Names in $dir sorted bytewise (extra roots merged into the root), or
	 * null when it cannot be listed.
	 *
	 * @return string[]|null
	 */
	private function list_dir( string $dir ): ?array {
		$names = @scandir( $this->roots->abs( $dir ), SCANDIR_SORT_NONE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $names ) {
			return null;
		}
		$names = array_values( array_diff( $names, array( '.', '..' ) ) );
		if ( '' === $dir ) {
			$names = array_values( array_unique( array_merge( $names, $this->roots->extra_names() ) ) );
		}
		sort( $names, SORT_STRING ); // bytewise; scandir's own sort uses strcoll()
		return $names;
	}

	/**
	 * Record one entry of $dir.
	 *
	 * @return bool false when $dir turned out not to be searchable: it is
	 *              recorded as failed and the rest of it is skipped
	 */
	private function visit( Job $job, string $dir, string $name ): bool {
		$rel = '' === $dir ? $name : $dir . '/' . $name;
		$abs = $this->roots->abs( $rel );
		if ( $this->roots->is_excluded( $rel, $abs ) ) {
			$job->count( 'scan_excluded' );
			return true;
		}
		if ( ! Paths::validate_rel( $rel ) ) {
			$job->warn( 'path_too_long', $rel );
			return true;
		}
		$st = $this->roots->is_extra( $rel ) ? @stat( $abs ) : @lstat( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $st ) {
			return $this->stat_failed( $job, $dir, $name, $rel );
		}
		$fmt    = $st['mode'] & self::S_IFMT;
		$target = null;
		$size   = 0;
		if ( self::S_IFDIR === $fmt ) {
			$type = Wire::TYPE_DIR;
			$this->scan->push_dir( $rel );
		} elseif ( self::S_IFREG === $fmt ) {
			$type = Wire::TYPE_FILE;
			$size = (int) $st['size'];
		} elseif ( self::S_IFLNK === $fmt ) {
			$type   = Wire::TYPE_SYMLINK;
			$target = Host::stored_target( $abs );
			if ( null === $target ) {
				$job->warn( 'bad_symlink', $rel );
				$prev = $this->manifest->get( $rel );
				if ( null === $prev || ( Wire::TYPE_SYMLINK === $prev['type'] && -1 !== $prev['mtime'] ) ) {
					// The commit reports it as failed (GitLab #1264), for
					// which the service keeps the version it has: right for
					// a link, but not for the directory or the file that
					// stood there before, nor for one to send again
					// (Manifest::recheck). Those go now, as deleted; the
					// next run reports the link.
					$this->scan->put_unread_link( $rel );
					$job->count( 'scan_unread_links' );
				}
				return true;
			}
			$covered = $this->roots->covers( $abs );
			if ( @is_dir( $abs ) || ( ! $covered && @file_exists( $abs ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- open_basedir
				$job->warn( 'symlink_not_followed', $rel, $covered ? 'target is backed up where it is in the site' : 'target outside the site: not backed up' );
			}
		} else {
			// FIFOs, sockets, devices: opening a FIFO would block the request.
			$job->warn( 'special_file', $rel, sprintf( 'type %o', $fmt ) );
			return true;
		}
		$mode  = $st['mode'] & Wire::MAX_MODE;
		$mtime = (int) $st['mtime'];
		if ( $mtime < self::MTIME_MIN || $mtime > self::MTIME_MAX ) {
			$job->warn( 'mtime_out_of_range', $rel, (string) $mtime );
			$mtime = max( self::MTIME_MIN, min( self::MTIME_MAX, $mtime ) );
		}
		$prev = $this->manifest->get( $rel );
		if ( null === $prev ) {
			$state = ScanTable::NEW_ENTRY;
		} elseif ( $prev['type'] !== $type || $prev['mode'] !== $mode || $prev['mtime'] !== $mtime || $prev['size'] !== $size || (string) $prev['target'] !== (string) $target ) {
			$state = ScanTable::CHANGED;
		} else {
			$state = ScanTable::UNCHANGED;
		}
		$is_file = Wire::TYPE_FILE === $type;
		if ( ScanTable::UNCHANGED === $state && $is_file && ( $mtime < self::MTIME_FLOOR || $mtime > $this->now + 86400 ) ) {
			$state = ScanTable::AUDIT; // implausible mtime: always re-hash
		}
		$this->scan->put(
			array(
				'path'     => $rel,
				'type'     => $type,
				'size'     => $size,
				'mtime'    => $mtime,
				'mode'     => $mode,
				'sha256'   => ScanTable::UNCHANGED === $state ? $prev['sha256'] : null,
				'target'   => $target,
				'prev_sha' => null === $prev ? null : $prev['sha256'],
				'state'    => $state,
				'hashed'   => ( ScanTable::UNCHANGED === $state || ! $is_file ) ? ScanTable::HASH_DONE : ScanTable::HASH_PENDING,
			)
		);
		$job->count( 'scan_entries' );
		$job->work();
		if ( $is_file ) {
			$job->count( 'scan_bytes', $size );
		}
		if ( ScanTable::UNCHANGED !== $state ) {
			$job->count( ScanTable::NEW_ENTRY === $state ? 'scan_new' : ( ScanTable::CHANGED === $state ? 'scan_changed' : 'audit_files' ) );
		}
		return true;
	}

	/**
	 * $rel was listed but could not be (l)stat-ed (GitLab #537). Only an
	 * entry gone from its directory has vanished; anything else must not
	 * look deleted, or the run would delete it from the backup although it
	 * is still on the disk:
	 *  - $dir lists but cannot be searched (read without execute
	 *    permission, e.g. after a "chmod -R 644"): every lstat below it
	 *    fails, so $dir is recorded as failed, like a directory that cannot
	 *    be listed, and the rest of it is skipped; a root aborts the run;
	 *  - an extra root directory that cannot be followed aborts the run, as
	 *    when it cannot be listed;
	 *  - an entry its directory still lists is recorded as failed itself.
	 *
	 * @return bool false when $dir was recorded as failed
	 */
	private function stat_failed( Job $job, string $dir, string $name, string $rel ): bool {
		if ( $this->roots->is_root( $rel ) ) {
			throw new Failure( Failure::SCAN_ROOT, 'cannot read ' . Paths::display_path( $rel ) );
		}
		$abs_dir = $this->roots->abs( $dir );
		// (is_executable() of a directory means searchable on POSIX only)
		if ( '/' === DIRECTORY_SEPARATOR && ! $this->roots->is_extra( $rel ) && ! @is_executable( $abs_dir ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- open_basedir
			if ( $this->roots->is_root( $dir ) ) {
				throw new Failure( Failure::SCAN_ROOT, 'cannot search ' . ( '' === $dir ? 'the site root' : Paths::display_path( $dir ) ) );
			}
			$job->warn( 'unreadable_dir', $dir, 'listed, but its entries cannot be read (no execute permission)' );
			$this->scan->add_failed( $dir );
			return false;
		}
		$names = @scandir( $abs_dir, SCANDIR_SORT_NONE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( $this->roots->is_extra( $rel ) || false === $names || in_array( $name, $names, true ) ) {
			$job->warn( 'unreadable', $rel, 'its type and size could not be read' );
			$this->scan->add_failed( $rel );
			return true;
		}
		$job->warn( 'vanished', $rel );
		return true;
	}
}
