<?php
/**
 * Site Health tests: the connection and the age of the last backup; and for a
 * connected site, whether the service gets its backups started (GitLab #122).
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
	/** Seconds without a question of a site that asks every few minutes: worth a look, and no backup today. */
	const ASKED_LATE = 6 * 3600;
	const ASKED_GONE = 86400;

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
		if ( null !== $this->plugin->asking()->state() ) {
			$tests['direct']['kamra_backup_reach'] = array(
				'label' => __( 'The service can reach this site, or the site can ask', 'kamra-backup' ),
				'test'  => array( $this, 'reach' ),
			);
		}
		return $tests;
	}

	/**
	 * Whether the service calls this site, or the site asks it (PollState).
	 *
	 * @return array<string,mixed>
	 */
	public function reach(): array {
		$asking = $this->plugin->asking();
		$state  = $asking->state();
		$now    = time();
		$s      = null === $state ? array() : $state->read();
		$link   = '<p><a href="' . esc_url( Admin::url( Admin::SLUG_SETS ) ) . '">' . esc_html__( 'Kamra Backup settings', 'kamra-backup' ) . '</a></p>';
		$result = static function ( string $status, string $label, string $text ) use ( $link ): array {
			return array(
				'label'       => $label,
				'status'      => $status,
				'badge'       => array(
					'label' => __( 'Backups', 'kamra-backup' ),
					'color' => 'blue',
				),
				'description' => '<p>' . esc_html( $text ) . '</p>',
				'actions'     => 'good' === $status ? '' : $link,
				'test'        => 'kamra_backup_reach',
			);
		};
		if ( null === $state || ! $state->polls() ) {
			if ( null !== $state && $state->silent( $now ) ) {
				return $result(
					'recommended',
					__( 'The wpKamra service has not called this site for more than a day', 'kamra-backup' ),
					$asking->off()
						? __( 'This site is set never to ask the service for work. If the service cannot reach it, it gets no backups.', 'kamra-backup' )
						: __( 'The site asks the service once a day whether that is right. If the service cannot reach the site, the site asks for its backups itself from then on.', 'kamra-backup' )
				);
			}
			return $result( 'good', __( 'The wpKamra service calls this site for its backups', 'kamra-backup' ), __( 'The service starts the backups and restores by calling this site.', 'kamra-backup' ) );
		}
		if ( $asking->off() ) {
			return $result( 'critical', __( 'This site gets no backups', 'kamra-backup' ), __( 'The service does not call this site, and the site is set never to ask the service for work.', 'kamra-backup' ) );
		}
		if ( $now - $s['asked_at'] > self::ASKED_LATE || $s['failures'] > 0 ) {
			return $result(
				$now - $s['asked_at'] > self::ASKED_GONE ? 'critical' : 'recommended',
				__( 'This site does not get through to the wpKamra service', 'kamra-backup' ),
				( $s['failures'] > 0
					? __( 'The site asks the service for its backups itself, and the service did not answer the last time.', 'kamra-backup' )
					: __( 'The site asks the service for its backups itself, but has not done so for hours. It can only ask when somebody visits it or its scheduled tasks run.', 'kamra-backup' ) )
				/* translators: %s: a command, "wp kamra-backup work" */
				. ' ' . sprintf( __( 'Let a system cron job run “%s” every five minutes.', 'kamra-backup' ), 'wp kamra-backup work' )
			);
		}
		if ( '' !== $s['copy'] ) {
			return $result( 'recommended', __( 'Two copies of this site ask the wpKamra service for work', 'kamra-backup' ), __( 'Only one of them is backed up. The settings of Kamra Backup say which one, and what to do with the other.', 'kamra-backup' ) );
		}
		return $result( 'good', __( 'This site asks the wpKamra service for its backups', 'kamra-backup' ), __( 'The service does not call this site. The site asks it for work every few minutes, and the service answers.', 'kamra-backup' ) );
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
