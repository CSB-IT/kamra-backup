<?php
/**
 * What the restore phases share: the file system writer, the plugin and
 * theme directories swapped whole, database paths, and the database
 * connection with its cleanup of earlier restores' tables (TableSet). The
 * scope and the snapshot's facts are RestoreScope and SnapshotFacts.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Backup\Environment;
use KamraBackup\Backup\Roots;
use KamraBackup\Db\Connection;
use KamraBackup\Db\SqlError;
use KamraBackup\Job\Context;
use KamraBackup\Job\Job;
use KamraBackup\Job\Transient;
use KamraBackup\Wire;
use KamraBackup\Wire\Paths;

/**
 * Restore helpers.
 */
final class Setup {

	/**
	 * The writer: never wp-config.php (this host's credentials), the paths
	 * excluded now or when the snapshot was taken (M1), the state directory
	 * or the plugin's own directory. The site's roots are resolved here,
	 * once (LocalFs::roots).
	 */
	public static function fs( Context $ctx, Job $job ): LocalFs {
		$plugin = ( $ctx->env->other_dirs()['plugins'] ?? '' ) . '/' . $ctx->env->plugin_basename();
		return new LocalFs( Roots::from_env( $ctx->env, $ctx->config->excludes() ), array( $ctx->env->state_dir(), $ctx->env->plugin_dir() ), array( 'wp-config.php', '.maintenance' ), SnapshotFacts::of( $job )->excludes, $plugin );
	}

	/**
	 * The content directory's area path ("wp-content" mostly).
	 */
	public static function content_rel( Roots $roots ): string {
		$l = $roots->layout();
		return isset( $l['content_dir'] ) ? (string) $l['content_dir'] : 'wp-content';
	}

	/**
	 * Whether $rel is a directory swapped whole: wp-admin, wp-includes, a
	 * plugin or a theme directory.
	 */
	public static function is_unit( string $content, string $rel ): bool {
		if ( 'wp-admin' === $rel || 'wp-includes' === $rel ) {
			return true;
		}
		foreach ( array( '/plugins/', '/themes/' ) as $kind ) {
			$p = $content . $kind;
			if ( 0 === strpos( $rel, $p ) && false === strpos( substr( $rel, strlen( $p ) ), '/' ) && strlen( $rel ) > strlen( $p ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The plugin or theme directory $rel is below, or null.
	 */
	public static function unit_of( string $content, string $rel ): ?string {
		foreach ( array( 'wp-admin', 'wp-includes' ) as $core ) {
			if ( 0 === strpos( $rel, $core . '/' ) ) {
				return $core;
			}
		}
		foreach ( array( '/plugins/', '/themes/' ) as $kind ) {
			$p = $content . $kind;
			if ( 0 === strpos( $rel, $p ) ) {
				$rest  = substr( $rel, strlen( $p ) );
				$slash = strpos( $rest, '/' );
				if ( false !== $slash ) {
					return $p . substr( $rest, 0, $slash );
				}
			}
		}
		return null;
	}

	/**
	 * The table a database-area file belongs to; $schema tells whether it
	 * is the schema file. Null for anything else.
	 *
	 * @param bool|null $schema set to whether the path is a schema file
	 */
	public static function db_table( string $path, &$schema ): ?string {
		$schema = false;
		try {
			if ( 1 === preg_match( '#^schema/([^/]+)\.sql$#D', $path, $m ) ) {
				$schema = true;
				return Paths::decode_table_name( $m[1] );
			}
			if ( 1 === preg_match( '#^data/([^/]+)/[0-9]{4,7}\.sql$#D', $path, $m ) ) {
				return Paths::decode_table_name( $m[1] );
			}
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
		return null;
	}

	/**
	 * An entry the snapshot lacks (a deletion).
	 *
	 * @return array{path:string,type:string,size:int,mtime:int,mode:int,sha256:string,target:string}
	 */
	public static function bare( string $rel, string $type ): array {
		return array(
			'path'   => $rel,
			'type'   => in_array( $type, Wire::ENTRY_TYPES, true ) ? $type : Wire::TYPE_FILE,
			'size'   => 0,
			'mtime'  => 0,
			'mode'   => 0,
			'sha256' => '',
			'target' => '',
		);
	}

	/**
	 * The restore's own database connection (the dumper's, Db/Connection:
	 * pinned sql_mode, plus STRICT_ALL_TABLES, and time_zone), with foreign
	 * key checks off: the temp
	 * tables have no foreign keys, and the ones re-added after the swap are
	 * not re-validated (a dump is consistent per table, PLAN §0).
	 *
	 * @throws Transient When the database cannot be reached.
	 */
	public static function db( Context $ctx ): Connection {
		return self::connect( $ctx->env );
	}

	/**
	 * db() without a site's state (SwapVisit).
	 *
	 * @throws Transient When the server cannot be reached.
	 */
	public static function connect( Environment $env ): Connection {
		try {
			$db = Connection::open( $env->db_params() );
			$db->query( 'SET SESSION foreign_key_checks = 0' );
			// strict: a value that does not fit (a truncation) fails the import
			// instead of being cut silently; zero dates stay allowed
			$db->query( "SET SESSION sql_mode = '" . Connection::SQL_MODE . ",STRICT_ALL_TABLES'" );
			return $db;
		} catch ( SqlError $e ) {
			throw new Transient( $e->getMessage() );
		}
	}

	/**
	 * Drop the table sets earlier restores left unswapped (TableSet::drop_stale).
	 */
	public static function drop_stale_sets( Context $ctx, Job $job ): void {
		if ( ! TableSet::tokens( $ctx->kv() ) ) {
			return;
		}
		$db = self::db( $ctx );
		try {
			$job->count( 'restore_stale_sets_dropped', TableSet::drop_stale( $db, $ctx->kv() ) );
		} finally {
			$db->close();
		}
	}
}
