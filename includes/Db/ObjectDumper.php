<?php
/**
 * The views and triggers of a dump's scope in their canonical form
 * (GitLab #857; docs/PACKAGE.md "Views and triggers"): what the database
 * area's objects.sql holds, and those left out with the reason.
 *
 *  - Views: those of the scope (TableLister::not_dumped: the prefix, or
 *    every one with db_other_tables). SHOW CREATE VIEW's header becomes
 *    CREATE OR REPLACE SQL SECURITY INVOKER VIEW (no DEFINER, no
 *    ALGORITHM: a restored view runs with the rights of whoever queries
 *    it); the query is the server's own rendering. A view may read the
 *    dump's tables and the views written before it: they are written in
 *    dependency order (by name among equals); one that reads a view left
 *    out, a table outside the dump or itself through others is left out.
 *  - Triggers: those on the dump's tables. SHOW CREATE TRIGGER's "SQL
 *    Original Statement" without its DEFINER (and without IF NOT EXISTS,
 *    FOLLOWS or PRECEDES and a schema qualifier, which canonical() drops);
 *    information_schema.TRIGGERS' ACTION_STATEMENT is not used, because
 *    MySQL 8.0 writes its string literals there with their escapes taken
 *    out. A table's triggers are written in their ACTION_ORDER, so they
 *    run in the same order after a restore. A trigger created under an SQL
 *    mode that reads its text otherwise (SqlObjects::foreign_mode) is left
 *    out; one whose mode holds behaviour a restore does not carry (strict
 *    mode, SqlObjects::dropped_modes) is backed up and named in modes, as
 *    the objects file has no place for a statement's mode (#1071). The
 *    tables the user has no TRIGGER privilege on, whose triggers the
 *    server does not give it, are returned in blind (TriggerGrants, #1079).
 *  - Every statement goes through SqlObjects::canonical with $dump (plain
 *    comments dropped, versioned comments refused), the grammar the
 *    restore enforces again; the bounds are the restore's (64 KiB a
 *    statement, 8 MiB and 2,000 statements a file).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Db;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; they become the plain-text reason of db_views_triggers_not_dumped and the commit's db_triggers, which the admin screens escape with esc_html() and the dashboard as text.

use KamraBackup\Restore\SqlObjects;

/**
 * Views and triggers for the dump.
 */
final class ObjectDumper {

	/**
	 * The scope's views and triggers: the canonical statements (without
	 * their ";") in the order a restore runs them, and those left out.
	 *
	 * @param string[] $tables the dump's tables
	 * blind: the dump's tables whose triggers the user cannot read
	 * (TriggerGrants, #1079).
	 *
	 * @return array{stmts:string[],views:string[],triggers:array<int,array{name:string,table:string}>,refused:array<int,array{kind:string,name:string,table:string,reason:string}>,modes:array<int,array{name:string,table:string,modes:string[]}>,blind:string[]}
	 * @throws SqlError When the views and triggers cannot be listed (one
	 *                  that cannot be read is refused with the error).
	 */
	public static function dump( Connection $db, string $prefix, bool $include_others, array $tables ): array {
		$list    = TableLister::not_dumped( $db, $prefix, $include_others, $tables );
		$known   = array_fill_keys( $tables, true );
		$refused = array();
		$parsed  = array();
		$all     = $known + array_fill_keys( $list['views'], true );
		foreach ( $list['views'] as $v ) {
			try {
				$row  = $db->query( 'SHOW CREATE VIEW ' . Connection::ident( $v ) )->fetch_row();
				$stmt = SqlObjects::view_from_show_create( (string) ( $row[1] ?? '' ) );
				if ( '' === $stmt ) {
					throw new \RuntimeException( 'SHOW CREATE VIEW has an unknown header' );
				}
				$o = SqlObjects::canonical( $stmt, $all, '', '', true );
				if ( $o['name'] !== $v ) {
					throw new \RuntimeException( 'SHOW CREATE VIEW names another view' );
				}
				$parsed[ $v ] = $o;
			} catch ( \RuntimeException $e ) {
				// an SqlError too: SHOW CREATE VIEW refused (a user without
				// the SHOW VIEW privilege) leaves out this view, not every
				// view and trigger (#1068)
				$refused[] = self::refusal( SqlObjects::VIEW, $v, '', self::reason( 'SHOW CREATE VIEW', $e ) );
			}
		}
		$stmts = array();
		$views = array();
		foreach ( self::view_order( $parsed, $known, $refused ) as $v ) {
			$stmts[]     = substr( $parsed[ $v ]['sql'], 0, -1 );
			$views[]     = $v;
			$known[ $v ] = true;
		}
		$triggers = array();
		foreach ( self::trigger_rows( $db, $list['triggers'] ) as $r ) {
			try {
				$o          = self::trigger( $db, $r, $known );
				$stmts[]    = substr( $o['sql'], 0, -1 );
				$triggers[] = array(
					'name'  => $r['name'],
					'table' => $r['table'],
					'modes' => $o['modes'],
				);
			} catch ( \RuntimeException $e ) {
				$refused[] = self::refusal( SqlObjects::TRIGGER, $r['name'], $r['table'], self::reason( 'SHOW CREATE TRIGGER', $e ) );
			}
		}
		$out          = self::bounded( $stmts, $views, $triggers, $refused );
		$out['blind'] = self::blind( $db, $tables );
		return $out;
	}

