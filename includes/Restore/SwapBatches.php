<?php
/**
 * The switch of a set of tables that is too large for one step (GitLab
 * #1233): several RENAME TABLE statements, one after the other, in as many
 * steps as they need. Shared by the plugin's restore (DbSwapPhase, OpenSwap)
 * and the standalone restorer (KamraRestore\Importer).
 *
 * How large is too large: for a table that replaces another one (two
 * renames; InnoDB, every commit on disk) MariaDB 10.11 and 11.4 took 6 to
 * 11 ms, MySQL 8.0 with its binary log 19 to 31 ms. So SINGLE tables take 2
 * to 9 s of a step, which has 15 s at least. Up to SINGLE tables nothing
 * here is used: one statement switches them all, as ever.
 *
 * Between two batches the database is mixed, so the caller keeps visitors
 * away (the plugin's SwapGate, the restorer's guard), and the order is
 * chosen for the one who still works then, the plugin inside WordPress on
 * the network's main site: first the tables of the network's other sites,
 * site by site, which nothing of the main site needs; last, in one
 * statement, those of the main site and of the network itself (up to LAST;
 * the ones WordPress cannot start without at the very end). Until that last
 * statement WordPress starts from the old main site, after it from the
 * restored one, and never from half of each.
 *
 * The list is written into the restore's progress table before the first
 * batch, when every imported table was seen to be there. From then on an
 * imported table that is gone was switched by us: what is left to do is read
 * from the database's tables, so a step that was killed, or a statement the
 * server finished without it, is taken up as it is found (TableSwapper::lock
 * waits for one that still runs).
 *
 * A table that the server refuses to rename, each time, must not keep the
 * site closed for good (GitLab #1251). Before the first batch is through it
 * fails the restore, and nothing has changed. After that its batch is tried
 * table by table, and the table that cannot be switched is left out: the
 * site keeps the table it has, the imported one stays under its kbr name, the
 * rest is switched, and the caller reports it (problems).
 *
 * The tables of ESSENTIAL are switched together or not at all: usermeta gives
 * users their rights by number, and options and blogs name what else is
 * there, so a main site with one of them old and another restored could give
 * somebody's rights to somebody else. When they are refused, or the import of
 * one is gone, the whole switch is taken back (GitLab #1260): the site is
 * then as it was before the restore, and not the snapshot's posts with the
 * old users. The way back is the way forward from its last part to its first:
 * each restored table gets its kbr name again and the old one its own, in
 * batches of the same size, over as many steps as they need. That the switch
 * goes back is noted before the first statement of the way back (turn_back),
 * so whoever goes on with it goes the same way. A table that is refused
 * there too stays as it is and is reported.
 *
 * An error that is not a table's (TableSwapper::server_error) is thrown, and
 * tried again by the next step. As not every such error is known by its
 * number (a proxy, a cluster), no table is given up at its first refusal: it
 * is noted, and tried once more by a later step (GitLab #1262).
 *
 * A part of the list that cannot be read (somebody wrote into the progress
 * table) turns the switch back too, when none of its tables is switched yet:
 * they stay as they are, and the others go back to them. If it was switched
 * already, the switch goes on, for nothing tells the names of its old tables
 * any more. When it has to go back later all the same, the report says so.
 * Which of the two it is, the marks tell (GitLab #1268): one table of each
 * part, in a row of their own. A part that is switched does not hide another
 * one that is not, such as the main site's.
 *
 * WordPress-free.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Db\Connection;
use KamraBackup\Db\SqlError;

/**
 * A switch in batches.
 */
final class SwapBatches {

	/** Tables up to which one statement switches the whole set. */
	const SINGLE = 300;
	/** Tables of the last statement at most: the main site's and the network's. */
	const LAST = 250;
	/** Tables of a part, the unit of the list; a batch takes whole parts. */
	const PART = 50;
	/** Tables of the first batch, before anything was measured. */
	const FIRST = 100;
	/** Seconds a batch should take, by the time the ones before it took. */
	const SECONDS = 5.0;

	/** What WordPress needs to start: the last ones of all. */
	const ESSENTIAL = array( 'site', 'sitemeta', 'blogs', 'blogmeta', 'users', 'usermeta', 'options' );

