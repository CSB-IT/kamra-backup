<?php
/**
 * Plans a restore (PLAN §6, WP 2.1): reads the prepared restore's
 * description (restore/info), lists the snapshot's files and compares each
 * entry with the site (type, size and mtime; the sha256 when only the mtime
 * differs), walks the site for entries the snapshot lacks (deletions), and
 * lists the snapshot's database files. Only what differs is downloaded
 * later.
 *
 * Steps (cursor "step"): info → failed (what the snapshot's backup could
 * not take up, paged) → files (paged by the listing cursor) → walk
 * (the restore_walk queue) → db (paged) → done. Every step checkpoints its
 * rows with the cursor. A restore onto a fresh WordPress (WP 2.2,
 * Restore\Fresh) adds compat (the snapshot's plugin and theme headers,
 * Extensions) and decide (wait for the administrator's core mode; "keep
 * current core" turns every core entry into keep) before done.
 *
 * A directory of the snapshot that is a link on the site is restored as a
 * directory, all below it downloaded (LinkedDirs, GitLab #1273).
 *
 * Never planned: wp-config.php (it holds this host's database credentials;
 * a warning says when the snapshot's differs), excluded paths, the state
 * directory and the plugin's own directory.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Backup\Roots;
use KamraBackup\Job\Context;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\Failure;
use KamraBackup\Job\Host;
use KamraBackup\Job\Job;
use KamraBackup\Job\Phase;
use KamraBackup\Store\RestoreState as RS;
use KamraBackup\Wire;
use KamraBackup\Wire\Paths;

defined( 'ABSPATH' ) || exit;

/**
 * The plan phase.
 */
final class PlanPhase implements Phase {

	/** Entries the walk for deletions visits between two checkpoints. */
	const WALK_ENTRIES = 2000;

	/** @var Context */
	private $ctx;
	/** @var RS */
	private $rs;

	public function __construct( Context $ctx ) {
		$this->ctx = $ctx;
		$this->rs  = $ctx->restore();
	}

	public function step( Job $job, Deadline $deadline ): bool {
		if ( 'info' === $job->cursor( 'step', 'info' ) && ! OpenSwap::finish( $this->ctx, $deadline, $job ) ) {
			return false; // a restore before this one ended between two batches of its switch (GitLab #1233)
		}
		$fs = Setup::fs( $this->ctx, $job );
		while ( ! $deadline->expired() ) {
			switch ( $job->cursor( 'step', 'info' ) ) {
				case 'info':
					$this->info( $job );
					$fs = Setup::fs( $this->ctx, $job ); // the snapshot's excludes are known now
					break;
				case 'failed':
					$this->failed( $job );
					break;
				case 'files':
					$this->files( $job, $fs, $deadline );
					break;
				case 'walk':
					$this->walk( $job, $fs, $deadline );
					break;
				case 'db':
					$this->db( $job );
					break;
				case 'compat':
					if ( ( new Extensions( $this->ctx ) )->step( $job, $fs, $deadline ) ) {
						$this->report( $job );
						$job->set_cursor( 'step', 'decide' );
					}
					break;
				case 'decide':
					if ( ! $this->decide( $job ) ) {
						$this->ctx->checkpoint( $job );
						return false; // the service asks again in Fresh::DECISION_POLL seconds
					}
					break;
				default:
					return true;
			}
			$this->ctx->checkpoint( $job );
		}
		return false;
	}

	private function info( Job $job ): void {
		$info = $this->ctx->client()->restore_info( $job->id() );
		if ( $info['job_id'] !== $job->id() ) {
			throw new Failure( Failure::SERVER_REFUSED, 'restore/info: another job' );
		}
		$this->rs->reset();
		Setup::drop_stale_sets( $this->ctx, $job );
		$job->set_run( 'snapshot_id', $info['snapshot_id'] );
		$job->set_run( 'snapshot_time', $info['snapshot_time'] );
		$job->set_run( 'scope', RestoreScope::to_run( $info['scope'] ) );
		$job->set_run( 'snapshot', SnapshotFacts::to_run( $info['snapshot'] ) );
		$job->set_run( 'tok', Names::new_token() );
		$job->set_run( LinkedDirs::MARKS, 1 );
		$fresh = Fresh::recorded( $this->ctx->kv() );
		// nothing is written yet: the target refuses what it must not restore
		RestoreTarget::start( $job, null !== $fresh && $fresh['job_id'] === $job->id() )->check( $this->ctx, $job, $info );
		$scope = $info['scope'];
		Subsites::refuse_later( $this->ctx->env, $scope['tables'], $info['snapshot_time'] );
		$files = Wire::SCOPE_ALL === $scope['kind'] || Wire::SCOPE_FILES === $scope['kind'] || $scope['paths'];
		$job->set_cursor( 'step', $files ? 'failed' : 'db' );
	}

