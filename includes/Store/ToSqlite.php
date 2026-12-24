<?php
/**
 * The move of a main file store to SQLite once PHP has pdo_sqlite (GitLab
 * #1070): a site that was set up without pdo_sqlite kept its file store
 * for good (GitLab #120), and restores need SQLite (RestoreState).
 *
 * What moves: the key/value facts and the jobs (the current one and the
 * history). What does not: the committed manifest and table state, the
 * scan and the database chunk ranges; the facts that name them (the last
 * commit, the last full dump, the audit clock) are left out with them, as
 * RemoteState::forget() leaves them, so the next backup is a full one.
 * The pairing is not in the store (site.key, options) and the nonce store
 * stays as it is (it needs nothing of SQLite).
 *
 * Safety against other requests and crashes:
 *
 *  - the move holds the file store's write lock from before it reads it
 *    until the SQLite file is in place, so no change is committed to the
 *    file store meanwhile;
 *  - the SQLite store is built and committed under a temporary name
 *    beside state.sqlite and renamed into place (rename() is atomic), so
 *    state.sqlite is either absent or complete. A crash before the rename
 *    leaves the file store as it was (the next move removes the
 *    temporary file); after it, the SQLite store is the store;
 *  - a file store whose SQLite file exists takes no more writes
 *    (Files\FileDb::begin() checks under the lock), so a request that
 *    opened the file store before the move fails its next write instead
 *    of writing where nothing reads;
 *  - not while a job runs: its phases keep their cursors in the scan and
 *    the tables that do not move. The move waits for the job to end;
 *  - the old directory stays for RETIRE_AFTER seconds, for the requests
 *    that still read it, then a later open removes it.
 *
 * Plain PHP, no WordPress dependency.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.
// phpcs:disable WordPress.WP.AlternativeFunctions -- private 0600/0700 state under the PHP user, as the stores themselves; WP_Filesystem may write via FTP as another owner.

use KamraBackup\Store\Files\FileDb;
use KamraBackup\Store\Files\Tables;
use RuntimeException;

/**
 * File store → SQLite store.
 */
final class ToSqlite {

	/** Nothing to move: no file store, or already SQLite. */
	const NONE = 'none';
	/** Moved. */
	const MOVED = 'moved';
	/** A job runs: the move waits for it to end. */
	const WAITING = 'waiting';

	/** How long a moved file store's directory is kept for requests that still read it, in seconds. */
	const RETIRE_AFTER = 900;

	/** The marker of a moved file store directory (its mtime: when it moved). */
	const MARKER = 'moved';

	/** Infix of the SQLite file under construction: <file>.move-<hex>. */
	const TMP_INFIX = '.move-';