	/** What an entry of the list was at the start: imported (else moved aside only), and a table of its name was live. */
	const IMPORTED = 1;
	const REPLACES = 2;
	/** ... and whether it is one of ESSENTIAL. */
	const NEEDED = 4;

	/** Seconds a table takes that is tried alone, at least. */
	const ALONE = 0.05;
	/** Tables that a report names at most. */
	const NAMED = 5;

	/** The rows of the progress table. */
	const KEY = 'swap:';

	/** Why a switch is taken back, or a part of it cannot be. */
	const UNREADABLE = 'the list of the tables to switch cannot be read';

	/** @var Connection */
	private $db;
	/** @var Progress */
	private $p;
	/** @var TableSwapper */
	private $sw;
	/** @var int tables switched by this object */
	private $switched = 0;

	/** @var int|null tests: SINGLE */
	private static $single;

	public function __construct( Connection $db, Progress $p, TableSwapper $sw ) {
		$this->db = $db;
		$this->p  = $p;
		$this->sw = $sw;
	}

	/**
	 * Tests: from how many tables on a set is switched in batches (null: SINGLE).
	 */
	public static function set_single( ?int $tables ): void {
		self::$single = $tables;
	}

	/**
	 * Whether a set of $tables tables is switched in batches.
	 */
	public static function needed( int $tables ): bool {
		return $tables > ( null === self::$single ? self::SINGLE : self::$single );
	}

	/**
	 * The open list of the restore $tok, or null: none was written, or it is
	 * closed. Creates nothing.
	 */
	public static function of( Connection $db, string $tok, TableSwapper $sw ): ?self {
		if ( ! ( new TableSet( $db, $tok ) )->has_progress() ) {
			return null;
		}
		$b = new self( $db, new Progress( $db, $tok ), $sw );
		return $b->open() ? $b : null;
	}

	/** The restore that the list belongs to. */
	public function token(): string {
		return $this->p->tok;
	}

	/**
	 * Whether a list was written and not closed yet.
	 */
	public function open(): bool {
		return $this->p->v( self::KEY . 'parts' ) > 0;
	}

	/**
	 * Whether a part of the set is live already: an imported table is gone,
	 * or a live one was moved aside; also when the switch is on its way back.
	 * A list alone is no switch yet; a first statement that failed changed
	 * nothing.
	 */
	public function begun(): bool {
		$set = new TableSet( $this->db, $this->p->tok );
		return $this->p->v( self::KEY . 'at' ) > 0 || null !== $this->went_back() || (bool) $set->backups() || count( $set->imported() ) < (int) $this->p->s( self::KEY . 'parts' );
	}

	/**
	 * Write the list. The caller has checked that every imported table is
	 * there and the names are free (TableSwapper::pairs).
	 *
	 * @param array<int,array{0:string,1:int}> $set      as for TableSwapper::pairs
	 * @param int[]                            $imported
	 * @param array<string,string>             $live
	 * @param string                           $prefix   the table prefix of the live site
	 */
	public function write( array $set, array $imported, array $live, bool $ci, string $prefix ): void {
		$n = $this->note( $set, $imported, $live, $ci, $prefix );
		$this->p->put( self::KEY . 'parts', $n, (string) count( $imported ) ); // last: the list is whole
	}

	/**
	 * Only note what the tables are called (names()), for a set that one
	 * statement switches: no list is open then. Arguments as for write().
	 *
	 * @param array<int,array{0:string,1:int}> $set
	 * @param int[]                            $imported
	 * @param array<string,string>             $live
	 * @return int the parts
	 */
	public function note( array $set, array $imported, array $live, bool $ci, string $prefix ): int {
		$this->p->delete_like( self::KEY );
		$this->p->put( self::KEY . 'prefix', 0, $prefix );
		$imported = array_fill_keys( array_map( 'intval', $imported ), true );
		$n        = 0;
		$marks    = array();
		foreach ( self::parts( $set, $prefix ) as $part ) {
			$rows = array();
			foreach ( $part as $e ) {
				$rows[] = array(
					base64_encode( (string) $e[0] ),
					(int) $e[1],
					( isset( $imported[ (int) $e[1] ] ) ? self::IMPORTED : 0 ) + ( isset( $live[ TableSwapper::key( (string) $e[0], $ci ) ] ) ? self::REPLACES : 0 )
						+ ( null === self::essential( (string) $e[0], $prefix ) ? 0 : self::NEEDED ),
				);
			}
			$this->p->put( self::KEY . 'part:' . ( ++$n ), count( $rows ), (string) json_encode( $rows ) );
			$marks[] = self::mark( $rows );
		}
		$this->p->put( self::KEY . 'marks', $n, (string) json_encode( $marks ) );
		return $n;
	}

