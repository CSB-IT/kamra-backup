<?php
/**
 * The Restore screen (DESIGN.md §1, WP 2.1), native WordPress only:
 *
 *  - the snapshots the service holds (SnapshotsTable), each with "Restore…";
 *  - the confirmation step: the scope (everything, files, database, or
 *    selected tables and folders, or one site of a multisite network,
 *    which is such a selection: Restore\Subsites), a warning that the site
 *    is overwritten, an explicit checkbox; the request goes to admin-post
 *    (kamra_backup_restore) and on to the service;
 *  - while the restore runs: its progress, refreshed by assets/restore.js
 *    from the REST route kamra-backup/v1/admin/restore and announced with
 *    wp.a11y.speak; at the end a result notice.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Admin;

use KamraBackup\Job\Job;
use KamraBackup\Plugin;
use KamraBackup\Restore\Compat;
use KamraBackup\Restore\Fresh;
use KamraBackup\Restore\MissingLinks;
use KamraBackup\Restore\Partial;
use KamraBackup\Restore\Status as RestoreStatus;
use KamraBackup\Restore\Subsites;
use KamraBackup\Store\Jobs;
use KamraBackup\Store\Kv;
use KamraBackup\Wire;
use KamraBackup\Wire\Ids;

/**
 * Restore screen.
 */
final class RestorePage {

	/** The form's choice of one site of the network; no scope of the protocol (Subsites makes it one). */
	const SUBSITE = 'subsite';

	/** @var Plugin */
	private $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * The progress script, on this screen only.
	 */
	public function enqueue( string $hook ): void {
		if ( false === strpos( $hook, Admin::SLUG_RESTORE ) ) {
			return;
		}
		wp_enqueue_script( 'kamra-backup-restore', plugins_url( 'assets/restore.js', $this->plugin->file() ), array( 'wp-a11y', 'wp-api-fetch' ), KAMRA_BACKUP_VERSION, true );
		wp_localize_script(
			'kamra-backup-restore',
			'kamraBackupRestore',
			array(
				'path'     => '/kamra-backup/v1/admin/restore',
				'loginUrl' => wp_login_url( Admin::url( Admin::SLUG_RESTORE ) ),
				'text'     => RestoreText::texts(),
			)
		);
	}

	public function render(): void {
		if ( ! Admin::allowed() ) {
			return;
		}
		echo '<div class="wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Restore', 'kamra-backup' ) . '</h1>';
		echo '<hr class="wp-header-end" />';
		Admin::flash_render();
		if ( ! $this->plugin->state_ok() || ! $this->plugin->pairing()->is_paired() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This site is not connected to wpKamra yet.', 'kamra-backup' ) . ' <a href="' . esc_url( Admin::url( Admin::SLUG_SETS ) ) . '">' . esc_html__( 'Connect it in the settings.', 'kamra-backup' ) . '</a></p></div>';
			echo '<p>' . esc_html__( 'Is this a fresh WordPress for a site that wpKamra backed up?', 'kamra-backup' ) . ' <a href="' . esc_url( Admin::url( Admin::SLUG_SETS ) . '#kamra-backup-restore-existing' ) . '">' . esc_html__( 'Restore an existing site', 'kamra-backup' ) . '</a></p>';
			echo '</div>';
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only views
		$snapshot = isset( $_GET['snapshot'] ) ? sanitize_text_field( wp_unslash( $_GET['snapshot'] ) ) : '';
		$time     = isset( $_GET['time'] ) ? absint( $_GET['time'] ) : 0;
		$snap_wp  = isset( $_GET['wp'] ) ? sanitize_text_field( wp_unslash( $_GET['wp'] ) ) : '';
		$cursor   = isset( $_GET['cursor'] ) ? sanitize_text_field( wp_unslash( $_GET['cursor'] ) ) : '';
		// phpcs:enable
		// Everything below reads the local store, which may not open
		// (pdo_sqlite missing, an unreadable file, a schema newer than the
		// plugin): say so, as the Backups screen does, instead of a fatal
		// error (GitLab #661). Buffered, so no half-drawn view is left.
		try {
			// an archive's link, once (GitLab #124, #867): outside the buffer
			// below, whose failure would drop it after it was deleted
			DownloadBox::issued_render( new Kv( $this->plugin->store() ) );
		} catch ( \Throwable $e ) {
			unset( $e ); // the store does not open: the block below says so
		}
		ob_start();
		try {
			$status = $this->plugin->restores()->status();
			if ( null !== $status && ! $status->finished() ) {
				$this->progress( $status );
			} elseif ( '' !== $snapshot && Ids::is_run_id( $snapshot ) ) {
				$this->result( $status );
				$this->fresh_pending();
				$this->confirm( $snapshot, $time, $snap_wp );
			} else {
				$this->result( $status );
				$this->fresh_pending();
				$this->snapshots( $cursor );
			}
			ob_end_flush();
		} catch ( \Throwable $e ) {
			ob_end_clean();
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The local backup state cannot be read.', 'kamra-backup' ) . '</p></div>';
		}
		echo '</div>';
	}

