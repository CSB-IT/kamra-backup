<?php
/**
 * wp-admin integration (DESIGN.md §1): the top-level "Kamra Backup" menu with
 * Backups and Settings, the form actions, the admin notices and the
 * dashboard widget. WordPress markup and classes only. On a multisite
 * network the menu is in the Network Admin (GitLab #126), which runs as the
 * main site; the form actions, the widget and Site Health are the main
 * site's, as the Network Admin has none of them.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Admin;

use KamraBackup\Plugin;
use KamraBackup\State\StateDir;
use KamraBackup\State\UnreachableSite;
use KamraBackup\Store\Kv;
use KamraBackup\Wire;
use KamraBackup\Wire\Ids;
use KamraBackup\Wire\Text;

/**
 * Admin hooks and actions.
 */
final class Admin {

	const SLUG      = 'kamra-backup';
	const SLUG_SETS = 'kamra-backup-settings';

	const SLUG_RESTORE = 'kamra-backup-restore';

	/** The action of a form, and its nonce, is this prefix and the action's name (ACTIONS). */
	const ACTION_PREFIX = 'kamra_backup_';

	/**
	 * The form actions (admin-post.php), by name: the screen that shows the
	 * outcome's notice, and how a failure is worded. Each is registered as
	 * admin_post_<ACTION_PREFIX><name> (register()); a form posts it with
	 * post_form(), which prints the nonce and the action field from the
	 * name; dispatch() checks the capability and the nonce once, runs the
	 * handler (the method of this class of the same name: it returns the
	 * notice, or throws), flashes the notice and returns to the screen.
	 */
	const ACTIONS = array(
		'pair'             => array( self::SLUG_SETS, self::FAILED_AS_IS ),
		'pair_unchecked'   => array( self::SLUG_SETS, self::FAILED_AS_IS ),
		'disconnect'       => array( self::SLUG_SETS, self::FAILED_STATE ),
		'repair'           => array( self::SLUG_SETS, self::FAILED_NO_PLACE ),
		'backup_now'       => array( self::SLUG, self::FAILED_BACKUP ),
		'restore'          => array( self::SLUG_RESTORE, self::FAILED_RESTORE ),
		'restore_existing' => array( self::ONCE_PAIRED, self::FAILED_AS_IS ),
		'fresh_decide'     => array( self::SLUG_RESTORE, self::FAILED_AS_IS ),
		'fresh_restart'    => array( self::SLUG_RESTORE, self::FAILED_RESTORE ),
		'archive'          => array( self::SLUG_RESTORE, self::FAILED_ARCHIVE ),
	);

	/** The screen of ACTIONS: Restore once the site is paired, else Settings (GitLab #661). */
	const ONCE_PAIRED = '';

	/** How a failure of ACTIONS is worded (failure()). */
	const FAILED_AS_IS    = 'as_is';    // the exception's message, written for the administrator
	const FAILED_BACKUP   = 'backup';   // the backup could not be requested, and why
	const FAILED_RESTORE  = 'restore';  // the restore could not be requested, and why; a scope the protocol refuses
	const FAILED_STATE    = 'state';    // the state directory is not usable
	const FAILED_NO_PLACE = 'no_place'; // no place for a new state directory
	const FAILED_ARCHIVE  = 'archive';  // the package or download could not be requested, and why