	/**
	 * The table that tells whether a part is switched when the part cannot be
	 * read: the number of one that replaces another, whose old table is aside
	 * then; or, below 0, that of a new one, whose import is gone then.
	 *
	 * @param array<int,array{0:string,1:int,2:int}> $rows
	 */
	private static function mark( array $rows ): int {
		foreach ( $rows as $r ) {
			if ( 0 !== ( $r[2] & self::REPLACES ) ) {
				return $r[1];
			}
		}
		return -$rows[0][1];
	}

	/** Whether the part $no of $n, which cannot be read, is switched already. */
	private function switched( int $no, int $n ): bool {
		$marks = json_decode( (string) $this->p->s( self::KEY . 'marks' ), true );
		$mark  = is_array( $marks ) && count( $marks ) === $n && is_int( $marks[ $no - 1 ] ?? null ) ? $marks[ $no - 1 ] : 0;
		if ( 0 === $mark ) {
			return $this->unnamed( $n )['switched']; // a list of before GitLab #1268: whether any such part is
		}
		return $mark > 0 ? $this->exists( Names::backup( $this->p->tok, $mark ) ) : ! $this->exists( Names::temp( $this->p->tok, -$mark ) );
	}

	/** The place of a table among ESSENTIAL, or null. */
	private static function essential( string $name, string $prefix ): ?int {
		$at = '' === $prefix || 0 === strpos( $name, $prefix ) ? array_search( substr( $name, strlen( $prefix ) ), self::ESSENTIAL, true ) : false;
		return false === $at ? null : (int) $at;
	}

	/**
	 * The set in the order of its switch, in parts; the last one is switched
	 * by one statement of its own.
	 *
	 * @param array<int,array{0:string,1:int}> $set
	 * @return array<int,array<int,array{0:string,1:int}>>
	 */
	public static function parts( array $set, string $prefix ): array {
		$rank = array();
		$own  = 0; // tables of no other site
		foreach ( $set as $i => $e ) {
			$rest = '' === $prefix || 0 === strpos( (string) $e[0], $prefix ) ? substr( (string) $e[0], strlen( $prefix ) ) : '';
			$last = self::essential( (string) $e[0], $prefix );
			if ( 1 === preg_match( '/^([1-9][0-9]{0,17})_/', $rest, $m ) ) {
				$rank[ $i ] = array( 0, (int) $m[1], $i );
				continue;
			}
			++$own;
			$rank[ $i ] = null === $last ? array( 1, 0, $i ) : array( 2, $last, $i );
		}
		asort( $rank ); // arrays of one length compare element by element; $i keeps the order
		$sorted = array();
		foreach ( array_keys( $rank ) as $i ) {
			$sorted[] = $set[ $i ];
		}
		$tail  = max( 1, min( $own, self::LAST ) );
		$parts = array_chunk( array_slice( $sorted, 0, count( $sorted ) - $tail ), self::PART );
		if ( $sorted ) {
			$parts[] = array_slice( $sorted, -$tail );
		}
		return $parts;
	}

	/**
	 * Go on with the switch, or with the way back, until it is through or the
	 * time is over; at least one statement. A lock is $retry's
	 * (TableSwapper::rename); other errors of the server are thrown.
	 *
	 * @param callable(float):bool     $fits  whether there is time for something that takes so many seconds
	 * @param callable(SqlError):bool  $retry
	 * @param (callable(int):void)|null $did   told the tables of each batch
	 * @return bool whether nothing is left to do; went_back() tells which way it went
	 * @throws SqlError When the server cannot do it now, or the first batch is refused.
	 */
	public function run( callable $fits, callable $retry, ?callable $did = null ): bool {
		if ( null === $this->went_back() && ! $this->through( false, $fits, $retry, $did ) ) {
			return false;
		}
		return null === $this->went_back() || $this->through( true, $fits, $retry, $did );
	}

