<?php
/**
 * One site of a multisite network out of the network's snapshot (GitLab #126,
 * docs/PLAN-1.4-MULTISITE.md 5.2): the sites that can be chosen, and the
 * "selected" scope that a choice stands for, its tables ("wp_2_*") and its
 * uploads folder. The service knows no subsites, and the restore only
 * recognises such a scope (in_scope()).
 *
 * What the snapshot holds is not known here before the restore, so the
 * tables are those that the site has now, those of its last backup and
 * WordPress's own; a name that the snapshot does not have is passed over.
 * The restore's plan, which has the snapshot's time and its list of tables,
 * looks again (refuse_later(), refuse_absent(); GitLab #1235).
 *
 * Refused, before anything is asked of the service: a site that the network
 * does not have (any more), the main site, whose tables or uploads have no
 * number of their own, a site flagged for deletion, and one that was created
 * after the snapshot, in which its number is nobody's or another site's.
 *
 * WordPress glue (the texts are for the administrator).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use RuntimeException;
use KamraBackup\Backup\Environment;
use KamraBackup\Backup\Roots;
use KamraBackup\Db\Connection;
use KamraBackup\Db\SqlError;
use KamraBackup\Db\TableLister;
use KamraBackup\Job\Context;
use KamraBackup\Job\Failure;
use KamraBackup\Store\DbTables;
use KamraBackup\Wire;

/**
 * The network's sites, for a restore of one.
 */
final class Subsites {

	/** The Restore screen lists up to this many sites; in a larger network the site is typed in. */
	const MAX_LISTED = 200;

	/** WordPress's tables of each site ($wpdb->tables; the later blogmeta and the like are the network's). */
	const TABLES = array( 'commentmeta', 'comments', 'links', 'options', 'postmeta', 'posts', 'term_relationships', 'term_taxonomy', 'termmeta', 'terms' );

	/** @var Connection */
	private $db;
	/** @var string the network's table prefix */
	private $prefix;
	/** @var int */
	private $main;

	public function __construct( Connection $db, string $prefix, int $main_site ) {
		$this->db     = $db;
		$this->prefix = $prefix;
		$this->main   = $main_site;
	}

	/**
	 * The sites to choose from (listed()); null where they are too many for
	 * a list or cannot be read. None on a single site.
	 *
	 * @return array<int,string>|null
	 */
	public static function choices( Environment $env ): ?array {
		try {
			return self::with(
				$env,
				static function ( self $s ): ?array {
					return $s->listed();
				}
			);
		} catch ( SqlError $e ) {
			return null;
		} catch ( RuntimeException $e ) {
			return array(); // no network
		}
	}

	/**
	 * The restore that a chosen site stands for.
	 *
	 * @param string $which    the site's number or address
	 * @param string $snapshot the snapshot's id
	 * @return array{address:string,tables:string,scope:array{kind:string,tables:string[],paths:string[]}}
	 * @throws RuntimeException With a message for the administrator.
	 */
	public static function choose( Context $ctx, string $which, string $snapshot ): array {
		$known   = ( new DbTables( $ctx->store ) )->names();
		$content = Setup::content_rel( Roots::from_env( $ctx->env, $ctx->config->excludes() ) );
		return self::with(
			$ctx->env,
			static function ( self $s ) use ( $which, $snapshot, $known, $content ): array {
				$site = $s->find( $which );
				$s->check( $site, $snapshot );
				return array(
					'address' => $site['address'],
					'tables'  => $s->prefix . $site['id'] . '_*',
					'scope'   => $s->scope( $site, $known, $content ),
				);
			}
		);
	}

	/**
	 * What a restore of one site leaves as it is, said before it starts.
	 *
	 * @return string[]
	 */
	public static function limits(): array {
		return array(
			__( 'Users, and which role they have on the site, are not restored: the network keeps them for all of its sites together.', 'kamra-backup' ),
			__( 'The network’s own settings and tables are not restored, nor are tables that a plugin keeps for all sites together.', 'kamra-backup' ),
			__( 'Plugins and themes are not restored. The site switches back to those it used at the time of the snapshot; check that the network still has them.', 'kamra-backup' ),
			__( 'The site’s address in the network stays as it is. If it has changed since the snapshot, the restored settings and content name the old one.', 'kamra-backup' ),
			__( 'Tables that the site got after the snapshot stay. A plugin’s table that is missing from the site and from its last backup is not restored: name it under “Selected tables and folders”.', 'kamra-backup' ),
		);
	}

	/**
	 * @return mixed what $then returns
	 * @throws RuntimeException On a single site; SqlError on a database error.
	 */
	private static function with( Environment $env, callable $then ) {
		$net = $env->network();
		if ( null === $net ) {
			throw new RuntimeException( __( 'This WordPress is not a multisite network.', 'kamra-backup' ) );
		}
		$db = Connection::open( $env->db_params() );
		try {
			return $then( new self( $db, $env->table_prefix(), $net['main_site'] ) );
		} finally {
			$db->close();
		}
	}

