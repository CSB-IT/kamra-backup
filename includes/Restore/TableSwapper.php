<?php
/**
 * The database swap engine the plugin's restore (DbSwapPhase) and the
 * standalone restorer (KamraRestore\Importer) share (GitLab #669): the
 * imported temp tables switched live with one RENAME TABLE batch, the
 * restored tables' constraints put back, the foreign keys of other tables
 * pointed at the restored ones, and a changed table prefix carried into the
 * data. WordPress-free; the callers keep their own steps around it (the
 * plugin's options copy, the restorer's progress flags), their notes, retry
 * policy, counters and failure codes. Every step checks the database first,
 * so it can repeat.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Db\Connection;
use KamraBackup\Db\SqlError;

/**
 * Switches a restore's tables live.
 */
final class TableSwapper {

	/** MySQL errors a RENAME is retried on: lock wait timeout, deadlock. */
	const RETRY_ERRORS = array( 1205, 1213 );

	/**
	 * Errors that say nothing about the table a statement names, besides the
	 * client's own (2000 to 2999, a lost connection): the disk, a quota or
	 * the memory is full, the server is starting, stopping, read-only or out
	 * of connections, the statement or its connection was ended.
	 */
	const SERVER_ERRORS = array( 1021, 1037, 1038, 1040, 1041, 1047, 1053, 1114, 1152, 1158, 1159, 1160, 1161, 1203, 1226, 1290, 1317, 1792, 1836, 1927, 1969, 3024, 3169, 4031 );

	/** What a user meta key starts with between its two prefixes; a table prefix has letters, digits and _ only. */
	const CARRYING = '~kb~';

	/** Seconds between two looks at the server's list of statements, where it has no named locks. */
	const LOOK = '0.5';

	/** @var Connection */
	private $db;
	/** @var int milliseconds the last successful RENAME batch took */
	public $rename_ms = 0;
	/** @var bool|null the server compares table names case-insensitively */
	private $ci;

	public function __construct( Connection $db ) {
		$this->db = $db;
	}

	/**
	 * Whether the server compares table names case-insensitively
	 * (lower_case_table_names 1 or 2: Windows, macOS, some managed MySQL).
	 */
	public function ci(): bool {
		if ( null === $this->ci ) {
			$this->ci = $this->db->case_insensitive_names();
		}
		return $this->ci;
	}

	/**
	 * A table name as live() keys it: lowercased where the server compares
	 * names case-insensitively (GitLab #849), as is.
	 */
	public static function key( string $name, bool $ci ): string {
		return $ci ? strtolower( $name ) : $name;
	}

	/**
	 * The database's base tables, keyed by key() (on a case-insensitive
	 * server a snapshot's wp_wfLogins is the live wp_wflogins).
	 *
	 * @return array<string,string> key => name as the server lists it
	 */
	public function live(): array {
		$ci  = $this->ci();
		$out = array();
		foreach ( $this->db->all( "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'" ) as $row ) {
			$name                           = (string) reset( $row );
			$out[ self::key( $name, $ci ) ] = $name;
		}
		return $out;
	}

	/**
	 * The snapshot tables a restore leaves out because another one of the
	 * restore gets the same final name (GitLab #850): with "other tables",
	 * a snapshot of prefix wp_ holding wp_posts and wpx_posts, restored
	 * under wpx_; or, on a server that compares names case-insensitively,
	 * wp_wfLogins and wp_wflogins. The table that takes the name is the one
	 * renamed from the snapshot's prefix (the site's own table under the
	 * new prefix), else the first by bytes of its snapshot name; the
	 * others are left out, the caller warns. Deterministic, so a plan
	 * built again leaves out the same tables.
	 *
	 * @param array<int,array{name:string,final:string}> $tables
	 * @param bool                                       $ci     key(): how the server compares names
	 * @return array<string,string> left-out snapshot name => the snapshot name that takes its final name
	 */
	public static function clashes( array $tables, string $src_prefix, string $dst_prefix, bool $ci ): array {
		$renamed = static function ( string $name ) use ( $src_prefix, $dst_prefix ): bool {
			return '' !== $src_prefix && $src_prefix !== $dst_prefix && 0 === strpos( $name, $src_prefix );
		};
		$taker   = array(); // key of the final name => snapshot name
		foreach ( $tables as $t ) {
			$k = self::key( (string) $t['final'], $ci );
			$n = (string) $t['name'];
			if ( ! isset( $taker[ $k ] ) ) {
				$taker[ $k ] = $n;
				continue;
			}
			$o = $taker[ $k ];
			if ( $renamed( $n ) !== $renamed( $o ) ? $renamed( $n ) : strcmp( $n, $o ) < 0 ) {
				$taker[ $k ] = $n;
			}
		}
		$out = array();
		foreach ( $tables as $t ) {
			$n = (string) $t['name'];
			$w = $taker[ self::key( (string) $t['final'], $ci ) ];
			if ( $w !== $n ) {
				$out[ $n ] = $w;
			}
		}
		return $out;
	}