	/**
	 * Take the switch back, for $why: nothing is switched any more from here
	 * on, and run() goes the way back. The caller holds the lock.
	 */
	public function turn_back( string $why ): void {
		if ( null === $this->went_back() ) {
			$this->p->put( self::KEY . 'back', 1, $why );
		}
	}

	/** Why the switch is being taken back, or was; null: it is not. */
	public function went_back(): ?string {
		return $this->p->s( self::KEY . 'back' );
	}

	/**
	 * One way through the list: forward from the first part to the last, back
	 * from the last to the first. True at its end, or when the way forward
	 * has turned.
	 */
	private function through( bool $back, callable $fits, callable $retry, ?callable $did ): bool {
		$way  = self::KEY . ( $back ? 'back_' : '' );
		$n    = $this->p->v( self::KEY . 'parts' );
		$at   = $this->p->v( $way . 'at' ); // the parts that are through
		$us   = $this->p->v( self::KEY . 'us' ); // microseconds per table, by the last batch
		$live = $at < $n ? $this->sw->live() : array();
		while ( $at < $n ) {
			if ( $at < $this->p->v( $way . 'alone' ) ) {
				if ( ! $this->one_by_one( $back, $back ? $n - $at : $at + 1, $n, max( self::ALONE, $us / 1e6 ), $fits, $retry, $did ) ) {
					return false;
				}
				if ( ! $back && null !== $this->went_back() ) {
					return true;
				}
				$this->p->put( $way . 'at', ++$at );
				$live = $this->sw->live();
				continue;
			}
			$max   = 0 === $us ? self::FIRST : (int) min( self::SINGLE, max( 1, self::SECONDS * 1e6 / $us ) );
			$pairs = array();
			$count = 0;
			$next  = $at;
			while ( $next < $n ) {
				$no   = $back ? $n - $next : $next + 1;
				$part = $this->part( $no );
				if ( null === $part ) {
					if ( ! $back && ! $this->switched( $no, $n ) ) {
						$this->turn_back( self::UNREADABLE );
						return true;
					}
					$part = array(); // note_unnamed() tells
				}
				if ( $count > 0 && ( $no === $n || ( $back && 1 === $next ) || $count + count( $part ) > $max ) ) {
					break; // the last part is a statement of its own, both ways
				}
				$todo   = $back ? $this->back_pairs( $part, $live ) : $this->pairs( $no, $part, $live );
				$count += $todo ? count( $part ) : 0; // a part that is through costs nothing
				$pairs  = array_merge( $pairs, $todo );
				++$next;
			}
			$gone = ! $back && $next === $n ? $this->needed_gone( $n ) : '';
			if ( '' !== $gone ) {
				$this->turn_back( 'the imported ' . $gone . ' was gone, and WordPress cannot start without that table' );
				return true;
			}
			if ( $pairs ) {
				if ( $us > 0 && $this->switched > 0 && ! call_user_func( $fits, $count * $us / 1e6 ) ) {
					return false;
				}
				try {
					if ( ! $this->sw->rename( $pairs, $retry ) ) {
						return false;
					}
				} catch ( SqlError $e ) {
					if ( TableSwapper::server_error( $e ) || ( ! $back && ! $this->begun() ) ) {
						throw $e;
					}
					$this->p->put( $way . 'alone', $next ); // up to here table by table
					continue;
				}
				$this->switched += $count;
				if ( null !== $did ) {
					$did( $count ); // first: the switch got on, also when that cannot be noted here
				}
				$us = max( 1, (int) ( $this->sw->rename_ms * 1000 / $count ) );
				$this->p->put( self::KEY . 'us', $us );
			}
			$at = $next;
			$this->p->put( $way . 'at', $at );
		}
		$this->note_unnamed( $back, $n );
		return true;
	}

