<?php
/**
 * Translated labels and summaries of jobs, shared by the admin screens.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Admin;

use KamraBackup\Backup\PreUpdate;
use KamraBackup\Job\Job;
use KamraBackup\Plugin;
use KamraBackup\Restore\Partial;

/**
 * Status helpers.
 */
final class Status {

	public static function state_label( string $state ): string {
		switch ( $state ) {
			case Job::RUNNING:
				return __( 'Running', 'kamra-backup' );
			case Job::DONE:
				return __( 'Completed', 'kamra-backup' );
			case Job::FAILED:
				return __( 'Failed', 'kamra-backup' );
			default:
				return __( 'Canceled', 'kamra-backup' );
		}
	}

	/**
	 * The kind of a job (Job::KIND_*), for people.
	 */
	public static function kind_label( string $kind ): string {
		return Job::KIND_RESTORE === $kind ? __( 'Restore', 'kamra-backup' ) : __( 'Backup', 'kamra-backup' );
	}

	public static function phase_label( string $phase ): string {
		$labels = array(
			'start'      => __( 'Starting', 'kamra-backup' ),
			'scan'       => __( 'Scanning files', 'kamra-backup' ),
			'hash'       => __( 'Checking file contents', 'kamra-backup' ),
			'delta'      => __( 'Comparing with the last backup', 'kamra-backup' ),
			'upload'     => __( 'Uploading files', 'kamra-backup' ),
			'db'         => __( 'Backing up the database', 'kamra-backup' ),
			'commit'     => __( 'Finishing', 'kamra-backup' ),
			// restores
			'plan'       => __( 'Comparing the site with the snapshot', 'kamra-backup' ),
			'download'   => __( 'Downloading the differing files', 'kamra-backup' ),
			'db_import'  => __( 'Importing the database into temporary tables', 'kamra-backup' ),
			'files'      => __( 'Writing the files back', 'kamra-backup' ),
			'db_swap'    => __( 'Switching the database tables', 'kamra-backup' ),
			'db_adapt'   => __( 'Adapting the database to this site (table prefix, addresses)', 'kamra-backup' ),
			'db_objects' => __( 'Recreating the views and triggers of the database', 'kamra-backup' ),
			'recover'    => __( 'Upgrading the database and checking the plugins and the theme', 'kamra-backup' ),
		);
		return isset( $labels[ $phase ] ) ? $labels[ $phase ] : $phase;
	}