	/**
	 * The addresses of the sites that can be restored by themselves, by
	 * their numbers; null when there are more than MAX_LISTED.
	 *
	 * @return array<int,string>|null
	 * @throws SqlError On an SQL error.
	 */
	public function listed(): ?array {
		$rows = $this->rows( 'deleted = 0 AND blog_id NOT IN (1, ' . $this->main . ') ORDER BY domain, path LIMIT ' . ( self::MAX_LISTED + 1 ) );
		if ( count( $rows ) > self::MAX_LISTED ) {
			return null;
		}
		return array_column( $rows, 'address', 'id' );
	}

	/**
	 * The site with a number or an address (with or without "https://").
	 *
	 * @return array{id:int,address:string,registered:string,deleted:bool}
	 * @throws RuntimeException When the network has no such site; SqlError on an SQL error.
	 */
	public function find( string $which ): array {
		$which = trim( $which );
		if ( '' === $which ) {
			throw new RuntimeException( __( 'Choose the site of the network to restore.', 'kamra-backup' ) );
		}
		if ( 1 === preg_match( '/^[0-9]{1,18}$/D', $which ) ) {
			$rows = $this->rows( 'blog_id = ' . (int) $which );
		} else {
			$at   = explode( '/', (string) preg_replace( '~^https?://~i', '', $which ), 2 );
			$path = trim( $at[1] ?? '', '/' );
			$rows = $this->rows( 'domain = ' . $this->db->quote( $at[0] ) . ' AND path = ' . $this->db->quote( '' === $path ? '/' : '/' . $path . '/' ) . ' LIMIT 1' );
		}
		if ( ! $rows ) {
			/* translators: %s: what the administrator gave, a number or an address */
			throw new RuntimeException( sprintf( __( 'This network has no site with the number or address %s. A site that was deleted for good comes back only with a restore of the whole network.', 'kamra-backup' ), $which ) );
		}
		return $rows[0];
	}

	/**
	 * Refuse a site that a snapshot cannot give back by itself.
	 *
	 * @param array{id:int,address:string,registered:string,deleted:bool} $site
	 * @throws RuntimeException With a message for the administrator.
	 */
	public function check( array $site, string $snapshot ): void {
		if ( 1 === $site['id'] || $this->main === $site['id'] ) {
			/* translators: %s: address of a site */
			throw new RuntimeException( sprintf( __( 'The site %s cannot be restored by itself: the tables of the network’s first site and the uploads of its main site are not kept apart from the rest. Restore everything, or name the tables and folders under “Selected tables and folders”.', 'kamra-backup' ), $site['address'] ) );
		}
		if ( $site['deleted'] ) {
			/* translators: %s: address of a site */
			throw new RuntimeException( sprintf( __( 'The site %s is flagged for deletion. Remove the flag under Network Admin → Sites first.', 'kamra-backup' ), $site['address'] ) );
		}
		// recorded after the database was dumped: a site made in between passes here, and the plan refuses it
		if ( self::later( $site['registered'], self::taken( $snapshot ) ) ) {
			/* translators: 1: address of a site, 2: its number */
			throw new RuntimeException( sprintf( __( 'The site %1$s was created after this snapshot, in which its number, %2$s, belongs to no site or to another one. Choose a newer snapshot.', 'kamra-backup' ), $site['address'], $site['id'] ) );
		}
	}

	/** Whether a site registered at $registered (UTC) is newer than $time; false where one of them is not known. */
	private static function later( string $registered, int $time ): bool {
		$since = strtotime( $registered . ' UTC' ); // no or a negative time for 0000-00-00
		return $time > 0 && false !== $since && $since > $time;
	}

	/**
	 * The numbers of the sites whose restore a scope is: it names each of
	 * WordPress's tables of a site (scope()).
	 *
	 * @param string[] $tables the scope's
	 * @return int[]
	 */
	public static function in_scope( array $tables, string $prefix ): array {
		$named = array_flip( $tables );
		$out   = array();
		foreach ( $tables as $t ) {
			if ( 1 !== preg_match( '/^' . preg_quote( $prefix, '/' ) . '([1-9][0-9]{0,17})_options$/D', $t, $m ) ) {
				continue;
			}
			foreach ( self::TABLES as $w ) {
				if ( ! isset( $named[ $prefix . $m[1] . '_' . $w ] ) ) {
					continue 2;
				}
			}
			$out[] = (int) $m[1];
		}
		return $out;
	}