	/**
	 * Switch the tables of a part whose batch was refused one at a time (the
	 * ESSENTIAL ones of the last part first, together). What is refused by
	 * two steps is left out; ESSENTIAL ones on the way forward turn the switch
	 * back then, and until then nothing after them is switched. False when a
	 * later step has to go on; one table is always tried.
	 *
	 * @param int   $no      the part, of $n
	 * @param float $seconds what a table takes
	 */
	private function one_by_one( bool $back, int $no, int $n, float $seconds, callable $fits, callable $retry, ?callable $did ): bool {
		$first = array();
		$todo  = array();
		$part  = $this->part( $no );
		if ( null === $part && ! $back && ! $this->switched( $no, $n ) ) {
			$this->turn_back( self::UNREADABLE );
		}
		foreach ( (array) $part as $e ) {
			if ( $no === $n && 0 !== ( $e[2] & self::NEEDED ) ) {
				$first[] = $e;
			} else {
				$todo[] = array( $e );
			}
		}
		if ( $first ) {
			array_unshift( $todo, $first );
		}
		$live  = $this->sw->live();
		$out   = self::KEY . ( $back ? 'stay:' : 'left:' );
		$left  = $this->p->rows( $out );
		$tried = 0;
		$done  = true;

		// told at once: an error of the server may end this after any table
		$did_one = function ( int $tables ) use ( &$tried, $did ): void {
			$tried          += $tables;
			$this->switched += $tables;
			if ( null !== $did ) {
				$did( $tables );
			}
		};
		foreach ( $todo as $i => $tables ) {
			if ( isset( $left[ $out . $tables[0][1] ] ) ) {
				continue;
			}
			$pairs = $back ? $this->back_pairs( $tables, $live ) : $this->pairs( $no, $tables, $live );
			if ( ! $pairs ) {
				continue;
			}
			if ( $tried > 0 && ! call_user_func( $fits, $seconds * count( $tables ) ) ) {
				$done = false;
				break;
			}
			try {
				if ( ! $this->sw->rename( $pairs, $retry ) ) {
					$done = false;
					break;
				}
			} catch ( SqlError $e ) {
				if ( TableSwapper::server_error( $e ) ) {
					throw $e;
				}
				$this->db->query( 'SELECT 1' ); // a connection that is gone says so here
				foreach ( $tables as $t ) {
					$this->undo( $t[0], $t[1] );
				}
				$again  = self::KEY . ( $back ? 'back_again:' : 'again:' ) . $tables[0][1];
				$second = $this->p->v( $again ) > 0;
				if ( ! $second ) {
					$this->p->put( $again, 1 );
					$done = false; // the next step tries it once more
				}
				if ( ! $back && $first && 0 === $i ) {
					if ( $second ) {
						$this->turn_back( 'the tables that WordPress cannot start without (' . implode( ', ', array_column( $tables, 0 ) ) . ') could not be switched: ' . $e->getMessage() );
					}
					$did_one( count( $tables ) );
					break;
				}
				if ( $second ) {
					foreach ( $tables as $t ) {
						$this->p->put( $out . $t[1], $t[2] & self::IMPORTED, base64_encode( $t[0] ) . ' ' . $e->getMessage() );
					}
				}
			}
			$did_one( count( $tables ) );
		}
		return $done;
	}

	/** The first of the ESSENTIAL tables whose import was gone before its switch, or ''. */
	private function needed_gone( int $n ): string {
		$lost = $this->p->rows( self::KEY . 'lost:' );
		foreach ( $lost ? (array) $this->part( $n ) : array() as $e ) {
			if ( 0 !== ( $e[2] & self::NEEDED ) && isset( $lost[ self::KEY . 'lost:' . $e[1] ] ) ) {
				return $e[0];
			}
		}
		return '';
	}

	/**
	 * The restore's tables in the database that the list does not name, as
	 * parts of it cannot be read.
	 *
	 * @return array{parts:int[],switched:bool,old:string[],new:string[]} those parts; whether any of their tables is switched; the tables of before the restore, moved aside; the imported ones that wait
	 */
	private function unnamed( int $n ): array {
		$set     = new TableSet( $this->db, $this->p->tok );
		$old     = array_fill_keys( $set->backups(), true );
		$new     = array_fill_keys( $set->imported(), true );
		$missing = (int) $this->p->s( self::KEY . 'parts' ) - count( $new ); // imports that are switched, or gone
		$parts   = array();
		for ( $no = 1; $no <= $n; $no++ ) {
			$part = $this->part( $no );
			if ( null === $part ) {
				$parts[] = $no;
			}
			foreach ( (array) $part as $e ) {
				$temp     = Names::temp( $this->p->tok, $e[1] );
				$missing -= 0 !== ( $e[2] & self::IMPORTED ) && ! isset( $new[ $temp ] ) ? 1 : 0;
				unset( $new[ $temp ], $old[ Names::backup( $this->p->tok, $e[1] ) ], $old[ Names::backup( $this->p->tok, $e[1] ) . '_x' ] );
			}
		}
		return array(
			'parts'    => $parts,
			'switched' => $old || $missing > 0,
			'old'      => array_keys( $old ),
			'new'      => array_keys( $new ),
		);
	}