	/**
	 * The reason of a failed job (Job\Failure codes) for people.
	 */
	public static function error_label( string $code ): string {
		$labels = array(
			'too_many_errors'           => __( 'repeated errors (network, server or database), see the technical detail', 'kamra-backup' ),
			'scan_root_unreadable'      => __( 'the site directory could not be read', 'kamra-backup' ),
			'too_many_unreadable'       => __( 'too many files or directories could not be read for a complete backup; correct their permissions', 'kamra-backup' ),
			'server_refused'            => __( 'the wpKamra service refused the data', 'kamra-backup' ),
			'quota_exceeded'            => __( 'storage quota exceeded', 'kamra-backup' ),
			'run_conflict'              => __( 'another backup of this site was still running', 'kamra-backup' ),
			'forbidden'                 => __( 'the wpKamra service did not accept this site (disconnected or suspended)', 'kamra-backup' ),
			'db_unavailable'            => __( 'the database could not be read', 'kamra-backup' ),
			'state_unavailable'         => __( 'the plugin’s state directory is not usable', 'kamra-backup' ),
			'not_paired'                => __( 'the site is not connected', 'kamra-backup' ),
			'restore_no_space'          => __( 'not enough free disk space for the restore', 'kamra-backup' ),
			'restore_corrupt'           => __( 'a downloaded file did not match the snapshot', 'kamra-backup' ),
			'restore_sql_invalid'       => __( 'the snapshot’s database dump has an unexpected statement', 'kamra-backup' ),
			'restore_files_failed'      => __( 'a file could not be written back', 'kamra-backup' ),
			'restore_swap_failed'       => __( 'the database tables could not be switched', 'kamra-backup' ),
			'restore_prefix_mismatch'   => __( 'the snapshot’s database uses another table prefix than this site; this attempt changed nothing. Restore it onto a fresh WordPress instead (“Restore an existing site”)', 'kamra-backup' ),
			'restore_network_mismatch'  => __( 'the snapshot and this site are not of the same kind: one is a multisite network, the other a single site; this attempt changed nothing. Restore the snapshot on another server with a package or the restorer (wpkamra-restore.php), or select single tables or folders', 'kamra-backup' ),
			'restore_subsite_missing'   => __( 'the chosen site of the network was created after the backup of this snapshot began, so the snapshot does not have it or not all of it; this attempt changed nothing. Choose a newer snapshot', 'kamra-backup' ),
			'restore_core_change'       => __( 'the snapshot holds another WordPress version and replacing the core was not confirmed; this attempt changed nothing', 'kamra-backup' ),
			'restore_core_incompatible' => __( 'the snapshot’s WordPress version does not run on this server’s PHP; this attempt changed nothing. Restore without the core files', 'kamra-backup' ),
			'restore_duplicate_key'     => __( 'the snapshot’s database holds a primary key twice; this attempt changed nothing', 'kamra-backup' ),
			'restore_value_too_large'   => __( 'the snapshot’s database holds a value that is larger than this database server takes; this attempt changed nothing. The hosting provider can raise max_allowed_packet', 'kamra-backup' ),
			'restore_foreign_keys'      => __( 'the tables were restored, but some foreign keys or CHECK constraints could not be re-added; see the technical detail', 'kamra-backup' ),
			'restore_fresh_unsupported' => __( 'this snapshot cannot be restored onto a fresh WordPress (see the technical detail); this attempt changed nothing', 'kamra-backup' ),
			'restore_mode_not_chosen'   => __( 'no restore mode was chosen in time; this attempt changed nothing. Start the restore again', 'kamra-backup' ),
			'update_started'            => __( 'an automatic update started before this backup finished, so it was stopped', 'kamra-backup' ),
		);
		return isset( $labels[ $code ] ) ? $labels[ $code ] : __( 'internal error, see the technical detail', 'kamra-backup' );
	}