	/**
	 * The RENAME TABLE pairs that switch a set live: each live table of
	 * the set's names to its backup table kbo<tok>_<n>, each temp table to
	 * its name. Null when the set was renamed already: none of its temp
	 * tables is left, as the batch is all or nothing (a step that died
	 * after it).
	 *
	 * @param array<int,array{0:string,1:int}> $set      [final name, order], from the plan's list: the imported tables, and live tables moved aside without a replacement
	 * @param int[]                            $imported the orders imported into temp tables
	 * @param array<string,string>             $live     live()
	 * @param bool                             $ci       ci(): how live() keys the names
	 * @return string[]|null
	 * @throws ImportError When only some of the temp tables are there, or two of the set's tables would get one name.
	 */
	public static function pairs( string $tok, array $set, array $imported, array $live, bool $ci = false ): ?array {
		$seen = array();
		foreach ( $set as $e ) {
			$k = self::key( (string) $e[0], $ci );
			if ( isset( $seen[ $k ] ) ) {
				throw new ImportError( ImportError::NAME_TWICE, 'two tables of the restore get the name ' . $e[0] );
			}
			$seen[ $k ] = true;
		}
		$present = 0;
		foreach ( $imported as $ord ) {
			$present += isset( $live[ self::key( Names::temp( $tok, (int) $ord ), $ci ) ] ) ? 1 : 0;
		}
		if ( 0 === $present && $imported ) {
			return null;
		}
		if ( count( $imported ) !== $present ) {
			throw new ImportError( ImportError::INCOMPLETE, 'restore temp tables incomplete: ' . $present . '/' . count( $imported ) );
		}
		$pairs = array();
		foreach ( $set as $e ) {
			$name = (string) $e[0];
			$ord  = (int) $e[1];
			if ( isset( $live[ self::key( $name, $ci ) ] ) ) {
				$pairs[] = Connection::ident( $name ) . ' TO ' . Connection::ident( Names::backup( $tok, $ord ) );
			}
			if ( isset( $live[ self::key( Names::temp( $tok, $ord ), $ci ) ] ) ) {
				$pairs[] = Connection::ident( Names::temp( $tok, $ord ) ) . ' TO ' . Connection::ident( $name );
			}
		}
		return $pairs;
	}

	/**
	 * Wait until no other connection renames tables of the restore $tok, for
	 * at most $seconds; false when one still does. The server finishes a
	 * RENAME whose client is gone (a PHP process that was killed), and until
	 * then the list of the tables shows a state that is about to change
	 * (GitLab #1233). So every step takes this lock before it looks, and
	 * keeps it until its connection ends, which for a killed step is when
	 * the server is done with its statement. A server without named locks (a
	 * Galera cluster that refuses them) is asked for its running statements.
	 */
	public function lock( string $tok, int $seconds ): bool {
		$name = 'kamra-swap-' . substr( hash( 'sha256', (string) $this->db->scalar( 'SELECT DATABASE()' ) . "\n" . $tok ), 0, 32 );
		try {
			$got = $this->db->scalar( 'SELECT GET_LOCK(' . $this->db->quote( $name ) . ', ' . max( 0, $seconds ) . ')' );
		} catch ( SqlError $e ) {
			$got = null;
		}
		if ( null !== $got ) {
			return 1 === (int) $got;
		}
		$end = microtime( true ) + $seconds;
		while ( $this->renaming( $tok ) ) {
			if ( microtime( true ) >= $end ) {
				return false;
			}
			$this->db->scalar( 'SELECT SLEEP(' . self::LOOK . ')' );
		}
		return true;
	}

