<?php
/**
 * Site Health test: the connection and the age of the last backup.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Admin;

use KamraBackup\Plugin;

/**
 * Site Health integration.
 */
final class SiteHealth {

	const GOOD_AGE        = 2 * 86400;
	const RECOMMENDED_AGE = 7 * 86400;

	/** @var Plugin */
	private $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * @param array<string,mixed> $tests
	 * @return array<string,mixed>
	 */
	public function register( $tests ) {
		$tests['direct']['kamra_backup_backup'] = array(
			'label' => __( 'Kamra Backup', 'kamra-backup' ),
			'test'  => array( $this, 'test' ),
		);
		return $tests;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function test(): array {
		$r = array(
			'label'       => __( 'Backups are taken by the wpKamra service', 'kamra-backup' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Backups', 'kamra-backup' ),
				'color' => 'blue',
			),
			'description' => '',
			'actions'     => '<p><a href="' . esc_url( Admin::url( Admin::SLUG ) ) . '">' . esc_html__( 'View backups', 'kamra-backup' ) . '</a></p>',
			'test'        => 'kamra_backup_backup',
		);
		if ( $this->plugin->store_blocked() || ! $this->plugin->state_ok() ) {
			$r['status']      = 'critical';
			$r['label']       = __( 'Kamra Backup cannot take backups', 'kamra-backup' );
			$r['description'] = '<p>' . esc_html__( 'The PHP extension pdo_sqlite or the plugin’s state directory is missing. See the notice in wp-admin.', 'kamra-backup' ) . '</p>';
			return $r;
		}
		if ( ! $this->plugin->pairing()->is_paired() ) {
			$r['status']      = 'recommended';
			$r['label']       = __( 'The site is not connected to wpKamra', 'kamra-backup' );
			$r['description'] = '<p>' . esc_html__( 'Connect the site with a connect key to start backups.', 'kamra-backup' ) . '</p>';
			$r['actions']     = '<p><a href="' . esc_url( Admin::url( Admin::SLUG_SETS ) ) . '">' . esc_html__( 'Connect', 'kamra-backup' ) . '</a></p>';
			return $r;
		}
		// a file store backs up but cannot restore (GitLab #120)
		$note = $this->plugin->restores_unavailable() ? '<p>' . esc_html( $this->plugin->restores_unavailable_message() ) . '</p>' : '';
		$o    = Status::overview( $this->plugin );
		$last = $o['last_done'];
		$age  = null === $last ? PHP_INT_MAX : time() - $last->finished_at();
		if ( $age <= self::GOOD_AGE ) {
			/* translators: %s: time span */
			$r['description'] = '<p>' . esc_html( sprintf( __( 'The last backup finished %s ago.', 'kamra-backup' ), human_time_diff( $last->finished_at() ) ) ) . '</p>' . $note;
			return $r;
		}
		$r['status']      = $age <= self::RECOMMENDED_AGE ? 'recommended' : 'critical';
		$r['label']       = __( 'The last backup is old', 'kamra-backup' );
		$r['description'] = '<p>' . esc_html(
			null === $last
				? __( 'No backup has completed on this site yet.', 'kamra-backup' )
				/* translators: %s: time span */
				: sprintf( __( 'The last backup finished %s ago.', 'kamra-backup' ), human_time_diff( $last->finished_at() ) )
		) . '</p>' . $note;
		return $r;
	}
}