	/**
	 * At the end of a way: the tables it could not take along because a part
	 * of the list cannot be read. Kept as a table of the order 0 (problems()).
	 */
	private function note_unnamed( bool $back, int $n ): void {
		$u     = $this->unnamed( $n );
		$these = $back ? $u['old'] : $u['new'];
		if ( $u['parts'] && ( $these || ( $back && $u['switched'] ) ) ) {
			$names = implode( ', ', array_slice( $these, 0, self::NAMED ) );
			$more  = count( $these ) - self::NAMED;
			$parts = array_filter( // those that stay; all of them where the list does not tell (switched())
				$u['parts'],
				function ( int $no ) use ( $back, $n ): bool {
					return $this->switched( $no, $n ) === $back;
				}
			);
			$this->p->put(
				self::KEY . ( $back ? 'stay:0' : 'left:0' ),
				0,
				base64_encode( 'the tables of ' . count( $parts ? $parts : $u['parts'] ) . ' part(s) of the list' ) . ' ' . self::UNREADABLE . ', so nothing tells their names'
				. ( $these ? ( $back ? '; the ones of before the restore are ' : '; the snapshot\'s ones are ' ) . $names . ( $more > 0 ? ' and ' . $more . ' more' : '' ) : '' )
			);
		}
	}

	/**
	 * The old table under its name again, where a refused statement was not
	 * taken back whole (a server without atomic statements).
	 */
	private function undo( string $name, int $ord ): void {
		$old = Names::backup( $this->p->tok, $ord );
		if ( ! $this->exists( $name ) && $this->exists( $old ) ) {
			$this->db->try_query( 'RENAME TABLE ' . Connection::ident( $old ) . ' TO ' . Connection::ident( $name ) );
		}
	}

