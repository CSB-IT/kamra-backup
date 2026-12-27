<?php
/**
 * What DbAdaptPhase does with the imported tables of a multisite network
 * (GitLab #126), before the swap: the network has to be numbered like a new
 * one, its sites get this network's address (NetworkAddress), and of the
 * other sites' active plugins those that cannot run here are switched off.
 * The recover phase checks the plugins of the whole network and of the main
 * site one by one; those of the other sites stay as they were, unchecked:
 * their addresses need not lead to this server yet.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use RuntimeException;
use KamraBackup\Db\Connection;
use KamraBackup\Db\SqlError;
use KamraBackup\Job\Context;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\Failure;
use KamraBackup\Job\Job;

/**
 * The imported tables of a network.
 */
final class NetworkTables {

	/** @var Context */
	private $ctx;
	/** @var Connection */
	private $db;
	/** @var Job */
	private $job;
	/** @var RestoreTarget */
	private $target;
	/** @var array<string,string> the snapshot's name without its prefix => the temp table, in the import's order */
	private $tables = array();

	public function __construct( Context $ctx, Connection $db, Job $job ) {
		$this->ctx    = $ctx;
		$this->db     = $db;
		$this->job    = $job;
		$this->target = RestoreTarget::of( $job );
		list( $src )  = $this->target->prefixes();
		foreach ( $ctx->restore()->tables() as $t ) {
			if ( 0 === strpos( $t['name'], $src ) ) {
				$this->tables[ (string) substr( $t['name'], strlen( $src ) ) ] = Names::temp( (string) $job->run( 'tok' ), $t['ord'] );
			}
		}
	}

	/**
	 * Refuse a network whose main site is not where and what this one's is:
	 * the site 1, at the network's own address, with "www." or without (GitLab
	 * #1234). The service asked the same of the snapshot's description; the
	 * tables have the last word.
	 *
	 * @throws Failure When they do not fit; nothing of the site was changed.
	 */
	public function check(): void {
		foreach ( array( 'site', 'blogs', 'sitemeta' ) as $t ) {
			if ( ! isset( $this->tables[ $t ] ) ) {
				throw new Failure( Failure::RESTORE_FRESH, 'the snapshot has no table ' . $t . ' of its multisite network' );
			}
		}
		$main = $this->db->all( 'SELECT id, domain AS d, path AS p FROM ' . $this->table( 'site' ) . ' ORDER BY id LIMIT 1' );
		if ( ! $main || 1 !== (int) $main[0]['id'] || ! $this->main_is_first( (string) $main[0]['d'], (string) $main[0]['p'] ) ) {
			throw new Failure( Failure::RESTORE_FRESH, 'the first site of the snapshot\'s multisite network is not its main site; restore it with a portable package or the restorer (wpkamra-restore.php)' );
		}
	}

	/** Whether the site 1 stands at the network's address, and no other one stands there exactly. */
	private function main_is_first( string $domain, string $path ): bool {
		$net  = array(
			'domain' => $domain,
			'path'   => $path,
		);
		$rows = $this->db->all( 'SELECT blog_id AS id, domain, path FROM ' . $this->table( 'blogs' ) . ' WHERE blog_id = 1 OR (domain = ' . $this->db->quote( $domain ) . ' AND path = ' . $this->db->quote( $path ) . ') ORDER BY blog_id' );
		return 1 === count( $rows ) && 1 === (int) $rows[0]['id'] && NetworkAddress::at_home( $rows[0], $net );
	}

	/**
	 * Give the network's sites this network's address. Kept in the job for
	 * the report ('network').
	 *
	 * @throws Failure When two sites would get one address, or a table does not allow it.
	 */
	public function move( Progress $p ): void {
		$net = $this->ctx->env->network();
		if ( null === $net ) {
			throw new Failure( Failure::RESTORE_FRESH, 'this WordPress is no multisite network any more' );
		}
		try {
			$done = $this->address( $p )->change( $net['home'], $net['subdomain'] );
		} catch ( SqlError $e ) {
			throw $e; // of the database, not of the network
		} catch ( RuntimeException $e ) {
			throw new Failure( Failure::RESTORE_FRESH, $e->getMessage() );
		}
		$this->job->set_run( 'network', $done );
		$this->job->count( 'restore_network_moved' );
	}

	/** For the URL replace, after move(). */
	public function hosts( Progress $p ): array {
		return $this->address( $p )->hosts();
	}

