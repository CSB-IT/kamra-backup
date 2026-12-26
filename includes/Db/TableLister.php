<?php
/**
 * The tables a dump covers (REVIEW-PHASE0 §2 H3): base tables whose name
 * starts with this install's $wpdb->base_prefix (which covers every site of
 * a multisite), and the others only when explicitly enabled. Several
 * installs often share one database on shared hosting.
 *
 * A prefix is also a prefix of longer prefixes ("wp_" of "wp_shop_"): a
 * longer prefix p for which both p."options" and p."users" exist is another
 * install and is left out too. A multisite network's sites ("wp_2_") have
 * no users table of their own, so they stay in; one to which a plugin gave
 * such a table stays in as well, as the network's blogs table lists it
 * (GitLab #1176).
 *
 * Views and triggers are no tables: not_dumped() names those of the
 * dump's scope, and ObjectDumper writes those within the vetted grammar
 * into the database area's objects.sql (GitLab #857, docs/PACKAGE.md
 * "Views and triggers").
 *
 * @package KamraBackup
 */

namespace KamraBackup\Db;

use KamraBackup\Restore\Names;
use KamraBackup\Wire\Paths;

/**
 * Table selection.
 */
final class TableLister {

	/**
	 * @return array{tables:string[],skipped:string[]} names sorted bytewise; skipped: other tables left out
	 * @throws SqlError On an SQL error.
	 */
	public static function tables( Connection $db, string $prefix, bool $include_others ): array {
		$ci    = $db->case_insensitive_names();
		$names = array();
		foreach ( $db->all( "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'" ) as $row ) {
			$names[] = (string) reset( $row );
		}
		return self::filter( $names, $prefix, $include_others, $ci, self::subsites( $db, $names, $prefix, $ci ) );
	}

	/**
	 * The prefixes ("wp_2_") that look like another install's (foreign), but
	 * are those of this network's own subsites: a plugin gave the subsite a
	 * users table of its own (GitLab #1176). The network's blogs table says
	 * which numbers are its subsites; a database without a network's tables
	 * has none.
	 *
	 * @param string[] $names every table
	 * @return string[]
	 * @throws SqlError On an SQL error.
	 */
	public static function subsites( Connection $db, array $names, string $prefix, bool $case_insensitive ): array {
		$ids = array();
		foreach ( self::foreign( $names, $prefix, $case_insensitive ) as $p ) {
			if ( preg_match( '/^([1-9][0-9]{0,18})_$/D', substr( $p, strlen( $prefix ) ), $m ) ) {
				$ids[ $m[1] ][] = $p;
			}
		}
		if ( ! $ids ) {
			return array();
		}
		$fold = static function ( string $s ) use ( $case_insensitive ): string {
			return $case_insensitive ? strtolower( $s ) : $s;
		};
		$have = array_combine( array_map( $fold, $names ), $names );
		foreach ( array( 'blogs', 'site', 'sitemeta' ) as $t ) {
			if ( ! isset( $have[ $fold( $prefix . $t ) ] ) ) {
				return array(); // no network: a plugin's own table may be called blogs
			}
		}
		$own = array();
		foreach ( array_chunk( array_keys( $ids ), 500 ) as $some ) {
			$sql = 'SELECT blog_id FROM ' . Connection::ident( $have[ $fold( $prefix . 'blogs' ) ] ) . ' WHERE blog_id IN (' . implode( ',', $some ) . ')';
			foreach ( $db->all( $sql ) as $row ) {
				$own = array_merge( $own, $ids[ (string) reset( $row ) ] ?? array() );
			}
		}
		return $own;
	}

	/**
	 * The longer prefixes with an options and a users table of their own:
	 * other installs, but for a network's own subsites (subsites).
	 *
	 * @param string[] $names
	 * @return string[]
	 */
	private static function foreign( array $names, string $prefix, bool $case_insensitive ): array {
		$set = array_flip( $names );
		$out = array();
		foreach ( $names as $n ) {
			$p      = substr( $n, 0, -strlen( 'options' ) );
			$suffix = substr( $n, -7 );
			$users  = $p . ( 'options' === $suffix ? 'users' : 'USERS' );
			if ( strlen( $n ) > 7 && 0 === strcasecmp( 'options', $suffix ) && strlen( $p ) > strlen( $prefix ) && isset( $set[ $users ] )
				&& self::starts( $p, $prefix, $case_insensitive ) ) {
				$out[] = $p;
			}
		}
		return $out;
	}