	/** Whether anything, a table or a view, has the name. */
	private function exists( string $name ): bool {
		return null !== $this->db->scalar( 'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $this->db->quote( $name ) );
	}

	/**
	 * What the switch of $tok did not switch, as far as it got, also after
	 * its list was closed: tables that were left out, and tables whose import
	 * was gone before its switch (somebody dropped it). For those the site
	 * keeps the table it has, if it has one. Of a switch that was taken back
	 * (undone()): the tables that could not be, which are the snapshot's.
	 *
	 * @return array<int,array{ord:int,table:string,why:string}>
	 */
	public static function problems( Connection $db, string $tok ): array {
		$out = array();
		if ( ! ( new TableSet( $db, $tok ) )->has_progress() ) {
			return $out;
		}
		$p    = new Progress( $db, $tok );
		$back = null !== $p->s( self::KEY . 'back' );
		$key  = self::KEY . ( $back ? 'stay:' : 'left:' );
		foreach ( $p->rows( $key ) as $k => $row ) {
			$ord               = (int) substr( $k, strlen( $key ) );
			list( $b64, $why ) = explode( ' ', (string) $row['s'], 2 );
			if ( 0 === $ord ) {
				$where = ''; // from note_unnamed: it says it itself
			} elseif ( $back ) {
				$where = 'the one of before the restore is ' . Names::backup( $tok, $ord ) . ': ';
			} else {
				$where = ( $row['v'] > 0 ? 'the snapshot\'s one is ' . Names::temp( $tok, $ord ) : 'the snapshot has none' ) . ': ';
			}
			$out[] = array(
				'ord'   => $ord,
				'table' => (string) base64_decode( $b64 ),
				'why'   => $where . $why,
			);
		}
		foreach ( $back ? array() : $p->rows( self::KEY . 'lost:' ) as $k => $row ) {
			$out[] = array(
				'ord'   => (int) substr( $k, strlen( self::KEY . 'lost:' ) ),
				'table' => (string) $row['s'],
				'why'   => 'its imported table was gone',
			);
		}
		return $out;
	}

	/**
	 * The restores in this database with an open list for the table prefix
	 * $prefix, found without a site's state (OpenSwap); $only: this one, if it
	 * is one of them.
	 *
	 * @return string[] tokens
	 */
	public static function tokens( Connection $db, string $prefix, ?string $only = null ): array {
		$out = array();
		$sw  = new TableSwapper( $db );
		foreach ( $sw->live() as $name ) {
			if ( 1 !== preg_match( '/^kbr([0-9a-f]{6})__progress$/D', $name, $m ) || ( null !== $only && $only !== $m[1] ) ) {
				continue;
			}
			$list = self::of( $db, $m[1], $sw );
			if ( null !== $list && $list->p->s( self::KEY . 'prefix' ) === $prefix ) {
				$out[] = $m[1];
			}
		}
		return $out;
	}

	/**
	 * Why the switch of $tok was taken back (GitLab #1260), also after its
	 * list was closed; null: it was not.
	 */
	public static function undone( Connection $db, string $tok ): ?string {
		return ( new TableSet( $db, $tok ) )->has_progress() ? ( new Progress( $db, $tok ) )->s( self::KEY . 'back' ) : null;
	}

	/**
	 * undone() and problems() in one line.
	 *
	 * @param array<int,array{ord:int,table:string,why:string}> $problems
	 */
	public static function report( ?string $undone, array $problems ): string {
		$text = array();
		foreach ( array_slice( $problems, 0, self::NAMED ) as $p ) {
			$text[] = $p['table'] . ' (' . $p['why'] . ')';
		}
		$more = count( $problems ) - count( $text );
		$list = implode( '; ', $text ) . ( $more > 0 ? '; and ' . $more . ' more' : '' );
		if ( null === $undone ) {
			return 'tables that could not be switched, the site keeps the ones it has: ' . $list;
		}
		return $problems ? 'the switch of the tables was taken back: ' . $undone . '; tables that could not be put back and are the snapshot\'s: ' . $list
			: 'no table was switched, the database is as it was before the restore: ' . $undone;
	}

	/**
	 * Close the list: everything is switched, or back. Its parts stay as long as the
	 * progress table does (names()).
	 */
	public function close(): void {
		$this->p->delete( array( self::KEY . 'parts' ) );
	}

	/**
	 * What the tables that a switch moved aside were called, as long as the
	 * progress table is there: backup table => name. A restore that ended
	 * after its switch, in batches or not, has not pointed the foreign keys
	 * of other tables back yet; the next one does (GitLab #1252).
	 *
	 * @return array<string,string>
	 */
	public static function names( Connection $db, string $tok ): array {
		$out = array();
		if ( ! ( new TableSet( $db, $tok ) )->has_progress() ) {
			return $out;
		}
		foreach ( ( new Progress( $db, $tok ) )->rows( self::KEY . 'part:' ) as $row ) {
			foreach ( (array) json_decode( (string) $row['s'], true ) as $e ) {
				$out[ Names::backup( $tok, (int) $e[1] ) ] = (string) base64_decode( (string) $e[0] );
			}
		}
		return $out;
	}

	/**
	 * A part of the list; null when it cannot be read whole.
	 *
	 * @return array<int,array{0:string,1:int,2:int}>|null
	 */
	private function part( int $n ): ?array {
		$key  = self::KEY . 'part:' . $n;
		$rows = json_decode( (string) $this->p->s( $key ), true );
		if ( ! is_array( $rows ) || ! $rows || count( $rows ) !== $this->p->v( $key ) ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $r ) {
			$name = is_array( $r ) && is_string( $r[0] ?? null ) && is_int( $r[1] ?? null ) && is_int( $r[2] ?? null ) ? (string) base64_decode( $r[0], true ) : '';
			if ( '' === $name || $r[1] < 1 ) {
				return null;
			}
			$out[] = array( $name, $r[1], $r[2] );
		}
		return $out;
	}

	/**
	 * Note that the live tables of $ords, of the part $n, were gone before
	 * their switch: without it, their imports would look like lost ones once
	 * they are switched (GitLab #1262).
	 *
	 * @param int[] $ords
	 */
	private function replaces_none( int $n, array $ords ): void {
		$rows = array();
		foreach ( (array) $this->part( $n ) as $e ) {
			$rows[] = array( base64_encode( $e[0] ), $e[1], in_array( $e[1], $ords, true ) ? $e[2] & ~self::REPLACES : $e[2] );
		}
		$this->p->put( self::KEY . 'part:' . $n, count( $rows ), (string) json_encode( $rows ) );
	}

	/**
	 * What is left to rename of tables of the part $no, by the tables that
	 * are there.
	 *
	 * @param array<int,array{0:string,1:int,2:int}> $part
	 * @param array<string,string>                   $live
	 * @return string[]
	 */
	private function pairs( int $no, array $part, array $live ): array {
		$ci    = $this->sw->ci();
		$tok   = $this->p->tok;
		$there = static function ( string $name ) use ( $live, $ci ): bool {
			return isset( $live[ TableSwapper::key( $name, $ci ) ] );
		};
		$pairs = array();
		$none  = array();
		foreach ( $part as $e ) {
			list( $name, $ord, $was ) = $e;
			$temp                     = Names::temp( $tok, $ord );
			$old                      = Names::backup( $tok, $ord );
			$imported                 = 0 !== ( $was & self::IMPORTED );
			if ( $imported && ! $there( $temp ) ) {
				if ( ! $there( $name ) || ( 0 !== ( $was & self::REPLACES ) && ! $there( $old ) ) ) {
					// not switched by us: somebody dropped it. The site cannot
					// stay closed for that; the old table is what there is
					$this->p->put( self::KEY . 'lost:' . $ord, 1, $name );
					if ( ! $there( $name ) && $there( $old ) ) {
						$pairs[] = Connection::ident( $old ) . ' TO ' . Connection::ident( $name );
					}
				}
				continue; // else switched already
			}
			if ( $imported && 0 !== ( $was & self::REPLACES ) && ! $there( $name ) && ! $there( $old ) ) {
				$none[] = $ord;
			}
			if ( $there( $name ) && ! $there( $old ) ) {
				$pairs[] = Connection::ident( $name ) . ' TO ' . Connection::ident( $old );
			} elseif ( $there( $name ) && $imported ) {
				// the old one is aside (a server that died half way through a
				// statement) and something made the table anew meanwhile
				$pairs[] = Connection::ident( $name ) . ' TO ' . Connection::ident( $old . '_x' );
			}
			if ( $imported ) {
				$pairs[] = Connection::ident( $temp ) . ' TO ' . Connection::ident( $name );
			}
		}
		if ( $none ) {
			$this->replaces_none( $no, $none ); // before the statement
		}
		return $pairs;
	}

	/**
	 * What is left to rename of a part on the way back, by the tables that
	 * are there: a restored table gets its kbr name, the old one its own.
	 *
	 * @param array<int,array{0:string,1:int,2:int}> $part
	 * @param array<string,string>                   $live
	 * @return string[]
	 */
	private function back_pairs( array $part, array $live ): array {
		$ci    = $this->sw->ci();
		$tok   = $this->p->tok;
		$there = static function ( string $name ) use ( $live, $ci ): bool {
			return isset( $live[ TableSwapper::key( $name, $ci ) ] );
		};
		$lost  = $this->p->rows( self::KEY . 'lost:' );
		$pairs = array();
		foreach ( $part as $e ) {
			list( $name, $ord, $was ) = $e;
			$temp                     = Names::temp( $tok, $ord );
			$old                      = Names::backup( $tok, $ord );
			// as pairs() tells that an import was switched
			$switched = 0 !== ( $was & self::IMPORTED ) && ! $there( $temp ) && $there( $name ) && ( 0 === ( $was & self::REPLACES ) || $there( $old ) ) && ! isset( $lost[ self::KEY . 'lost:' . $ord ] );
			if ( $switched ) {
				$pairs[] = Connection::ident( $name ) . ' TO ' . Connection::ident( $temp );
			}
			if ( $there( $old ) ) {
				if ( ! $switched && $there( $name ) ) { // something made the table anew meanwhile
					$pairs[] = Connection::ident( $name ) . ' TO ' . Connection::ident( $old . '_x' );
				}
				$pairs[] = Connection::ident( $old ) . ' TO ' . Connection::ident( $name );
			}
		}
		return $pairs;
	}
}