	/**
	 * Refuse the restore of a site that was created after the backup began,
	 * by the snapshot's own time.
	 *
	 * @param string[] $tables the scope's
	 * @param int      $time   the snapshot's
	 * @throws Failure When it is newer; nothing was changed. SqlError on an SQL error.
	 */
	public static function refuse_later( Environment $env, array $tables, int $time ): void {
		$ids = self::in_scope( $tables, $env->table_prefix() );
		$net = $ids ? $env->network() : null;
		if ( null === $net ) {
			return;
		}
		$db = Connection::open( $env->db_params() );
		try {
			foreach ( ( new self( $db, $env->table_prefix(), $net['main_site'] ) )->rows( 'blog_id IN (' . implode( ', ', $ids ) . ')' ) as $site ) {
				if ( self::later( $site['registered'], $time ) ) {
					throw new Failure( Failure::RESTORE_SUBSITE, sprintf( 'the site %s (number %d) was created at %s UTC, after the backup of the snapshot began (%s UTC)', $site['address'], $site['id'], $site['registered'], gmdate( 'Y-m-d H:i:s', $time ) ) );
				}
			}
		} finally {
			$db->close();
		}
	}

	/**
	 * Refuse the restore of a site of which the snapshot has none of
	 * WordPress's tables: nothing of it would come back, and the restore
	 * would end as done.
	 *
	 * @param string[] $tables the scope's
	 * @param string[] $has    those of them that the snapshot has
	 * @throws Failure When there are none; nothing was changed.
	 */
	public static function refuse_absent( array $tables, array $has, string $prefix ): void {
		$has = array_flip( array_map( 'strtolower', $has ) );
		foreach ( self::in_scope( $tables, $prefix ) as $id ) {
			foreach ( self::TABLES as $w ) {
				if ( isset( $has[ strtolower( $prefix . $id . '_' . $w ) ] ) ) {
					continue 2;
				}
			}
			throw new Failure( Failure::RESTORE_SUBSITE, sprintf( 'the snapshot has none of WordPress\'s tables of the site number %d (%s)', $id, $prefix . $id . '_*' ) );
		}
	}

	/**
	 * When the service recorded a snapshot, from its id (a UUID of version 7
	 * begins with the time in milliseconds); 0: the id does not say.
	 */
	public static function taken( string $snapshot ): int {
		return 1 === preg_match( '/^([0-9a-f]{8})-([0-9a-f]{4})-7[0-9a-f]{3}-/D', strtolower( $snapshot ), $m ) ? intdiv( (int) hexdec( $m[1] . $m[2] ), 1000 ) : 0;
	}

	/**
	 * The site's tables and uploads as a restore's scope.
	 *
	 * @param array{id:int,address:string,registered:string,deleted:bool} $site
	 * @param string[]                                                    $known   the tables of the last backup
	 * @param string                                                      $content the content directory's area path
	 * @return array{kind:string,tables:string[],paths:string[]}
	 * @throws RuntimeException When the tables are too many; SqlError on an SQL error.
	 */
	public function scope( array $site, array $known, string $content ): array {
		$own   = $this->prefix . $site['id'] . '_';
		$ci    = $this->db->case_insensitive_names();
		$live  = TableLister::tables( $this->db, $this->prefix, false );
		$names = array();
		foreach ( array_diff( array_merge( $live['tables'], $known ), $live['skipped'] ) as $t ) {
			if ( 0 === ( $ci ? strncasecmp( $t, $own, strlen( $own ) ) : strncmp( $t, $own, strlen( $own ) ) ) ) {
				$names[ $t ] = true;
			}
		}
		foreach ( self::TABLES as $t ) {
			$names[ $own . $t ] = true;
			if ( $ci ) {
				$names[ strtolower( $own . $t ) ] = true; // as such a server stores them
			}
		}
		if ( count( $names ) > Wire::MAX_SCOPE_TABLES ) {
			/* translators: 1: address of a site, 2: the largest number of tables */
			throw new RuntimeException( sprintf( __( 'The site %1$s has more than %2$s tables, too many to restore it by itself. Restore the whole network.', 'kamra-backup' ), $site['address'], number_format_i18n( Wire::MAX_SCOPE_TABLES ) ) );
		}
		$tables = array_map( 'strval', array_keys( $names ) );
		sort( $tables, SORT_STRING );
		return array(
			'kind'   => Wire::SCOPE_SELECTED,
			'tables' => $tables,
			'paths'  => array( $content . '/uploads/sites/' . $site['id'], $content . '/blogs.dir/' . $site['id'] ),
		);
	}

	/**
	 * Rows of the network's list of sites, read past WordPress's cache.
	 *
	 * @return array<int,array{id:int,address:string,registered:string,deleted:bool}>
	 * @throws SqlError On an SQL error.
	 */
	private function rows( string $where ): array {
		$out = array();
		foreach ( $this->db->all( 'SELECT blog_id, domain, path, registered, deleted FROM ' . Connection::ident( $this->prefix . 'blogs' ) . ' WHERE ' . $where ) as $r ) {
			$out[] = array(
				'id'         => (int) $r['blog_id'],
				'address'    => rtrim( $r['domain'] . $r['path'], '/' ),
				'registered' => (string) $r['registered'],
				'deleted'    => (int) $r['deleted'] > 0,
			);
		}
		return $out;
	}
}
