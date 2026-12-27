<?php
/**
 * One restore's table set (GitLab #707): the tables named after the token
 * a restore drew (Names), its temp tables kbr<tok>_<n>, the backup tables
 * kbo<tok>_<n> that the swap moves the replaced live tables to, and its
 * progress table kbr<tok>__progress. The set finds its tables by their
 * names in information_schema, never by a count of ordinals, and its state
 * from the database rather than from a write that must reach a
 * checkpoint: it is swapped when backup tables are there and no temp table
 * is left (the RENAME is one all-or-nothing batch that moves every temp
 * table), so a restore reset after its RENAME but before the checkpoint
 * that would have noted it still has its backup tables dropped later. A
 * very large set is switched in batches (SwapBatches, GitLab #1233); while
 * its list is open and a part of it is live, its temp tables are the only
 * copy of what the site is to run on, and nothing here drops them.
 *
 * The plugin registers the token in the key-value store before the set's
 * first table is created (register) and forgets it once the set is gone,
 * so later restores, uninstall and repair clean up exactly its sets:
 * another install sharing the database may have tables of the same shape.
 * WordPress-free; the standalone restorer uses the set without the
 * registry.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use KamraBackup\Db\Connection;
use KamraBackup\Store\Kv;

/**
 * A restore's table set.
 */
final class TableSet {

	/** Kv: the registered tokens (JSON object, token => anything). */
	const KV_SETS = 'restore_sets';

	/** @var Connection */
	private $db;
	/** @var string */
	private $tok;

	public function __construct( Connection $db, string $tok ) {
		$this->db  = $db;
		$this->tok = $tok;
	}

	/**
	 * The set's temp tables (kbr<tok>_<n>, not the progress table).
	 *
	 * @return string[]
	 */
	public function temps(): array {
		return $this->like( 'kbr', Names::progress( $this->tok ) );
	}

	/**
	 * The set's temp tables that hold an imported table each, without the
	 * search-replace's helpers (kbr<tok>__sr<n>).
	 *
	 * @return string[]
	 */
	public function imported(): array {
		return preg_grep( '/^kbr[0-9a-f]{6}_[0-9]+$/D', $this->temps() );
	}

	/**
	 * Whether the progress table is there (one of that name with other
	 * columns is not the set's).
	 */
	public function has_progress(): bool {
		return null !== $this->db->scalar(
			"SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'v' AND TABLE_NAME = " . $this->db->quote( Names::progress( $this->tok ) )
		);
	}

	/**
	 * The set's backup tables (kbo<tok>_<n>).
	 *
	 * @return string[]
	 */
	public function backups(): array {
		return $this->like( 'kbo', '' );
	}

	/**
	 * Whether the set was swapped: its backup tables hold the tables it
	 * replaced, and no temp table is left.
	 */
	public function swapped(): bool {
		return ! $this->temps() && (bool) $this->backups();
	}

	/**
	 * Whether a switch in batches is under way: a part of the set is live,
	 * the rest is not; or it is being taken back.
	 */
	public function half(): bool {
		$batches = SwapBatches::of( $this->db, $this->tok, new TableSwapper( $this->db ) );
		return null !== $batches && $batches->begun() && ( null !== $batches->went_back() || (bool) $this->imported() );
	}

	public function drop_temps(): void {
		$this->drop( $this->temps() );
	}

	/**
	 * @param (callable():bool)|null $go_on asked after each table whether there is time for another one; null: all of them
	 * @return bool whether none is left
	 */
	public function drop_backups( ?callable $go_on = null ): bool {
		return $this->drop( $this->backups(), $go_on );
	}

	public function drop_progress(): void {
		$this->db->query( 'DROP TABLE IF EXISTS ' . Connection::ident( Names::progress( $this->tok ) ) );
	}

