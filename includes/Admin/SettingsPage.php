<?php
/**
 * Kamra Backup → Settings: the connection (status, connect form, disconnect) and
 * the backup options through the Settings API (form-table).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Admin;

use KamraBackup\Config;
use KamraBackup\Plugin;
use KamraBackup\State\Pairing;

/**
 * Settings screen.
 */
final class SettingsPage {

	const GROUP = 'kamra-backup';

	/** @var Plugin */
	private $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	public function register_settings(): void {
		register_setting(
			self::GROUP,
			Plugin::OPT_SETTINGS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => array(),
				'show_in_rest'      => false,
			)
		);
		add_settings_section( 'kamra_backup_backup', __( 'What is backed up', 'kamra-backup' ), array( $this, 'section_intro' ), Admin::SLUG_SETS );
		add_settings_field( 'kamra_backup_excludes', __( 'Excluded paths', 'kamra-backup' ), array( $this, 'field_excludes' ), Admin::SLUG_SETS, 'kamra_backup_backup', array( 'label_for' => 'kamra_backup_excludes' ) );
		add_settings_field( 'kamra_backup_other_tables', __( 'Other database tables', 'kamra-backup' ), array( $this, 'field_other_tables' ), Admin::SLUG_SETS, 'kamra_backup_backup' );
		add_settings_section( 'kamra_backup_updates', __( 'Automatic updates', 'kamra-backup' ), array( $this, 'section_updates' ), Admin::SLUG_SETS );
		add_settings_field( 'kamra_backup_pre_update', __( 'Backup before updates', 'kamra-backup' ), array( $this, 'field_pre_update' ), Admin::SLUG_SETS, 'kamra_backup_updates' );
	}

	/**
	 * @param mixed $in
	 * @return array{excludes:string,other_tables:bool,pre_update:bool}
	 */
	public function sanitize( $in ): array {
		$in    = is_array( $in ) ? $in : array();
		$lines = preg_split( '/\R/', isset( $in['excludes'] ) ? (string) $in['excludes'] : '' );
		$keep  = array();
		foreach ( false === $lines ? array() : $lines as $l ) {
			$l = trim( sanitize_text_field( $l ), " \t/" );
			if ( '' !== $l && false === strpos( $l, '..' ) ) {
				$keep[] = $l;
			}
		}
		return array(
			'excludes'     => implode( "\n", array_slice( array_unique( $keep ), 0, 200 ) ),
			'other_tables' => ! empty( $in['other_tables'] ),
			'pre_update'   => ! empty( $in['pre_update'] ),
		);
	}

	public function section_intro(): void {
		echo '<p>' . esc_html__( 'All files of the WordPress installation and its database tables are backed up, except caches and other backup plugins’ archives.', 'kamra-backup' ) . '</p>';
	}

	public function field_excludes(): void {
		$s = $this->plugin->settings();
		echo '<textarea name="' . esc_attr( Plugin::OPT_SETTINGS ) . '[excludes]" id="kamra_backup_excludes" rows="6" cols="60" class="large-text code">' . esc_textarea( $s['excludes'] ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'One path per line, relative to the WordPress directory, for example wp-content/uploads/videos. Always excluded:', 'kamra-backup' ) . ' <code>' . esc_html( implode( ', ', Config::defaults()['excludes'] ) ) . '</code></p>';
	}

	public function field_other_tables(): void {
		global $wpdb;
		$s = $this->plugin->settings();
		echo '<fieldset><legend class="screen-reader-text"><span>' . esc_html__( 'Other database tables', 'kamra-backup' ) . '</span></legend><label for="kamra_backup_other_tables">';
		echo '<input type="checkbox" id="kamra_backup_other_tables" name="' . esc_attr( Plugin::OPT_SETTINGS ) . '[other_tables]" value="1" ' . checked( $s['other_tables'], true, false ) . ' /> ';
		/* translators: %s: table prefix, e.g. wp_ */
		echo esc_html( sprintf( __( 'Also back up tables that do not start with %s', 'kamra-backup' ), $wpdb->base_prefix ) ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Leave this off when several sites share the database: their tables would be backed up, and later restored, together with this site.', 'kamra-backup' ) . '</p></fieldset>';
	}

	public function section_updates(): void {
		echo '<p>' . esc_html__( 'WordPress can update its core, plugins and themes by itself. Kamra Backup can back up the site right before such an update, so you can go back if the update breaks something.', 'kamra-backup' ) . '</p>';
	}

	public function field_pre_update(): void {
		$s    = $this->plugin->settings();
		$wait = (int) $this->plugin->config()->get( 'pre_update_wait' );
		echo '<fieldset><legend class="screen-reader-text"><span>' . esc_html__( 'Backup before updates', 'kamra-backup' ) . '</span></legend><label for="kamra_backup_pre_update">';
		echo '<input type="checkbox" id="kamra_backup_pre_update" name="' . esc_attr( Plugin::OPT_SETTINGS ) . '[pre_update]" value="1" aria-describedby="kamra_backup_pre_update_desc" ' . checked( $s['pre_update'], true, false ) . ' /> ';
		echo esc_html__( 'Back up the site before an automatic core, plugin or theme update', 'kamra-backup' ) . '</label>';
		/* translators: %d: minutes */
		$desc = sprintf( _n( 'The update waits for the backup at most %d minute. It always goes ahead: also when the backup fails, takes longer or the wpKamra service cannot be reached. Updates you start yourself are not affected.', 'The update waits for the backup at most %d minutes. It always goes ahead: also when the backup fails, takes longer or the wpKamra service cannot be reached. Updates you start yourself are not affected.', max( 1, (int) round( $wait / 60 ) ), 'kamra-backup' ), max( 1, (int) round( $wait / 60 ) ) );
		echo '<p class="description" id="kamra_backup_pre_update_desc">' . esc_html( $desc ) . '</p>';
		$last = $this->plugin->pre_update()->last();
		if ( null !== $last ) {
			$what = '' === $last['name'] ? $last['type'] : $last['name'];
			/* translators: 1: when (e.g. "5 minutes ago (…)"), 2: what was updated (a plugin file, a theme or a WordPress version), 3: what happened */
			echo '<p class="description">' . esc_html( sprintf( __( 'Last: %1$s, before the update of %2$s. %3$s', 'kamra-backup' ), Status::when( (int) $last['at'] ), $what, Status::pre_update_label( $last ) ) ) . '</p>';
		}
		echo '</fieldset>';
	}

	public function render(): void {
		if ( ! Admin::allowed() ) {
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Kamra Backup settings', 'kamra-backup' ) . '</h1>';
		Admin::flash_render();
		// options.php files its "Settings saved." under the setting 'general'
		// and prints it by itself only on the screens under Settings; this
		// screen sits under its own menu (GitLab #660).
		settings_errors( 'general' );
		settings_errors( self::GROUP );
		$this->connection();
		echo '<form method="post" action="options.php">';
		settings_fields( self::GROUP );
		do_settings_sections( Admin::SLUG_SETS );
		submit_button();
		echo '</form></div>';
	}

	private function connection(): void {
		echo '<h2>' . esc_html__( 'Connection', 'kamra-backup' ) . '</h2>';
		if ( ! $this->plugin->state_ok() ) {
			echo '<p>' . esc_html__( 'The state directory needs a repair before the site can be connected (see the notice above).', 'kamra-backup' ) . '</p>';
			return;
		}
		$p      = $this->plugin->pairing();
		$paired = $p->is_paired();
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Status', 'kamra-backup' ) . '</th><td>';
		echo $paired ? '<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> ' . esc_html__( 'Connected', 'kamra-backup' ) : '<span class="dashicons dashicons-warning" aria-hidden="true"></span> ' . esc_html__( 'Not connected', 'kamra-backup' );
		echo '</td></tr>';
		if ( $paired ) {
			$rows = array(
				__( 'wpKamra service', 'kamra-backup' ) => $p->server_url(),
				__( 'Site ID', 'kamra-backup' )         => $p->site_id(),
				__( 'Endpoint', 'kamra-backup' )        => (string) get_option( Pairing::OPT_ENDPOINT, '' ),
				__( 'Connected', 'kamra-backup' )       => Status::when( (int) get_option( Pairing::OPT_PAIRED_AT, 0 ) ),
			);
			foreach ( $rows as $label => $value ) {
				echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><code>' . esc_html( $value ) . '</code></td></tr>';
			}
			echo '</tbody></table>';
			Admin::post_form(
				'disconnect',
				static function () {
					echo '<p><button type="submit" class="button button-link-delete">' . esc_html__( 'Disconnect this site', 'kamra-backup' ) . '</button></p>';
				}
			);
			return;
		}
		echo '</tbody></table>';
		if ( $this->plugin->store_blocked() ) {
			// pairing would use up the key on the service and then fail here (GitLab #578)
			echo '<p>' . esc_html__( 'The site cannot be connected while the PHP extension pdo_sqlite is missing (see the notice above).', 'kamra-backup' ) . '</p>';
			return;
		}
		$default = defined( 'KAMRA_BACKUP_SERVER_URL' ) ? (string) KAMRA_BACKUP_SERVER_URL : $p->server_url();
		Admin::post_form(
			'pair',
			static function () use ( $default ) {
				echo '<table class="form-table" role="presentation"><tbody>';
				echo '<tr><th scope="row"><label for="kamra_backup_server_url">' . esc_html__( 'wpKamra service address', 'kamra-backup' ) . '</label></th><td>';
				echo '<input type="url" class="regular-text code" id="kamra_backup_server_url" name="kamra_backup_server_url" value="' . esc_attr( $default ) . '" required placeholder="https://" />';
				echo '<p class="description">' . esc_html__( 'The address your provider gave you, starting with https://.', 'kamra-backup' ) . '</p></td></tr>';
				echo '<tr><th scope="row"><label for="kamra_backup_connect_key">' . esc_html__( 'Connect key', 'kamra-backup' ) . '</label></th><td>';
				echo '<input type="text" class="regular-text code" id="kamra_backup_connect_key" name="kamra_backup_connect_key" value="" required autocomplete="off" spellcheck="false" />';
				echo '<p class="description">' . esc_html__( 'A one-time key from the wpKamra dashboard or your provider’s client area.', 'kamra-backup' ) . '</p></td></tr>';
				echo '</tbody></table>';
				submit_button( __( 'Connect', 'kamra-backup' ), 'primary', 'submit', true );
			}
		);
		$this->restore_existing( $default );
	}

	/**
	 * "Restore an existing site" (WP 2.2): pair this fresh WordPress with a
	 * restore key and bring a backed-up site back onto it.
	 */
	private function restore_existing( string $server ): void {
		if ( is_multisite() ) {
			return; // the restore would replace the whole network (Plugin::restore_existing_site refuses it too)
		}
		echo '<h2 id="kamra-backup-restore-existing">' . esc_html__( 'Restore an existing site', 'kamra-backup' ) . '</h2>';
		if ( $this->plugin->restores_unavailable() ) {
			echo '<p>' . esc_html( $this->plugin->restores_unavailable_message() ) . '</p>'; // GitLab #120
			return;
		}
		echo '<p>' . esc_html__( 'Bring a site that wpKamra backed up back onto this WordPress, for example after moving to a new host. Create a restore key for the snapshot in the wpKamra dashboard, with this site’s address as the target, and paste it here.', 'kamra-backup' ) . '</p>';
		Admin::post_form(
			'restore_existing',
			static function () use ( $server ) {
				echo '<table class="form-table" role="presentation"><tbody>';
				echo '<tr><th scope="row"><label for="kamra_backup_restore_server">' . esc_html__( 'wpKamra service address', 'kamra-backup' ) . '</label></th><td>';
				echo '<input type="url" class="regular-text code" id="kamra_backup_restore_server" name="kamra_backup_server_url" value="' . esc_attr( $server ) . '" required placeholder="https://" /></td></tr>';
				echo '<tr><th scope="row"><label for="kamra_backup_restore_key">' . esc_html__( 'Restore key', 'kamra-backup' ) . '</label></th><td>';
				echo '<input type="text" class="regular-text code" id="kamra_backup_restore_key" name="kamra_backup_restore_key" value="" required autocomplete="off" spellcheck="false" aria-describedby="kamra_backup_restore_key_desc" />';
				echo '<p class="description" id="kamra_backup_restore_key_desc">' . esc_html__( 'It starts with wpkr_ and works once. The key decides how this site is connected: as the backed-up site itself (its old installation is disconnected) or as a copy that counts as a new site.', 'kamra-backup' ) . '</p></td></tr>';
				echo '</tbody></table>';
				echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The restore replaces this WordPress: its posts, pages, users, settings, plugins and themes become the backed-up site’s. You log in with the backed-up site’s username and password afterwards. Before anything is replaced you see which plugins and themes will not run here and choose how WordPress itself is restored.', 'kamra-backup' ) . '</p></div>';
				echo '<p><label><input type="checkbox" name="kamra_backup_confirm" value="1" required /> ' . esc_html__( 'I understand that this WordPress will be replaced.', 'kamra-backup' ) . '</label></p>';
				submit_button( __( 'Restore this site', 'kamra-backup' ), 'secondary', 'submit', false );
			}
		);
	}
}
