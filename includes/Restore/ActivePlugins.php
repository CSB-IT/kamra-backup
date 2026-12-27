<?php
/**
 * The imported active_plugins option (and theme) before the swap: an
 * in-place restore keeps the running Kamra Backup active, on a network also
 * in the imported list of the plugins active on every site; a restore onto a
 * fresh WordPress sets the snapshot's extensions aside, a network's too
 * (DbSwapPhase).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use KamraBackup\Db\Connection;
use KamraBackup\Job\Context;
use KamraBackup\Job\Job;

/**
 * The imported table's active plugins.
 */
final class ActivePlugins {

	/** @var Context */
	private $ctx;
	/** @var Connection */
	private $db;
	/** @var bool whether the whole network has the running Kamra Backup active once the tables are switched */
	private $network_active = false;

	public function __construct( Context $ctx, Connection $db ) {
		$this->ctx = $ctx;
		$this->db  = $db;
	}

	/**
	 * A network's list of the plugins active on every site, in $live
	 * (sitemeta) and, where the restore replaces that table, in $dst, the
	 * imported one: a running Kamra Backup that is active on the whole
	 * network stays so (GitLab #126), also with a snapshot from when only
	 * the main site had it active. Without it the ticks that finish the
	 * restore would find no plugin. An older copy of the plugin leaves the
	 * list, as in keep_active(), which this precedes.
	 */
	public function keep_network_active( Job $job, string $live, ?string $dst ): void {
		$mine = $this->ctx->env->plugin_basename();
		if ( '' === $mine ) {
			return;
		}
		$now                  = $this->network_plugins( $live );
		$this->network_active = isset( $now[0][ $mine ] );
		if ( null === $dst ) {
			return;
		}
		list( $was, $raw ) = $this->network_plugins( $dst );
		$list              = $was;
		foreach ( array_keys( $list ) as $p ) {
			if ( basename( (string) $p ) === basename( $mine ) && $p !== $mine ) {
				unset( $list[ $p ] );
				$job->count( 'restore_old_plugin_copy_deactivated' );
			}
		}
		if ( $this->network_active && ! isset( $list[ $mine ] ) ) {
			$list[ $mine ] = time();
		}
		$this->network_active = isset( $list[ $mine ] );
		if ( $list === $was ) {
			return;
		}
		$this->set_network_plugins( $dst, $list, $raw );
		$job->count( 'restore_active_plugins_adjusted' );
	}

