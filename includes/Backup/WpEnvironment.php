<?php
/**
 * The Environment of a running WordPress.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Backup;

use KamraBackup\Db\Connection;
use KamraBackup\Db\SqlError;
use KamraBackup\Db\SubsitePlugins;
use KamraBackup\Restore\NetworkAddress;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress environment.
 */
final class WpEnvironment implements Environment {

	/** @var string */
	private $state_dir;

	public function __construct( string $state_dir ) {
		$this->state_dir = $state_dir;
	}

	public function abspath(): string {
		return rtrim( ABSPATH, '/' );
	}

	public function content_dir(): string {
		return rtrim( WP_CONTENT_DIR, '/' );
	}

	/**
	 * wp-load.php loads ../wp-config.php when ABSPATH has none and the parent
	 * is not another WordPress (no wp-settings.php there).
	 */
	public function wp_config_above(): ?string {
		$parent = dirname( $this->abspath() );
		if ( file_exists( ABSPATH . 'wp-config.php' ) || ! @file_exists( $parent . '/wp-config.php' ) || @file_exists( $parent . '/wp-settings.php' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- open_basedir
			return null;
		}
		return $parent . '/wp-config.php';
	}

	public function state_dir(): string {
		return $this->state_dir;
	}

	public function other_dirs(): array {
		$uploads = wp_upload_dir( null, false );
		return array(
			'plugins'    => rtrim( WP_PLUGIN_DIR, '/' ),
			'mu-plugins' => rtrim( WPMU_PLUGIN_DIR, '/' ),
			'uploads'    => isset( $uploads['basedir'] ) ? rtrim( (string) $uploads['basedir'], '/' ) : '',
		);
	}

	public function wp_version(): string {
		global $wp_version;
		return (string) $wp_version;
	}

	public function plugin_basename(): string {
		return plugin_basename( KAMRA_BACKUP_FILE );
	}

	public function plugin_dir(): string {
		return dirname( __DIR__, 2 );
	}

	public function db_params(): array {
		return array(
			'host'     => (string) DB_HOST,
			'user'     => (string) DB_USER,
			'password' => (string) DB_PASSWORD,
			'name'     => (string) DB_NAME,
			'flags'    => defined( 'MYSQL_CLIENT_FLAGS' ) ? (int) MYSQL_CLIENT_FLAGS : 0,
			'charset'  => defined( 'DB_CHARSET' ) ? (string) DB_CHARSET : 'utf8',
		);
	}

	public function table_prefix(): string {
		global $wpdb;
		return (string) $wpdb->base_prefix;
	}

	public function site_meta(): array {
		global $wp_version, $wpdb;
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = array();
		$active  = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$installed = get_plugins();
		if ( is_multisite() ) {
			$active = array_merge( $active, $this->active_on_subsites( array_diff( array_keys( $installed ), $active ) ) );
		}
		foreach ( $installed as $file => $data ) {
			$plugins[] = array(
				'slug'    => false === strpos( $file, '/' ) ? basename( $file, '.php' ) : dirname( $file ),
				'version' => (string) $data['Version'],
				'active'  => in_array( $file, $active, true ),
			);
		}
		$theme   = wp_get_theme();
		$network = is_multisite() ? $this->network_facts() : null;
		return ( null === $network ? array() : array( 'network' => $network ) ) + array(
			'site_url'     => site_url(),
			'home'         => home_url(),
			'wp_version'   => (string) $wp_version,
			'wp_locale'    => get_locale(),
			'db_version'   => (string) get_option( 'db_version' ),
			'php_version'  => PHP_VERSION,
			'charset'      => (string) $wpdb->charset,
			'collation'    => (string) $wpdb->collate,
			'table_prefix' => (string) $wpdb->base_prefix,
			'multisite'    => is_multisite(),
			'active_theme' => array(
				'slug'    => $theme->get_stylesheet(),
				'version' => (string) $theme->get( 'Version' ),
			),
			'plugins'      => $plugins,
		);
	}

	/**
	 * How many sites the backed-up network has and where they are (GitLab
	 * #126). The sites are counted as WordPress counts them (its own number is
	 * renewed twice a day only): without archived, spam and deleted ones. Of
	 * an install with several networks all are counted, as all are backed up.
	 *
	 * main_network and main_site say whether a new network could take it,
	 * main_elsewhere (only where it is so) that the main site is not at the
	 * network's own address, so that no other one can be given to the network
	 * (GitLab #1234).
	 *
	 * @return array{sites:int,subdomain:bool,domain:string,path:string,main_network:int,main_site:int,main_elsewhere?:bool}
	 */
	private function network_facts(): array {
		$net   = get_network( get_main_network_id() );
		$facts = array(
			'sites'        => (int) get_sites(
				array(
					'count'    => true,
					'archived' => 0,
					'spam'     => 0,
					'deleted'  => 0,
				)
			),
			'subdomain'    => is_subdomain_install(),
			'domain'       => $net ? (string) $net->domain : '',
			'path'         => $net ? (string) $net->path : '',
			'main_network' => (int) get_main_network_id(),
			'main_site'    => (int) get_main_site_id( get_main_network_id() ),
		);
		if ( $net && $this->main_elsewhere( $facts['main_site'], $facts['domain'], $facts['path'] ) ) {
			$facts['main_elsewhere'] = true;
		}
		return $facts;
	}

	/** Whether the network's main site is not at its address, with "www." or without, or another site stands there. */
	private function main_elsewhere( int $id, string $domain, string $path ): bool {
		$site = $id > 0 ? get_site( $id ) : null;
		if ( ! $site ) {
			return false; // not known
		}
		$net  = array(
			'domain' => $domain,
			'path'   => $path,
		);
		$main = array(
			'domain' => (string) $site->domain,
			'path'   => (string) $site->path,
		);
		$else = array(
			'fields'       => 'ids',
			'number'       => 1,
			'site__not_in' => array( $id ),
		);
		return ! NetworkAddress::at_home( $main, $net ) || array() !== get_sites( $net + $else );
	}

	/**
	 * The plugin files among $files that only a subsite has active (#1177).
	 * Facts for the snapshot's description: a database error leaves them
	 * unknown and never fails the backup.
	 *
	 * @param string[] $files
	 * @return string[]
	 */
	private function active_on_subsites( array $files ): array {
		if ( ! $files ) {
			return array();
		}
		$db = null;
		try {
			$db = Connection::open( $this->db_params() );
			return SubsitePlugins::active( $db, $this->table_prefix(), $files );
		} catch ( SqlError $e ) {
			return array();
		} finally {
			if ( null !== $db ) {
				$db->close();
			}
		}
	}

	public function flush_object_cache(): void {
		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}
	}