	/**
	 * One page of what the snapshot's backup could not take up (GitLab
	 * #1264). A service before 1.4.0 does not tell: what PHP can read now is
	 * all that the walk goes by then (Unbacked::why).
	 */
	private function failed( Job $job ): void {
		$page = $this->ctx->client()->restore_failed( (string) $job->cursor( 'next', '' ), $job->id() );
		foreach ( null === $page ? array() : $page['items'] as $rel ) {
			$this->rs->add_failed( $rel );
		}
		$job->work();
		if ( null === $page || '' === $page['next'] ) {
			$job->set_cursor( 'next', null );
			$job->set_cursor( 'step', 'files' );
			return;
		}
		$job->set_cursor( 'next', $page['next'] );
	}

	/**
	 * One page of the files listing, or as much of it as the deadline
	 * allows (GitLab #554): the items of the page already planned are kept
	 * in the cursor ("at"; the listing never changes once the restore is
	 * ready), so the next tick fetches the same page again and goes on
	 * after them. Every call plans at least one item.
	 */
	private function files( Job $job, LocalFs $fs, Deadline $deadline ): void {
		$scope   = RestoreScope::of( $job );
		$page    = $this->ctx->client()->restore_list( Wire::AREA_FILES, (string) $job->cursor( 'next', '' ), $job->id() );
		$content = Setup::content_rel( $fs->roots() );
		$at      = (int) $job->cursor( 'at', 0 );
		$n       = count( $page['items'] );
		for ( $i = $at; $i < $n; $i++ ) {
			$it = $page['items'][ $i ];
			if ( $i > $at && $deadline->expired() ) {
				$job->set_cursor( 'at', $i );
				return;
			}
			$rel = $it['path'];
			$job->work();
			if ( ! $scope->has_path( $rel ) ) {
				continue;
			}
			if ( $fs->untouchable( $rel ) ) {
				$this->rs->add( Wire::AREA_FILES, $it, RS::KEEP );
				if ( 'wp-config.php' === $rel && ! $fs->same_content( $rel, $it['size'], $it['sha256'] ) ) {
					$job->warn( 'restore_wp_config_kept', $rel, 'the site keeps its own wp-config.php' );
				}
				continue;
			}
			$link = $fs->link_above( $rel );
			$kept = false;
			if ( '' !== $link ) {
				$above = $this->rs->item( Wire::AREA_FILES, $link );
				if ( null === $above ) {
					throw LinkedDirs::refuse_below( $fs, $rel, $link );
				}
				$kept = RS::KEEP === $above['action'];
			} elseif ( Wire::TYPE_DIR === $it['type'] && $fs->is_link( $rel ) ) {
				LinkedDirs::note( $job, $fs, $rel );
				$it['target'] = LinkedDirs::target( $fs->abs( $rel ) );
				$kept         = $this->rs->under_failed( $rel ); // the snapshot does not tell what was in it (#1264)
				if ( $kept ) {
					$job->warn( 'restore_unreadable_dir', $rel, Unbacked::FAILED );
					$this->file_by_file( $content, $rel );
				} elseif ( '' !== $fs->own_behind( $rel ) ) {
					throw LinkedDirs::refuse_own( $fs, $rel, $this->ctx->env->state_dir() );
				}
			}
			if ( $kept ) {
				$this->rs->add( Wire::AREA_FILES, $it, RS::KEEP );
				continue;
			}
			if ( '' === $link && Wire::TYPE_DIR === $it['type'] && Setup::is_unit( $content, $rel ) ) {
				// what is below a directory that the backup could not list stays (#1264): never switched as a whole
				$unit = $this->rs->under_failed( $rel ) ? null : $this->rs->add_unit( $rel );
			} else {
				$owner = Setup::unit_of( $content, $rel );
				$unit  = null === $owner ? null : $this->rs->unit_id( $owner );
			}
			$action = '' === $link ? $this->action( $job, $fs, $it, $deadline, $i ) : LinkedDirs::action( $it );
			if ( null === $action ) {
				$job->set_cursor( 'at', $i ); // its hash begins the next tick
				return;
			}
			if ( RS::LINK === $action && ! Host::can_link() ) {
				MissingLinks::plan( $job, $it );
				$action = RS::KEEP; // what stands there stays
				MissingLinks::core( $job, $rel );
			}
			$this->rs->add( Wire::AREA_FILES, $it, $action, $unit );
		}
		$job->set_cursor( 'at', null );
		$job->set_cursor( 'hash_deferred', null );
		if ( '' === $page['next'] ) {
			$this->check_content( $scope, $fs, $content );
			MissingLinks::planned( $job );
			if ( ! Fresh::is_fresh( $job ) ) { // else once the core mode is chosen
				LinkedDirs::settle( $job, $this->rs, $fs );
				$this->check_core_link( $job );
			}
			$this->walk_roots( $job, $scope, $fs );
			$job->set_cursor( 'next', null );
			$job->set_cursor( 'step', 'walk' );
			return;
		}
		$job->set_cursor( 'next', $page['next'] );
	}

