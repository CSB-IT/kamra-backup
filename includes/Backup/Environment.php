<?php
/**
 * What the backup needs to know about the site, behind an interface so the
 * phases run without WordPress in tests (WpEnvironment is the real one).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Backup;

/**
 * Site environment.
 */
interface Environment {

	/** ABSPATH without the trailing slash. */
	public function abspath(): string;

	/** WP_CONTENT_DIR without the trailing slash. */
	public function content_dir(): string;

	/**
	 * The wp-config.php WordPress loads from above ABSPATH, or null.
	 */
	public function wp_config_above(): ?string;

	/** The plugin's state directory (never backed up). */
	public function state_dir(): string;

	/**
	 * Directories WordPress uses that may lie outside ABSPATH and the
	 * content directory (plugins, mu-plugins, uploads), by label.
	 *
	 * @return array<string,string>
	 */
	public function other_dirs(): array;

	/**
	 * @return array{host:string,user:string,password:string,name:string,flags?:int,charset?:string}
	 */
	public function db_params(): array;

	/** $wpdb->base_prefix. */
	public function table_prefix(): string;

	/**
	 * Site metadata for the commit (snapshot.SiteMeta fields; the layout is
	 * added by the commit phase).
	 *
	 * @return array<string,mixed>
	 */
	public function site_meta(): array;

	/**
	 * Absolute path of this plugin's own directory (a restore never writes
	 * or deletes below it).
	 */
	public function plugin_dir(): string;

	/**
	 * The running WordPress version.
	 */
	public function wp_version(): string;

	/**
	 * This plugin's basename as WordPress lists it in active_plugins
	 * ("kamra-backup/kamra-backup.php").
	 */
	public function plugin_basename(): string;

	/**
	 * Flush WordPress's object cache (a restore switched the tables under
	 * it; with a persistent cache it would keep serving the previous rows).
	 */
	public function flush_object_cache(): void;

	// -- after a restore onto a fresh WordPress (WP 2.2, Restore\RecoverPhase) --

	/**
	 * Whether this WordPress is a multisite network.
	 */
	public function is_multisite(): bool;

	/**
	 * The id of the main network, whose sitemeta rows list the plugins
	 * active on all its sites; 0 on a single site.
	 */
	public function network_id(): int;

	/**
	 * What a restore onto this WordPress has to know of the multisite
	 * network it is (Restore\FreshNetwork); null on a single site. sites:
	 * all of them, archived and deleted ones too. home: the main site's
	 * address. sunrise: whether wp-config.php lets sunrise.php load.
	 *
	 * @return array{id:int,main_site:int,sites:int,subdomain:bool,domain:string,path:string,home:string,sunrise:bool}|null
	 */
	public function network(): ?array;

	/**
	 * The plugins the network has active on all its sites: file => time;
	 * none on a single site.
	 *
	 * @return array<string,int>
	 */
	public function network_plugins(): array;

	/**
	 * @param array<string,int> $plugins
	 */
	public function set_network_plugins( array $plugins ): void;

	/**
	 * Run WordPress's database upgrade (wp_upgrade()) when the database is
	 * older than the installed core; db_version before and after.
	 *
	 * @return array{from:string,to:string}
	 */
	public function upgrade_database(): array;

	/**
	 * One loopback round: the HTTP status of the front page and of
	 * admin-ajax.php requested from the site to itself (0: no answer, with
	 * the transport error).
	 *
	 * @return array{front:int,admin:int,error:string}
	 */
	public function loopback(): array;

	/**
	 * A WordPress option's value (unserialized), or $fallback.
	 *
	 * @param mixed $fallback
	 * @return mixed
	 */
	public function get_option( string $name, $fallback = false );

	/**
	 * Set a WordPress option (its autoload unchanged).
	 *
	 * @param mixed $value
	 */
	public function set_option( string $name, $value ): void;

	/**
	 * Whether a plugin (its file relative to the plugins directory) or a
	 * theme (its directory name) is installed.
	 */
	public function extension_exists( string $type, string $id ): bool;

	/**
	 * The installed theme to fall back on when the restored one breaks the
	 * site: WordPress's default theme, else the newest "Twenty" theme; ''
	 * when there is none.
	 */
	public function fallback_theme(): string;
}
