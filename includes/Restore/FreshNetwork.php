<?php
/**
 * Whether this WordPress is an empty multisite network onto which a
 * network's snapshot can be restored with a restore key (GitLab #126;
 * docs/PLUGIN.md "Restore onto a fresh WordPress"). WordPress itself made
 * the network (Tools > Network Setup), so wp-config.php is right and stays;
 * everything else is replaced. Asked before the restore key is used
 * (Plugin::restore_existing_site) and again by the plan, before anything is
 * written (FreshTarget); there the sites that this very restore brought before
 * it was cut are no obstacle (FreshSwitch, GitLab #1232).
 *
 * WordPress-free.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use KamraBackup\Db\Connection;

/**
 * The empty network a restore needs.
 */
final class FreshNetwork {

	/** It has sites besides its main one, which the restore would remove. */
	const SITES = 'sites';
	/** Its main site or network is not number 1, as the snapshot's are. */
	const MAIN = 'main';
	/** Its main site is not at the address the network has in wp-config.php, or at one that a network cannot have. */
	const ADDRESS = 'address';
	/** The database has tables that the snapshot's sites would replace, of another WordPress. */
	const TABLES = 'tables';

	/**
	 * What stands in the way of a restore onto this network ('' nothing).
	 *
	 * @param array{id:int,main_site:int,sites:int,subdomain:bool,domain:string,path:string,home:string,sunrise:bool} $net  Environment::network()
	 * @param FreshSwitch|null                                                                                        $again a restart of a restore that has switched its tables
	 */
	public static function problem( array $net, Connection $db, string $prefix, ?FreshSwitch $again = null ): string {
		if ( $net['sites'] > 1 && ( null === $again || ! $again->brought( $db, Connection::ident( $prefix . 'blogs' ) ) ) ) {
			return self::SITES;
		}
		if ( 1 !== $net['id'] || 1 !== $net['main_site'] ) {
			return self::MAIN;
		}
		$at = NetworkAddress::parts( $net['home'] );
		if ( null === $at || strtolower( $net['domain'] ) !== $at['domain'] || $net['path'] !== $at['path'] || ! NetworkAddress::allowed( $net['home'], $net['subdomain'] ) ) {
			return self::ADDRESS;
		}
		return self::others( $db, $prefix, $again ) ? self::TABLES : '';
	}

	/**
	 * For the job's technical detail; the screens have their own words
	 * (FreshFlow).
	 */
	public static function text( string $problem ): string {
		$texts = array(
			self::SITES   => 'this multisite network has other sites already; a network is only restored onto one with nothing but its main site',
			self::MAIN    => 'the main site of this multisite network is not its first site',
			self::ADDRESS => 'the main site of this multisite network is not at the network\'s own address, or that address has a port',
			self::TABLES  => 'this database holds the tables of another WordPress whose table prefix begins with this network\'s; they would be replaced',
		);
		return $texts[ $problem ] ?? $problem;
	}

	/**
	 * Whether the database holds the options table of a site with a number
	 * under $prefix (wp_2_options): this network has no such site, so it is
	 * another install's (its prefix is wp_2_), or what a deleted network left.
	 * The snapshot's site 2 would take its tables' names. Not counted: those
	 * that $again brought.
	 */
	private static function others( Connection $db, string $prefix, ?FreshSwitch $again ): bool {
		$like = $db->quote( addcslashes( $prefix, '\\%_' ) . '%\\_options' );
		foreach ( $db->all( "SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE {$like}" ) as $r ) {
			$n = self::site_of( (string) $r['t'], $prefix );
			if ( 0 !== $n && ( null === $again || ! $again->has_number( $n ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The number of the site whose options table this is; 0: of none.
	 */
	public static function site_of( string $table, string $prefix ): int {
		return 1 === preg_match( '/^([1-9][0-9]{0,17})_options$/Di', substr( $table, strlen( $prefix ) ), $m ) && 0 === stripos( $table, $prefix ) ? (int) $m[1] : 0;
	}
}
