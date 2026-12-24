<?php
/**
 * The tables a dump covers (REVIEW-PHASE0 §2 H3): base tables whose name
 * starts with this install's $wpdb->base_prefix (which covers every site of
 * a multisite), and the others only when explicitly enabled. Several
 * installs often share one database on shared hosting.
 *
 * A prefix is also a prefix of longer prefixes ("wp_" of "wp_shop_"): a
 * longer prefix p for which both p."options" and p."users" exist is another
 * install and is left out too. Multisite sites ("wp_2_") have no users
 * table of their own, so they stay in.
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
		return self::filter( $names, $prefix, $include_others, $ci );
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
		$views = array_values( array_intersect( self::filter( $names, $prefix, $include_others, $ci )['tables'], $views ) );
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
	 * @return array{tables:string[],skipped:string[]}
	 */
	public static function filter( array $names, string $prefix, bool $include_others, bool $case_insensitive = false ): array {
		$starts  = static function ( string $s, string $p ) use ( $case_insensitive ): bool {
			return 0 === ( $case_insensitive ? strncasecmp( $s, $p, strlen( $p ) ) : strncmp( $s, $p, strlen( $p ) ) );
		};
		$out     = array();
		$skipped = array();
		$set     = array_flip( $names );
		$foreign = array();
		foreach ( $names as $n ) {
			$p      = substr( $n, 0, -strlen( 'options' ) );
			$suffix = substr( $n, -7 );
			$users  = $p . ( 'options' === $suffix ? 'users' : 'USERS' );
			if ( strlen( $n ) > 7 && 0 === strcasecmp( 'options', $suffix ) && strlen( $p ) > strlen( $prefix ) && isset( $set[ $users ] ) && $starts( $p, $prefix ) ) {
				$foreign[] = $p;
			}
		}
		foreach ( $names as $n ) {
			if ( Names::is_restore_table( $n ) ) {
				continue; // a restore's own temp and backup tables
			}
			$mine = '' === $prefix || $starts( $n, $prefix );
			foreach ( $foreign as $f ) {
				if ( $starts( $n, $f ) ) {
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