	/**
	 * The content directory has the same path in the snapshot as here
	 * (GitLab #1297). One outside ABSPATH is "wp-content" or
	 * Roots::EXTERNAL, whichever ABSPATH leaves free at the time, and a site
	 * may have renamed its own. With another path the snapshot's uploads,
	 * plugins and themes would go where WordPress does not look, and the walk
	 * would delete the site's, which the snapshot seems to lack.
	 *
	 * @throws Failure When the paths differ; nothing is changed yet.
	 */
	private function check_content( RestoreScope $scope, LocalFs $fs, string $content ): void {
		$roots = $fs->roots();
		// a plain directory of that name below ABSPATH is restored as it is
		$stray = ! $roots->is_extra( Roots::EXTERNAL ) && ( $roots->is_extra( $content ) || null === LocalFs::lstat( $fs->abs( Roots::EXTERNAL ) ) );
		if ( $scope->paths ) {
			$found = false;
			foreach ( $scope->paths as $p ) {
				$found = $found || Roots::EXTERNAL === explode( '/', $p )[0];
			}
			$lost = false;
		} else {
			$found = null !== $this->rs->item( Wire::AREA_FILES, Roots::EXTERNAL );
			$lost  = null === $this->rs->item( Wire::AREA_FILES, $content ) && is_dir( $fs->abs( $content ) )
				&& ! $fs->untouchable( $content ) && ! $this->rs->under_failed( $content ) && ! $this->is_linked_content( $fs, $content );
		}
		if ( $lost || ( $stray && $found ) ) {
			throw new Failure( Failure::RESTORE_FILES, 'this attempt changed nothing: the content directory (plugins, themes, uploads) has another path in the snapshot than on this site, where it is ' . $content . '; restore the snapshot to a WordPress whose WP_CONTENT_DIR is set as it was at the backup, or restore the database only' );
		}
	}

	/**
	 * Whether the site's wp-content has become a link to the content
	 * directory, which counts as one outside ABSPATH then, while the snapshot
	 * has it as a directory: that is put back in the link's place, and what
	 * the link leads to stays (LinkedDirs).
	 */
	private function is_linked_content( LocalFs $fs, string $content ): bool {
		$link = $fs->abs( 'wp-content' );
		$item = $this->rs->item( Wire::AREA_FILES, 'wp-content' );
		return Roots::EXTERNAL === $content && null !== $item && Wire::TYPE_DIR === $item['type']
			&& is_link( $link ) && realpath( $link ) === realpath( $fs->abs( $content ) );
	}

	/**
	 * WordPress itself is a link in the snapshot (a core that sites share)
	 * which cannot be made here (MissingLinks, or LinkedDirs::settle): what stands in its place stays, and that
	 * must be the snapshot's version, or the restore would leave two
	 * versions mixed.
	 *
	 * @throws Failure When it is another version.
	 */
	private function check_core_link( Job $job ): void {
		$rel  = (string) $job->run( 'core_link', '' );
		$snap = SnapshotFacts::of( $job )->wp_version;
		$here = $this->ctx->env->wp_version();
		if ( '' === $rel || '' === $snap || $snap === $here ) {
			return;
		}
		$or = Fresh::is_fresh( $job ) ? '; restore with "keep current core"' : '';
		throw new Failure( Failure::RESTORE_FILES, 'this attempt changed nothing: ' . $rel . ' is a symbolic link in the snapshot, and ' . ( Host::can_link() ? 'the directory here holds files that no restore deletes' : MissingLinks::WHY ) . '; without it WordPress ' . $snap . ' and ' . $here . ' would be mixed' . $or );
	}