	private static function starts( string $s, string $prefix, bool $case_insensitive ): bool {
		return 0 === ( $case_insensitive ? strncasecmp( $s, $prefix, strlen( $prefix ) ) : strncmp( $s, $prefix, strlen( $prefix ) ) );
	}

	/**
	 * The views and triggers of the dump's scope, which the table dump
	 * leaves out (ObjectDumper takes them): the views whose names the
	 * scope takes ($prefix, $include_others: as for
	 * tables) and the triggers on the dump's $tables. Each list sorted
	 * bytewise; a trigger as {name, table}.
	 *
	 * @param string[] $tables
	 * @return array{views:string[],triggers:array<int,array{name:string,table:string}>}
	 * @throws SqlError On an SQL error.
	 */
	public static function not_dumped( Connection $db, string $prefix, bool $include_others, array $tables ): array {
		$ci    = $db->case_insensitive_names();
		$names = array();
		$views = array();
		foreach ( $db->all( "SHOW FULL TABLES WHERE Table_type IN ('BASE TABLE', 'VIEW')" ) as $row ) {
			list( $name, $type ) = array_map( 'strval', array_values( $row ) );
			$names[]             = $name;
			if ( 'VIEW' === $type ) {
				$views[] = $name;
			}
		}
		$own   = self::subsites( $db, $names, $prefix, $ci );
		$views = array_values( array_intersect( self::filter( $names, $prefix, $include_others, $ci, $own )['tables'], $views ) );
		$fold  = static function ( string $s ) use ( $ci ): string {
			return $ci ? strtolower( $s ) : $s;
		};
		$on    = array_flip( array_map( $fold, $tables ) );
		$trigs = array();
		foreach ( $db->all( 'SELECT TRIGGER_NAME AS n, EVENT_OBJECT_TABLE AS t FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()' ) as $r ) {
			if ( isset( $on[ $fold( (string) $r['t'] ) ] ) ) {
				$trigs[] = array(
					'name'  => (string) $r['n'],
					'table' => (string) $r['t'],
				);
			}
		}
		usort(
			$trigs,
			static function ( array $a, array $b ): int {
				return strcmp( $a['name'], $b['name'] );
			}
		);
		return array(
			'views'    => $views,
			'triggers' => $trigs,
		);
	}

	/**
	 * @param string[] $names
	 * @param string[] $own prefixes that are this network's subsites, never another install (subsites)
	 * @return array{tables:string[],skipped:string[]}
	 */
	public static function filter( array $names, string $prefix, bool $include_others, bool $case_insensitive = false, array $own = array() ): array {
		$out     = array();
		$skipped = array();
		$foreign = array_diff( self::foreign( $names, $prefix, $case_insensitive ), $own );
		foreach ( $names as $n ) {
			if ( Names::is_restore_table( $n ) ) {
				continue; // a restore's own temp and backup tables
			}
			$mine = '' === $prefix || self::starts( $n, $prefix, $case_insensitive );
			foreach ( $foreign as $f ) {
				if ( self::starts( $n, $f, $case_insensitive ) ) {
					$mine = false;
				}
			}
			if ( ! $mine && ! $include_others ) {
				$skipped[] = $n;
				continue;
			}
			try {
				Paths::db_schema_path( $n ); // the name must fit a chunk file name
			} catch ( \InvalidArgumentException $e ) {
				$skipped[] = $n;
				continue;
			}
			$out[] = $n;
		}
		sort( $out, SORT_STRING );
		sort( $skipped, SORT_STRING );
		return array(
			'tables'  => $out,
			'skipped' => $skipped,
		);
	}
}