	/**
	 * The last restore's outcome, once.
	 */
	private function result( ?RestoreStatus $status ): void {
		if ( null === $status || ! $status->finished() ) {
			return;
		}
		$local = $status->local();
		// the run's details (its warnings with their paths), also after this
		// notice was shown once: the Backups screen lists restores too (GitLab #656)
		$run = null === $local ? '' : ' <a href="' . esc_url( Admin::url( Admin::SLUG, array( 'run' => $local->id() ) ) ) . '">' . esc_html__( 'See the restore run', 'kamra-backup' ) . '</a>';
		if ( RestoreStatus::DONE === $status->state() ) {
			$msg = RestoreText::texts()['done'];
			$n   = null === $local ? 0 : $local->counter( 'warnings' );
			if ( $n > 0 ) {
				$msg .= ' ' . sprintf( /* translators: %s: number of warnings */ _n( 'There was %s warning.', 'There were %s warnings.', $n, 'kamra-backup' ), number_format_i18n( $n ) );
			}
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $msg ) . ( $n > 0 ? $run : '' ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $run is built from escaped parts
			$dups = null === $local ? array() : (array) $local->run( 'duplicates', array() );
			if ( $dups ) {
				$list = array();
				foreach ( $dups as $t => $n ) {
					$list[] = $t . ' (' . number_format_i18n( (int) $n ) . ')';
				}
				echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Rows with a duplicate value in a unique column were skipped:', 'kamra-backup' ) . '</strong> ' . esc_html( implode( ', ', $list ) ) . '</p></div>';
			}
			$this->fresh_report( $status->job_id() );
		} else {
			$why     = RestoreText::failure( $status );
			$detail  = null !== $local && Job::FAILED === $local->state() ? $local->error_code() . ': ' . $local->error_message() : '';
			$partial = RestoreText::partial( $status );
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( sprintf( /* translators: %s: reason */ __( 'The restore failed: %s.', 'kamra-backup' ), $why ) ) . $run . '</p>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $run is built from escaped parts
				. ( '' === $partial ? '' : '<p><strong>' . esc_html( $partial ) . '</strong></p>' )
				. ( '' === $detail ? '' : '<p><code>' . esc_html( $detail ) . '</code></p>' ) . '</div>';
		}
		$this->plugin->restores()->forget();
	}

	/**
	 * A restore that has not finished: the decision a fresh restore waits
	 * for, else its progress.
	 */
	private function progress( RestoreStatus $status ): void {
		if ( $status->awaits_decision() ) {
			$this->decision( $status->local() );
			return;
		}
		$text  = RestoreText::line( $status );
		$asks  = $this->plugin->asking()->state();
		$drive = null !== $asks && $asks->polls()
			? __( 'This site asks the service for each step of the restore, so it goes on only while somebody visits the site or its scheduled tasks run. You can leave this screen.', 'kamra-backup' )
			: __( 'The service drives the restore; you can leave this screen.', 'kamra-backup' );
		if ( ( new PageSteps( $this->plugin ) )->runs() ) {
			$drive = ''; // the page runs the steps, and says that it has to stay open
		}
		Admin::postbox(
			__( 'Restore in progress', 'kamra-backup' ),
			static function () use ( $text, $drive ) {
				echo '<p id="kamra-restore-status">' . esc_html( $text ) . '</p>';
				echo '<p><progress id="kamra-restore-progress" aria-labelledby="kamra-restore-status"></progress></p>';
				echo '<p class="description">' . esc_html( '' === $drive ? '' : $drive . ' ' ) . esc_html__( 'The site may be slow or briefly show old and new content mixed while the files are written back; the database is switched in one step at the end.', 'kamra-backup' ) . '</p>';
				echo '<div id="kamra-restore-result" aria-live="polite"></div>';
			}
		);
	}