	/**
	 * Where the walk for deletions starts: the whole area, or the scope's
	 * paths. A selected path the snapshot lacks is left alone with a warning
	 * (it is never deleted on a guess).
	 */
	private function walk_roots( Job $job, RestoreScope $scope, LocalFs $fs ): void {
		if ( ! $scope->paths ) {
			$this->rs->push_dir( '' );
			$roots = $fs->roots();
			foreach ( $roots->extra_names() as $name ) {
				if ( $roots->is_root( $name ) ) {
					$this->rs->push_dir( $name );
				}
			}
			return;
		}
		foreach ( $scope->paths as $p ) {
			$item = $this->rs->item( Wire::AREA_FILES, $p );
			$t    = LocalFs::type_of( LocalFs::lstat( $fs->abs( $p ) ) );
			if ( null !== $item ) {
				if ( Wire::TYPE_DIR === $item['type'] && Wire::TYPE_DIR === $t ) {
					$this->rs->push_dir( $p );
				}
			} elseif ( '' !== $t ) {
				// not in the snapshot: kept (M4), never deleted on a guess
				$job->warn( 'restore_path_not_in_snapshot', $p );
			}
		}
	}

	/**
	 * What to do with a listed entry. A file that PHP cannot read is
	 * downloaded, as it is not known to be the snapshot's and has lost its
	 * mode (GitLab #1265). A local file of the snapshot's size
	 * but another mtime is hashed within the deadline (FileHash): one the
	 * deadline cuts is left to the next tick (null; "hash_deferred" notes
	 * the page index $i) unless it began with more than half of the tick
	 * or was deferred already, then it is downloaded rather than compared.
	 *
	 * @param array<string,mixed> $it
	 */
	private function action( Job $job, LocalFs $fs, array $it, Deadline $deadline, int $i ): ?string {
		$abs = $fs->abs( $it['path'] );
		$st  = LocalFs::lstat( $abs );
		$t   = LocalFs::type_of( $st );
		switch ( $it['type'] ) {
			case Wire::TYPE_DIR:
				return RS::DIR;
			case Wire::TYPE_SYMLINK:
				return Wire::TYPE_SYMLINK === $t && Host::link_target( $abs ) === $it['target'] ? RS::SAME : RS::LINK;
		}
		if ( Wire::TYPE_FILE !== $t || $st['size'] !== $it['size'] ) {
			return RS::FETCH;
		}
		if ( ! Unbacked::readable( $abs ) ) {
			return RS::FETCH; // neither compared nor copied into a directory switched as a whole (#1265)
		}
		if ( $st['mtime'] === $it['mtime'] ) {
			// another mode is put back (LocalFs::meta), also where no directory is switched as a whole (#1269)
			return $it['mode'] > 0 && ( $st['mode'] & 0777 ) !== LocalFs::file_mode( $it['mode'] ) ? RS::META : RS::SAME;
		}
		$whole = $deadline->fresh() || $i === $job->cursor( 'hash_deferred' );
		$sha   = FileHash::sha256( $abs, $deadline );
		if ( null === $sha ) {
			if ( ! $whole ) {
				$job->set_cursor( 'hash_deferred', $i );
				return null;
			}
			$job->count( 'restore_plan_hash_skipped' ); // too large to hash in one tick: downloaded
			return RS::FETCH;
		}
		return $sha === $it['sha256'] ? RS::META : RS::FETCH;
	}