	/**
	 * The tables whose triggers the user cannot read: no TRIGGER privilege
	 * on them in its own SHOW GRANTS (#1079). A server error names none:
	 * the views and triggers read are backed up all the same.
	 *
	 * @param string[] $tables
	 * @return string[]
	 */
	private static function blind( Connection $db, array $tables ): array {
		if ( ! $tables ) {
			return array();
		}
		try {
			$grants = array();
			foreach ( $db->all( 'SHOW GRANTS' ) as $row ) {
				$grants[] = (string) reset( $row );
			}
			$database = (string) $db->scalar( 'SELECT DATABASE()' );
			$ci       = $db->case_insensitive_names();
		} catch ( \RuntimeException $e ) {
			return array();
		}
		return TriggerGrants::blind( $grants, $database, $tables, $ci );
	}

	/**
	 * The views in an order that has every view after those it reads (by
	 * name among the ready ones); the others are added to $refused.
	 *
	 * @param array<string,array{refs:string[]}> $parsed
	 * @param array<string,bool>                 $tables
	 * @param array<int,array<string,string>>    $refused
	 * @return string[]
	 */
	private static function view_order( array $parsed, array $tables, array &$refused ): array {
		$order = array();
		$done  = array();
		$left  = $parsed;
		while ( $left ) {
			$ready = array();
			foreach ( $left as $v => $o ) {
				$wait = false;
				foreach ( $o['refs'] as $ref ) {
					if ( ! isset( $tables[ $ref ] ) && ! isset( $done[ $ref ] ) ) {
						$wait = true;
					}
				}
				if ( ! $wait ) {
					$ready[] = (string) $v;
				}
			}
			if ( ! $ready ) {
				break;
			}
			sort( $ready, SORT_STRING );
			foreach ( $ready as $v ) {
				$order[]    = $v;
				$done[ $v ] = true;
				unset( $left[ $v ] );
			}
		}
		$names = array_map( 'strval', array_keys( $left ) );
		sort( $names, SORT_STRING );
		foreach ( $names as $v ) {
			$refused[] = self::refusal( SqlObjects::VIEW, $v, '', 'it reads a view that is not backed up, or itself' );
		}
		return $order;
	}