	/**
	 * @param string[]               $tables
	 * @param (callable():bool)|null $go_on
	 */
	private function drop( array $tables, ?callable $go_on = null ): bool {
		$left = count( $tables );
		foreach ( $tables as $t ) {
			$this->db->query( 'DROP TABLE IF EXISTS ' . Connection::ident( $t ) );
			if ( --$left > 0 && null !== $go_on && ! $go_on() ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The tables named $kind<tok>_..., but $skip.
	 *
	 * @return string[]
	 */
	private function like( string $kind, string $skip ): array {
		$out = array();
		$sql = 'SELECT TABLE_NAME AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '
			. $this->db->quote( $kind . $this->tok . '\\_%' ) . ' ORDER BY TABLE_NAME';
		foreach ( $this->db->all( $sql ) as $r ) {
			$n = (string) $r['n'];
			if ( $n !== $skip ) {
				$out[] = $n;
			}
		}
		return $out;
	}

	// -- the registry of the plugin's sets ------------------------------------------

	/**
	 * Register a set: before its first table is created.
	 */
	public static function register( Kv $kv, string $tok ): void {
		$sets         = self::registered( $kv );
		$sets[ $tok ] = array();
		$kv->set( self::KV_SETS, (string) json_encode( $sets ) );
	}

	public static function forget( Kv $kv, string $tok ): void {
		$sets = self::registered( $kv );
		unset( $sets[ $tok ] );
		$kv->set( self::KV_SETS, (string) json_encode( $sets ) );
	}

	/**
	 * The registered tokens (6 hex: Names::new_token); a value written by
	 * an earlier version ({state, n}) is read as its token only.
	 *
	 * @return string[]
	 */
	public static function tokens( Kv $kv ): array {
		$out = array();
		foreach ( array_keys( self::registered( $kv ) ) as $tok ) {
			$tok = (string) $tok;
			if ( 1 === preg_match( '/^[0-9a-f]{6}$/D', $tok ) ) {
				$out[] = $tok;
			}
		}
		return $out;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function registered( Kv $kv ): array {
		$sets = json_decode( (string) $kv->get( self::KV_SETS ), true );
		return is_array( $sets ) ? $sets : array();
	}

	// -- what earlier restores left -------------------------------------------------

	/**
	 * Drop the sets earlier restores left unswapped (a failed or canceled
	 * restore): their temp and progress tables. A swapped set (the
	 * previous live tables, kept because a later step failed) stays until
	 * a restore swaps successfully (drop_swapped); so do the backup tables
	 * of a set that left a table out (SwapBatches::problems), with the
	 * progress table that knows their names. Returns the sets dropped.
	 */
	public static function drop_stale( Connection $db, Kv $kv ): int {
		$n = 0;
		foreach ( self::tokens( $kv ) as $tok ) {
			$set = new self( $db, $tok );
			if ( $set->swapped() || $set->half() ) {
				continue;
			}
			$set->drop_temps();
			if ( ! $set->backups() ) {
				$set->drop_progress();
				self::forget( $kv, $tok );
			}
			++$n;
		}
		return $n;
	}

	/**
	 * After a successful swap: drop the other sets' backup and progress
	 * tables (every set but $keep without temp tables). $go_on and the
	 * result as for drop_backups().
	 */
	public static function drop_swapped( Connection $db, Kv $kv, string $keep, ?callable $go_on = null ): bool {
		foreach ( self::tokens( $kv ) as $tok ) {
			$set = new self( $db, $tok );
			if ( $tok === $keep || $set->temps() ) {
				continue;
			}
			if ( ! $set->drop_backups( $go_on ) ) {
				return false;
			}
			$set->drop_progress();
			self::forget( $kv, $tok );
		}
		return true;
	}

	/**
	 * Drop every registered set, whatever its state: its temp, backup and
	 * progress tables (uninstall and repair, before the store that
	 * registers them goes; GitLab #659). But one that is half switched
	 * keeps them all: they hold tables that the site lacks.
	 */
	public static function drop_all( Connection $db, Kv $kv ): void {
		foreach ( self::tokens( $kv ) as $tok ) {
			$set = new self( $db, $tok );
			if ( $set->half() ) {
				continue;
			}
			$set->drop_temps();
			$set->drop_backups();
			$set->drop_progress();
			self::forget( $kv, $tok );
		}
	}
}
