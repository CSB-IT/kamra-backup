<?php
/**
 * Kamra Backup → Settings: the connection (status, connect form, disconnect) and
 * the backup options through the Settings API (form-table).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Admin;

use KamraBackup\Backup\WpEnvironment;
use KamraBackup\Config;
use KamraBackup\Plugin;
use KamraBackup\Restore\FreshFlow;
use KamraBackup\State\Pairing;
use KamraBackup\Wire;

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
		add_settings_section( 'kamra_backup_asking', __( 'Asking for work', 'kamra-backup' ), array( $this, 'section_asking' ), Admin::SLUG_SETS );
		add_settings_field( 'kamra_backup_never_ask', __( 'Questions to the service', 'kamra-backup' ), array( $this, 'field_never_ask' ), Admin::SLUG_SETS, 'kamra_backup_asking' );
	}

	/**
	 * @param mixed $in
	 * @return array{excludes:string,other_tables:bool,pre_update:bool,never_ask:bool}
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
			'never_ask'    => ! empty( $in['never_ask'] ),
		);
	}

	public function section_intro(): void {
		echo '<p>' . esc_html__( 'All files of the WordPress installation and its database tables are backed up, except caches and other backup plugins’ archives.', 'kamra-backup' ) . '</p>';
	}

	public function field_excludes(): void {
		$s = $this->plugin->settings();
		echo '<textarea name="' . esc_attr( Plugin::OPT_SETTINGS ) . '[excludes]" id="kamra_backup_excludes" rows="6" cols="60" class="large-text code">' . esc_textarea( $s['excludes'] ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'One path per line, relative to the WordPress directory, for example wp-content/uploads/videos. Always excluded:', 'kamra-backup' ) . ' <code>' . esc_html( implode( ', ', Config::defaults( Plugin::content_path() )['excludes'] ) ) . '</code></p>';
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

	public function section_asking(): void {
		echo '<p>' . esc_html__( 'The wpKamra service starts the backups and restores by calling this site. When it cannot reach the site, the site asks the service every few minutes whether there is work. A site that the service reaches asks only when the service tells it to, or after 26 hours without a call, once a day. No content of the site is sent with the question.', 'kamra-backup' ) . '</p>';
	}

	public function field_never_ask(): void {
		$s = $this->plugin->settings();
		echo '<fieldset><legend class="screen-reader-text"><span>' . esc_html__( 'Questions to the service', 'kamra-backup' ) . '</span></legend><label for="kamra_backup_never_ask">';
		echo '<input type="checkbox" id="kamra_backup_never_ask" name="' . esc_attr( Plugin::OPT_SETTINGS ) . '[never_ask]" value="1" aria-describedby="kamra_backup_never_ask_desc" ' . checked( $s['never_ask'], true, false ) . ' /> ';
		echo esc_html__( 'Never ask the service for work', 'kamra-backup' ) . '</label>';
		echo '<p class="description" id="kamra_backup_never_ask_desc">' . esc_html__( 'A site that the service cannot reach then gets no backups and no restores.', 'kamra-backup' ) . '</p></fieldset>';
	}

	/**
	 * How backups are started: by the service, or by this site, which asks
	 * for them (GitLab #122), and what an administrator may have to do then.
	 */
	private function started_by(): void {
		$state = $this->plugin->asking()->state();
		if ( null === $state ) {
			return;
		}
		$s = $state->read();
		echo '<tr><th scope="row">' . esc_html__( 'How backups are started', 'kamra-backup' ) . '</th><td>';
		if ( ! $state->polls() ) {
			echo esc_html__( 'The wpKamra service calls this site.', 'kamra-backup' ) . '</td></tr>';
			return;
		}
		echo esc_html__( 'This site asks the wpKamra service for work every few minutes. The service does not call it.', 'kamra-backup' );
		if ( $s['asked_at'] > 0 ) {
			$via = array(
				Wire::WORK_VIA_CRON     => 'WP-Cron',
				Wire::WORK_VIA_LOOPBACK => __( 'a request of the site to itself', 'kamra-backup' ),
				Wire::WORK_VIA_CLI      => 'WP-CLI',
			);
			/* translators: 1: when (e.g. "5 minutes ago (…)"), 2: what started it: "WP-Cron", "WP-CLI" or "a request of the site to itself" */
			$last = isset( $via[ $s['via'] ] ) ? sprintf( __( 'Asked last: %1$s, started by %2$s.', 'kamra-backup' ), Status::when( $s['asked_at'] ), $via[ $s['via'] ] )
				/* translators: %s: when (e.g. "5 minutes ago (…)") */
				: sprintf( __( 'Asked last: %s.', 'kamra-backup' ), Status::when( $s['asked_at'] ) );
			echo '<p class="description">' . esc_html( $last ) . '</p>';
		}
		if ( $s['unverified'] ) {
			echo '<p class="description">' . esc_html__( 'The address of the site is not verified: the service has not reached it yet.', 'kamra-backup' ) . '</p>';
		}
		if ( $this->plugin->asking()->off() ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'This site is set never to ask the service for work (below), so it gets no backups.', 'kamra-backup' ) . '</p></div>';
		} else {
			/* translators: %s: a command, "wp kamra-backup work" */
			echo '<p class="description">' . esc_html( sprintf( __( 'Backups depend on visits to the site. If it has few, let a system cron job run “%s” every five minutes.', 'kamra-backup' ), 'wp kamra-backup work' ) ) . '</p>';
		}
		if ( Wire::COPY_DRIVEN === $s['copy'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Two copies of this site ask the service for work. The backups are taken from this one. Deactivate the plugin on the other copy. Do not disconnect or delete it there: both copies use the same connection, so this site would be disconnected too.', 'kamra-backup' ) . '</p></div>';
		} elseif ( Wire::COPY_OTHER === $s['copy'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Two copies of this site ask the service for work, and the backups are taken from the other one. When the other copy has not asked for a day, this one takes its place.', 'kamra-backup' ) . '</p></div>';
		}
		echo '</td></tr>';
	}

	/**
	 * After a connection that the service refused because it could not reach
	 * the site: connect it without the check.
	 */
	private function offer(): void {
		if ( null === $this->plugin->pairing()->offered() ) {
			return;
		}
		echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The service cannot reach this site. The site can ask the service for work instead, every few minutes. Backups then depend on visits or a cron job.', 'kamra-backup' ) . '</p>';
		Admin::post_form(
			'pair_unchecked',
			static function () {
				echo '<p><button type="submit" class="button">' . esc_html__( 'Connect without a check of the address', 'kamra-backup' ) . '</button></p>';
			}
		);
		echo '</div>';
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
		// the Network Admin has no options.php: the main site's saves the
		// form, and returns to the address the form was on
		echo '<form method="post" action="' . ( is_multisite() ? esc_url( admin_url( 'options.php' ) ) : 'options.php' ) . '">';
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
		if ( is_multisite() ) {
			echo '<p class="description">' . esc_html__( 'The connection is for the whole network: all of its sites are backed up together, as one site.', 'kamra-backup' ) . '</p>';
		}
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
			$this->started_by();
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
		$this->offer();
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
		echo '<h2 id="kamra-backup-restore-existing">' . esc_html__( 'Restore an existing site', 'kamra-backup' ) . '</h2>';
		if ( $this->plugin->restores_unavailable() ) {
			echo '<p>' . esc_html( $this->plugin->restores_unavailable_message() ) . '</p>'; // GitLab #120
			return;
		}
		if ( is_multisite() ) {
			// asked again before the key is used (Plugin::restore_existing_site)
			$problem = FreshFlow::problem( new WpEnvironment( $this->plugin->state_dir() ) );
			if ( '' !== $problem ) {
				echo '<p>' . esc_html( $problem ) . '</p>';
				return;
			}
			echo '<p>' . esc_html__( 'Bring a multisite network that wpKamra backed up, with all its sites, back onto this new network, for example after moving to a new host. Create a restore key for the snapshot in the wpKamra dashboard, with this network’s address as the target, and paste it here. The sites of both networks must be addressed alike: subdomains or folders.', 'kamra-backup' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Bring a site that wpKamra backed up back onto this WordPress, for example after moving to a new host. Create a restore key for the snapshot in the wpKamra dashboard, with this site’s address as the target, and paste it here.', 'kamra-backup' ) . '</p>';
			echo '<p>' . esc_html__( 'To bring back a multisite network, make this WordPress a network first: deactivate all plugins, set the network up under Tools → Network Setup, with subdomains or folders as the backed-up one has, then activate Kamra Backup again and enter the key.', 'kamra-backup' ) . '</p>';
		}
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
