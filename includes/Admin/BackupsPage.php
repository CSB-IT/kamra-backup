<?php
/**
 * Kamra Backup → Backups: the last backup, the run in progress, the history of
 * runs (backups and restores), and a run's details.
 *
 * The site has no protocol call yet to list the snapshots the service keeps
 * (only the staging listing used by restores); the snapshots and their
 * restore points are in the wpKamra dashboard.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Admin;

use KamraBackup\Job\Job;
use KamraBackup\Plugin;

/**
 * Backups screen.
 */
final class BackupsPage {

	/** @var Plugin */
	private $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	public function render(): void {
		if ( ! Admin::allowed() ) {
			return;
		}
		$run = isset( $_GET['run'] ) ? sanitize_text_field( wp_unslash( $_GET['run'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view
		echo '<div class="wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Backups', 'kamra-backup' ) . '</h1>';
		echo '<hr class="wp-header-end" />';
		Admin::flash_render();
		if ( '' !== $run ) {
			$this->details( $run );
		} else {
			$this->overview();
		}
		echo '</div>';
	}

	private function overview(): void {
		$o = Status::overview( $this->plugin );
		if ( '' !== $o['error'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The local backup state cannot be read.', 'kamra-backup' ) . '</p></div>';
		} elseif ( $this->plugin->state_ok() && ! $this->plugin->pairing()->is_paired() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This site is not connected to wpKamra yet.', 'kamra-backup' ) . ' <a href="' . esc_url( Admin::url( Admin::SLUG_SETS ) ) . '">' . esc_html__( 'Connect it in the settings.', 'kamra-backup' ) . '</a></p></div>';
		}
		Admin::postbox(
			__( 'Status', 'kamra-backup' ),
			function () use ( $o ) {
				echo '<table class="form-table" role="presentation"><tbody>';
				$last = $o['last_done'];
				$this->row( __( 'Last successful backup', 'kamra-backup' ), null === $last ? __( 'None yet', 'kamra-backup' ) : Status::when( $last->finished_at() ) );
				$cur = $o['current'];
				if ( null !== $cur ) {
					$text = Status::kind_label( $cur->kind() ) . ': ' . Status::state_label( $cur->state() ); // a backup or a restore (GitLab #656)
					if ( Job::RUNNING === $cur->state() ) {
						$text .= ': ' . Status::phase_label( $cur->phase() );
					} elseif ( Job::FAILED === $cur->state() ) {
						$text .= ' (' . Status::error_label( $cur->error_code() ) . ')';
					}
					$this->row( __( 'Latest run', 'kamra-backup' ), $text . ' — ' . Status::when( $cur->updated() ) );
				}
				echo '</tbody></table>';
				echo '<p class="description">' . esc_html__( 'Backups run on the schedule of your wpKamra plan. The snapshots kept by the service are on the Restore screen and in the wpKamra dashboard.', 'kamra-backup' ) . '</p>';
				if ( '' === $o['error'] && $this->plugin->state_ok() && $this->plugin->pairing()->is_paired() ) {
					Admin::backup_now_button();
				}
			}
		);

		echo '<h2>' . esc_html__( 'Backup and restore runs', 'kamra-backup' ) . '</h2>';
		$table = new RunsTable( '' === $o['error'] ? $this->safe_jobs() : null );
		$table->prepare_items();
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( Admin::SLUG ) . '" />';
		$table->display();
		echo '</form>';
	}

	private function details( string $id ): void {
		$jobs = $this->safe_jobs();
		$job  = null === $jobs ? null : $jobs->get( $id );
		echo '<p><a href="' . esc_url( Admin::url( Admin::SLUG ) ) . '">' . esc_html__( '← All runs', 'kamra-backup' ) . '</a></p>';
		if ( null === $job ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'This run is not known.', 'kamra-backup' ) . '</p></div>';
			return;
		}
		Admin::postbox(
			sprintf( /* translators: %s: run id */ __( 'Run %s', 'kamra-backup' ), $job->id() ),
			function () use ( $job ) {
				echo '<table class="form-table" role="presentation"><tbody>';
				$this->row( __( 'Type', 'kamra-backup' ), Status::kind_label( $job->kind() ) );
				$this->row( __( 'Status', 'kamra-backup' ), Status::state_label( $job->state() ) . ( Job::RUNNING === $job->state() ? ': ' . Status::phase_label( $job->phase() ) : '' ) );
				$this->row( __( 'Started', 'kamra-backup' ), Status::when( $job->created() ) );
				if ( $job->is_finished() ) {
					$this->row( __( 'Finished', 'kamra-backup' ), Status::when( $job->finished_at() ) );
				}
				if ( Job::FAILED === $job->state() ) {
					$this->row( __( 'Error', 'kamra-backup' ), Status::error_label( $job->error_code() ) );
					$this->row( __( 'Technical detail', 'kamra-backup' ), $job->error_code() . ': ' . $job->error_message() );
				}
				if ( Job::KIND_RESTORE === $job->kind() ) {
					$this->row( __( 'Files downloaded', 'kamra-backup' ), number_format_i18n( $job->counter( 'restore_files_downloaded' ) ) . ' (' . size_format( $job->counter( 'restore_bytes_downloaded' ) ) . ')' );
					$this->row( __( 'Files written back', 'kamra-backup' ), number_format_i18n( $job->counter( 'restore_files_written' ) ) );
					$this->row( __( 'Deleted files', 'kamra-backup' ), number_format_i18n( $job->counter( 'restore_deleted' ) ) );
					/* translators: %s: number of tables */
					$imported = sprintf( __( '%s imported', 'kamra-backup' ), number_format_i18n( $job->counter( 'restore_tables_imported' ) ) );
					$this->row( __( 'Database tables', 'kamra-backup' ), $imported );
				} else {
					$this->row( __( 'Files scanned', 'kamra-backup' ), number_format_i18n( $job->counter( 'scan_entries' ) ) . ' (' . size_format( $job->counter( 'scan_bytes' ) ) . ')' );
					$this->row( __( 'New or changed files', 'kamra-backup' ), number_format_i18n( $job->counter( 'scan_new' ) + $job->counter( 'scan_changed' ) ) );
					$this->row( __( 'Files uploaded', 'kamra-backup' ), number_format_i18n( $job->counter( 'upload_files' ) ) . ' (' . size_format( $job->counter( 'upload_bytes' ) ) . ')' );
					$this->row( __( 'Deleted files', 'kamra-backup' ), number_format_i18n( $job->counter( 'delta_deletes' ) ) );
					$this->row( __( 'Database tables', 'kamra-backup' ), sprintf( /* translators: 1: tables dumped, 2: tables unchanged */ __( '%1$s dumped, %2$s unchanged', 'kamra-backup' ), number_format_i18n( $job->counter( 'db_tables' ) ), number_format_i18n( $job->counter( 'db_tables_unchanged' ) ) ) );
					$this->row( __( 'Database rows', 'kamra-backup' ), number_format_i18n( $job->counter( 'db_rows' ) ) );
				}
				echo '</tbody></table>';
			}
		);

		$warnings = $job->warnings();
		echo '<h2>' . esc_html( sprintf( /* translators: %s: number of warnings */ __( 'Warnings (%s)', 'kamra-backup' ), number_format_i18n( $job->counter( 'warnings' ) ) ) ) . '</h2>';
		if ( ! $warnings ) {
			echo '<p>' . esc_html__( 'No warnings.', 'kamra-backup' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Code', 'kamra-backup' ) . '</th><th scope="col">' . esc_html__( 'Path or table', 'kamra-backup' ) . '</th><th scope="col">' . esc_html__( 'Detail', 'kamra-backup' ) . '</th></tr></thead><tbody>';
		foreach ( $warnings as $w ) {
			echo '<tr><td>' . esc_html( Status::warning_label( $w['code'] ) ) . ' <code>' . esc_html( $w['code'] ) . '</code></td><td>' . esc_html( $w['path'] ) . '</td><td>' . esc_html( $w['detail'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private function row( string $label, string $value ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
	}

	private function safe_jobs(): ?\KamraBackup\Store\Jobs {
		try {
			return $this->plugin->jobs();
		} catch ( \Throwable $e ) {
			return null;
		}
	}
}