	private function address( Progress $p ): NetworkAddress {
		list( , $dst ) = $this->target->prefixes();
		return new NetworkAddress( $this->db, $p, $dst, $this->tables );
	}

	/**
	 * Switch off, on each site but the main one, the plugins that cannot run
	 * with this PHP and the WordPress chosen (the compatibility listing), and
	 * other copies of Kamra Backup; the same in the lists of further networks
	 * of the install. What is switched off is kept in the job
	 * ('subsite_plugins_off') before it is written, so a step that died says
	 * it too. False: the time is up, the cursor 'sub' has the last table done.
	 */
	public function plugins( Deadline $deadline ): bool {
		$off  = $this->cannot_run();
		$last = (string) $this->job->cursor( 'sub', '' );
		$seen = '' === $last;
		foreach ( $this->tables as $name => $table ) {
			$name = (string) $name;
			if ( ! $seen ) {
				$seen = $name === $last;
				continue;
			}
			if ( 'sitemeta' === $name ) {
				$this->switch_off( $table, 'meta_value', "meta_key = 'active_sitewide_plugins' AND site_id <> 1", 'site_id', $off );
			} elseif ( 1 === preg_match( '/^[1-9][0-9]*_options$/D', $name ) ) {
				$this->switch_off( $table, 'option_value', "option_name = 'active_plugins'", '', $off );
			} else {
				continue;
			}
			$this->job->work();
			$this->job->set_cursor( 'sub', $name );
			if ( $deadline->expired() ) {
				return false;
			}
		}
		$this->job->set_cursor( 'sub', null );
		return true;
	}

	/**
	 * The plugin files the listing found a problem with, in the core mode chosen.
	 *
	 * @return array<string,true>
	 */
	private function cannot_run(): array {
		$key = Fresh::KEEP === Fresh::core( $this->job ) ? 'problem_keep' : 'problem_exact';
		$out = array();
		foreach ( (array) ( ( (array) $this->job->run( 'compat', array() ) )['extensions'] ?? array() ) as $e ) {
			if ( 'plugin' === $e['type'] && '' !== (string) $e[ $key ] ) {
				$out[ (string) $e['file'] ] = true;
			}
		}
		return $out;
	}

	/**
	 * Take the plugins $off, and other copies of this one, out of the lists
	 * in $column of the rows $where. A site's list has the files as values, a
	 * network's as keys.
	 *
	 * @param string             $id  the column that tells the rows apart ('' there is one row)
	 * @param array<string,true> $off
	 */
	private function switch_off( string $table, string $column, string $where, string $id, array $off ): void {
		$t    = Connection::ident( $table );
		$mine = $this->ctx->env->plugin_basename();
		foreach ( $this->db->all( 'SELECT ' . ( '' === $id ? '0' : $id ) . " AS id, {$column} AS v FROM {$t} WHERE {$where}" ) as $r ) {
			$was = @unserialize( (string) $r['v'], array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- WordPress's own serialized option value, no objects allowed
			if ( ! is_array( $was ) ) {
				continue;
			}
			$keep  = array();
			$gone  = array();
			$sites = '' === $id;
			foreach ( $was as $k => $v ) {
				$file = $sites ? $v : $k;
				if ( ! is_string( $file ) || $file === $mine || ( ! isset( $off[ $file ] ) && basename( $file ) !== basename( $mine ) ) ) {
					$keep[ $k ] = $v;
				} elseif ( isset( $off[ $file ] ) ) {
					$gone[] = $file;
				}
			}
			if ( count( $keep ) === count( $was ) ) {
				continue;
			}
			if ( $gone ) {
				$this->job->set_run( 'subsite_plugins_off', array_values( array_unique( array_merge( (array) $this->job->run( 'subsite_plugins_off', array() ), $gone ) ) ) );
				$this->ctx->checkpoint( $this->job );
			}
			$new = $this->db->quote( serialize( $sites ? array_values( $keep ) : $keep ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- WordPress stores its plugin lists serialized
			$this->db->query( "UPDATE {$t} SET {$column} = {$new} WHERE {$where}" . ( $sites ? '' : " AND {$id} = " . (int) $r['id'] ) );
			$this->job->count( 'restore_subsite_plugins_adjusted' );
		}
	}

	private function table( string $t ): string {
		return Connection::ident( $this->tables[ $t ] );
	}
}