	/**
	 * Write a sitemeta table's list; $raw: the row's value now, null without a row.
	 *
	 * @param array<int|string,mixed> $plugins
	 */
	private function set_network_plugins( string $dst, array $plugins, ?string $raw ): void {
		$new = $this->db->quote( serialize( $plugins ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- WordPress stores active_sitewide_plugins serialized
		if ( null === $raw ) {
			$this->db->query( "INSERT INTO {$dst} (site_id, meta_key, meta_value) VALUES ({$this->ctx->env->network_id()}, 'active_sitewide_plugins', {$new})" );
		} else {
			$this->db->query( "UPDATE {$dst} SET meta_value = {$new} WHERE {$this->network_row()}" );
		}
	}

	/**
	 * A restore onto an empty network (GitLab #126): what sandbox() does,
	 * for the plugins active on every site. The imported list becomes this
	 * plugin alone if this network has it active for all its sites, else
	 * nothing; the snapshot's is kept in the job for the recover phase.
	 */
	public function sandbox_network( Job $job, string $live, ?string $dst ): void {
		$mine                 = $this->ctx->env->plugin_basename();
		$this->network_active = '' !== $mine && isset( $this->network_plugins( $live )[0][ $mine ] );
		if ( null === $dst ) {
			return;
		}
		list( $was, $raw ) = $this->network_plugins( $dst );
		if ( null === $job->run( 'fresh_network_plugins' ) ) {
			$own = basename( '' === $mine ? 'kamra-backup.php' : $mine );
			$out = array();
			foreach ( array_keys( $was ) as $p ) {
				if ( basename( (string) $p ) !== $own ) {
					$out[] = (string) $p;
				} elseif ( $p !== $mine ) {
					$job->count( 'restore_old_plugin_copy_deactivated' );
				}
			}
			$job->set_run( 'fresh_network_plugins', $out );
			$this->ctx->checkpoint( $job );
		}
		$this->set_network_plugins( $dst, $this->network_active ? array( $mine => time() ) : array(), $raw );
	}

	/**
	 * The plugins a sitemeta table lists as active on every site (file =>
	 * time), and the row's value, null without a row.
	 *
	 * @return array{0:array<int|string,mixed>,1:?string}
	 */
	private function network_plugins( string $table ): array {
		$raw = $this->db->scalar( "SELECT meta_value FROM {$table} WHERE {$this->network_row()}" );
		$val = null === $raw ? array() : @unserialize( (string) $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- WordPress's own serialized option value, no objects allowed
		return array( is_array( $val ) ? $val : array(), null === $raw ? null : (string) $raw );
	}

	private function network_row(): string {
		return "site_id = {$this->ctx->env->network_id()} AND meta_key = 'active_sitewide_plugins'";
	}

	/**
	 * A restore onto a fresh WordPress (WP 2.2): no extension of the
	 * snapshot runs before it was checked. The imported active_plugins
	 * becomes this plugin alone and the theme (template, stylesheet) is set
	 * aside (nothing at all where the whole network has this plugin active,
	 * sandbox_network); the snapshot's values are kept in the job (without any copy of
	 * this plugin) for the recover phase, which switches them on one by one
	 * with a loopback check after each. Recorded once: a repeated call (a
	 * tick that died before the swap) finds the sandboxed values.
	 */
	public function sandbox( Job $job, string $dst ): void {
		$mine = $this->ctx->env->plugin_basename();
		if ( null === $job->run( 'fresh_plugins' ) ) {
			$raw = $this->db->scalar( "SELECT option_value FROM {$dst} WHERE option_name = 'active_plugins'" );
			$val = null === $raw ? array() : @unserialize( (string) $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- WordPress's own serialized option value, no objects allowed
			$own = basename( '' === $mine ? 'kamra-backup.php' : $mine );
			$out = array();
			foreach ( is_array( $val ) ? $val : array() as $p ) {
				if ( ! is_string( $p ) || basename( $p ) === $own ) {
					if ( is_string( $p ) && $p !== $mine ) {
						$job->count( 'restore_old_plugin_copy_deactivated' );
					}
					continue;
				}
				$out[] = $p;
			}
			$theme = array();
			foreach ( $this->db->all( "SELECT option_name AS n, option_value AS v FROM {$dst} WHERE option_name IN ('template', 'stylesheet')" ) as $r ) {
				$theme[ (string) $r['n'] ] = (string) $r['v'];
			}
			$job->set_run( 'fresh_plugins', array_values( array_unique( $out ) ) );
			$job->set_run( 'fresh_theme', $theme );
			$this->ctx->checkpoint( $job );
		}
		$new = serialize( '' === $mine || $this->network_active ? array() : array( $mine ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- WordPress stores active_plugins serialized
		$this->db->query( "DELETE FROM {$dst} WHERE option_name = 'active_plugins'" );
		$this->db->query( "INSERT INTO {$dst} (option_name, option_value, autoload) VALUES ('active_plugins', " . $this->db->quote( $new ) . ", 'yes')" );
		$this->db->query( "UPDATE {$dst} SET option_value = '' WHERE option_name IN ('template', 'stylesheet')" );
		$job->count( 'restore_extensions_set_aside' );
	}

	/**
	 * After the swap the running Kamra Backup must stay active under its own
	 * basename, and an older copy of the plugin the snapshot lists as active
	 * (another directory with kamra-backup.php) must not take its place.
	 * The imported active_plugins is adjusted before the swap. Where the
	 * whole network has the plugin active, nothing is added: the entry would
	 * outlive a "Network Deactivate" (GitLab #126).
	 */
	public function keep_active( Job $job, string $dst ): void {
		$mine = $this->ctx->env->plugin_basename();
		if ( '' === $mine ) {
			return;
		}
		$raw = $this->db->scalar( "SELECT option_value FROM {$dst} WHERE option_name = 'active_plugins'" );
		$val = null === $raw ? array() : @unserialize( (string) $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- WordPress's own serialized option value, no objects allowed
		if ( ! is_array( $val ) ) {
			$val = array();
		}
		$own  = basename( $mine );
		$keep = array();
		foreach ( $val as $p ) {
			if ( is_string( $p ) && basename( $p ) === $own && $p !== $mine ) {
				$job->count( 'restore_old_plugin_copy_deactivated' );
				continue;
			}
			$keep[] = $p;
		}
		if ( ! $this->network_active && ! in_array( $mine, $keep, true ) ) {
			$keep[] = $mine;
		}
		sort( $keep );
		$new = serialize( array_values( $keep ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- WordPress stores active_plugins serialized
		if ( $new === $raw ) {
			return;
		}
		if ( null === $raw ) {
			$this->db->query( "INSERT INTO {$dst} (option_name, option_value, autoload) VALUES ('active_plugins', " . $this->db->quote( $new ) . ", 'yes')" );
		} else {
			$this->db->query( "UPDATE {$dst} SET option_value = " . $this->db->quote( $new ) . " WHERE option_name = 'active_plugins'" );
		}
		$job->count( 'restore_active_plugins_adjusted' );
	}
}
