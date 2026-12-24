<?php
/**
 * The imported active_plugins option (and theme) before the swap: an
 * in-place restore keeps the running Kamra Backup active, a restore onto a
 * fresh WordPress sets the snapshot's extensions aside (DbSwapPhase).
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

	public function __construct( Context $ctx, Connection $db ) {
		$this->ctx = $ctx;
		$this->db  = $db;
	}

	/**
	 * A restore onto a fresh WordPress (WP 2.2): no extension of the
	 * snapshot runs before it was checked. The imported active_plugins
	 * becomes this plugin alone and the theme (template, stylesheet) is set
	 * aside; the snapshot's values are kept in the job (without any copy of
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
		$new = serialize( '' === $mine ? array() : array( $mine ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- WordPress stores active_plugins serialized
		$this->db->query( "DELETE FROM {$dst} WHERE option_name = 'active_plugins'" );
		$this->db->query( "INSERT INTO {$dst} (option_name, option_value, autoload) VALUES ('active_plugins', " . $this->db->quote( $new ) . ", 'yes')" );
		$this->db->query( "UPDATE {$dst} SET option_value = '' WHERE option_name IN ('template', 'stylesheet')" );
		$job->count( 'restore_extensions_set_aside' );
	}

	/**
	 * After the swap the running Kamra Backup must stay active under its own
	 * basename, and an older copy of the plugin the snapshot lists as active
	 * (another directory with kamra-backup.php) must not take its place.
	 * The imported active_plugins is adjusted before the swap.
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
		if ( ! in_array( $mine, $keep, true ) ) {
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
