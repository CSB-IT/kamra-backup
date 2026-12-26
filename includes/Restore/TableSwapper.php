<?php
/**
 * The database swap engine the plugin's restore (DbSwapPhase) and the
 * standalone restorer (KamraRestore\Importer) share (GitLab #669): the
 * imported temp tables switched live with one RENAME TABLE batch, the
 * restored tables' constraints put back, and a changed table prefix
 * carried into the data. WordPress-free; the callers keep their own steps
 * around it (the plugin's options copy and its foreign keys of other
 * tables, the restorer's progress flags), their retry policy, counters and
 * failure codes. Every step checks the database first, so it can repeat.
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
	 * own tables (sitemeta) hold nothing under the prefix. Idempotent: a key
	 * already carried is skipped, but for a network that gets the prefix of
	 * one of its sites (wp_ to wp_2_): there the site 2's old key looks like
	 * the main site's new one, so nothing is skipped (left alone, it would
	 * make the site's administrators the main site's); the restorer, the only
	 * caller with networks, runs this in one transaction with its flag.
	 * Returns the meta keys changed.
	 *
	 * @param array<string,string> $tables the snapshot's table name => the table it is in now
	 */
	public static function carry_prefix( Connection $db, array $tables, string $src, string $dst ): int {
		if ( '' === $src ) {
			return 0; // unknown: nothing can be told apart
		}
		$keys = 0;
		// a key already carried matches the old prefix again only when the new one starts with it
		$skip = 0 === strpos( $dst, $src )
			&& ( ! isset( $tables[ $src . 'blogs' ] ) || 1 !== preg_match( '/^[1-9][0-9]*_$/D', substr( $dst, strlen( $src ) ) ) );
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
			$db->query(
				"UPDATE {$t} SET meta_key = CONCAT(" . $db->quote( $dst ) . ', SUBSTRING(meta_key, ' . ( strlen( $src ) + 1 ) . '))'
				. ' WHERE meta_key LIKE ' . $db->quote( addcslashes( $src, '\\%_' ) . '%' )
				. ( $skip ? ' AND meta_key NOT LIKE ' . $db->quote( addcslashes( $dst, '\\%_' ) . '%' ) : '' )
			);
			$keys += max( 0, (int) $db->raw()->affected_rows );
		}
		return $keys;
	}
}