	/**
	 * Walk the site for entries the snapshot lacks: they are deleted.
	 * Directories the snapshot has are descended into; one it lacks is
	 * deleted whole later (sparing anything untouchable below it). What no
	 * backup can take up here stays (Unbacked, #1258), and so does what the
	 * snapshot's backup reported as failed (#1264) and all that is in a
	 * directory that cannot be read or that the backup could not read.
	 *
	 * Like the backup's scan, the cursor ("walk") holds the directory being
	 * listed and the last name visited in it, names sorted bytewise, so a
	 * huge directory is walked across ticks (GitLab #615): the deadline is
	 * checked before every entry, at most WALK_ENTRIES entries go into one
	 * checkpoint (the step's), and every entry counts as work. Every call
	 * visits at least one entry or directory.
	 */
	private function walk( Job $job, LocalFs $fs, Deadline $deadline ): void {
		$n       = 0;
		$content = Setup::content_rel( $fs->roots() );
		$fs->spare( LinkedDirs::targets( $job ) );
		while ( true ) {
			$cur = $job->cursor( 'walk' );
			if ( null === $cur ) {
				if ( $n > 0 && ( $deadline->expired() || $n >= self::WALK_ENTRIES ) ) {
					return;
				}
				$dir = $this->rs->pop_dir();
				if ( null === $dir ) {
					Unbacked::planned( $job );
					$job->set_cursor( 'step', RestoreScope::of( $job )->db ? 'db' : 'done' );
					return;
				}
				$job->work(); // progress the service sees (its no-progress limit)
				++$n;
				$cur = array(
					'dir'   => base64_encode( $dir ),
					'after' => null,
				);
				$job->set_cursor( 'walk', $cur );
			}
			$dir   = (string) base64_decode( (string) $cur['dir'] );
			$after = null === $cur['after'] ? null : (string) base64_decode( (string) $cur['after'] );
			if ( null === $after && $this->rs->under_failed( $dir ) ) {
				$this->leave_dir( $job, $content, $dir, Unbacked::FAILED );
				continue;
			}
			$names = @scandir( $fs->abs( $dir ), SCANDIR_SORT_NONE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false === $names ) {
				$this->leave_dir( $job, $content, $dir );
				continue;
			}
			sort( $names, SORT_STRING ); // bytewise: "after" is the same order in every tick
			foreach ( $names as $name ) {
				$name = (string) $name;
				if ( '.' === $name || '..' === $name || ( null !== $after && strcmp( $name, $after ) <= 0 ) ) {
					continue;
				}
				if ( $n > 0 && ( $deadline->expired() || $n >= self::WALK_ENTRIES ) ) {
					return; // the cursor names the last entry visited
				}
				++$n;
				$job->work();
				$job->set_cursor(
					'walk',
					array(
						'dir'   => $cur['dir'],
						'after' => base64_encode( $name ),
					)
				);
				$rel = '' === $dir ? $name : $dir . '/' . $name;
				if ( ! Paths::validate_rel( $rel ) || $fs->untouchable( $rel ) ) {
					continue;
				}
				$st = LocalFs::lstat( $fs->abs( $rel ) );
				if ( null === $st && '/' === DIRECTORY_SEPARATOR && ! @is_executable( $fs->abs( $dir ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- listed, but not to be searched: no entry's type can be told. Asked only now, as in ScanPhase::stat_failed: it goes by the user the process was started as (GitLab #1271)
					$this->leave_dir( $job, $content, $dir );
					continue 2;
				}
				$t    = LocalFs::type_of( $st );
				$item = $this->rs->item( Wire::AREA_FILES, $rel );
				if ( null !== $item ) {
					if ( Wire::TYPE_DIR === $t && Wire::TYPE_DIR === $item['type'] ) {
						$this->rs->push_dir( $rel );
					}
					continue;
				}
				if ( $fs->spared( $rel ) ) {
					continue; // nor is a unit that holds it switched whole (LocalFs::holds_untouchable)
				}
				$why = $this->rs->is_failed( $rel ) ? Unbacked::FAILED : Unbacked::why( $fs->abs( $rel ) );
				if ( '' !== $why ) {
					Unbacked::keep( $job, $rel, $why );
					$this->file_by_file( $content, $rel );
					continue;
				}
				$owner = Setup::unit_of( $content, $rel );
				$this->rs->add( Wire::AREA_FILES, Setup::bare( $rel, $t ), RS::DELETE, null === $owner ? null : $this->rs->unit_id( $owner ) );
			}
			$job->set_cursor( 'walk', null );
		}
	}

	/**
	 * The walk leaves all that is in $dir: nobody can tell, now or when the
	 * backup ran, what the snapshot lacks of it.
	 */
	private function leave_dir( Job $job, string $content, string $dir, string $why = '' ): void {
		$job->warn( 'restore_unreadable_dir', $dir, $why );
		$this->file_by_file( $content, $dir );
		$job->set_cursor( 'walk', null );
	}

	/**
	 * Something at or below $rel stays although the snapshot does not tell
	 * of it: the plugin, theme or core directory it is in is switched file
	 * by file, as a new one put in its place whole would lack it (GitLab
	 * #1258).
	 */
	private function file_by_file( string $content, string $rel ): void {
		$unit = $this->rs->unit_id( Setup::is_unit( $content, $rel ) ? $rel : (string) Setup::unit_of( $content, $rel ) );
		if ( null !== $unit ) {
			$this->rs->dissolve_unit( $unit );
		}
	}

	/**
	 * One page of the database listing: the schema and chunk files of the
	 * tables in scope.
	 */
	private function db( Job $job ): void {
		$scope  = RestoreScope::of( $job );
		$target = RestoreTarget::of( $job );
		$page   = $this->ctx->client()->restore_list( Wire::AREA_DATABASE, (string) $job->cursor( 'next', '' ), $job->id() );
		foreach ( $page['items'] as $it ) {
			$job->work();
			if ( Wire::TYPE_FILE !== $it['type'] ) {
				continue;
			}
			if ( Paths::DB_OBJECTS_PATH === $it['path'] ) {
				// the views and triggers (#857): with the whole database
				// only, as they read and act on any of its tables
				if ( ! $scope->tables ) {
					$this->rs->add( Wire::AREA_DATABASE, $it, RS::FETCH );
				}
				continue;
			}
			$table = Setup::db_table( $it['path'], $schema );
			if ( null === $table || ! $scope->has_table( $table ) ) {
				continue;
			}
			if ( ! $target->takes( $table ) ) {
				// a table without the snapshot's prefix (WP 2.2): left out
				// unless the administrator includes it at decide
				$this->rs->add( Wire::AREA_DATABASE, $it, RS::KEEP );
				if ( $schema ) {
					$others   = (array) $job->run( 'other_tables', array() );
					$others[] = $table;
					$job->set_run( 'other_tables', array_values( array_unique( $others ) ) );
				}
				continue;
			}
			$this->rs->add( Wire::AREA_DATABASE, $it, RS::FETCH );
			if ( $schema ) {
				$this->rs->add_table( $table );
			}
		}
		if ( '' === $page['next'] ) {
			$this->leave_out_clashes( $job, $target );
			$this->check_tables( $target, $scope );
			$job->set_cursor( 'next', null );
			$job->set_cursor( 'step', $target->after_db() );
			return;
		}
		$job->set_cursor( 'next', $page['next'] );
	}

	/**
	 * Two planned tables that would get one name in this database
	 * (GitLab #850; TableSwapper::clashes: on a server that compares table
	 * names case-insensitively, a snapshot's wp_wfLogins and wp_wflogins)
	 * are not both restored: the one left out is warned about and its
	 * files are not fetched.
	 */
	private function leave_out_clashes( Job $job, RestoreTarget $target ): void {
		$tables = array();
		foreach ( $this->rs->tables() as $t ) {
			$tables[] = array(
				'name'  => $t['name'],
				'final' => $target->final_name( $t['name'] ),
			);
		}
		list( $from, $to ) = $target->prefixes();
		// Names that clash compared byte for byte clash case-insensitively
		// too: only when they do is the server asked for its rule (a
		// restore without such twins, or without tables, connects to no
		// database here).
		$clashes = TableSwapper::clashes( $tables, $from, $to, true );
		if ( $clashes ) {
			$db = Setup::db( $this->ctx );
			try {
				$ci = $db->case_insensitive_names();
			} finally {
				$db->close();
			}
			$clashes = $ci ? $clashes : TableSwapper::clashes( $tables, $from, $to, false );
		}
		foreach ( $clashes as $name => $taker ) {
			$name = (string) $name;
			$this->rs->remove_table( $name );
			foreach ( $this->rs->db_files( Paths::db_schema_path( $name ), 'data/' . Paths::encode_table_name( $name ) . '/' ) as $f ) {
				$this->rs->set_action( $f['id'], RS::KEEP );
			}
			$job->warn( 'restore_table_name_taken', '', self::name_taken( $name, $taker, $target->final_name( $taker ) ) );
		}
	}

	/** The warning's text for a snapshot table left out (GitLab #850). */
	private static function name_taken( string $name, string $taker, string $here ): string {
		return 'table ' . $name . ': not restored, as table ' . $taker . ' of the snapshot gets the same name here (' . $here . ')';
	}

	/**
	 * A full database restore must bring this site's own core tables (its
	 * prefix's options and users): otherwise the swap would leave WordPress
	 * without them (H1). That of one site of a network must bring the site's
	 * (GitLab #1235).
	 *
	 * @throws Failure When they are missing.
	 */
	private function check_tables( RestoreTarget $target, RestoreScope $scope ): void {
		$names = array_column( $this->rs->tables(), 'name' );
		$target->check_tables( $names );
		if ( $scope->tables ) {
			Subsites::refuse_absent( $scope->tables, $names, $this->ctx->env->table_prefix() );
		}
		if ( $scope->tables || ! $names ) {
			return;
		}
		$p = $target->core_prefix( $this->ctx->env->table_prefix() );
		foreach ( array( $p . 'options', $p . 'users' ) as $t ) {
			if ( ! in_array( $t, $names, true ) ) {
				throw new Failure( Failure::RESTORE_PREFIX, sprintf( 'the snapshot has no table %s for this site\'s table prefix "%s"', $t, $p ) );
			}
		}
	}

	/**
	 * The compatibility listing (Extensions::report) into the job, for the
	 * Restore screen.
	 */
	private function report( Job $job ): void {
		$job->set_run( 'compat', Extensions::report( $job, SnapshotFacts::of( $job ), PHP_VERSION, $this->ctx->env->wp_version() ) );
	}

	/**
	 * Wait for the administrator's core mode (Fresh::decide). Exact needs a
	 * snapshot core this PHP runs (Compat); keep needs the installed one to
	 * run (it does: this code runs on it). Keep turns every core entry into
	 * keep: WordPress core stays as installed, the database is upgraded
	 * after the swap (recover).
	 *
	 * @throws Failure When the decision cannot be carried out.
	 */
	private function decide( Job $job ): bool {
		$core = Fresh::decision( $this->ctx->kv(), $job->id() );
		if ( '' === $core ) {
			if ( 1 !== (int) $job->run( 'waiting', 0 ) ) {
				$job->set_run( 'waiting', 1 );
				$job->set_run( 'waiting_since', $this->ctx->now() );
			} elseif ( $this->ctx->now() - (int) $job->run( 'waiting_since', 0 ) > Fresh::DECISION_TIMEOUT ) {
				// end cleanly before the service's stall limit (30 minutes without progress)
				$job->set_run( 'waiting', null );
				throw new Failure( Failure::RESTORE_UNDECIDED, 'no restore mode was chosen in time; this attempt changed nothing' );
			}
			return false;
		}
		$job->set_run( 'waiting', null );
		$compat = (array) $job->run( 'compat', array() );
		if ( Fresh::EXACT === $core && '' !== (string) ( $compat['core_problem'] ?? '' ) ) {
			throw new Failure( Failure::RESTORE_CORE_PHP, $compat['core_problem'] . '; restore with "keep current core"' );
		}
		$job->set_run( 'core', $core );
		if ( Fresh::include_others( $this->ctx->kv(), $job->id() ) ) {
			$this->include_others( $job );
		}
		if ( Fresh::KEEP === $core ) {
			$this->keep_current_core( $job, Setup::fs( $this->ctx, $job ) );
		}
		LinkedDirs::settle( $job, $this->rs, Setup::fs( $this->ctx, $job ) );
		if ( Fresh::EXACT === $core ) {
			$this->check_core_link( $job );
		}
		$job->set_cursor( 'step', 'done' );
		return true;
	}

	/**
	 * "Keep current core": every entry Compat::kept_by_current_core names
	 * is left to the installed WordPress (restore_core_kept), except the
	 * snapshot's own files below wp-admin and wp-includes that this site
	 * lacks (#1091, as a package's build, a push and the standalone
	 * restorer do beside an installed release, #1072, #1078): a site's
	 * wp-admin/.htaccess with its .htpasswd, a .user.ini, a folder of its
	 * own there. Of those, PHP files (Compat::PHP_RE: planted code, or a
	 * file an older core had) are left out and named (the first
	 * Compat::PHP_NAMED, then one warning with the number of the rest;
	 * restore_core_php_skipped); the others keep their planned action
	 * (restore_core_own) and are written by the core step, their
	 * directories made as they need them, so an empty directory an older
	 * core had is not. What this site has on such a path (a file, a
	 * directory or a link, its own or the core's) is never replaced: an
	 * entry below a non-directory of the site stays out too. Decided once,
	 * here, against the site's files before anything is written.
	 */
	private function keep_current_core( Job $job, LocalFs $fs ): void {
		$wp   = $this->ctx->env->wp_version();
		$php  = 0;
		$own  = 0;
		$kept = $this->rs->keep_where(
			static function ( string $rel, string $type, string $action ) use ( $job, $fs, $wp, &$php, &$own ): bool {
				if ( ! Compat::kept_by_current_core( $rel ) ) {
					return false;
				}
				if ( false === strpos( $rel, '/' ) || RS::DELETE === $action || Wire::TYPE_DIR === $type || ! self::site_lacks( $fs, $rel ) ) {
					return true; // the core's root files and directories, and what this site has
				}
				if ( Compat::is_php_name( $rel ) ) {
					++$php;
					if ( $php <= Compat::PHP_NAMED ) {
						$job->warn( 'restore_core_php_skipped', $rel, 'WordPress ' . $wp . ' does not have it' );
					}
					return true;
				}
				++$own;
				return false;
			}
		);
		if ( $php > Compat::PHP_NAMED ) {
			$job->warn( 'restore_core_php_skipped', '', ( $php - Compat::PHP_NAMED ) . ' more PHP files on core paths that WordPress ' . $wp . ' does not have' );
		}
		$job->count( 'restore_core_kept', $kept - $php );
		foreach ( array(
			'restore_core_php_skipped' => $php,
			'restore_core_own'         => $own,
		) as $k => $n ) {
			if ( $n > 0 ) {
				$job->count( $k, $n );
			}
		}
	}

	/**
	 * Whether the site has nothing at $rel (below wp-admin or wp-includes)
	 * and every parent of it that it has, wp-admin and wp-includes
	 * included, is a real directory it can read (a file or a link in the
	 * way would be replaced; in a directory it cannot read, as in the
	 * standalone restorer's FileStage::folder_walk, nothing is written,
	 * #1123).
	 */
	private static function site_lacks( LocalFs $fs, string $rel ): bool {
		$parts = explode( '/', $rel );
		array_pop( $parts );
		$cur = '';
		foreach ( $parts as $p ) {
			$cur = '' === $cur ? $p : $cur . '/' . $p;
			$abs = $fs->abs( $cur );
			$t   = LocalFs::type_of( LocalFs::lstat( $abs ) );
			if ( '' === $t ) {
				return true; // nothing below a missing directory either
			}
			if ( Wire::TYPE_DIR !== $t || ! self::readable_dir( $abs ) ) {
				return false;
			}
		}
		return '' === LocalFs::type_of( LocalFs::lstat( $fs->abs( $rel ) ) );
	}

	/**
	 * Whether this process can list the directory $abs (an lstat below one
	 * it cannot search fails as for a missing entry).
	 */
	private static function readable_dir( string $abs ): bool {
		$d = @opendir( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- an unreadable directory
		if ( false === $d ) {
			return false;
		}
		closedir( $d );
		return true;
	}

	/**
	 * The administrator included the snapshot's tables without its prefix:
	 * each is restored under its own name, except where this database has a
	 * table of that name already (never replaced: it is not this site's).
	 */
	private function include_others( Job $job ): void {
		$db   = Setup::db( $this->ctx );
		$live = array();
		try {
			$ci = $db->case_insensitive_names();
			foreach ( $db->all( 'SHOW TABLES' ) as $row ) {
				$live[ TableSwapper::key( (string) reset( $row ), $ci ) ] = true;
			}
		} finally {
			$db->close();
		}
		// the names the site's own tables get: an other table never takes
		// one (GitLab #850: wp_posts restored under wpx_ beside the
		// snapshot's own wpx_posts)
		$target = RestoreTarget::of( $job );
		$taken  = array();
		foreach ( $this->rs->tables() as $s ) {
			$taken[ TableSwapper::key( $target->final_name( $s['name'] ), $ci ) ] = $s['name'];
		}
		foreach ( (array) $job->run( 'other_tables', array() ) as $t ) {
			$t = (string) $t;
			if ( isset( $live[ TableSwapper::key( $t, $ci ) ] ) ) {
				$job->warn( 'restore_other_table_kept', '', 'table ' . $t . ' exists in this database and is kept' );
				continue;
			}
			$k = TableSwapper::key( $t, $ci );
			if ( isset( $taken[ $k ] ) ) {
				$job->warn( 'restore_table_name_taken', '', self::name_taken( $t, (string) $taken[ $k ], $target->final_name( (string) $taken[ $k ] ) ) );
				continue;
			}
			$taken[ $k ] = $t;
			foreach ( $this->rs->db_files( Paths::db_schema_path( $t ), 'data/' . Paths::encode_table_name( $t ) . '/' ) as $f ) {
				$this->rs->set_action( $f['id'], RS::FETCH );
			}
			$this->rs->add_table( $t );
			$job->count( 'restore_other_tables_included' );
		}
	}
}