	/**
	 * Move the file store of $file to the SQLite file $file when it is a
	 * file store and SQLite is usable here; remove a moved store's old
	 * directory once RETIRE_AFTER has passed. Call it before Store::open().
	 *
	 * @param array<int,callable(\PDO):void> $migrations the SQLite store's chain (Migrations::main())
	 * @param int                            $now the time (tests)
	 * @return string NONE, MOVED or WAITING
	 * @throws RuntimeException When the move failed; the file store is left as it was.
	 */
	public static function move( string $file, array $migrations, int $now = 0 ): string {
		$now = 0 === $now ? time() : $now;
		$dir = Store::files_dir( $file );
		if ( is_file( $file ) ) {
			if ( is_dir( $dir ) ) {
				self::retire( $dir, $now );
			}
			return self::NONE;
		}
		if ( ! is_dir( $dir ) || ! Store::makes_sqlite() ) {
			return self::NONE;
		}
		$db = FileDb::open( $dir, array(), $file );
		if ( self::job_runs( new Tables( $db ) ) ) {
			return self::WAITING; // read without the lock, which a running job's ticks take often
		}
		try {
			$db->begin();
		} catch ( \Throwable $e ) {
			if ( $db->retired() ) {
				return self::NONE; // another request moved it meanwhile
			}
			throw $e;
		}
		$tmp = '';
		try {
			$tables = new Tables( $db );
			if ( self::job_runs( $tables ) ) {
				return self::WAITING;
			}
			self::remove_leftovers( $file );
			$tmp = $file . self::TMP_INFIX . bin2hex( random_bytes( 6 ) );
			self::build( $tmp, $migrations, $tables );
			if ( ! @rename( $tmp, $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- the failure is the exception below
				throw new RuntimeException( 'cannot rename the new SQLite state store into place' );
			}
			self::unlink( $tmp . '-journal' ); // empty after the commit (journal_mode TRUNCATE)
			$tmp = '';
			// the marker dates the move for retire(); best effort, a later
			// open writes it when it is missing
			@touch( $dir . '/' . self::MARKER, $now ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- best effort
			return self::MOVED;
		} finally {
			if ( '' !== $tmp ) {
				self::unlink( $tmp );
				self::unlink( $tmp . '-journal' );
			}
			$db->rollback(); // nothing was written to the file store: this releases its lock
		}
	}

	private static function job_runs( Tables $t ): bool {
		$cur = $t->jobs()->current();
		return null !== $cur && ! $cur->is_finished();
	}

	/**
	 * Build the SQLite store $tmp from the file store's tables (in the
	 * caller's transaction, under its lock), committed and closed.
	 *
	 * @param array<int,callable(\PDO):void> $migrations
	 * @throws RuntimeException When the SQLite file cannot be written.
	 */
	private static function build( string $tmp, array $migrations, Tables $from ): void {
		$store = Store::open( $tmp, $migrations );
		if ( $store->is_files() ) {
			throw new RuntimeException( 'the new state store is not a SQLite store' );
		}
		$kv   = new Kv( $store );
		$jobs = new Jobs( $store );
		$skip = array_flip( array( Kv::LAST_COMMIT, Kv::DB_LAST_FULL, Kv::LAST_AUDIT ) );
		$cur  = $from->jobs()->current();
		$store->begin();
		try {
			foreach ( $from->kv()->keys( '' ) as $k ) {
				$v = $from->kv()->get( $k );
				if ( null !== $v && ! isset( $skip[ $k ] ) ) {
					$kv->set( $k, $v );
				}
			}
			$all = $from->jobs()->recent( '', $from->jobs()->count( '' ) );
			foreach ( array_reverse( $all ) as $job ) {
				if ( null === $cur || $job->id() !== $cur->id() ) {
					$jobs->save( $job );
				}
			}
			if ( null !== $cur ) {
				$jobs->save( $cur, true );
			}
			$store->commit();
		} catch ( \Throwable $e ) {
			$store->rollback();
			throw $e;
		}
		unset( $kv, $jobs, $store ); // closes the SQLite connection before the rename
	}

	/**
	 * Remove the directory of a moved file store once it moved more than
	 * RETIRE_AFTER seconds ago (its marker's mtime; a missing marker is
	 * written now). Best effort.
	 */
	private static function retire( string $dir, int $now ): void {
		$marker = $dir . '/' . self::MARKER;
		clearstatcache( true, $marker );
		if ( ! is_file( $marker ) ) {
			@touch( $marker, $now ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- best effort, the next open tries again
			return;
		}
		$at = (int) filemtime( $marker );
		if ( $at > $now - self::RETIRE_AFTER ) {
			return;
		}
		$names = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- best effort
		if ( false === $names ) {
			return;
		}
		foreach ( $names as $n ) {
			if ( '.' !== $n && '..' !== $n && self::MARKER !== $n && is_file( $dir . '/' . $n ) ) {
				self::unlink( $dir . '/' . $n );
			}
		}
		self::unlink( $marker ); // last: an interrupted removal is finished by a later open
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- best effort
	}

	/**
	 * Remove what an interrupted move left beside $file (under the file
	 * store's lock, so no other move is building one).
	 */
	private static function remove_leftovers( string $file ): void {
		$found = glob( $file . self::TMP_INFIX . '*' );
		foreach ( false === $found ? array() : $found as $f ) {
			if ( 1 === preg_match( '/' . preg_quote( self::TMP_INFIX, '/' ) . '[0-9a-f]{12}(-journal)?$/', $f ) ) {
				self::unlink( $f );
			}
		}
	}

	private static function unlink( string $f ): void {
		if ( is_file( $f ) ) {
			@unlink( $f ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- best effort
		}
	}
}