	/**
	 * What differs between the snapshot's WordPress and this one: core files
	 * of another version need a confirmation (and a PHP that runs them); a
	 * database-only or files-only restore across versions is explained.
	 */
	private function version_warnings( string $snap_wp, string $wp ): void {
		if ( '' === $snap_wp || $snap_wp === $wp ) {
			return;
		}
		echo '<div class="notice notice-warning inline"><p><strong>' . esc_html( sprintf( /* translators: 1: WordPress version of the snapshot, 2: WordPress version of the site */ __( 'The snapshot was taken on WordPress %1$s; this site runs WordPress %2$s.', 'kamra-backup' ), $snap_wp, $wp ) ) . '</strong></p><ul class="ul-disc">';
		echo '<li>' . esc_html__( 'Restoring everything, the files, or the wp-admin or wp-includes folder replaces WordPress itself with the snapshot’s version. The site’s PHP must support that WordPress version.', 'kamra-backup' ) . '</li>';
		if ( version_compare( $snap_wp, $wp, '<' ) ) {
			echo '<li>' . esc_html__( 'Restoring only the database under the newer WordPress: WordPress will ask for a database update afterwards.', 'kamra-backup' ) . '</li>';
			echo '<li>' . esc_html__( 'Restoring only the files puts the older WordPress over a database a newer WordPress has updated; restore the database too.', 'kamra-backup' ) . '</li>';
		}
		echo '</ul>';
		$problem = Compat::problem( $snap_wp, PHP_VERSION );
		if ( '' !== $problem ) {
			echo '<p>' . esc_html( sprintf( /* translators: 1: WordPress version, 2: PHP version */ __( 'WordPress %1$s does not run on this server’s PHP %2$s: a restore that includes the core files will be refused. Restore the database and the wp-content folder only (selected tables and folders); keeping the current WordPress core in a full restore comes with “restore onto a fresh WordPress”.', 'kamra-backup' ), $snap_wp, PHP_VERSION ) ) . '</p>';
		}
		echo '<p><label><input type="checkbox" name="kamra_backup_allow_core" value="1" /> ' . esc_html( sprintf( /* translators: %s: WordPress version */ __( 'Replace WordPress itself with version %s where the restore includes core files.', 'kamra-backup' ), $snap_wp ) ) . '</label></p>';
		echo '</div>';
	}

	private function snapshots( string $cursor ): void {
		echo '<p>' . esc_html__( 'Choose the snapshot to restore. Only what differs from the site is downloaded.', 'kamra-backup' ) . '</p>';
		try {
			$page = $this->plugin->client()->snapshots( Ids::is_run_id( $cursor ) || '' === $cursor ? $cursor : '', 20 );
		} catch ( \RuntimeException $e ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( __( 'The snapshots could not be loaded from the wpKamra service:', 'kamra-backup' ) . ' ' . $e->getMessage() ) . '</p></div>';
			return;
		}
		$table = new SnapshotsTable( $page['items'], $this->plugin->archives_served() );
		$table->prepare_items();
		$table->display();
		$links = array();
		if ( '' !== $cursor ) {
			$links[] = '<a class="button" href="' . esc_url( Admin::url( Admin::SLUG_RESTORE ) ) . '">' . esc_html__( 'Newest snapshots', 'kamra-backup' ) . '</a>';
		}
		if ( '' !== $page['next'] ) {
			$links[] = '<a class="button" href="' . esc_url( Admin::url( Admin::SLUG_RESTORE, array( 'cursor' => $page['next'] ) ) ) . '">' . esc_html__( 'Older snapshots', 'kamra-backup' ) . '</a>';
		}
		if ( $links ) {
			echo '<p>' . implode( ' ', $links ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts
		}
	}

	private function confirm( string $snapshot, int $time, string $snap_wp ): void {
		$when = $time > 0 ? Status::date( $time ) : $snapshot;
		$wp   = get_bloginfo( 'version' );
		echo '<p><a href="' . esc_url( Admin::url( Admin::SLUG_RESTORE ) ) . '">' . esc_html__( '← All snapshots', 'kamra-backup' ) . '</a></p>';
		if ( $this->plugin->restores_unavailable() ) {
			// the restore's tables need SQLite (GitLab #120); the download box works
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $this->plugin->restores_unavailable_message() ) . '</p></div>';
		} else {
			$this->confirm_form( $snapshot, $when, $wp, $snap_wp );
		}
		if ( $this->plugin->archives_served() ) {
			DownloadBox::render( $snapshot, $when );
		}
	}

