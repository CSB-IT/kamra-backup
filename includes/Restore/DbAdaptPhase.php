<?php
/**
 * Adapts the imported tables to this site before the swap (WP 2.2, restore
 * onto a fresh WordPress; Restore\Fresh). Nothing else restores do: an
 * in-place restore returns at once.
 *
 * Steps (cursor "step"), all on the temp tables kbr<tok>_<n>, so the site
 * never runs with half-adapted data:
 *  - prefix: when the snapshot's table prefix differs from this site's,
 *    options.<prefix>user_roles and the usermeta keys that start with the
 *    snapshot's prefix (capabilities, user level, settings) get this site's
 *    (the tables themselves get their names at the swap); idempotent, but
 *    for some networks, so of a network in one transaction with its flag;
 *  - network, subsites: of a multisite network only (NetworkTables, GitLab
 *    #126): the addresses of its sites, and the plugins of the other sites
 *    that cannot run here;
 *  - urls: the snapshot's home and siteurl (read from the imported options)
 *    are replaced by this site's in every text column of every imported
 *    table whose rows can be told apart, serialization-safe and in one
 *    pass (Replacer, DbReplace: shared with the standalone restorer), 200
 *    rows per transaction with the cursor in the progress table, so a
 *    killed tick never replaces a row twice; the rows of each committed
 *    batch count as work (the service's no-progress limit). A value that
 *    no longer fits its column with the new address keeps the old one and
 *    is reported (restore_url_value_kept). The plugin's own options are
 *    copied from the live table at the swap and never replaced.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use KamraBackup\Db\Connection;
use KamraBackup\Job\Context;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\Job;
use KamraBackup\Job\Phase;

defined( 'ABSPATH' ) || exit;

/**
 * The fresh restore's table adaptation phase.
 */
final class DbAdaptPhase implements Phase {

	/** @var Context */
	private $ctx;
	/** @var RestoreTarget */
	private $target;

	public function __construct( Context $ctx ) {
		$this->ctx = $ctx;
	}

	public function step( Job $job, Deadline $deadline ): bool {
		$this->target = RestoreTarget::of( $job );
		if ( ! $this->target->adapts() || ! $this->ctx->restore()->tables() ) {
			return true;
		}
		$tok = (string) $job->run( 'tok' );
		$db  = Setup::db( $this->ctx );
		try {
			while ( ! $deadline->expired() ) {
				switch ( $job->cursor( 'step', 'prefix' ) ) {
					case 'prefix':
						$network = SnapshotFacts::of( $job )->multisite;
						if ( $network ) {
							( new NetworkTables( $this->ctx, $db, $job ) )->check();
						}
						$this->carry_prefix( $job, $db, $tok, $network );
						$job->set_cursor( 'step', $network ? 'network' : 'urls' );
						break;
					case 'network':
						( new NetworkTables( $this->ctx, $db, $job ) )->move( new Progress( $db, $tok ) );
						$job->set_cursor( 'step', 'subsites' );
						break;
					case 'subsites':
						if ( ! ( new NetworkTables( $this->ctx, $db, $job ) )->plugins( $deadline ) ) {
							return false;
						}
						$job->set_cursor( 'step', 'urls' );
						break;
					case 'urls':
						if ( ! $this->urls( $job, $db, $tok, $deadline ) ) {
							return false;
						}
						$job->set_cursor( 'step', 'done' );
						break;
					default:
						return true;
				}
				$this->ctx->checkpoint( $job );
			}
			return false;
		} finally {
			$db->close();
		}
	}

	/**
	 * The temp table a snapshot table was imported into, or ''.
	 */
	private function temp_of( string $tok, string $snapshot_name ): string {
		foreach ( $this->ctx->restore()->tables() as $t ) {
			if ( $t['name'] === $snapshot_name ) {
				return Names::temp( $tok, $t['ord'] );
			}
		}
		return '';
	}

