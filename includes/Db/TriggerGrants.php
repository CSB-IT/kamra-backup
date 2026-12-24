<?php
/**
 * The tables whose triggers the database user cannot read (GitLab #1079).
 *
 * A trigger is shown to a user only with the TRIGGER privilege on its table:
 * MySQL 8 leaves the others out of information_schema.TRIGGERS, and MariaDB
 * 11.4 shows them there (unless the user has a table-level grant in the
 * database) but refuses their SHOW CREATE TRIGGER. Either way a backup cannot
 * dump them, and on MySQL it would not even know they exist. So the dump
 * reads the user's own SHOW GRANTS, the one source both servers fill alike:
 * MySQL 8 writes the privileges of the active roles into the user's lines,
 * MariaDB adds the lines of its current role, while information_schema's
 * privilege tables show the roles' privileges on neither (checked on MariaDB
 * 11.4.13 and MySQL 8.4.13).
 *
 * TRIGGER (or ALL PRIVILEGES) counts when it is granted ON *.*, ON a
 * database pattern that matches the dump's database (`wp\_db`.*, `wp%`.*: the
 * LIKE wildcards of a schema grant), or ON the table; MySQL's partial revoke
 * (REVOKE TRIGGER ON `db`.* of a global grant) takes the global one back.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Db;

/**
 * TRIGGER privileges from SHOW GRANTS.
 */
final class TriggerGrants {

	/**
	 * The tables of $tables, in their order, on which the grants give no
	 * TRIGGER privilege.
	 *
	 * @param string[] $grants   the lines of SHOW GRANTS
	 * @param string   $database the dump's database
	 * @param string[] $tables   the dump's tables
	 * @param bool     $ci       names compare without case (lower_case_table_names)
	 * @return string[]
	 */
	public static function blind( array $grants, string $database, array $tables, bool $ci ): array {
		$fold    = static function ( string $s ) use ( $ci ): string {
			return $ci ? strtolower( $s ) : $s;
		};
		$global  = false;
		$revoked = false;
		$on      = array();
		foreach ( $grants as $line ) {
			$g = self::parse( $line );
			if ( null === $g || ! $g['trigger'] ) {
				continue;
			}
			if ( null === $g['db'] ) {
				$global = $global || ! $g['revoke'];
				continue;
			}
			if ( $g['revoke'] ) {
				// a partial revoke names its database literally
				if ( null === $g['table'] && $fold( $g['db'] ) === $fold( $database ) ) {
					$revoked = true;
				}
				continue;
			}
			if ( null === $g['table'] ) {
				if ( self::like( $database, $g['db'], $ci ) ) {
					return array();
				}
			} elseif ( $fold( $g['db'] ) === $fold( $database ) ) {
				$on[ $fold( $g['table'] ) ] = true;
			}
		}
		if ( $global && ! $revoked ) {
			return array();
		}
		$out = array();
		foreach ( $tables as $t ) {
			if ( ! isset( $on[ $fold( $t ) ] ) ) {
				$out[] = $t;
			}
		}
		return $out;
	}

	/**
	 * One line of SHOW GRANTS on tables: whether it grants or revokes
	 * TRIGGER, and on what (db null: *.*, table null: db.*). null for the
	 * other lines (roles, PROXY, routines).
	 *
	 * @return array{revoke:bool,trigger:bool,db:?string,table:?string}|null
	 */
	private static function parse( string $line ): ?array {
		$name = '(\*|`(?:[^`]|``)*`)';
		if ( 1 !== preg_match( '/^(GRANT|REVOKE) (.+?) ON ' . $name . '\.' . $name . ' (?:TO|FROM) /s', $line, $m ) ) {
			return null;
		}
		$privs   = array_map( 'trim', explode( ',', (string) preg_replace( '/\([^)]*\)/', '', $m[2] ) ) );
		$trigger = false;
		foreach ( $privs as $p ) {
			$p = strtoupper( $p );
			if ( 'TRIGGER' === $p || 'ALL' === $p || 'ALL PRIVILEGES' === $p ) {
				$trigger = true;
			}
		}
		$unquote = static function ( string $s ): ?string {
			return '*' === $s ? null : str_replace( '``', '`', substr( $s, 1, -1 ) );
		};
		return array(
			'revoke'  => 'REVOKE' === $m[1],
			'trigger' => $trigger,
			'db'      => $unquote( $m[3] ),
			'table'   => $unquote( $m[4] ),
		);
	}

	/**
	 * Whether $name matches a schema grant's pattern: "%" any run, "_" one
	 * character, "\" makes the next one literal.
	 */
	private static function like( string $name, string $pattern, bool $ci ): bool {
		$re  = '';
		$len = strlen( $pattern );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $pattern[ $i ];
			if ( '\\' === $c && $i + 1 < $len ) {
				$re .= preg_quote( $pattern[ ++$i ], '/' );
			} elseif ( '%' === $c ) {
				$re .= '.*';
			} elseif ( '_' === $c ) {
				$re .= '.';
			} else {
				$re .= preg_quote( $c, '/' );
			}
		}
		// "_" is one character: UTF-8 mode when the name is valid UTF-8
		$utf8 = 1 === preg_match( '//u', $name ) && 1 === preg_match( '//u', $pattern );
		return 1 === preg_match( '/^' . $re . '$/sD' . ( $ci ? 'i' : '' ) . ( $utf8 ? 'u' : '' ), $name );
	}
}