	/**
	 * Whether another connection of this database user runs a RENAME of the
	 * restore's tables.
	 */
	private function renaming( string $tok ): bool {
		try {
			return null !== $this->db->scalar(
				"SELECT 1 FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND INFO LIKE 'RENAME TABLE %'"
				. ' AND INFO LIKE ' . $this->db->quote( '%kbr' . $tok . '\\_%' ) . ' LIMIT 1'
			);
		} catch ( SqlError $e ) {
			return false; // nothing to go by
		}
	}

	/**
	 * One RENAME TABLE batch. On a lock wait timeout or a deadlock,
	 * $retry( $e ) decides: true tries again (it may wait first), false
	 * gives up for now (rename returns false); it may throw. Other errors
	 * are thrown.
	 *
	 * @param string[]               $pairs
	 * @param callable(SqlError):bool $retry
	 * @throws SqlError When the server refuses the batch.
	 */
	public function rename( array $pairs, callable $retry ): bool {
		while ( true ) {
			$t0 = microtime( true );
			try {
				$this->db->query( 'RENAME TABLE ' . implode( ', ', $pairs ) );
				$this->rename_ms = (int) round( ( microtime( true ) - $t0 ) * 1000 );
				return true;
			} catch ( SqlError $e ) {
				if ( ! in_array( $e->getCode(), self::RETRY_ERRORS, true ) ) {
					throw $e;
				}
				if ( ! $retry( $e ) ) {
					return false;
				}
			}
		}
	}

	/**
	 * Whether $e is no table's fault (SERVER_ERRORS): the same statement may
	 * go through later.
	 */
	public static function server_error( SqlError $e ): bool {
		$code = (int) $e->getCode();
		return ( $code >= 2000 && $code < 3000 ) || in_array( $code, array_merge( self::RETRY_ERRORS, self::SERVER_ERRORS ), true )
			|| 1 === preg_match( '/err(?:no|code):? (?:28|122)\b|error 28\b/i', $e->getMessage() ); // no space, over the quota: named inside a table's error
	}

	/**
	 * Whether $table has the constraint $name of $type (FOREIGN KEY, CHECK).
	 */
	public function constraint( string $table, string $name, string $type ): bool {
		return null !== $this->db->scalar(
			'SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = '
			. $this->db->quote( $table ) . ' AND CONSTRAINT_NAME = ' . $this->db->quote( $name ) . ' AND CONSTRAINT_TYPE = ' . $this->db->quote( $type )
		);
	}

	/**
	 * Drop a FOREIGN KEY or CHECK constraint, if it exists. CHECK: DROP
	 * CONSTRAINT (MariaDB, MySQL >= 8.0.19), else DROP CHECK (MySQL 8.0.16+).
	 */
	public function drop_constraint( string $table, string $name, string $type ): void {
		$alter = 'ALTER TABLE ' . Connection::ident( $table );
		if ( 'FOREIGN KEY' === $type ) {
			$this->db->try_query( $alter . ' DROP FOREIGN KEY ' . Connection::ident( $name ) );
			return;
		}
		if ( ! $this->db->try_query( $alter . ' DROP CONSTRAINT ' . Connection::ident( $name ) ) ) {
			$this->db->try_query( $alter . ' DROP CHECK ' . Connection::ident( $name ) );
		}
	}

