<?php
/**
 * Creates a snapshot's views and triggers (GitLab #857) after its tables
 * are in place: the plugin's db_objects phase and the standalone
 * restorer's OBJECTS stage share it. WordPress-free.
 *
 *  - Only the statements SqlObjects::plan accepted run, exactly as it
 *    made them (canonical, the names moved to this site's prefix). They
 *    run under sql_mode '' (no ANSI_QUOTES or PIPES_AS_CONCAT, so they
 *    read as the grammar read them; a trigger keeps the session's mode, so
 *    it runs non-strict, as under WordPress's own connection, also one
 *    created under strict mode, which the backup names: #1071,
 *    SqlObjects::dropped_modes) and the file's SET NAMES charset.
 *  - A view takes no name another object of this database holds: a table
 *    of that name, or a view of that name outside the site's prefix (with
 *    a prefix), is left alone and the view is not created; one of the
 *    site's own is replaced (CREATE OR REPLACE).
 *  - A trigger of that name on the same table (created by an earlier try
 *    of this step) is dropped first; on another table it is left alone and
 *    the trigger is not created.
 *  - What the server refuses (a column the view or trigger names is
 *    missing, a server without a function it calls) is reported, never a
 *    reason to fail the restore: the tables are restored already.
 *  - A server that writes a binary log (log_bin) with
 *    log_bin_trust_function_creators off lets only a user with the SUPER
 *    privilege create a trigger (error 1419), which shared hosting rarely
 *    grants (MySQL 8 logs by default): trigger_warning names that
 *    condition once before the first trigger, and each refusal says it in
 *    plain words (#1081). The triggers are still tried: the check reads
 *    only the user's direct global privileges.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use KamraBackup\Db\Connection;
use KamraBackup\Db\SqlError;

/**
 * Applies planned views and triggers.
 */
final class ObjectApplier {

	/**
	 * The session for the statements: the objects file's charset (checked
	 * by SqlObjects::parse_file) and sql_mode ''.
	 *
	 * @throws SqlError On an SQL error.
	 */
	public static function session( Connection $db, string $charset ): void {
		$db->query( 'SET NAMES ' . $charset );
		$db->query( "SET SESSION sql_mode = ''" );
	}

	/** The server's error for a trigger it refuses for want of SUPER while it writes a binary log. */
	const ER_BINLOG_NEED_SUPER = 1419;

	/**
	 * The warning to give before the planned statements $ok run, or '':
	 * they hold a trigger, and this server will most likely refuse it
	 * (binlog_block; #1081).
	 *
	 * @param array<int,array{kind:string}> $ok SqlObjects::plan's accepted statements
	 */
	public static function trigger_warning( Connection $db, array $ok ): string {
		$n = 0;
		foreach ( $ok as $o ) {
			if ( SqlObjects::TRIGGER === $o['kind'] ) {
				++$n;
			}
		}
		$why = 0 === $n ? '' : self::binlog_block( $db );
		if ( '' === $why ) {
			return '';
		}
		return sprintf( '%d %s of the snapshot will most likely not be recreated: %s; ask the host to set log_bin_trust_function_creators = 1 (or to grant SUPER) and restore again, or recreate them by hand as a user with SUPER', $n, 1 === $n ? 'trigger' : 'triggers', $why );
	}

	/**
	 * Why this server refuses CREATE TRIGGER to this user, or '': it
	 * writes a binary log (@@log_bin), log_bin_trust_function_creators is
	 * off, and the user holds neither SUPER nor (MySQL 8.0) SET_USER_ID
	 * among its global privileges (its own rows of
	 * information_schema.USER_PRIVILEGES; a privilege a role gives is not
	 * listed there). '' too when the server does not tell.
	 */
	public static function binlog_block( Connection $db ): string {
		try {
			$v = $db->all( 'SELECT @@GLOBAL.log_bin AS b, @@GLOBAL.log_bin_trust_function_creators AS t' );
			if ( 1 !== (int) ( $v[0]['b'] ?? 0 ) || 0 !== (int) ( $v[0]['t'] ?? 1 ) ) {
				return '';
			}
			// GRANTEE is 'user'@'host'; the host is what follows the last @
			$grantee = "CONCAT('''', LEFT(CURRENT_USER(), CHAR_LENGTH(CURRENT_USER()) - CHAR_LENGTH(SUBSTRING_INDEX(CURRENT_USER(), '@', -1)) - 1), '''@''', SUBSTRING_INDEX(CURRENT_USER(), '@', -1), '''')";
			$privs   = $db->all( 'SELECT PRIVILEGE_TYPE AS p FROM information_schema.USER_PRIVILEGES WHERE GRANTEE = ' . $grantee );
		} catch ( SqlError $e ) {
			return '';
		}
		foreach ( $privs as $r ) {
			if ( in_array( strtoupper( (string) $r['p'] ), array( 'SUPER', 'SET_USER_ID' ), true ) ) {
				return '';
			}
		}
		return 'the database server writes a binary log (log_bin is ON) with log_bin_trust_function_creators OFF, and its user lacks the SUPER privilege, which creating a trigger then needs';
	}

	/**
	 * Create one planned view or trigger. '' when done, else the reason
	 * it was not.
	 *
	 * @param array{kind:string,name:string,final:string,table:string,sql:string} $o
	 * @param string                                                             $src the snapshot's table prefix
	 * @param string                                                             $dst this site's table prefix
	 * @throws SqlError On an SQL error of the checks (not of the statement).
	 */
	public static function apply( Connection $db, array $o, string $src, string $dst ): string {
		$ci   = $db->case_insensitive_names();
		$same = static function ( string $a, string $b ) use ( $ci ): bool {
			return $ci ? 0 === strcasecmp( $a, $b ) : $a === $b;
		};
		$name = $o['final'];
		if ( SqlObjects::VIEW === $o['kind'] ) {
			foreach ( $db->all( 'SELECT TABLE_NAME AS n, TABLE_TYPE AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = LOWER(' . $db->quote( $name ) . ')' ) as $r ) {
				if ( ! $same( (string) $r['n'], $name ) ) {
					continue;
				}
				if ( 'VIEW' !== (string) $r['t'] ) {
					return 'a table of that name is in this database';
				}
				if ( '' !== $dst && 0 !== strpos( $name, $dst ) ) {
					return "a view of that name is in this database, outside the site's table prefix";
				}
			}
		} else {
			$table = Names::final_name( $o['table'], $src, $dst );
			foreach ( $db->all( 'SELECT TRIGGER_NAME AS n, EVENT_OBJECT_TABLE AS t FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND LOWER(TRIGGER_NAME) = LOWER(' . $db->quote( $name ) . ')' ) as $r ) {
				if ( 0 !== strcasecmp( (string) $r['n'], $name ) ) {
					continue; // trigger names compare without case
				}
				if ( ! $same( (string) $r['t'], $table ) ) {
					return 'a trigger of that name is on another table in this database';
				}
				$db->query( 'DROP TRIGGER ' . Connection::ident( (string) $r['n'] ) );
			}
		}
		try {
			$db->query( substr( $o['sql'], 0, -1 ) );
		} catch ( SqlError $e ) {
			if ( self::ER_BINLOG_NEED_SUPER === $e->getCode() ) {
				return 'the database server refused it: it writes a binary log, log_bin_trust_function_creators is OFF, and this database user lacks the SUPER privilege';
			}
			return 'the database server refused it: ' . $e->getMessage();
		}
		return '';
	}
}