	/** @var Plugin */
	private $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * The capability every Kamra Backup screen and action needs. A backup
	 * and a restore cover the whole installation (all sites' tables under
	 * the base prefix, every file, wp-config.php), so on a multisite
	 * network only a super admin may pair, back up or restore (GitLab
	 * #532), never a subsite's administrator.
	 */
	public static function cap(): string {
		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}

	/**
	 * Whether the current user may use Kamra Backup on this site: the
	 * capability, on a site the plugin works on (Plugin::site_supported).
	 */
	public static function allowed(): bool {
		return Plugin::site_supported() && current_user_can( self::cap() );
	}

	public function register(): void {
		if ( ! Plugin::site_supported() ) {
			// another site of a multisite network: no screens or actions
			// (GitLab #532), only the way to them
			if ( is_main_network() ) {
				add_action( 'admin_notices', array( $this, 'subsite_notice' ) );
			}
			return;
		}
		$settings = new SettingsPage( $this->plugin );
		$restore  = new RestorePage( $this->plugin );
		add_action(
			is_multisite() ? 'network_admin_menu' : 'admin_menu',
			function () use ( $settings, $restore ) {
				$backups = new BackupsPage( $this->plugin );
				add_menu_page( __( 'Kamra Backup', 'kamra-backup' ), __( 'Kamra Backup', 'kamra-backup' ), self::cap(), self::SLUG, array( $backups, 'render' ), 'dashicons-backup', 81 );
				add_submenu_page( self::SLUG, __( 'Backups', 'kamra-backup' ), __( 'Backups', 'kamra-backup' ), self::cap(), self::SLUG, array( $backups, 'render' ) );
				add_submenu_page( self::SLUG, __( 'Restore', 'kamra-backup' ), __( 'Restore', 'kamra-backup' ), self::cap(), self::SLUG_RESTORE, array( $restore, 'render' ) );
				add_submenu_page( self::SLUG, __( 'Kamra Backup settings', 'kamra-backup' ), __( 'Settings', 'kamra-backup' ), self::cap(), self::SLUG_SETS, array( $settings, 'render' ) );
			}
		);
		add_action( 'admin_init', array( $settings, 'register_settings' ) );
		// options.php saves the Settings API group with manage_options unless
		// told otherwise; on a network that would let the main site's
		// administrator change what is backed up (GitLab #532).
		add_filter( 'option_page_capability_' . SettingsPage::GROUP, array( self::class, 'cap' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		$links = 'plugin_action_links_' . plugin_basename( $this->plugin->file() );
		if ( is_multisite() ) {
			add_action( 'network_admin_notices', array( $this, 'notices' ) );
			add_action( 'admin_menu', array( $this, 'redirect_to_network' ) );
			add_filter( 'network_admin_' . $links, array( $this, 'action_links' ) );
		}
		add_filter( $links, array( $this, 'action_links' ) );
		add_action( 'wp_dashboard_setup', array( new DashboardWidget( $this->plugin ), 'register' ) );
		foreach ( array_keys( self::ACTIONS ) as $name ) {
			add_action(
				'admin_post_' . self::ACTION_PREFIX . $name,
				function () use ( $name ) {
					$this->dispatch( $name );
				}
			);
		}
		add_action( 'admin_enqueue_scripts', array( $restore, 'enqueue' ) );
	}

	/**
	 * The plugin's own link in its row of the Plugins screen, for those who
	 * can follow it: a network's main site has administrators who cannot.
	 *
	 * @param string[] $links
	 * @return string[]
	 */
	public function action_links( $links ) {
		if ( ! is_multisite() || self::allowed() ) {
			array_unshift( $links, '<a href="' . esc_url( self::url( self::SLUG_SETS ) ) . '">' . esc_html__( 'Settings', 'kamra-backup' ) . '</a>' );
		}
		return $links;
	}

	/**
	 * The address of a screen: in the Network Admin on a network.
	 */
	public static function url( string $slug, array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => $slug ), $args ), is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) );
	}

	/**
	 * A screen's address in the main site's admin, where a network's screens
	 * were up to 1.3 (a bookmark, and in the Network Admin itself the
	 * command palette of WordPress 7, which builds a menu entry's address
	 * that way): on to the Network Admin. Without the capability WordPress's
	 * own refusal follows, as the page is not registered there. On
	 * admin_menu, which runs in a site's admin only and before WordPress
	 * looks the page up (what it does then differs between versions).
	 */
	public function redirect_to_network(): void {
		global $pagenow;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a redirect between read-only views
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'admin.php' !== $pagenow || ! in_array( $page, array( self::SLUG, self::SLUG_RESTORE, self::SLUG_SETS ), true ) || ! self::allowed() ) {
			return;
		}
		$args = array();
		foreach ( array( 'run', 'snapshot', 'time', 'wp', 'cursor' ) as $k ) {
			if ( isset( $_GET[ $k ] ) && is_string( $_GET[ $k ] ) ) {
				$args[ $k ] = rawurlencode( sanitize_text_field( wp_unslash( $_GET[ $k ] ) ) );
			}
		}
		// phpcs:enable
		wp_safe_redirect( self::url( $page, $args ) );
		exit;
	}

	/**
	 * On a subsite that has the plugin active for itself (from before 1.4,
	 * whose Network header ended that): where it works, for those who may
	 * use it there; on the Dashboard and the Plugins screen only.
	 */
	public function subsite_notice(): void {
		$screen = get_current_screen();
		$mine   = plugin_basename( $this->plugin->file() );
		if ( null === $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) || ! current_user_can( self::cap() ) || is_plugin_active_for_network( $mine ) ) {
			return;
		}
		if ( in_array( $mine, (array) get_blog_option( get_main_site_id(), 'active_plugins', array() ), true ) ) {
			$url  = self::url( self::SLUG );
			$link = __( 'Open Kamra Backup in the Network Admin', 'kamra-backup' );
		} else {
			$url  = network_admin_url( 'plugins.php' );
			$link = __( 'Activate it for the network in the Network Admin', 'kamra-backup' );
		}
		echo '<div class="notice notice-info"><p>' . esc_html__( 'Kamra Backup works for the whole network, not for one site: it does nothing here and can be deactivated on this site.', 'kamra-backup' ) . ' <a href="' . esc_url( $url ) . '">' . esc_html( $link ) . '</a></p></div>';
	}

	/**
	 * Problems that block backups, on every admin page (for administrators).
	 */
	public function notices(): void {
		if ( ! self::allowed() ) {
			return;
		}
		if ( $this->plugin->store_blocked() ) {
			// a SQLite store pdo_sqlite cannot open any more; without one the
			// plugin keeps its state in files (GitLab #120)
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Kamra Backup cannot run: the PHP extension pdo_sqlite is missing. Ask your host to enable it.', 'kamra-backup' ) . '</p></div>';
		}
		$status = $this->plugin->state_status();
		if ( StateDir::OK === $status ) {
			return;
		}
		if ( StateDir::NONE === $status ) {
			$msg = __( 'Kamra Backup could not create its private state directory. Make the uploads directory writable, then repair.', 'kamra-backup' );
		} elseif ( StateDir::UNWRITABLE === $status ) {
			$msg = __( 'The Kamra Backup state directory is not writable. Backups are stopped until it is fixed or repaired.', 'kamra-backup' );
		} else {
			$msg = __( 'The Kamra Backup state directory is missing. Backups are stopped. Repairing creates a new one; the site then has to be connected again.', 'kamra-backup' );
		}
		echo '<div class="notice notice-error"><p>' . esc_html( $msg ) . '</p>';
		self::post_form(
			'repair',
			static function () {
				echo '<p>';
				submit_button( __( 'Repair', 'kamra-backup' ), 'secondary', 'submit', false );
				echo '</p>';
			}
		);
		echo '</div>';
	}

	/**
	 * A form that posts the action $name (ACTIONS) to admin-post.php: its
	 * nonce and action fields, then what $body prints.
	 *
	 * @param callable():void $body
	 */
	public static function post_form( string $name, callable $body ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::ACTION_PREFIX . $name );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_PREFIX . $name ) . '" />';
		$body();
		echo '</form>';
	}

	/**
	 * A postbox (WordPress's own box markup, not sortable) titled $title,
	 * around what $body prints.
	 *
	 * @param callable():void $body
	 */
	public static function postbox( string $title, callable $body ): void {
		echo '<div class="metabox-holder"><div class="postbox"><div class="postbox-header"><h2 class="hndle is-non-sortable">' . esc_html( $title ) . '</h2></div><div class="inside">';
		$body();
		echo '</div></div></div>';
	}

	/**
	 * One-time result message of the last form action.
	 */
	public static function flash_render(): void {
		$key = 'kamra_backup_flash_' . get_current_user_id();
		$msg = get_transient( $key );
		if ( ! is_array( $msg ) || empty( $msg['text'] ) ) {
			return;
		}
		delete_transient( $key );
		$type = in_array( $msg['type'], array( 'success', 'error', 'warning', 'info' ), true ) ? $msg['type'] : 'info';
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( (string) $msg['text'] ) . '</p></div>';
	}

	private static function flash( string $type, string $text ): void {
		set_transient(
			'kamra_backup_flash_' . get_current_user_id(),
			array(
				'type' => $type,
				'text' => $text,
			),
			120
		);
	}

	/**
	 * Run the form action $name (ACTIONS): the capability and the nonce,
	 * then its handler; the notice it returns, or its failure worded as
	 * ACTIONS says, is flashed, and the request returns to the action's
	 * screen (or where the notice says).
	 */
	private function dispatch( string $name ): void {
		if ( ! self::allowed() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'kamra-backup' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION_PREFIX . $name );
		list( $screen, $failed ) = self::ACTIONS[ $name ];
		try {
			$notice = $this->{$name}();
		} catch ( \RuntimeException $e ) {
			$notice = array( 'error', self::failure( $failed, $e ) );
		} catch ( \InvalidArgumentException $e ) {
			if ( self::FAILED_RESTORE !== $failed ) {
				throw $e;
			}
			$notice = array( 'error', __( 'Check the selection: the table names and paths must be exact, without wildcards, and “Selected tables and folders” needs at least one.', 'kamra-backup' ) );
		}
		self::flash( $notice[0], $notice[1] );
		wp_safe_redirect( $notice[2] ?? self::url( $this->screen( $screen ) ) );
		exit;
	}

	/**
	 * The screen of ACTIONS for the request's end.
	 */
	private function screen( string $screen ): string {
		if ( self::ONCE_PAIRED !== $screen ) {
			return $screen;
		}
		return $this->plugin->state_ok() && $this->plugin->pairing()->is_paired() ? self::SLUG_RESTORE : self::SLUG_SETS;
	}

	/**
	 * The notice of a failed action ($how: ACTIONS' FAILED_*).
	 */
	private static function failure( string $how, \RuntimeException $e ): string {
		switch ( $how ) {
			case self::FAILED_BACKUP:
				return __( 'The backup could not be requested:', 'kamra-backup' ) . ' ' . $e->getMessage();
			case self::FAILED_RESTORE:
				return __( 'The restore could not be requested:', 'kamra-backup' ) . ' ' . $e->getMessage();
			case self::FAILED_ARCHIVE:
				return __( 'The download could not be requested:', 'kamra-backup' ) . ' ' . $e->getMessage();
			case self::FAILED_STATE:
				return __( 'The state directory is not usable; repair it first.', 'kamra-backup' );
			case self::FAILED_NO_PLACE:
				return __( 'No writable place was found for the state directory.', 'kamra-backup' );
			default:
				return $e->getMessage();
		}
	}

	// -- the handlers of ACTIONS: the notice (type, text and, to go elsewhere
	// than the action's screen, the URL), or an exception; the nonce was
	// verified by dispatch()

	/**
	 * Connect the site with a connect key (Settings).
	 *
	 * @return string[]
	 */
	private function pair(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in dispatch()
		$server = isset( $_POST['kamra_backup_server_url'] ) ? esc_url_raw( wp_unslash( $_POST['kamra_backup_server_url'] ), array( 'https', 'http' ) ) : '';
		$key    = isset( $_POST['kamra_backup_connect_key'] ) ? sanitize_text_field( wp_unslash( $_POST['kamra_backup_connect_key'] ) ) : '';
		// phpcs:enable
		try {
			$this->plugin->pair( $server, $key );
		} catch ( UnreachableSite $e ) {
			$this->plugin->pairing()->offer( $server, $key ); // Settings shows the button for pair_unchecked()
			throw $e;
		}
		return array( 'success', __( 'The site is connected to wpKamra.', 'kamra-backup' ) );
	}

	/**
	 * Connect the site that the service could not reach, without the check of
	 * its address (Settings, after a refused pair(); GitLab #122).
	 *
	 * @return string[]
	 */
	private function pair_unchecked(): array {
		$o = $this->plugin->state_ok() ? $this->plugin->pairing()->offered() : null;
		if ( null === $o ) {
			return array( 'error', __( 'Too much time has passed. Enter the connect key again.', 'kamra-backup' ) );
		}
		$this->plugin->pair( $o['server'], $o['key'], true );
		return array( 'success', __( 'The site is connected to wpKamra without a check of its address. It asks the service for work every few minutes.', 'kamra-backup' ) );
	}

	/**
	 * @return string[]
	 */
	private function disconnect(): array {
		$told = $this->plugin->disconnect();
		if ( ! $told['paired'] ) {
			return array( 'success', __( 'The site is disconnected. Backups already on the wpKamra service are kept.', 'kamra-backup' ) );
		}
		if ( $told['service'] ) {
			return array( 'success', __( 'The site is disconnected, also on the wpKamra service, where it no longer counts against the account’s sites. Backups already on the service are kept.', 'kamra-backup' ) );
		}
		if ( '' === $told['reason'] ) {
			// a service that is not known to take the disconnect (before
			// 1.1.0): what 1.0 said, and what is left to do
			return array( 'warning', __( 'The site is disconnected. Backups already on the wpKamra service are kept. Disconnect the site in the wpKamra dashboard too, so that it no longer counts against the account’s sites.', 'kamra-backup' ) );
		}
		/* translators: %s: technical reason, e.g. "disconnect: unsigned answer (HTTP 502)" */
		return array( 'warning', sprintf( __( 'The site is disconnected here, but the wpKamra service could not be told (%s). Disconnect the site in the wpKamra dashboard too, so that it no longer counts against the account’s sites. Backups already on the service are kept.', 'kamra-backup' ), $told['reason'] ) );
	}

	/**
	 * @return string[]
	 */
	private function repair(): array {
		if ( $this->plugin->repair_state() ) {
			return array( 'success', __( 'A new state directory was created. Connect the site again. Its earlier connection stays on the wpKamra service: disconnect it in the wpKamra dashboard, so that the site does not count twice against the account’s sites.', 'kamra-backup' ) );
		}
		return array( 'success', __( 'A new state directory was created. Connect the site again.', 'kamra-backup' ) );
	}

	/**
	 * "Back up now": ask the service for a backup. No time is promised: the
	 * backup may wait behind a running one, or for the service to fetch the
	 * large files from the site's server first (server access, GitLab
	 * #941), which the service says since 1.1.2 (#949).
	 *
	 * @return string[]
	 */
	private function backup_now(): array {
		if ( $this->plugin->request_backup()['after_pull'] ) {
			return array( 'success', __( 'The backup is queued. The wpKamra service first fetches the large files from this site’s server; then the backup starts and appears in the list of runs.', 'kamra-backup' ) );
		}
		return array( 'success', __( 'The backup is queued. Once it starts, it appears in the list of runs.', 'kamra-backup' ) );
	}

	/**
	 * Ask the service to restore a snapshot into this site.
	 *
	 * @return string[]
	 */
	private function restore(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in dispatch()
		$snapshot = isset( $_POST['kamra_backup_snapshot'] ) ? sanitize_text_field( wp_unslash( $_POST['kamra_backup_snapshot'] ) ) : '';
		$kind     = isset( $_POST['kamra_backup_scope'] ) ? sanitize_key( wp_unslash( $_POST['kamra_backup_scope'] ) ) : '';
		// one name per line, through sanitize_textarea_field() (GitLab #1019);
		// Wire\Scope::check then validates each name exactly. A list the
		// sanitizer changed in anything but the whitespace around it is
		// refused below, never restored as other names (GitLab #1020).
		$tables = isset( $_POST['kamra_backup_tables'] ) ? sanitize_textarea_field( wp_unslash( $_POST['kamra_backup_tables'] ) ) : '';
		$paths  = isset( $_POST['kamra_backup_paths'] ) ? sanitize_textarea_field( wp_unslash( $_POST['kamra_backup_paths'] ) ) : '';
		$exact  = ( ! isset( $_POST['kamra_backup_tables'] ) || wp_slash( self::between_dots( sanitize_textarea_field( '.' . wp_unslash( $_POST['kamra_backup_tables'] ) . '.' ) ) ) === $_POST['kamra_backup_tables'] )
			&& ( ! isset( $_POST['kamra_backup_paths'] ) || wp_slash( self::between_dots( sanitize_textarea_field( '.' . wp_unslash( $_POST['kamra_backup_paths'] ) . '.' ) ) ) === $_POST['kamra_backup_paths'] );
		$sure   = ! empty( $_POST['kamra_backup_confirm'] );
		$site   = isset( $_POST['kamra_backup_subsite'] ) ? sanitize_text_field( wp_unslash( $_POST['kamra_backup_subsite'] ) ) : '';
		$core   = ! empty( $_POST['kamra_backup_allow_core'] );
		// phpcs:enable
		$lines = static function ( string $v ): array {
			$out = array();
			foreach ( (array) preg_split( '/\r\n|\n|\r/', $v ) as $l ) {
				$l = trim( trim( (string) $l, " \t" ), '/' );
				if ( '' !== $l ) {
					$out[ $l ] = true;
				}
			}
			return array_map( 'strval', array_keys( $out ) );
		};
		$scope = array( 'kind' => $kind );
		if ( Wire::SCOPE_SELECTED === $kind ) {
			$scope['tables'] = $lines( $tables );
			$scope['paths']  = $lines( $paths );
		}
		if ( ! $sure ) {
			return array( 'error', __( 'Confirm that the site will be overwritten.', 'kamra-backup' ), self::url( self::SLUG_RESTORE, array( 'snapshot' => $snapshot ) ) );
		}
		if ( Wire::SCOPE_SELECTED === $kind && ! $exact ) {
			return array( 'error', __( 'A table name or path in the selection contains “<”, a percent sign followed by two hexadecimal digits (such as %20) or an invalid character, so it cannot be selected here. Select the folder that holds it, or restore the whole database or everything instead.', 'kamra-backup' ), self::url( self::SLUG_RESTORE, array( 'snapshot' => $snapshot ) ) );
		}
		if ( RestorePage::SUBSITE === $kind ) {
			$scope = $this->plugin->choose_subsite( $site, $snapshot )['scope'];
		} elseif ( '' !== $site ) {
			// a site was chosen but not "One site of the network": never more than what was meant
			return array( 'error', __( 'You chose a site of the network, but not “One site of the network” under “What to restore”. Nothing was started. Choose “One site of the network”, or no site.', 'kamra-backup' ), self::url( self::SLUG_RESTORE, array( 'snapshot' => $snapshot ) ) );
		}
		if ( $this->plugin->fresh()->routes( $snapshot ) ) {
			// the snapshot this fresh site is being restored from: only a
			// restore of an existing site adapts the tables and addresses
			$this->plugin->fresh()->start();
			return array( 'info', __( 'This is the snapshot this site is being restored from, so it is restored as an existing site: everything, with the addresses and table prefix adapted. The restore is queued.', 'kamra-backup' ) );
		}
		$this->plugin->restores()->request( $snapshot, $scope, $core );
		return array( 'info', __( 'The restore is queued.', 'kamra-backup' ) );
	}

	/**
	 * Ask the service for a site package or a raw download of a snapshot
	 * (GitLab #124); its link is kept for the next view of the Restore
	 * screen, which shows it once (DownloadBox).
	 *
	 * @return string[]
	 */
	private function archive(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in dispatch()
		$snapshot = isset( $_POST['kamra_backup_snapshot'] ) ? sanitize_text_field( wp_unslash( $_POST['kamra_backup_snapshot'] ) ) : '';
		$kind     = isset( $_POST['kamra_backup_archive_kind'] ) ? sanitize_key( wp_unslash( $_POST['kamra_backup_archive_kind'] ) ) : '';
		$format   = isset( $_POST['kamra_backup_archive_format'] ) ? sanitize_text_field( wp_unslash( $_POST['kamra_backup_archive_format'] ) ) : '';
		$restorer = ! empty( $_POST['kamra_backup_archive_restorer'] );
		// sanitize_textarea_field(), not sanitize_text_field(), which always
		// collapses runs of spaces in a file name (GitLab #1019; the former
		// only when it removed a %XX code, which is refused anyway); the
		// service then checks the path exactly (store.ParseDownloadPath). A
		// path the sanitizer changed in anything but the whitespace around
		// it is refused below, never downloaded as another part (#1020).
		$path  = isset( $_POST['kamra_backup_archive_path'] ) ? sanitize_textarea_field( wp_unslash( $_POST['kamra_backup_archive_path'] ) ) : '';
		$exact = ! isset( $_POST['kamra_backup_archive_path'] ) || wp_slash( self::between_dots( sanitize_textarea_field( '.' . wp_unslash( $_POST['kamra_backup_archive_path'] ) . '.' ) ) ) === $_POST['kamra_backup_archive_path'];
		// phpcs:enable
		$path = trim( trim( $path ), '/' );
		$back = self::url( self::SLUG_RESTORE, array( 'snapshot' => $snapshot ) ) . '#' . DownloadBox::ANCHOR;
		// a path that is not UTF-8 cannot go into the request's JSON (Json::encode
		// throws, which WordPress shows as a critical error); only a crafted
		// request sends one, as the form's page is UTF-8 (GitLab #884)
		if ( ! Ids::is_run_id( $snapshot ) || ! in_array( $kind, Wire::ARCHIVE_KINDS, true ) || ! in_array( $format, Wire::ARCHIVE_FORMATS, true ) || ! Text::is_utf8( $path ) ) {
			return array( 'error', __( 'Choose what to download and its format.', 'kamra-backup' ), $back );
		}
		$package = Wire::ARCHIVE_PACKAGE === $kind;
		if ( ! $package && ! $exact ) {
			return array( 'error', __( 'The part of the snapshot contains “<”, a percent sign followed by two hexadecimal digits (such as %20) or an invalid character, so it cannot be downloaded by itself. Download the folder that holds it or the whole snapshot instead.', 'kamra-backup' ), $back );
		}
		if ( strlen( $path ) > Wire::MAX_PATH_BYTES ) {
			return array( 'error', __( 'The part of the snapshot is too long.', 'kamra-backup' ), $back );
		}
		$issued = $this->plugin->request_archive( $snapshot, $kind, $format, $package && $restorer, $package ? '' : $path );
		DownloadBox::keep( new Kv( $this->plugin->store() ), $issued );
		return array( 'success', __( 'The service is building the archive.', 'kamra-backup' ) );
	}

	/**
	 * A posted text that was sanitized between two dots, without the dots.
	 * sanitize_textarea_field() trims; the dots keep the whitespace around
	 * the text, so the result, slashed again, is the posted value exactly
	 * unless the sanitizer changed a name: removed a tag or a %XX code (and
	 * then collapsed runs of spaces), escaped a lone "<" and the characters
	 * after it, or emptied text that is not UTF-8 (GitLab #1020).
	 */
	private static function between_dots( string $sanitized ): string {
		return (string) substr( $sanitized, 1, -1 );
	}

	/**
	 * "Restore an existing site" (WP 2.2): pair with the restore key and ask
	 * for the restore. A failure returns to Settings unless the site was
	 * paired (ONCE_PAIRED).
	 *
	 * @return string[]
	 */
	private function restore_existing(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in dispatch()
		$server = isset( $_POST['kamra_backup_server_url'] ) ? esc_url_raw( wp_unslash( $_POST['kamra_backup_server_url'] ), array( 'https', 'http' ) ) : '';
		$key    = isset( $_POST['kamra_backup_restore_key'] ) ? sanitize_text_field( wp_unslash( $_POST['kamra_backup_restore_key'] ) ) : '';
		$sure   = ! empty( $_POST['kamra_backup_confirm'] );
		// phpcs:enable
		if ( ! $sure ) {
			return array( 'error', __( 'Confirm that this WordPress will be replaced.', 'kamra-backup' ), self::url( self::SLUG_SETS ) );
		}
		$this->plugin->restore_existing_site( $server, $key );
		return array( 'info', __( 'The site is connected and the restore is queued. The service prepares the snapshot; then you choose how WordPress itself is restored.', 'kamra-backup' ) );
	}

	/**
	 * The administrator's choice of the core mode for a waiting fresh restore.
	 *
	 * @return string[]
	 */
	private function fresh_decide(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in dispatch()
		$core   = isset( $_POST['kamra_backup_core'] ) ? sanitize_key( wp_unslash( $_POST['kamra_backup_core'] ) ) : '';
		$sure   = ! empty( $_POST['kamra_backup_confirm'] );
		$others = ! empty( $_POST['kamra_backup_other_tables'] );
		// phpcs:enable
		if ( ! $sure ) {
			return array( 'error', __( 'Confirm that this WordPress will be replaced.', 'kamra-backup' ) );
		}
		$this->plugin->fresh()->decide( $core, $others );
		return array( 'info', __( 'The restore continues.', 'kamra-backup' ) );
	}

	/**
	 * Start the recorded fresh restore again (after it failed or timed out).
	 *
	 * @return string[]
	 */
	private function fresh_restart(): array {
		$this->plugin->fresh()->start();
		return array( 'info', __( 'The restore is queued.', 'kamra-backup' ) );
	}

	/**
	 * A "Back up now" form button (Backups screen, dashboard widget); the
	 * answer is shown on the Backups screen.
	 */
	public static function backup_now_button(): void {
		self::post_form(
			'backup_now',
			static function () {
				submit_button( __( 'Back up now', 'kamra-backup' ), 'primary', 'submit', false );
			}
		);
	}
}