	private function confirm_form( string $snapshot, string $when, string $wp, string $snap_wp ): void {
		$sites = Subsites::choices( $this->plugin->context()->env );
		Admin::post_form(
			'restore',
			function () use ( $snapshot, $when, $wp, $snap_wp, $sites ) {
				echo '<input type="hidden" name="kamra_backup_snapshot" value="' . esc_attr( $snapshot ) . '" />';
				Admin::postbox(
					sprintf( /* translators: %s: date and time of the snapshot */ __( 'Restore the snapshot of %s', 'kamra-backup' ), $when ),
					function () use ( $wp, $snap_wp, $sites ) {
						echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row">' . esc_html__( 'What to restore', 'kamra-backup' ) . '</th><td><fieldset>';
						echo '<legend class="screen-reader-text">' . esc_html__( 'What to restore', 'kamra-backup' ) . '</legend>';
						$kinds = array(
							Wire::SCOPE_ALL      => __( 'Everything (files and database)', 'kamra-backup' ),
							Wire::SCOPE_FILES    => __( 'Files only', 'kamra-backup' ),
							Wire::SCOPE_DB       => __( 'Database only', 'kamra-backup' ),
							Wire::SCOPE_SELECTED => __( 'Selected tables and folders', 'kamra-backup' ),
						);
						if ( array() !== $sites ) {
							$kinds[ self::SUBSITE ] = __( 'One site of the network', 'kamra-backup' );
						}
						foreach ( $kinds as $k => $label ) {
							echo '<label><input type="radio" name="kamra_backup_scope" value="' . esc_attr( $k ) . '"' . checked( Wire::SCOPE_ALL, $k, false ) . ' /> ' . esc_html( $label ) . '</label><br />';
						}
						echo '</fieldset></td></tr>';
						$this->subsite_field( $sites );
						echo '<tr><th scope="row"><label for="kamra-backup-tables">' . esc_html__( 'Database tables', 'kamra-backup' ) . '</label></th><td>';
						echo '<textarea id="kamra-backup-tables" name="kamra_backup_tables" rows="4" class="large-text code" aria-describedby="kamra-backup-tables-desc"></textarea>';
						echo '<p class="description" id="kamra-backup-tables-desc">' . esc_html__( 'With “Selected tables and folders”: one table name per line, e.g. wp_posts.', 'kamra-backup' ) . ' ' . esc_html__( 'A table whose name contains “<” or a percent sign followed by two hexadecimal digits (such as %20) cannot be selected by itself; restore the whole database instead.', 'kamra-backup' ) . '</p></td></tr>';
						echo '<tr><th scope="row"><label for="kamra-backup-paths">' . esc_html__( 'Folders and files', 'kamra-backup' ) . '</label></th><td>';
						echo '<textarea id="kamra-backup-paths" name="kamra_backup_paths" rows="4" class="large-text code" aria-describedby="kamra-backup-paths-desc"></textarea>';
						echo '<p class="description" id="kamra-backup-paths-desc">' . esc_html__( 'With “Selected tables and folders”: one path per line, relative to the WordPress folder, e.g. wp-content/uploads.', 'kamra-backup' ) . ' ' . esc_html__( 'A file or folder whose name contains “<” or a percent sign followed by two hexadecimal digits (such as %20) cannot be selected by itself; select the folder that holds it instead.', 'kamra-backup' ) . '</p></td></tr>';
						echo '</tbody></table>';
						echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'The restore overwrites this site.', 'kamra-backup' ) . '</strong> '
							. esc_html__( 'Files and database tables in the chosen scope are replaced with the snapshot’s content, and files added since then are deleted. wp-config.php, excluded folders and the Kamra Backup plugin with its connection are kept. Logged-in users may have to log in again.', 'kamra-backup' ) . '</p>'
							. ( is_multisite() ? '<p>' . esc_html__( 'This is a multisite network: “Everything”, “Files only” and “Database only” restore all of its sites, not just one.', 'kamra-backup' ) . '</p>' : '' ) . '</div>';
						echo '<p>' . esc_html__( 'Below selected folders, files that are not in the snapshot are deleted; a selected folder that is not in the snapshot at all is left as it is.', 'kamra-backup' ) . '</p>';
						$this->version_warnings( $snap_wp, $wp );
						echo '<p><label><input type="checkbox" name="kamra_backup_confirm" value="1" required /> ' . esc_html__( 'I understand that the site’s current content will be overwritten.', 'kamra-backup' ) . '</label></p>';
						submit_button( __( 'Restore this snapshot', 'kamra-backup' ), 'primary', 'submit', false );
					}
				);
			}
		);
	}

	/**
	 * The choice of one site of the network, with what its restore leaves out
	 * (GitLab #126).
	 *
	 * @param array<int,string>|null $sites Subsites::choices()
	 */
	private function subsite_field( ?array $sites ): void {
		if ( array() === $sites ) {
			return;
		}
		echo '<tr><th scope="row"><label for="kamra-backup-subsite">' . esc_html__( 'Site of the network', 'kamra-backup' ) . '</label></th><td>';
		if ( null === $sites ) {
			echo '<input type="text" id="kamra-backup-subsite" name="kamra_backup_subsite" class="regular-text" aria-describedby="kamra-backup-subsite-desc" />';
		} else {
			echo '<select id="kamra-backup-subsite" name="kamra_backup_subsite" aria-describedby="kamra-backup-subsite-desc"><option value="">' . esc_html__( '— Select —', 'kamra-backup' ) . '</option>';
			foreach ( $sites as $id => $address ) {
				echo '<option value="' . esc_attr( (string) $id ) . '">' . esc_html( $address . ' (' . $id . ')' ) . '</option>';
			}
			echo '</select>';
		}
		echo '<p class="description" id="kamra-backup-subsite-desc">';
		if ( null === $sites ) {
			echo esc_html__( 'The number or the address of the site, as in Network Admin → Sites.', 'kamra-backup' ) . ' ';
		}
		echo esc_html__( 'With “One site of the network”: the database tables of this site and its uploads (uploads/sites/… or blogs.dir/… in wp-content) become what they were in the snapshot. The network’s other sites stay as they are. The main site and sites flagged for deletion cannot be chosen.', 'kamra-backup' ) . '</p>';
		echo '<details><summary>' . esc_html__( 'Not restored: users and their roles, plugins and themes, the network’s settings and the site’s address', 'kamra-backup' ) . '</summary><ul class="ul-disc">';
		foreach ( Subsites::limits() as $line ) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}
		echo '</ul></details></td></tr>';
	}

	/**
	 * A fresh restore waits for the administrator (WP 2.2): what will not
	 * run here, and how WordPress itself is restored.
	 */
	private function decision( Job $job ): void {
		$c   = (array) $job->run( 'compat', array() ) + array(
			'php'          => PHP_VERSION,
			'wp_current'   => get_bloginfo( 'version' ),
			'snap_wp'      => '',
			'snap_php'     => '',
			'core_problem' => '',
			'recommended'  => Fresh::KEEP,
			'extensions'   => array(),
		);
		$php = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
		Admin::post_form(
			'fresh_decide',
			function () use ( $c, $php, $job ) {
				Admin::postbox(
					__( 'Choose how to restore WordPress', 'kamra-backup' ),
					function () use ( $c, $php, $job ) {
						echo '<p>' . esc_html( $this->ready( (string) $job->run( 'snapshot_id', '' ) ) ) . '</p>';
						echo '<table class="form-table" role="presentation"><tbody>';
						echo '<tr><th scope="row">' . esc_html__( 'The snapshot', 'kamra-backup' ) . '</th><td>' . esc_html( sprintf( /* translators: 1: WordPress version, 2: PHP version */ __( 'WordPress %1$s on PHP %2$s', 'kamra-backup' ), $c['snap_wp'], $c['snap_php'] ) ) . '</td></tr>';
						echo '<tr><th scope="row">' . esc_html__( 'This server', 'kamra-backup' ) . '</th><td>' . esc_html( sprintf( /* translators: 1: WordPress version, 2: PHP version */ __( 'WordPress %1$s on PHP %2$s', 'kamra-backup' ), $c['wp_current'], $php ) ) . '</td></tr>';
						echo '</tbody></table>';
						if ( '' !== $c['core_problem'] ) {
							echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( /* translators: 1: WordPress version, 2: PHP version */ __( 'WordPress %1$s does not run on PHP %2$s, so the snapshot’s WordPress cannot be restored here. Keep the current WordPress: the site’s content, plugins, themes and settings are restored around it and its database is updated.', 'kamra-backup' ), $c['snap_wp'], $php ) ) . '</p></div>';
						}
						$links = $job->counter( MissingLinks::COUNT );
						if ( $links > 0 ) {
							echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( /* translators: %s: number of symbolic links */ _n( 'This server does not let PHP make symbolic links (the function symlink is switched off): %s symbolic link of the snapshot will be missing after the restore. The warnings of this run name it.', 'This server does not let PHP make symbolic links (the function symlink is switched off): %s symbolic links of the snapshot will be missing after the restore. The warnings of this run name them.', $links, 'kamra-backup' ), number_format_i18n( $links ) ) ) . '</p></div>';
						}
						$this->extensions( $c );
						$this->modes( $c, $php );
						$this->other_tables( (array) $job->run( 'other_tables', array() ) );
						echo '<p><label><input type="checkbox" name="kamra_backup_confirm" value="1" required /> ' . esc_html__( 'I understand that this WordPress will be replaced.', 'kamra-backup' ) . '</label></p>';
						submit_button( __( 'Continue the restore', 'kamra-backup' ), 'primary', 'submit', false );
						echo '<p class="description">' . esc_html__( 'Without a choice within 25 minutes this attempt ends without changing anything; you can start the restore again.', 'kamra-backup' ) . '</p>';
					}
				);
			}
		);
	}

	/**
	 * What the restore that waits for the choice finds on this site: it has
	 * changed nothing itself, but an earlier try may have (GitLab #1256).
	 */
	private function ready( string $snapshot_id ): string {
		switch ( $this->left_here( $snapshot_id ) ) {
			case Partial::EXTENSIONS:
			case Partial::DATABASE:
				return __( 'The snapshot is ready. This attempt has not changed anything yet, but the files and the database of the snapshot are already in place from an earlier one that did not complete its last steps. Check what will not run on this server, then continue. The restore runs from the beginning, so what was changed on the site in the meantime is overwritten.', 'kamra-backup' );
			case Partial::FILES:
				return __( 'The snapshot is ready. This attempt has not changed anything yet, but an earlier one wrote back the files of the snapshot, or some of them, and did not get to the database. Check what will not run on this server, then continue.', 'kamra-backup' );
		}
		return __( 'The snapshot is ready and nothing on this site has changed yet. Check what will not run on this server, then continue.', 'kamra-backup' );
	}

	/**
	 * What the tries of this snapshot's restore onto this WordPress left here
	 * (Partial::of_fresh); one that has changed nothing yet adds nothing.
	 */
	private function left_here( string $snapshot_id ): string {
		return Partial::of_fresh( $this->plugin->jobs()->recent( Job::KIND_RESTORE, Jobs::KEEP ), $snapshot_id );
	}

	/**
	 * The plugins and themes that declare requirements this server does not
	 * meet (with the recommended core mode).
	 *
	 * @param array<string,mixed> $c
	 */
	private function extensions( array $c ): void {
		$key  = Fresh::EXACT === $c['recommended'] ? 'problem_exact' : 'problem_keep';
		$wp   = Fresh::EXACT === $c['recommended'] ? $c['snap_wp'] : $c['wp_current'];
		$rows = array();
		foreach ( (array) $c['extensions'] as $e ) {
			if ( '' !== $e[ $key ] ) {
				$rows[] = $e;
			}
		}
		echo '<h3>' . esc_html__( 'Plugins and themes that will not run here', 'kamra-backup' ) . '</h3>';
		if ( ! $rows ) {
			echo '<p>' . esc_html( sprintf( /* translators: %s: number of plugins and themes */ _n( 'The %s plugin or theme in the snapshot declares no requirement this server misses.', 'None of the %s plugins and themes in the snapshot declares a requirement this server misses.', count( (array) $c['extensions'] ), 'kamra-backup' ), number_format_i18n( count( (array) $c['extensions'] ) ) ) ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Name', 'kamra-backup' ) . '</th><th scope="col">' . esc_html__( 'Type', 'kamra-backup' ) . '</th><th scope="col">' . esc_html__( 'Active in the snapshot', 'kamra-backup' ) . '</th><th scope="col">' . esc_html__( 'Needs', 'kamra-backup' ) . '</th></tr></thead><tbody>';
			foreach ( $rows as $e ) {
				$needs = 'php' === $e[ $key ]
					/* translators: %s: PHP version */
					? sprintf( __( 'PHP %s or newer', 'kamra-backup' ), $e['requires_php'] )
					/* translators: %s: WordPress version */
					: sprintf( __( 'WordPress %s or newer', 'kamra-backup' ), $e['requires_wp'] );
				echo '<tr><td><strong>' . esc_html( $e['name'] ) . '</strong>' . ( '' === $e['version'] ? '' : ' ' . esc_html( $e['version'] ) ) . '</td>';
				echo '<td>' . esc_html( 'theme' === $e['type'] ? __( 'Theme', 'kamra-backup' ) : __( 'Plugin', 'kamra-backup' ) ) . '</td>';
				echo '<td>' . esc_html( $e['active'] ? __( 'Yes', 'kamra-backup' ) : __( 'No', 'kamra-backup' ) ) . '</td>';
				echo '<td>' . esc_html( $needs ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '<p class="description">' . esc_html( sprintf( /* translators: 1: PHP version, 2: WordPress version */ __( 'Checked against PHP %1$s and WordPress %2$s from the “Requires PHP” and “Requires at least” headers. After the restore every plugin and the theme are switched on one by one; one that stops the site from working stays switched off and is listed for you. Nothing is updated automatically.', 'kamra-backup' ), PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $wp ) ) . '</p>';
	}

	/**
	 * The two core modes, the recommended one chosen; exact unavailable when
	 * this PHP cannot run the snapshot's WordPress.
	 *
	 * @param array<string,mixed> $c
	 */
	private function modes( array $c, string $php ): void {
		$exact_ok = '' === $c['core_problem'];
		echo '<fieldset><legend><h3>' . esc_html__( 'WordPress itself', 'kamra-backup' ) . '</h3></legend>';
		$opts = array(
			Fresh::KEEP  => array(
				/* translators: %s: WordPress version */
				sprintf( __( 'Keep the current WordPress %s', 'kamra-backup' ), $c['wp_current'] ),
				__( 'wp-content, the database and the site’s other files are restored; WordPress updates the database to its version.', 'kamra-backup' ),
				true,
			),
			Fresh::EXACT => array(
				/* translators: %s: WordPress version */
				sprintf( __( 'Restore WordPress %s from the snapshot', 'kamra-backup' ), $c['snap_wp'] ),
				$exact_ok ? __( 'The site is restored exactly as it was; files of the current WordPress that the snapshot does not have are removed.', 'kamra-backup' )
					/* translators: %s: PHP version */
					: sprintf( __( 'Not available: this WordPress version does not run on PHP %s.', 'kamra-backup' ), $php ),
				$exact_ok,
			),
		);
		foreach ( $opts as $mode => $o ) {
			$id   = 'kamra-backup-core-' . $mode;
			$best = $mode === $c['recommended'];
			echo '<p><label for="' . esc_attr( $id ) . '"><input type="radio" id="' . esc_attr( $id ) . '" name="kamra_backup_core" value="' . esc_attr( $mode ) . '" aria-describedby="' . esc_attr( $id ) . '-desc"'
				. checked( $best, true, false ) . disabled( $o[2], false, false ) . ' required /> ' . esc_html( $o[0] )
				. ( $best ? ' ' . esc_html__( '(recommended)', 'kamra-backup' ) : '' ) . '</label><br /><span class="description" id="' . esc_attr( $id ) . '-desc">' . esc_html( $o[1] ) . '</span></p>';
		}
		echo '</fieldset>';
	}

	/**
	 * The snapshot's tables without its table prefix (another application's
	 * or a plugin's own): left out unless the administrator includes them;
	 * a table of that name already in this database is never replaced.
	 *
	 * @param string[] $tables
	 */
	private function other_tables( array $tables ): void {
		if ( ! $tables ) {
			return;
		}
		echo '<fieldset><legend><h3>' . esc_html__( 'Other tables in the snapshot', 'kamra-backup' ) . '</h3></legend>';
		echo '<p>' . esc_html__( 'The snapshot also holds database tables without the site’s table prefix, for example of another application:', 'kamra-backup' ) . ' <code>' . esc_html( implode( ', ', array_slice( $tables, 0, 50 ) ) ) . '</code>' . ( count( $tables ) > 50 ? ' …' : '' ) . '</p>';
		echo '<p><label><input type="checkbox" name="kamra_backup_other_tables" value="1" aria-describedby="kamra-backup-other-desc" /> ' . esc_html__( 'Restore these tables too', 'kamra-backup' ) . '</label><br />';
		echo '<span class="description" id="kamra-backup-other-desc">' . esc_html__( 'They are restored under their own names. A table of the same name that already exists in this database is kept and not restored.', 'kamra-backup' ) . '</span></p>';
		echo '</fieldset>';
	}

	/**
	 * The outcome of a finished fresh restore: the core mode, the database
	 * update, and the plugins and themes left switched off.
	 */
	private function fresh_report( string $job_id ): void {
		$r = $this->plugin->fresh()->report();
		if ( null === $r || ( $r['job_id'] ?? '' ) !== $job_id ) {
			return;
		}
		$up  = is_array( $r['db_upgrade'] ?? null ) ? $r['db_upgrade'] : array();
		$msg = Fresh::KEEP === ( $r['core'] ?? '' ) ? __( 'The current WordPress was kept.', 'kamra-backup' ) : __( 'WordPress was restored from the snapshot.', 'kamra-backup' );
		if ( isset( $up['from'], $up['to'] ) && $up['from'] !== $up['to'] ) {
			$msg .= ' ' . __( 'Its database was updated.', 'kamra-backup' );
		}
		$msg .= ' ' . __( 'Log in with the restored site’s username and password.', 'kamra-backup' );
		echo '<div class="notice notice-info"><p>' . esc_html( $msg ) . '</p></div>';
		$reasons = array(
			'fatal'     => __( 'stopped the site from working', 'kamra-backup' ),
			'missing'   => __( 'not in the snapshot', 'kamra-backup' ),
			'site_down' => __( 'not checked: the site answers with an error even without it', 'kamra-backup' ),
		);
		$left    = (array) ( $r['left_off'] ?? array() );
		if ( $left ) {
			echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'These plugins and themes were left switched off:', 'kamra-backup' ) . '</strong></p><ul class="ul-disc">';
			foreach ( $left as $e ) {
				$type = 'theme' === ( $e['type'] ?? '' ) ? __( 'Theme', 'kamra-backup' ) : __( 'Plugin', 'kamra-backup' );
				echo '<li>' . esc_html( $type . ' ' . (string) ( $e['name'] ?? $e['id'] ?? '' ) . ': ' . ( $reasons[ $e['reason'] ?? '' ] ?? (string) ( $e['reason'] ?? '' ) ) ) . '</li>';
			}
			echo '</ul><p>' . esc_html__( 'Update or replace them under Plugins and Appearance, then activate them again.', 'kamra-backup' ) . '</p></div>';
		}
		if ( is_array( $r['network'] ?? null ) ) {
			$this->network_report( $r['network'] );
		}
		if ( 'unverified' === ( $r['health'] ?? '' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'The site could not request its own pages, so the plugins and the theme were switched on without a check. Open the site to see that it works.', 'kamra-backup' ) . '</p></div>';
		}
	}

	/**
	 * What is left to do for a restored multisite network (GitLab #126;
	 * RecoverPhase).
	 *
	 * @param array<string,mixed> $n
	 */
	private function network_report( array $n ): void {
		$todo = array();
		if ( '' !== (string) ( $n['subdomains'] ?? '' ) ) {
			/* translators: 1: domain name, 2: the DNS entry for all its subdomains, e.g. *.example.com */
			$todo[] = sprintf( __( 'The sites of the network are now subdomains of %1$s: its DNS (an entry for %2$s) and its certificate must cover them.', 'kamra-backup' ), (string) $n['subdomains'], '*.' . $n['subdomains'] );
		}
		if ( '' !== (string) ( $n['path'] ?? '' ) ) {
			/* translators: %s: a folder, e.g. /shop/ */
			$todo[] = sprintf( __( 'The folder of the network changed: set RewriteBase in the file .htaccess to %s, or its other sites are not found. Network Admin → Settings → Network Setup shows the rules.', 'kamra-backup' ), (string) $n['path'] );
		}
		if ( ! empty( $n['sunrise'] ) ) {
			/* translators: %s: a line of PHP code */
			$todo[] = sprintf( __( 'The backed-up network has the file wp-content/sunrise.php, which WordPress loads only if wp-config.php says so. If the network needs it, for example for its domains, add this line to wp-config.php, above the line that loads wp-settings.php: %s', 'kamra-backup' ), "define( 'SUNRISE', true );" );
		}
		if ( ! empty( $n['upgrade'] ) ) {
			$todo[] = __( 'The database was updated for the main site only: update the other sites under Network Admin → Upgrade Network.', 'kamra-backup' );
		}
		$mapped = array_map( 'strval', (array) ( $n['mapped'] ?? array() ) );
		if ( $mapped ) {
			$more = (int) ( $n['mapped_n'] ?? 0 ) > count( $mapped ) ? ', …' : '';
			/* translators: 1: number of sites, 2: their domain names */
			$todo[] = sprintf( __( 'Sites of the network with a domain of their own, which they keep: %1$s. To open them here, point their domains to this server: %2$s', 'kamra-backup' ), number_format_i18n( (int) ( $n['mapped_n'] ?? 0 ) ), implode( ', ', $mapped ) . $more );
		}
		$off = array_map( 'strval', (array) ( $n['plugins_off'] ?? array() ) );
		if ( $off ) {
			/* translators: %s: names of plugins */
			$todo[] = sprintf( __( 'These plugins cannot run here and were switched off on the other sites of the network: %s.', 'kamra-backup' ), implode( ', ', $off ) );
		}
		if ( (int) ( $n['sites'] ?? 0 ) > 1 ) {
			$todo[] = __( 'Only the main site was checked. Open the other sites of the network to see that their plugins and themes work.', 'kamra-backup' );
		}
		if ( ! $todo ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'What is left to do for the network:', 'kamra-backup' ) . '</strong></p><ul class="ul-disc">';
		foreach ( $todo as $t ) {
			echo '<li>' . esc_html( $t ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * A restore of an existing site that has not completed (never
	 * requested, failed or abandoned; Restore\Fresh::pending): what of it is
	 * on the site (GitLab #1255), also after the failure's notice was shown,
	 * and the button that starts it again. The pairing stays; a clone can do
	 * this while its restore key lives.
	 */
	private function fresh_pending(): void {
		$p = $this->plugin->fresh()->pending();
		if ( null === $p ) {
			return;
		}
		switch ( $this->left_here( $p['snapshot_id'] ) ) {
			case Partial::EXTENSIONS:
			case Partial::DATABASE:
				$text = __( 'The files and the database of the snapshot are in place, but the last steps of the restore are missing, such as updating the database and switching the theme and the plugins on again. Start the restore again to complete it. It runs from the beginning, so what was changed on the site in the meantime is overwritten; you choose how WordPress itself is restored before anything changes.', 'kamra-backup' );
				break;
			case Partial::FILES:
				$text = __( 'The files of the snapshot, or some of them, have been written back, but the site’s database has not been restored yet. Start the restore again; you choose how WordPress itself is restored before anything else changes.', 'kamra-backup' );
				break;
			default:
				$text = __( 'This site is connected to wpKamra, but its content has not been restored yet. Start the restore again; you choose how WordPress itself is restored before anything changes.', 'kamra-backup' );
		}
		echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'The restore of the existing site has not finished.', 'kamra-backup' ) . '</strong> ' . esc_html( $text ) . '</p>';
		Admin::post_form(
			'fresh_restart',
			static function () {
				echo '<p>';
				submit_button( __( 'Start the restore again', 'kamra-backup' ), 'primary', 'submit', false );
				echo '</p>';
			}
		);
		echo '</div>';
	}
}
