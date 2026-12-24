<?php
/**
 * The snapshot's site facts as restore/info gives them (Wire\Responses'
 * snapshot meta): its table prefix, versions, addresses, the paths it
 * excluded, whether it is a multisite network, its theme and active
 * plugins. Decoded once from the job's run block, where the excluded paths
 * are kept as base64.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use KamraBackup\Job\Job;

/**
 * A snapshot's site facts.
 */
final class SnapshotFacts {

	/** @var string */
	public $table_prefix = '';
	/** @var string */
	public $wp_version = '';
	/** @var string */
	public $php_version = '';
	/** @var string */
	public $db_version = '';
	/** @var string */
	public $site_url = '';
	/** @var string */
	public $home = '';
	/** @var string[] paths of the files area the snapshot excluded */
	public $excludes = array();
	/** @var bool */
	public $multisite = false;
	/** @var string */
	public $theme = '';
	/** @var string[] */
	public $active_plugins = array();

	/**
	 * The facts of a decoded restore/info for the job's run block.
	 *
	 * @param array<string,mixed> $meta decoded RestoreInfo snapshot
	 * @return array<string,mixed>
	 */
	public static function to_run( array $meta ): array {
		$meta['excludes'] = array_map( 'base64_encode', $meta['excludes'] );
		return $meta;
	}

	/**
	 * The job's facts (to_run); empty ones when the run block has none.
	 */
	public static function of( Job $job ): self {
		$m             = (array) $job->run( 'snapshot', array() );
		$m['excludes'] = array_map( 'base64_decode', isset( $m['excludes'] ) ? (array) $m['excludes'] : array() );
		return self::from_array( $m );
	}

	/**
	 * Facts from a decoded snapshot meta (missing ones empty).
	 *
	 * @param array<string,mixed> $m
	 */
	public static function from_array( array $m ): self {
		$f                 = new self();
		$f->table_prefix   = isset( $m['table_prefix'] ) ? (string) $m['table_prefix'] : '';
		$f->wp_version     = isset( $m['wp_version'] ) ? (string) $m['wp_version'] : '';
		$f->php_version    = isset( $m['php_version'] ) ? (string) $m['php_version'] : '';
		$f->db_version     = isset( $m['db_version'] ) ? (string) $m['db_version'] : '';
		$f->site_url       = isset( $m['site_url'] ) ? (string) $m['site_url'] : '';
		$f->home           = isset( $m['home'] ) ? (string) $m['home'] : '';
		$f->excludes       = isset( $m['excludes'] ) ? array_map( 'strval', (array) $m['excludes'] ) : array();
		$f->multisite      = ! empty( $m['multisite'] );
		$f->theme          = isset( $m['theme'] ) ? (string) $m['theme'] : '';
		$f->active_plugins = isset( $m['active_plugins'] ) ? array_map( 'strval', (array) $m['active_plugins'] ) : array();
		return $f;
	}
}