	/**
	 * The triggers' rows in the order a restore creates them: by table,
	 * timing, event and ACTION_ORDER.
	 *
	 * @param array<int,array{name:string,table:string}> $triggers
	 * @return array<int,array{name:string,table:string,timing:string,event:string,order:int}>
	 * @throws SqlError On an SQL error.
	 */
	private static function trigger_rows( Connection $db, array $triggers ): array {
		if ( ! $triggers ) {
			return array();
		}
		$want = array();
		foreach ( $triggers as $t ) {
			$want[ $t['name'] ] = $t['table'];
		}
		$rows = array();
		foreach ( $db->all( 'SELECT TRIGGER_NAME AS n, EVENT_OBJECT_TABLE AS t, ACTION_TIMING AS ti, EVENT_MANIPULATION AS ev, ACTION_ORDER AS o FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()' ) as $r ) {
			$name = (string) $r['n'];
			if ( isset( $want[ $name ] ) && $want[ $name ] === (string) $r['t'] ) {
				$rows[] = array(
					'name'   => $name,
					'table'  => (string) $r['t'],
					'timing' => strtoupper( (string) $r['ti'] ),
					'event'  => strtoupper( (string) $r['ev'] ),
					'order'  => (int) $r['o'],
				);
			}
		}
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return array( $a['table'], $a['timing'], $a['event'], $a['order'], $a['name'] ) <=> array( $b['table'], $b['timing'], $b['event'], $b['order'], $b['name'] );
			}
		);
		return $rows;
	}

	/**
	 * One trigger's canonical statement, and the modes of its sql_mode a
	 * restore does not carry (SqlObjects::dropped_modes).
	 *
	 * @param array{name:string,table:string,timing:string,event:string,order:int} $r
	 * @param array<string,bool>                                                   $known
	 * @return array{sql:string,modes:string[]}
	 * @throws \RuntimeException When it is left out.
	 * @throws SqlError On an SQL error.
	 */
	private static function trigger( Connection $db, array $r, array $known ): array {
		$row = $db->query( 'SHOW CREATE TRIGGER ' . Connection::ident( $r['name'] ) )->fetch_row();
		if ( ! is_array( $row ) || count( $row ) < 3 ) {
			throw new \RuntimeException( 'SHOW CREATE TRIGGER gave nothing' );
		}
		$mode = SqlObjects::foreign_mode( (string) $row[1] );
		if ( '' !== $mode ) {
			throw new \RuntimeException( 'it was created under the SQL mode ' . $mode );
		}
		$stmt = SqlObjects::trigger_from_show_create( (string) $row[2] );
		if ( '' === $stmt ) {
			throw new \RuntimeException( 'SHOW CREATE TRIGGER has an unknown header' );
		}
		$o = SqlObjects::canonical( $stmt, $known, '', '', true );
		if ( $o['name'] !== $r['name'] || 0 !== strcasecmp( $o['table'], $r['table'] ) ) {
			throw new \RuntimeException( 'SHOW CREATE TRIGGER names another trigger or table' );
		}
		$head = 'CREATE TRIGGER ' . Connection::ident( $o['name'] ) . ' ' . $r['timing'] . ' ' . $r['event'] . ' ON ';
		if ( 0 !== strncasecmp( $o['sql'], $head, strlen( $head ) ) ) {
			throw new \RuntimeException( "its timing or event is not information_schema's" );
		}
		return array(
			'sql'   => $o['sql'],
			'modes' => SqlObjects::dropped_modes( (string) $row[1] ),
		);
	}

	/**
	 * The restore's bounds (Go sqldump.MaxObjects, MaxObjectsBytes): the
	 * statements past them are left out. modes: the triggers backed up
	 * whose sql_mode a restore does not carry (#1071).
	 *
	 * @param string[]                                                    $stmts
	 * @param string[]                                                    $views
	 * @param array<int,array{name:string,table:string,modes:string[]}> $triggers
	 * @param array<int,array<string,string>>                             $refused
	 * @return array{stmts:string[],views:string[],triggers:array<int,array{name:string,table:string}>,refused:array<int,array{kind:string,name:string,table:string,reason:string}>,modes:array<int,array{name:string,table:string,modes:string[]}>}
	 */
	private static function bounded( array $stmts, array $views, array $triggers, array $refused ): array {
		$bytes = strlen( SqlObjects::format_file( 'utf8mb4', array() ) );
		$n     = 0;
		foreach ( $stmts as $s ) {
			if ( $n >= SqlObjects::MAX_OBJECTS || $bytes + strlen( $s ) + 2 > SqlObjects::MAX_OBJECTS_BYTES ) {
				break;
			}
			$bytes += strlen( $s ) + 2;
			++$n;
		}
		$nv = count( $views );
		foreach ( array_slice( $views, $n ) as $v ) {
			$refused[] = self::refusal( SqlObjects::VIEW, $v, '', 'the views and triggers are more than a restore takes' );
		}
		foreach ( array_slice( $triggers, max( 0, $n - $nv ) ) as $t ) {
			$refused[] = self::refusal( SqlObjects::TRIGGER, $t['name'], $t['table'], 'the views and triggers are more than a restore takes' );
		}
		$kept  = array();
		$modes = array();
		foreach ( array_slice( $triggers, 0, max( 0, $n - $nv ) ) as $t ) {
			$kept[] = array(
				'name'  => $t['name'],
				'table' => $t['table'],
			);
			if ( $t['modes'] ) {
				$modes[] = $t;
			}
		}
		return array(
			'stmts'    => array_slice( $stmts, 0, $n ),
			'views'    => array_slice( $views, 0, min( $n, $nv ) ),
			'triggers' => $kept,
			'refused'  => $refused,
			'modes'    => $modes,
		);
	}

	/**
	 * A refusal's reason: the grammar's, or the statement the server
	 * refused with its error.
	 */
	private static function reason( string $stmt, \RuntimeException $e ): string {
		return $e instanceof SqlError ? $stmt . ' failed: ' . $e->getMessage() : $e->getMessage();
	}

	/**
	 * @return array{kind:string,name:string,table:string,reason:string}
	 */
	private static function refusal( string $kind, string $name, string $table, string $reason ): array {
		return array(
			'kind'   => $kind,
			'name'   => $name,
			'table'  => $table,
			'reason' => $reason,
		);
	}
}
