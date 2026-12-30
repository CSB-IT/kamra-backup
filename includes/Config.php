<?php
/**
 * Tunables with the defaults of PLAN §0/§5.1. The plugin bootstrap passes
 * them through the `kamra_backup_config` filter; tests construct them directly.
 *
 * @package KamraBackup
 */

namespace KamraBackup;

/**
 * Immutable tunables.
 */
final class Config {

	/** What is never backed up of the content directory: caches and other backup plugins' archives. */
	const CONTENT_EXCLUDES = array(
		'cache',
		'upgrade',
		'upgrade-temp-backup',
		'updraft',
		'ai1wm-backups',
		'backups-dup-pro',
		'backups-dup-lite',
		'wpvivid_backup',
		'backup-db',
		'et-cache',
		'litespeed',
	);

	/** @var array<string,mixed> */
	private $v;

	/**
	 * @param array<string,mixed> $overrides known keys only
	 */
	public function __construct( array $overrides = array() ) {
		$defaults = self::defaults();
		$this->v  = array_merge( $defaults, array_intersect_key( $overrides, $defaults ) );
	}

	/**
	 * @param string $content the content directory's path in the files area (GitLab #1298)
	 * @return array<string,mixed>
	 */
	public static function defaults( string $content = 'wp-content' ): array {
		$excludes = array();
		foreach ( self::CONTENT_EXCLUDES as $name ) {
			$excludes[] = $content . '/' . $name;
		}
		return array(
			// Longest wall-clock step; the server's budget is used when smaller.
			'tick_budget'       => (float) Wire::MAX_TICK_BUDGET,
			// Upload chunk size of resumable sessions, and pack content target.
			'chunk_size'        => Wire::MAX_CHUNK_BYTES,
			// Files up to this size travel in packs.
			'pack_max_file'     => 1024 * 1024,
			// Entries per delta request (the server allows 5,000).
			'delta_batch'       => 1000,
			// Scan: checkpoint every N entries.
			'scan_commit'       => 2000,
			// Hash read buffer.
			'hash_buffer'       => 1024 * 1024,
			// Rolling audit: minimum bytes re-hashed per run; the budget grows
			// with the time since the last audit so that every file is
			// re-hashed at least every audit_period seconds.
			'audit_min_bytes'   => 32 * 1024 * 1024,
			'audit_period'      => 7 * 86400,
			// Database: chunk target (PK ranges are cut at this size and an
			// open last range splits at twice it), INSERT statement cap, bytes
			// per SELECT batch, PK-less tables up to this size are one file.
			'db_chunk_bytes'    => 1024 * 1024,
			'db_stmt_bytes'     => 1024 * 1024,
			'db_batch_bytes'    => 2 * 1024 * 1024,
			'db_single_max'     => 64 * 1024 * 1024,
			// Finished chunk files are uploaded once this many bytes wait.
			'db_flush_bytes'    => 8 * 1024 * 1024,
			// UPDATE_TIME skip of unchanged tables, with a full dump at least
			// every db_full_interval seconds.
			'db_skip_unchanged' => true,
			'db_full_interval'  => 7 * 86400,
			// Tables without the WordPress prefix are left out unless enabled.
			'db_other_tables'   => false,
			// Backup before automatic updates (Settings, Backup\PreUpdate):
			// the longest wait for it, in seconds, before the update goes
			// ahead anyway (short: hosts kill long requests, #466).
			'pre_update_wait'   => 120,
			// Paths relative to the files area that are never backed up.
			'excludes'          => $excludes,
		);
	}

	/**
	 * @return mixed
	 */
	public function get( string $k ) {
		return $this->v[ $k ];
	}

	public function int( string $k ): int {
		return (int) $this->v[ $k ];
	}

	public function bool( string $k ): bool {
		return (bool) $this->v[ $k ];
	}

	/**
	 * @return string[]
	 */
	public function excludes(): array {
		$out = array();
		foreach ( (array) $this->v['excludes'] as $e ) {
			$e = trim( (string) $e, " \t/" );
			if ( '' !== $e ) {
				$out[] = $e;
			}
		}
		return $out;
	}
}