	/**
	 * The live tables that are not in $names (the restored set) and no
	 * restore's own, always in the same order.
	 *
	 * @param string[] $names
	 * @return string[]
	 */
	public function others( array $names ): array {
		$live = $this->live();
		foreach ( $names as $name ) {
			unset( $live[ self::key( (string) $name, $this->ci() ) ] );
		}
		$out = array();
		foreach ( $live as $name ) {
			if ( ! Names::is_restore_table( $name ) ) {
				$out[] = (string) $name;
			}
		}
		sort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Drop the foreign keys of $table that followed a table into the backup
	 * set (the RENAME takes them along), to be added again to the restored
	 * table. $dropping( $name, $def ) is called for each of them before the
	 * first one is dropped, with the definition to add: DDL commits at once,
	 * so the caller notes it where a step that dies between the DROP and the
	 * ADD does not lose it (GitLab #553), and adds what it noted with
	 * add_again().
	 *
	 * The table is asked for by its name: a question about all of them at
	 * once makes the server open every table of the database, which for a
	 * network of 1,000 sites takes longer than a step (GitLab #1233).
	 *
	 * @param array<string,string>          $backups  backup table => the restored table that has its name now
	 * @param callable(string,string):void $dropping
	 * @throws SqlError When a key cannot be read or dropped.
	 */
	public function repoint( string $table, array $backups, callable $dropping ): void {
		$rows = $this->db->all(
			'SELECT CONSTRAINT_NAME AS c, REFERENCED_TABLE_NAME AS r FROM information_schema.REFERENTIAL_CONSTRAINTS'
			. ' WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ' . $this->db->quote( $table )
		);
		$tbl  = Connection::ident( $table );
		$keys = array();
		foreach ( $rows as $r ) {
			if ( isset( $backups[ (string) $r['r'] ] ) ) {
				$keys[ (string) $r['c'] ] = (string) $r['r'];
			}
		}
		if ( ! $keys ) {
			return;
		}
		$lines = explode( "\n", (string) $this->db->query( "SHOW CREATE TABLE {$tbl}" )->fetch_row()[1] );
		$drop  = array();
		foreach ( $keys as $name => $backup ) {
			foreach ( $lines as $line ) {
				$def = rtrim( trim( $line ), ',' );
				if ( 0 === strpos( $def, 'CONSTRAINT ' . Connection::ident( (string) $name ) . ' FOREIGN KEY ' ) ) {
					$dropping( (string) $name, str_replace( 'REFERENCES ' . Connection::ident( $backup ) . ' ', 'REFERENCES ' . Connection::ident( $backups[ $backup ] ) . ' ', $def ) );
					$drop[] = (string) $name;
					break;
				}
			}
		}
		foreach ( $drop as $name ) {
			$this->db->query( "ALTER TABLE {$tbl} DROP FOREIGN KEY " . Connection::ident( $name ) );
		}
	}

	/**
	 * Add a constraint that was noted before it was dropped, unless the table
	 * has it. The session's foreign_key_checks are off: a foreign key is
	 * added whether or not each row has its parent.
	 *
	 * @return bool whether it was missing
	 * @throws SqlError When it cannot be added.
	 */
	public function add_again( string $table, string $name, string $type, string $def ): bool {
		if ( $this->constraint( $table, $name, $type ) ) {
			return false;
		}
		$this->db->query( 'ALTER TABLE ' . Connection::ident( $table ) . ' ADD ' . $def );
		return true;
	}

	/**
	 * Put a restored table's constraints back, as its schema file had them
	 * (TableImporter::create): each CHECK under its own name (the temp name
	 * dropped, the CHECK added when it is missing, so a step that died in
	 * between adds it again) and each foreign key that is missing, its
	 * referenced table moved to the target prefix (a restore under another
	 * prefix moves it with the tables). $dropping( $name, $def ) is called
	 * before a CHECK's temp name is dropped, with the CHECK's name and its
	 * definition (the plugin notes it in the job first, GitLab #553), and
	 * $added( 'check' | 'fk' ) for each constraint added. Repeatable.
	 *
	 * @param array<int,array{name:string,temp:string,expr:string}> $checks
	 * @param string[]                                               $fks
	 * @param callable(string,string):void                           $dropping
	 * @param callable(string):void                                  $added
	 * @return string[] what could not be added: "table <t>, CHECK <c>: <error>" or "table <t>, <fk>: <error>"
	 */
	public function restore_constraints( string $table, array $checks, array $fks, string $src, string $dst, callable $dropping, callable $added ): array {
		$failed = array();
		$tbl    = Connection::ident( $table );
		foreach ( $checks as $c ) {
			$def = 'CONSTRAINT ' . Connection::ident( (string) $c['name'] ) . ' ' . $c['expr'];
			if ( $this->constraint( $table, (string) $c['temp'], 'CHECK' ) ) {
				$dropping( (string) $c['name'], $def );
				$this->drop_constraint( $table, (string) $c['temp'], 'CHECK' );
			}
			if ( $this->constraint( $table, (string) $c['name'], 'CHECK' ) ) {
				continue;
			}
			try {
				$this->db->query( "ALTER TABLE {$tbl} ADD {$def}" );
				$added( 'check' );
			} catch ( SqlError $e ) {
				$failed[] = 'table ' . $table . ', CHECK ' . $c['name'] . ': ' . $e->getMessage();
			}
		}
		foreach ( $fks as $fk ) {
			if ( 1 !== preg_match( '/^CONSTRAINT `((?:[^`]|``)+)` FOREIGN KEY\b/', (string) $fk, $m ) ) {
				continue;
			}
			if ( $this->constraint( $table, str_replace( '``', '`', $m[1] ), 'FOREIGN KEY' ) ) {
				continue;
			}
			try {
				$this->db->query( "ALTER TABLE {$tbl} ADD " . Names::repoint( (string) $fk, $src, $dst ) );
				$added( 'fk' );
			} catch ( SqlError $e ) {
				$failed[] = 'table ' . $table . ', ' . $m[1] . ': ' . $e->getMessage();
			}
		}
		return $failed;
	}

	/**
	 * Carry a changed table prefix into the data: the roles option
	 * <src>user_roles of the options table becomes <dst>user_roles (the
	 * snapshot's roles win over a stray row that has the new name already),
	 * and the user meta keys that start with $src (capabilities, user level,
	 * settings; <src>2_capabilities for a network's site 2) get $dst. Each
	 * site of a multisite network keeps its roles in an options table of its
	 * own, <src>2_user_roles in <src>2_options (GitLab #1178); a network's
	 * own tables (sitemeta) hold nothing under the prefix. Repeatable: a key
	 * already carried is skipped. Where a network gets the prefix of one of
	 * its sites (wp_ to wp_2_) that cannot be told: the site 2's old key looks
	 * like the main site's new one (left alone, it would make the site's
	 * administrators the main site's). There the keys go through CARRYING, a
	 * start that no prefix has, and a flag in $p, committed at once, says when
	 * none of the old ones is left; so a step that is cut can be repeated also
	 * with a table that has no transactions (GitLab #1236). Returns the meta
	 * keys changed.
	 *
	 * @param array<string,string> $tables the snapshot's table name => the table it is in now
	 */
	public static function carry_prefix( Connection $db, Progress $p, array $tables, string $src, string $dst ): int {
		if ( '' === $src ) {
			return 0; // unknown: nothing can be told apart
		}
		$keys = 0;
		// a key already carried matches the old prefix again only when the new one starts with it
		$again = 0 === strpos( $dst, $src );
		$site  = $again && isset( $tables[ $src . 'blogs' ] ) && 1 === preg_match( '/^[1-9][0-9]*_$/D', substr( $dst, strlen( $src ) ) );
		foreach ( $tables as $name => $table ) {
			$name = (string) $name;
			if ( 0 !== strpos( $name, $src ) || 1 !== preg_match( '/^((?:[1-9][0-9]*_)?)(options|usermeta)$/D', substr( $name, strlen( $src ) ), $m ) ) {
				continue;
			}
			$t = Connection::ident( $table );
			if ( 'options' === $m[2] ) {
				$old = $db->quote( $src . $m[1] . 'user_roles' );
				$new = $db->quote( $dst . $m[1] . 'user_roles' );
				if ( null !== $db->scalar( "SELECT 1 FROM {$t} WHERE option_name = {$old}" ) ) {
					$db->query( "DELETE FROM {$t} WHERE option_name = {$new}" );
					$db->query( "UPDATE {$t} SET option_name = {$new} WHERE option_name = {$old}" );
				}
				continue;
			}
			if ( ! $site ) {
				$keys += self::change_keys( $db, $t, $src, $dst, $again ? $dst : '' );
				continue;
			}
			$flag = 'prefix_carrying:' . $table;
			if ( $p->v( $flag ) < 1 ) {
				self::change_keys( $db, $t, $src, self::CARRYING, '' );
				$p->put( $flag, 1 );
				$db->query( 'COMMIT' );
			}
			$keys += self::change_keys( $db, $t, self::CARRYING, $dst, '' );
		}
		return $keys;
	}

	/**
	 * Give the user meta keys of $table (quoted) that start with $from the
	 * start $to instead, but for those that start with $but ('': none).
	 */
	private static function change_keys( Connection $db, string $table, string $from, string $to, string $but ): int {
		$db->query(
			"UPDATE {$table} SET meta_key = CONCAT(" . $db->quote( $to ) . ', SUBSTRING(meta_key, ' . ( strlen( $from ) + 1 ) . '))'
			. ' WHERE meta_key LIKE ' . $db->quote( addcslashes( $from, '\\%_' ) . '%' )
			. ( '' === $but ? '' : ' AND meta_key NOT LIKE ' . $db->quote( addcslashes( $but, '\\%_' ) . '%' ) )
		);
		return max( 0, (int) $db->raw()->affected_rows );
	}
}