	/**
	 * What a restore that did not finish had changed already
	 * (Restore\Partial), for people; '' when nothing.
	 */
	public static function partial_label( Job $job ): string {
		switch ( Partial::state( $job ) ) {
			case Partial::FILES:
				return __( 'The restore stopped after files of the site had been written back, before the database was switched: the site may now run the snapshot’s files with its current database. Start the restore of this snapshot again.', 'kamra-backup' );
			case Partial::DATABASE:
				return __( 'The restore stopped while the database was being switched in several steps. A later visit completed the switch: the site runs the snapshot’s database, but the last steps of the restore are missing. Start the restore of this snapshot again.', 'kamra-backup' );
			case Partial::SOME_FILES:
				return __( 'The restore stopped after some of the site’s files had been written back. Start the restore of this snapshot again.', 'kamra-backup' );
			case Partial::EXTENSIONS:
				$active = get_option( 'active_plugins', array() );
				$active = is_array( $active ) ? array_values( array_filter( $active, 'is_string' ) ) : array();
				if ( is_multisite() ) {
					$active = array_merge( $active, array_map( 'strval', array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) ) );
				}
				$off   = Partial::left_off( $job, $active, (string) get_option( 'stylesheet', '' ) );
				$names = '' === $off['theme'] ? $off['plugins'] : array_merge( array( $off['theme'] ), $off['plugins'] );
				if ( ! $names ) {
					return '';
				}
				/* translators: %s: comma-separated names of plugins and themes */
				return sprintf( __( 'The database was restored, but these plugins and themes of the snapshot were not switched on again: %s. Check that they work with this WordPress and activate them under Plugins and Appearance.', 'kamra-backup' ), implode( ', ', $names ) );
		}
		return '';
	}

	/**
	 * A warning code for people.
	 */
	public static function warning_label( string $code ): string {
		$labels = array(
			'unreadable'                   => __( 'Unreadable file (previous version kept)', 'kamra-backup' ),
			'unreadable_dir'               => __( 'Unreadable directory (nothing below it was removed from the backup)', 'kamra-backup' ),
			'vanished'                     => __( 'Deleted during the backup', 'kamra-backup' ),
			'changing'                     => __( 'Kept changing while it was read', 'kamra-backup' ),
			'unstable'                     => __( 'Kept changing during the upload (previous version kept)', 'kamra-backup' ),
			'changed_during_backup'        => __( 'Changed during the backup (sent again)', 'kamra-backup' ),
			'upload_refused'               => __( 'Refused by the service', 'kamra-backup' ),
			'special_file'                 => __( 'Special file (socket, pipe or device), skipped', 'kamra-backup' ),
			'path_too_long'                => __( 'Path too long, skipped', 'kamra-backup' ),
			'bad_symlink'                  => __( 'Unreadable symbolic link, skipped', 'kamra-backup' ),
			'bad_symlinks_left_out'        => __( 'More unreadable symbolic links than a backup can report; a restore does not know about the rest', 'kamra-backup' ),
			'unreadable_left_out'          => __( 'More unreadable files and directories than a backup can report; a restore does not know about the rest', 'kamra-backup' ),
			'symlink_not_followed'         => __( 'Symbolic link stored, not followed', 'kamra-backup' ),
			'left_out'                     => __( 'Directory outside the backed-up area', 'kamra-backup' ),
			'mtime_out_of_range'           => __( 'Implausible modification date, adjusted', 'kamra-backup' ),
			'audit_mismatch'               => __( 'Content changed without a date change (found by the periodic check)', 'kamra-backup' ),
			'db_tables_left_out'           => __( 'Tables of other installations left out', 'kamra-backup' ),
			'db_views_triggers_not_dumped' => __( 'Views or triggers not backed up: outside what a restore may run, or the service does not take them yet', 'kamra-backup' ),
			'db_views_triggers_unlisted'   => __( 'Views and triggers not backed up: the database did not list them', 'kamra-backup' ),
			'db_triggers_not_visible'      => __( 'Triggers possibly left out: the database user lacks the TRIGGER privilege', 'kamra-backup' ),
			'db_triggers_sql_mode'         => __( 'Triggers backed up that a restore recreates without some of their SQL modes (such as strict mode)', 'kamra-backup' ),
			'db_table_without_key'         => __( 'Table without a primary key', 'kamra-backup' ),
			'db_table_skipped'             => __( 'Table skipped: no key, large, with TEXT/BLOB columns', 'kamra-backup' ),
			'db_schema_changed'            => __( 'Table structure changed during the backup (dumped again)', 'kamra-backup' ),
			'db_table_vanished'            => __( 'Table dropped during the backup', 'kamra-backup' ),
			'db_rebaseline_scheduled'      => __( 'Table chunks will be re-cut next time', 'kamra-backup' ),
			'db_table_offset_inconsistent' => __( 'Table without a primary key changed while it was read in parts: rows may be missing or doubled', 'kamra-backup' ),
			'restore_wp_config_kept'       => __( 'wp-config.php kept: it holds this server’s database settings', 'kamra-backup' ),
			'restore_link_left_out'        => __( 'Symbolic link of the snapshot not restored: this server does not let PHP make symbolic links; what stands in its place stays', 'kamra-backup' ),
			'restore_link_replaced'        => __( 'A directory of the snapshot was a symbolic link here: it is a directory again with the snapshot’s files, and what the link points to was left as it is', 'kamra-backup' ),
			'restore_dir_replaced'         => __( 'A symbolic link of the snapshot was a directory here: the link is back, and the directory was deleted with all that was in it', 'kamra-backup' ),
			'restore_left_behind'          => __( 'Not in the snapshot, so the directory that replaced a symbolic link lacks it: it is only where the link pointed to', 'kamra-backup' ),
			'restore_link_around'          => __( 'This symbolic link pointed to a directory that contains it: nothing in that directory was deleted, also what the snapshot does not have', 'kamra-backup' ),
			'restore_place_taken'          => __( 'Something was made in a directory’s place while the restore put the directory there: it was moved aside, nothing of it was deleted', 'kamra-backup' ),
			'restore_link_left'            => __( 'When the restore ended, something else was in the place of a symbolic link: the link, or the directory made for it, stands beside it', 'kamra-backup' ),
			'restore_link_dir_kept'        => __( 'Symbolic link of the snapshot not restored: the directory in its place holds files that no restore deletes', 'kamra-backup' ),
			'restore_unreadable_dir'       => __( 'Unreadable directory (nothing below it was deleted)', 'kamra-backup' ),
			'restore_kept_unreadable'      => __( 'Kept, although the snapshot does not have it: the backup could not read it', 'kamra-backup' ),
			'restore_unreadable_left'      => __( 'Left as it is: PHP can neither read nor replace this file, which has the snapshot’s size and date', 'kamra-backup' ),
			'restore_not_deleted'          => __( 'Could not be deleted', 'kamra-backup' ),
			'restore_download_unverified'  => __( 'Downloaded file not checked as a whole (too large for one request); each of its parts was checked', 'kamra-backup' ),
			'restore_swap_failed'          => __( 'the database tables could not be switched', 'kamra-backup' ),
			'restore_visitors_let_in'      => __( 'Visitors were not kept away while the restore switched the network’s tables', 'kamra-backup' ),
			'restore_duplicate_rows'       => __( 'Rows with a duplicate key skipped', 'kamra-backup' ),
			'restore_table_restarted'      => __( 'Table imported again after an interruption', 'kamra-backup' ),
			'restore_path_not_in_snapshot' => __( 'Selected path not in the snapshot: left as it is', 'kamra-backup' ),
			'restore_url_not_replaced'     => __( 'Old address not replaced in a table', 'kamra-backup' ),
			'restore_url_value_kept'       => __( 'Old address kept in a value: with the new address it would be too large for its column or this database server, or PHP has too little memory for it', 'kamra-backup' ),
			'restore_extension_left_off'   => __( 'Plugin or theme left switched off after the restore', 'kamra-backup' ),
			'restore_health_unverified'    => __( 'The site could not request itself; plugins and theme switched on unchecked', 'kamra-backup' ),
			'restore_health_failed'        => __( 'The site answers with an error even without the snapshot’s plugins and theme', 'kamra-backup' ),
			'restore_other_table_kept'     => __( 'Table without the site’s prefix kept: one of that name exists in this database', 'kamra-backup' ),
			'restore_table_name_taken'     => __( 'Table of the snapshot not restored: another table of the snapshot gets the same name here', 'kamra-backup' ),
			'restore_db_object_skipped'    => __( 'View or trigger of the snapshot not recreated', 'kamra-backup' ),
			'restore_db_triggers_binlog'   => __( 'Triggers of the snapshot may not be recreated: the database server writes a binary log and its user lacks the SUPER privilege', 'kamra-backup' ),
			'restore_core_php_skipped'     => __( 'PHP file of the snapshot in wp-admin or wp-includes that the installed WordPress core does not have: not restored', 'kamra-backup' ),
			'restore_core_conf_skipped'    => __( 'PHP settings file of the snapshot in wp-admin or wp-includes not restored: it makes PHP load or run other files, or it is not a small regular file', 'kamra-backup' ),
			'restore_root_conf_skipped'    => __( 'PHP settings file of the snapshot in the site’s root directory not restored (the site’s own one stays): it loads a file that does not exist on this server (auto_prepend_file) or it is larger than 16 MiB; set up again in wp-admin what depends on it (such as Wordfence’s firewall)', 'kamra-backup' ),
			'restore_htaccess_line_off'    => __( 'Line of the snapshot’s .htaccess turned off: it loads a file that does not exist on this server (auto_prepend_file); set up again in wp-admin what depends on it (such as Wordfence’s firewall)', 'kamra-backup' ),
			'restore_root_conf_line_off'   => __( 'Line of the site’s own PHP settings file in the root directory (.user.ini, php.ini or .htaccess) turned off: it loads a file that this restore removes or that does not exist on this server (auto_prepend_file); set up again in wp-admin what depends on it (such as Wordfence’s firewall)', 'kamra-backup' ),
			'restore_root_conf_line_on'    => __( 'Line of the site’s own PHP settings file in the root directory (.user.ini, php.ini or .htaccess) turned on again: this restore had turned it off, and the file it loads is there again', 'kamra-backup' ),
		);
		return isset( $labels[ $code ] ) ? $labels[ $code ] : $code;
	}

	public static function date( int $ts ): string {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts );
	}

	/**
	 * The last backup before an automatic update (Backup\PreUpdate), for people.
	 *
	 * @param array<string,mixed> $last
	 */
	public static function pre_update_label( array $last ): string {
		switch ( $last['outcome'] ) {
			case PreUpdate::DONE:
				/* translators: %d: seconds the update waited */
				return sprintf( _n( 'Backed up; the update waited %d second.', 'Backed up; the update waited %d seconds.', (int) $last['waited'], 'kamra-backup' ), (int) $last['waited'] );
			case PreUpdate::COVERED:
				return __( 'Not needed: a backup before an update had just finished.', 'kamra-backup' );
			case PreUpdate::FAILED:
				return __( 'The backup failed; the update went ahead.', 'kamra-backup' );
			case PreUpdate::TIMEOUT:
				return __( 'The backup did not finish in time; the update went ahead, and the backup was stopped so that it does not save a half-updated site.', 'kamra-backup' );
			case PreUpdate::RUNNING:
				return __( 'A backup was already running; the update went ahead without waiting for it.', 'kamra-backup' );
			case PreUpdate::SKIPPED:
				return __( 'The previous wait for a backup was interrupted; the update went ahead without waiting again.', 'kamra-backup' );
			case PreUpdate::PENDING:
				return __( 'Waiting for the backup.', 'kamra-backup' );
			case PreUpdate::NO_TIME:
				return __( 'PHP’s time limit left no time to wait; no backup was asked for and the update went ahead.', 'kamra-backup' );
			default:
				return __( 'The wpKamra service could not be reached or refused the backup; the update went ahead.', 'kamra-backup' );
		}
	}

	public static function when( int $ts ): string {
		if ( $ts <= 0 ) {
			return '—';
		}
		/* translators: %s: time span, e.g. "5 minutes" */
		return sprintf( __( '%s ago', 'kamra-backup' ), human_time_diff( $ts ) ) . ' (' . wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) . ')';
	}

	/**
	 * @return array{last_done:?Job,current:?Job,error:string}
	 */
	public static function overview( Plugin $plugin ): array {
		try {
			if ( $plugin->store_missing() ) {
				// nothing ran yet; reading creates no store (GitLab #1070)
				return array(
					'last_done' => null,
					'current'   => null,
					'error'     => '',
				);
			}
			$jobs = $plugin->jobs();
			return array(
				'last_done' => $jobs->last_with_state( Job::DONE, Job::KIND_BACKUP ),
				'current'   => $jobs->current(),
				'error'     => '',
			);
		} catch ( \Throwable $e ) {
			return array(
				'last_done' => null,
				'current'   => null,
				'error'     => $e->getMessage(),
			);
		}
	}
}
