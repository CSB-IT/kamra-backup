<?php
/**
 * The site environment while WordPress core is being switched and
 * WordPress cannot start (GitLab #1180): what the tick that began the
 * switch knew about the site, read from the stand-in's record
 * (StandIn::RECORD). Only what the core step uses; everything else needs
 * WordPress and throws.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use LogicException;
use KamraBackup\Backup\Environment;

defined( 'ABSPATH' ) || exit;

/**
 * Recorded environment.
 */
final class RecordedEnv implements Environment {

	/** @var array<string,mixed> record()'s array */
	private $r;
	/** @var string */
	private $state_dir;

	/**
	 * @param array<string,mixed> $record
	 */
	public function __construct( array $record, string $state_dir ) {
		$this->r         = $record;
		$this->state_dir = $state_dir;
	}

	/**
	 * What the core step needs of $env later.
	 *
	 * @return array<string,mixed>
	 */
	public static function record( Environment $env ): array {
		return array(
			'abspath'         => $env->abspath(),
			'content_dir'     => $env->content_dir(),
			'wp_config_above' => $env->wp_config_above(),
			'other_dirs'      => $env->other_dirs(),
			'plugin_dir'      => $env->plugin_dir(),
			'plugin_basename' => $env->plugin_basename(),
			'wp_version'      => $env->wp_version(),
		);
	}

	public function abspath(): string {
		return (string) $this->r['abspath'];
	}

	public function content_dir(): string {
		return (string) $this->r['content_dir'];
	}

	public function wp_config_above(): ?string {
		return isset( $this->r['wp_config_above'] ) ? (string) $this->r['wp_config_above'] : null;
	}

	public function state_dir(): string {
		return $this->state_dir;
	}

	public function other_dirs(): array {
		return array_map( 'strval', (array) $this->r['other_dirs'] );
	}

	public function plugin_dir(): string {
		return (string) $this->r['plugin_dir'];
	}

	public function plugin_basename(): string {
		return (string) $this->r['plugin_basename'];
	}

	public function wp_version(): string {
		return (string) $this->r['wp_version'];
	}

	public function db_params(): array {
		throw self::needs_wordpress();
	}

	public function table_prefix(): string {
		throw self::needs_wordpress();
	}

	public function site_meta(): array {
		throw self::needs_wordpress();
	}

	public function flush_object_cache(): void {
		throw self::needs_wordpress();
	}

	public function is_multisite(): bool {
		throw self::needs_wordpress();
	}

	public function network_id(): int {
		throw self::needs_wordpress();
	}

	public function network(): ?array {
		throw self::needs_wordpress();
	}

	public function network_plugins(): array {
		throw self::needs_wordpress();
	}

	public function set_network_plugins( array $plugins ): void {
		throw self::needs_wordpress();
	}

	public function upgrade_database(): array {
		throw self::needs_wordpress();
	}

	public function loopback(): array {
		throw self::needs_wordpress();
	}

	public function get_option( string $name, $fallback = false ) {
		throw self::needs_wordpress();
	}

	public function set_option( string $name, $value ): void {
		throw self::needs_wordpress();
	}

	public function extension_exists( string $type, string $id ): bool {
		throw self::needs_wordpress();
	}

	public function fallback_theme(): string {
		throw self::needs_wordpress();
	}

	private static function needs_wordpress(): LogicException {
		return new LogicException( 'not available while WordPress core is switched' );
	}
}