	public function is_multisite(): bool {
		return is_multisite();
	}

	public function network_id(): int {
		return is_multisite() ? (int) get_main_network_id() : 0;
	}

	public function network(): ?array {
		if ( ! is_multisite() ) {
			return null;
		}
		$id  = (int) get_main_network_id();
		$net = get_network( $id );
		return array(
			'id'        => $id,
			'main_site' => (int) get_main_site_id( $id ),
			'sites'     => (int) get_sites( array( 'count' => true ) ),
			'subdomain' => is_subdomain_install(),
			'domain'    => $net ? (string) $net->domain : '',
			'path'      => $net ? (string) $net->path : '',
			'home'      => get_home_url( (int) get_main_site_id( $id ) ),
			'sunrise'   => defined( 'SUNRISE' ),
		);
	}

	public function network_plugins(): array {
		$v = is_multisite() ? get_site_option( 'active_sitewide_plugins', array() ) : array();
		return is_array( $v ) ? $v : array();
	}

	public function set_network_plugins( array $plugins ): void {
		update_site_option( 'active_sitewide_plugins', $plugins );
	}

	public function upgrade_database(): array {
		global $wp_db_version;
		wp_cache_flush(); // the request may hold options read before the restore switched the tables
		$from = (string) get_option( 'db_version' );
		if ( (int) $from !== (int) $wp_db_version ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			wp_upgrade();
			wp_cache_flush();
		}
		return array(
			'from' => $from,
			'to'   => (string) get_option( 'db_version' ),
		);
	}

	public function loopback(): array {
		$out   = array(
			'front' => 0,
			'admin' => 0,
			'error' => '',
		);
		$probe = array( 'kamra_backup_probe' => bin2hex( random_bytes( 6 ) ) ); // past page caches
		$args  = array(
			'timeout'     => 20,
			'redirection' => 0,
			'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own loopback setting (Site Health), not a hook of this plugin
			'headers'     => array( 'Cache-Control' => 'no-cache' ),
		);
		foreach ( array(
			'front' => add_query_arg( $probe, home_url( '/' ) ),
			'admin' => add_query_arg( $probe, admin_url( 'admin-ajax.php' ) ),
		) as $k => $url ) {
			$r = wp_remote_get( $url, $args );
			if ( is_wp_error( $r ) ) {
				$out['error'] = $r->get_error_message();
				continue;
			}
			$out[ $k ] = (int) wp_remote_retrieve_response_code( $r );
		}
		return $out;
	}

	public function get_option( string $name, $fallback = false ) {
		return get_option( $name, $fallback );
	}

	public function set_option( string $name, $value ): void {
		update_option( $name, $value );
	}

	public function extension_exists( string $type, string $id ): bool {
		if ( 'plugin' === $type ) {
			return 0 === validate_file( $id ) && '.php' === substr( $id, -4 ) && is_file( WP_PLUGIN_DIR . '/' . $id );
		}
		return 0 === validate_file( $id ) && wp_get_theme( $id )->exists();
	}

	public function fallback_theme(): string {
		$default = defined( 'WP_DEFAULT_THEME' ) ? (string) WP_DEFAULT_THEME : '';
		if ( '' !== $default && wp_get_theme( $default )->exists() ) {
			return $default;
		}
		$twenty = array();
		foreach ( array_keys( wp_get_themes() ) as $slug ) {
			if ( 0 === strpos( (string) $slug, 'twenty' ) ) {
				$twenty[] = (string) $slug;
			}
		}
		rsort( $twenty ); // twentytwentyfive before twentytwentyfour: newest first by name is close enough
		return $twenty ? $twenty[0] : '';
	}
}
