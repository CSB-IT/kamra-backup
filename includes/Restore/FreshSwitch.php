<?php
/**
 * Remembers that a fresh restore (Fresh) has put its snapshot's sites onto a
 * multisite network (GitLab #1232). Such a restore needs an empty network
 * (FreshNetwork); when it ends after the switch of the tables and before its
 * report, the network holds the snapshot's sites, and only a restart of the
 * same restore can finish it: switch the plugins and the theme on and write
 * the report. That restart, and nothing else, passes the check:
 *
 *  - it is the restore recorded for this site, of the same snapshot of the
 *    same site, asked for with the same key: a new pairing, the report, or a
 *    restore of any other kind that switches tables forgets the note;
 *  - its tables were really switched: noted right after, or, when the process
 *    died in between, seen in the database (its set is swapped, TableSet);
 *  - every site that the network has now came with the snapshot: the number
 *    and the time a site was made are compared, so a site that somebody added
 *    since, or made by hand in a network that was never switched, is not
 *    taken for one of them.
 *
 * WordPress-free.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use KamraBackup\Db\Connection;
use KamraBackup\Db\SqlError;
use KamraBackup\Store\Kv;

/**
 * The note of a fresh restore's switch.
 */
final class FreshSwitch {

	/** Kv: JSON mode, snapshot_id, source_site_id, tok, done, sites (id => time made), numbers (of the restored <prefix>N_options). */
	const KV = 'restore_fresh_switch';

	/** @var array<string,mixed> */
	private $note;

	/**
	 * @param array<string,mixed> $note
	 */
	private function __construct( array $note ) {
		$this->note = $note;
	}

	/**
	 * Before the first table is switched: which sites come. Committed by the
	 * caller before the switch.
	 *
	 * @param string   $tok    the restore's token
	 * @param string   $blogs  the imported blogs table, quoted
	 * @param string[] $tables the names of the restored tables
	 * @param string   $prefix the network's table prefix
	 */
	public static function plan( Kv $kv, Connection $db, string $tok, string $blogs, array $tables, string $prefix ): void {
		$rec = Fresh::recorded( $kv );
		if ( null === $rec ) {
			return;
		}
		$numbers = array();
		foreach ( $tables as $t ) {
			$n = FreshNetwork::site_of( (string) $t, $prefix );
			if ( 0 !== $n ) {
				$numbers[] = $n;
			}
		}
		$again = null !== self::of( $kv, $db ); // a restart: the network holds the snapshot's sites already
		try {
			$sites = self::sites( $db, $blogs );
		} catch ( SqlError $e ) {
			self::forget( $kv ); // no blogs table of WordPress's: the restore goes on, a restart is refused
			return;
		}
		$kv->set(
			self::KV,
			(string) json_encode(
				self::key( $rec ) + array(
					'tok'     => $tok,
					'done'    => $again,
					'sites'   => $sites,
					'numbers' => $numbers,
				)
			)
		);
	}

	/**
	 * Every table is switched.
	 */
	public static function done( Kv $kv, string $tok ): void {
		$note = json_decode( (string) $kv->get( self::KV ), true );
		if ( is_array( $note ) && ( $note['tok'] ?? '' ) === $tok ) {
			$note['done'] = true;
			$kv->set( self::KV, (string) json_encode( $note ) );
		}
	}

	/**
	 * The switch of $tok was taken back (SwapBatches, GitLab #1260): the
	 * network is what it was before. A note that this restore's plan()
	 * carried on from the one before it stays true.
	 */
	public static function undone( Kv $kv, string $tok ): void {
		$note = json_decode( (string) $kv->get( self::KV ), true );
		if ( is_array( $note ) && ( $note['tok'] ?? '' ) === $tok && true !== ( $note['done'] ?? false ) ) {
			self::forget( $kv );
		}
	}

	public static function forget( Kv $kv ): void {
		$kv->delete( self::KV );
	}

	/**
	 * The note, when the restore recorded for this site now is the one that
	 * has switched its tables; else null.
	 */
	public static function of( Kv $kv, Connection $db ): ?self {
		$note = json_decode( (string) $kv->get( self::KV ), true );
		$rec  = Fresh::recorded( $kv );
		if ( null === $rec || ! is_array( $note ) || ! isset( $note['tok'], $note['sites'], $note['numbers'] ) || ! is_array( $note['sites'] ) || ! is_array( $note['numbers'] ) ) {
			return null;
		}
		foreach ( self::key( $rec ) as $k => $v ) {
			if ( '' === $v || ( $note[ $k ] ?? null ) !== $v ) {
				return null;
			}
		}
		if ( true !== ( $note['done'] ?? false ) && ! ( new TableSet( $db, (string) $note['tok'] ) )->swapped() ) {
			return null;
		}
		return new self( $note );
	}

	/**
	 * What makes two restores the same.
	 *
	 * @param array<string,mixed> $rec Fresh::recorded()
	 * @return array{mode:string,snapshot_id:string,source_site_id:string}
	 */
	private static function key( array $rec ): array {
		return array(
			'mode'           => (string) $rec['mode'],
			'snapshot_id'    => (string) $rec['snapshot_id'],
			'source_site_id' => (string) $rec['source_site_id'],
		);
	}

	/**
	 * Whether every site in the live blogs table (quoted) came with the
	 * snapshot.
	 */
	public function brought( Connection $db, string $blogs ): bool {
		foreach ( self::sites( $db, $blogs ) as $id => $made ) {
			if ( ( $this->note['sites'][ $id ] ?? null ) !== $made ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether the snapshot brought tables of a site with this number.
	 */
	public function has_number( int $n ): bool {
		return in_array( $n, $this->note['numbers'], true );
	}

	/**
	 * @return array<int,string> site number => when it was made
	 */
	private static function sites( Connection $db, string $blogs ): array {
		$out = array();
		foreach ( $db->all( "SELECT blog_id, registered FROM {$blogs}" ) as $r ) {
			$out[ (int) $r['blog_id'] ] = (string) $r['registered'];
		}
		return $out;
	}
}
