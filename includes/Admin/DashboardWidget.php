<?php
/**
 * The dashboard widget: last backup, the latest run (a backup or a restore)
 * and "Back up now".
 *
 * @package KamraBackup
 */

namespace KamraBackup\Admin;

use KamraBackup\Job\Job;
use KamraBackup\Plugin;

/**
 * Dashboard widget.
 */
final class DashboardWidget {

	/** @var Plugin */
	private $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	public function register(): void {
		if ( Admin::allowed() ) {
			wp_add_dashboard_widget( 'kamra_backup_status', __( 'Kamra Backup', 'kamra-backup' ), array( $this, 'render' ) );
		}
	}

	public function render(): void {
		$o    = Status::overview( $this->plugin );
		$last = $o['last_done'];
		echo '<p><span class="dashicons dashicons-backup" aria-hidden="true"></span> ';
		echo esc_html__( 'Last successful backup:', 'kamra-backup' ) . ' <strong>' . esc_html( null === $last ? __( 'None yet', 'kamra-backup' ) : Status::when( $last->finished_at() ) ) . '</strong></p>';
		$cur     = $o['current']; // a backup or a restore (GitLab #656)
		$restore = null !== $cur && Job::KIND_RESTORE === $cur->kind();
		if ( null !== $cur && Job::RUNNING === $cur->state() ) {
			echo '<p>' . esc_html( ( $restore ? __( 'Restoring:', 'kamra-backup' ) : __( 'Running now:', 'kamra-backup' ) ) . ' ' . Status::phase_label( $cur->phase() ) ) . '</p>';
		} elseif ( null !== $cur && Job::FAILED === $cur->state() ) {
			$why = Status::error_label( $cur->error_code() );
			$msg = $restore
				/* translators: %s: reason, e.g. "not enough free disk space for the restore" */
				? sprintf( __( 'The latest restore failed: %s.', 'kamra-backup' ), $why )
				/* translators: %s: reason, e.g. "storage quota exceeded" */
				: sprintf( __( 'The latest backup failed: %s.', 'kamra-backup' ), $why );
			echo '<p><span class="dashicons dashicons-warning" aria-hidden="true"></span> ' . esc_html( $msg ) . '</p>';
		}
		if ( $this->plugin->state_ok() && ! $this->plugin->pairing()->is_paired() ) {
			echo '<p>' . esc_html__( 'This site is not connected to wpKamra yet.', 'kamra-backup' ) . '</p>';
		}
		echo '<p><a class="button" href="' . esc_url( Admin::url( Admin::SLUG ) ) . '">' . esc_html__( 'All backups', 'kamra-backup' ) . '</a></p>';
		if ( $this->plugin->state_ok() && $this->plugin->pairing()->is_paired() ) {
			Admin::backup_now_button();
		}
	}
}