	private function carry_prefix( Job $job, Connection $db, string $tok, bool $network ): void {
		list( $src, $dst ) = $this->target->prefixes();
		if ( $src === $dst ) {
			return;
		}
		$tables = array();
		foreach ( $this->ctx->restore()->tables() as $t ) {
			$tables[ $t['name'] ] = Names::temp( $tok, $t['ord'] );
		}
		$p    = new Progress( $db, $tok );
		$keys = $network ? self::carry_network_prefix( $db, $p, $tables, $src, $dst ) : TableSwapper::carry_prefix( $db, $p, $tables, $src, $dst );
		if ( isset( $tables[ $src . 'usermeta' ] ) ) {
			$job->count( 'restore_prefix_meta_keys', $keys );
		}
		$job->count( 'restore_prefix_carried' );
	}

	/**
	 * A whole network at once, with a flag, as in the standalone restorer:
	 * with InnoDB a step that is cut leaves nothing, and one that is
	 * repeated changes nothing also without transactions
	 * (TableSwapper::carry_prefix).
	 *
	 * @param array<string,string> $tables
	 */
	private static function carry_network_prefix( Connection $db, Progress $p, array $tables, string $src, string $dst ): int {
		if ( $p->v( 'prefix' ) > 0 ) {
			return 0;
		}
		$db->query( 'SET autocommit = 0' );
		try {
			$keys = TableSwapper::carry_prefix( $db, $p, $tables, $src, $dst );
			$p->put( 'prefix', 1 );
			$db->query( 'COMMIT' );
			return $keys;
		} catch ( \Throwable $e ) {
			$db->try_query( 'ROLLBACK' );
			throw $e;
		} finally {
			$db->query( 'SET autocommit = 1' );
		}
	}

	private function urls( Job $job, Connection $db, string $tok, Deadline $deadline ): bool {
		list( $src ) = $this->target->prefixes();
		if ( null === $job->run( 'url_pairs' ) ) {
			$options = $this->temp_of( $tok, $src . 'options' );
			$old     = array(
				'home'    => '',
				'siteurl' => '',
			);
			if ( '' !== $options ) {
				foreach ( $db->all( 'SELECT option_name AS n, option_value AS v FROM ' . Connection::ident( $options ) . " WHERE option_name IN ('home', 'siteurl')" ) as $r ) {
					$old[ (string) $r['n'] ] = (string) $r['v'];
				}
			}
			$meta  = $this->ctx->env->site_meta();
			$pairs = array();
			foreach ( array(
				array( $old['siteurl'], (string) $meta['site_url'] ),
				array( $old['home'], (string) $meta['home'] ),
			) as $p ) {
				$from = rtrim( $p[0], '/' );
				$to   = rtrim( $p[1], '/' );
				if ( '' !== $from && '' !== $to && $from !== $to && 1 === preg_match( '#^https?://[^/\s]+#i', $from ) ) {
					$pairs[] = array( $from, $to );
				}
			}
			$job->set_run( 'url_pairs', $pairs );
			$this->ctx->checkpoint( $job );
		}
		$pairs = (array) $job->run( 'url_pairs', array() );
		$p     = new Progress( $db, $tok );
		$r     = SnapshotFacts::of( $job )->multisite ? new Replacer( $pairs, ( new NetworkTables( $this->ctx, $db, $job ) )->hosts( $p ) ) : new Replacer( $pairs );
		if ( ! $r->active() ) {
			return true;
		}
		$tables = array();
		$labels = array();
		foreach ( $this->ctx->restore()->tables() as $t ) {
			$tables[ $t['ord'] ] = Names::temp( $tok, $t['ord'] );
			$labels[ $t['ord'] ] = $this->target->final_name( $t['name'] );
		}
		$replace = new DbReplace( $db, $p, $r );
		$done    = $replace->run( $tables, microtime( true ) + max( 1.0, $deadline->remaining() ), $labels );
		$job->count( 'restore_url_rows', $replace->rows );
		$job->work( $replace->scanned ); // progress the service sees (its no-progress limit, GitLab #549)
		foreach ( $replace->warnings as $w ) {
			$job->warn( 'restore_url_not_replaced', '', $w );
		}
		foreach ( $replace->kept as $w ) {
			$job->warn( 'restore_url_value_kept', '', $w ); // GitLab #617
		}
		if ( $replace->kept_count > 0 ) {
			$job->count( 'restore_url_values_kept', $replace->kept_count );
		}
		if ( $r->broken > 0 ) {
			$job->count( 'restore_url_values_unparsed', $r->broken );
		}
		return $done;
	}
}
