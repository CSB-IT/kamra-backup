<?php
/**
 * The file store: the plugin's state in plain files of one private
 * directory, for hosts without pdo_sqlite (GitLab #120). It keeps the
 * guarantees the plugin relies on from SQLite:
 *
 *  - one writer at a time: a transaction holds an exclusive flock() on
 *    the directory's lock file, waiting at most 5 s for it (SQLite's
 *    busy_timeout); other requests read without the lock;
 *  - atomic commits: root.json names everything committed (the small
 *    documents, the length of each data file, the counters) and is
 *    replaced by rename(); a transaction is committed when the new root
 *    is in place;
 *  - interrupted writes leave nothing half done: documents are new
 *    immutable files the root names; the data files (Pager) are changed
 *    in place, the original of every page first saved to the undo journal
 *    (Journal), which the next transaction applies when the root does not
 *    name its transaction;
 *  - bounded memory: the large tables (Manifest, Scan) are fixed-size
 *    records on paged files, read and written 4 KiB at a time;
 *  - one live store: once the SQLite file that replaces the directory
 *    exists (Store\ToSqlite, GitLab #1070), begin() refuses under the
 *    lock, so a request that opened the file store before the move cannot
 *    write a change that the SQLite store would never see.
 *
 * Plain PHP, no WordPress dependency.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store\Files;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.
// phpcs:disable WordPress.WP.AlternativeFunctions -- private 0600/0700 state under the PHP user, as the SQLite store; WP_Filesystem may write via FTP as another owner, and these files are read and written in pages.

use RuntimeException;
use KamraBackup\Job\Host;

/**
 * Transactions, documents and data files of a file store directory.
 */
final class FileDb {

	const FORMAT = 1;

	/** Names of documents and data files. */
	const NAME = '/^[a-z][a-z0-9_.-]{0,79}$/';

	/** How long begin() waits for the lock, in milliseconds. */
	const BUSY_MS = 5000;

	/** At most this many decoded documents are cached. */
	const CACHE = 64;

	/** @var string */
	private $dir;
	/** @var string the SQLite file whose existence retires this store, '' for none */
	private $retired_by;
	/** @var resource|null */
	private $lock;
	/** @var bool */
	private $in_tx = false;
	/** @var array<string,mixed> the root as this transaction changes it */
	private $root;
	/** @var array<string,mixed> the committed root */
	private $base;
	/** @var Journal */
	private $journal;
	/** @var array<string,Pager> */
	private $pagers = array();
	/** @var array<string,string|null> documents written in this transaction: name => JSON, null deleted */
	private $docs = array();
	/** @var array<string,mixed> committed document file => decoded value */
	private $cache = array();
	/** @var bool whether this transaction changed anything */
	private $changed = false;
	/** @var int counts the transactions begun here: what a table caches is valid within one */
	private $epoch = 0;

	private function __construct( string $dir, string $retired_by ) {
		$this->dir        = $dir;
		$this->retired_by = $retired_by;
		$this->journal    = new Journal( $dir . '/journal' );
		$this->root       = self::empty_root();
		$this->base       = $this->root;
	}

	/**
	 * Open (creating if needed) the store in $dir.
	 *
	 * @param array<string,int|string> $meta the counters of a new store
	 * @param string                   $retired_by the SQLite file that replaces this store once it exists ('' for none): begin() refuses then
	 * @throws RuntimeException When the directory cannot be created, or its format is newer than this code.
	 */
	public static function open( string $dir, array $meta = array(), string $retired_by = '' ): self {
		if ( ! is_dir( $dir ) ) {
			$old = umask( 0077 );
			@mkdir( $dir, 0700, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- the race with another request creating it is checked below
			umask( $old );
			if ( ! is_dir( $dir ) ) {
				throw new RuntimeException( 'cannot create the state store directory' );
			}
		}
		$db = new self( $dir, $retired_by );
		if ( ! is_file( $dir . '/root.json' ) ) {
			$db->begin();
			try {
				if ( 0 === $db->root['txid'] ) {
					foreach ( $meta as $k => $v ) {
						$db->set_meta( $k, $v );
					}
					$db->changed = true;
				}
				$db->commit();
			} catch ( \Throwable $e ) {
				$db->rollback();
				throw $e;
			}
		}
		$db->read_root();
		return $db;
	}

	public function dir(): string {
		return $this->dir;
	}

	/**
	 * The transaction a cached value belongs to (changes with every begin()).
	 */
	public function epoch(): int {
		return $this->epoch;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function empty_root(): array {
		return array(
			'format' => self::FORMAT,
			'txid'   => 0,
			'docs'   => array(),
			'files'  => array(),
			'meta'   => array(),
		);
	}

	// -- transactions -----------------------------------------------------

	public function in_transaction(): bool {
		return $this->in_tx;
	}

	/**
	 * Take the write lock, undo what an interrupted transaction left, and
	 * start a transaction on the latest committed state.
	 *
	 * @throws RuntimeException When the lock is busy for BUSY_MS, the store moved to SQLite, or it cannot be read.
	 */
	public function begin(): void {
		if ( $this->in_tx ) {
			return;
		}
		$this->lock();
		try {
			if ( $this->retired() ) {
				throw new RuntimeException( 'the state store moved to SQLite: try again' );
			}
			$this->base = $this->load_root();
			if ( $this->journal->undo( $this->dir, (int) $this->base['txid'] ) ) {
				$this->sweep();
			}
			$this->root    = $this->base;
			$this->docs    = array();
			$this->pagers  = array();
			$this->changed = false;
			$this->journal->begin( (int) $this->base['txid'] + 1 );
			$this->in_tx = true;
			++$this->epoch;
		} catch ( \Throwable $e ) {
			$this->unlock();
			throw $e;
		}
	}

	/**
	 * Make the transaction durable: the data files' pages, then the new
	 * documents, then the root that names them (the commit point).
	 *
	 * @throws RuntimeException When a file cannot be written; the transaction is undone then.
	 */
	public function commit(): void {
		if ( ! $this->in_tx ) {
			return;
		}
		try {
			if ( $this->changed ) {
				$txid = (int) $this->base['txid'] + 1;
				foreach ( $this->pagers as $name => $p ) {
					$p->flush( true );
					$this->root['files'][ $name ] = $p->length();
				}
				foreach ( $this->docs as $name => $json ) {
					if ( null === $json ) {
						unset( $this->root['docs'][ $name ] );
						continue;
					}
					$file = 'd-' . substr( md5( $name ), 0, 16 ) . '-' . $txid . '.json';
					$this->write_file( $file, $json );
					$this->root['docs'][ $name ] = $file;
				}
				$this->root['txid'] = $txid;
				$this->write_file( 'root.json', self::encode( $this->root ) );
			}
		} catch ( \Throwable $e ) {
			$this->rollback();
			throw $e;
		}
		$this->base = $this->root;
		$this->journal->clear();
		foreach ( $this->pagers as $p ) {
			$p->trim();
		}
		if ( $this->changed ) {
			$this->sweep();
		}
		$this->end();
	}

	/**
	 * Undo the transaction: the pages it wrote get their originals back.
	 */
	public function rollback(): void {
		if ( ! $this->in_tx ) {
			return;
		}
		try {
			foreach ( $this->pagers as $p ) {
				$p->close();
			}
			$this->journal->undo( $this->dir, (int) $this->base['txid'] );
		} finally {
			$this->root = $this->base;
			$this->end();
		}
	}

	private function end(): void {
		foreach ( $this->pagers as $p ) {
			$p->close();
		}
		$this->pagers  = array();
		$this->docs    = array();
		$this->changed = false;
		$this->in_tx   = false;
		$this->journal->close();
		$this->unlock();
	}

	/**
	 * Run $fn in the current transaction, or in one of its own when none
	 * is open (SQLite's autocommit).
	 *
	 * @template T
	 * @param callable():T $work
	 * @return T
	 */
	public function atomic( callable $work ) {
		if ( $this->in_tx ) {
			return $work();
		}
		$this->begin();
		try {
			$r = $work();
			$this->commit();
			return $r;
		} catch ( \Throwable $e ) {
			$this->rollback();
			throw $e;
		}
	}

	/**
	 * Whether the SQLite file that replaces this store exists (checked
	 * under the lock: the move renames it into place while holding it).
	 */
	public function retired(): bool {
		if ( '' === $this->retired_by ) {
			return false;
		}
		clearstatcache( true, $this->retired_by );
		return is_file( $this->retired_by );
	}

	/**
	 * @throws RuntimeException When the lock is busy for BUSY_MS.
	 */
	private function lock(): void {
		$old = umask( 0077 );
		$fh  = fopen( $this->dir . '/lock', 'c' );
		umask( $old );
		if ( false === $fh ) {
			throw new RuntimeException( 'cannot open the state store lock' );
		}
		$waited = 0;
		while ( ! flock( $fh, LOCK_EX | LOCK_NB ) ) {
			if ( $waited >= self::BUSY_MS ) {
				fclose( $fh );
				throw new RuntimeException( 'the state store is locked' );
			}
			Host::pause( 0.02 );
			$waited += 20;
		}
		$this->lock = $fh;
	}

	private function unlock(): void {
		if ( null !== $this->lock ) {
			flock( $this->lock, LOCK_UN );
			fclose( $this->lock );
			$this->lock = null;
		}
	}

	// -- root and documents -----------------------------------------------

	/**
	 * The committed root, read without the lock.
	 *
	 * @return array<string,mixed>
	 * @throws RuntimeException When the root is unreadable or of a newer format.
	 */
	private function load_root(): array {
		$file = $this->dir . '/root.json';
		clearstatcache( true, $file );
		if ( ! is_file( $file ) ) {
			return self::empty_root();
		}
		$raw  = file_get_contents( $file );
		$root = false === $raw ? null : json_decode( $raw, true );
		if ( ! is_array( $root ) || ! isset( $root['format'], $root['txid'], $root['docs'], $root['files'], $root['meta'] ) ) {
			throw new RuntimeException( 'the state store root is unreadable' );
		}
		if ( (int) $root['format'] > self::FORMAT ) {
			throw new RuntimeException( 'the state store format v' . (int) $root['format'] . ' is newer than this plugin (v' . self::FORMAT . ')' );
		}
		return $root;
	}

	private function read_root(): void {
		if ( ! $this->in_tx ) {
			$this->root = $this->load_root();
			$this->base = $this->root;
		}
	}

	/**
	 * A document's value, null when there is none. In a transaction what
	 * it wrote; outside one the latest committed value.
	 *
	 * @return mixed
	 * @throws RuntimeException When the document cannot be read.
	 */
	public function doc( string $name ) {
		self::check_name( $name );
		if ( $this->in_tx && array_key_exists( $name, $this->docs ) ) {
			return null === $this->docs[ $name ] ? null : json_decode( $this->docs[ $name ], true );
		}
		for ( $try = 0; $try < 20; $try++ ) {
			$this->read_root();
			if ( ! isset( $this->root['docs'][ $name ] ) ) {
				return null;
			}
			$file = (string) $this->root['docs'][ $name ];
			if ( array_key_exists( $file, $this->cache ) ) {
				return $this->cache[ $file ];
			}
			$raw = @file_get_contents( $this->dir . '/' . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a newer commit may have removed it: read the root again
			if ( false === $raw ) {
				if ( $this->in_tx ) {
					break;
				}
				Host::pause( 0.001 );
				continue;
			}
			$v = json_decode( $raw, true );
			if ( null === $v && 'null' !== trim( $raw ) ) {
				break;
			}
			if ( count( $this->cache ) >= self::CACHE ) {
				$this->cache = array();
			}
			$this->cache[ $file ] = $v;
			return $v;
		}
		throw new RuntimeException( 'the state store document ' . $name . ' is unreadable' );
	}

	/**
	 * Write a document (null deletes it). Only in a transaction.
	 *
	 * @param mixed $value any JSON value; strings must be UTF-8 (FileDb::bin for others)
	 * @throws RuntimeException Outside a transaction, or when $value cannot be encoded.
	 */
	public function put_doc( string $name, $value ): void {
		self::check_name( $name );
		$this->need_tx();
		$this->docs[ $name ] = null === $value ? null : self::encode( $value );
		$this->changed       = true;
	}

	/**
	 * A counter or small value of the root.
	 *
	 * @return int|string|null
	 */
	public function meta( string $k ) {
		$this->read_root();
		return isset( $this->root['meta'][ $k ] ) ? $this->root['meta'][ $k ] : null;
	}

	/**
	 * @param int|string|null $v null removes it
	 * @throws RuntimeException Outside a transaction.
	 */
	public function set_meta( string $k, $v ): void {
		$this->need_tx();
		if ( null === $v ) {
			unset( $this->root['meta'][ $k ] );
		} else {
			$this->root['meta'][ $k ] = $v;
		}
		$this->changed = true;
	}

	// -- data files -------------------------------------------------------

	/**
	 * The paged data file $name, in this transaction.
	 *
	 * @throws RuntimeException Outside a transaction.
	 */
	public function pager( string $name ): Pager {
		self::check_name( $name );
		$this->need_tx();
		if ( ! isset( $this->pagers[ $name ] ) ) {
			$len                   = isset( $this->root['files'][ $name ] ) ? (int) $this->root['files'][ $name ] : 0;
			$this->pagers[ $name ] = new Pager( $this, $this->journal, $name, $this->dir . '/' . $name, $len );
		}
		return $this->pagers[ $name ];
	}

	/**
	 * Drop the data file $name from the store (removed after the commit).
	 * A name is never used again in the same transaction: the tables name
	 * their files by generation.
	 *
	 * @throws RuntimeException Outside a transaction.
	 */
	public function drop_file( string $name ): void {
		$this->need_tx();
		if ( isset( $this->pagers[ $name ] ) ) {
			$this->pagers[ $name ]->close();
			unset( $this->pagers[ $name ] );
		}
		unset( $this->root['files'][ $name ] );
		$this->changed = true;
	}

	/**
	 * A pager changed its file (Pager calls this).
	 */
	public function touched(): void {
		$this->changed = true;
	}

	/**
	 * Remove every file the committed root does not name: documents a
	 * newer commit replaced, data files dropped, and what an interrupted
	 * commit left. Readers that still look for a removed document read
	 * the root again.
	 */
	private function sweep(): void {
		$keep = array(
			'root.json' => true,
			'lock'      => true,
			'journal'   => true,
		);
		foreach ( $this->base['docs'] as $file ) {
			$keep[ (string) $file ] = true;
		}
		foreach ( $this->base['files'] as $name => $len ) {
			$keep[ (string) $name ] = true;
		}
		$dh = opendir( $this->dir );
		if ( false === $dh ) {
			return;
		}
		$drop = array();
		for ( $f = readdir( $dh ); false !== $f; $f = readdir( $dh ) ) {
			if ( '.' !== $f && '..' !== $f && ! isset( $keep[ $f ] ) ) {
				$drop[] = $f;
			}
		}
		closedir( $dh );
		foreach ( $drop as $f ) {
			if ( is_file( $this->dir . '/' . $f ) ) {
				@unlink( $this->dir . '/' . $f ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.unlink_unlink -- best effort; the next sweep retries
			}
		}
	}

	/**
	 * Write $bytes to $file durably and atomically (a temp file renamed).
	 *
	 * @throws RuntimeException When the file cannot be written.
	 */
	private function write_file( string $file, string $bytes ): void {
		$tmp = $this->dir . '/' . $file . '.tmp';
		$old = umask( 0077 );
		$fh  = fopen( $tmp, 'wb' );
		umask( $old );
		if ( false === $fh ) {
			throw new RuntimeException( 'cannot write the state store file ' . $file );
		}
		$ok = fwrite( $fh, $bytes ) === strlen( $bytes ) && fflush( $fh );
		self::fsync( $fh );
		fclose( $fh );
		if ( ! $ok || ! rename( $tmp, $this->dir . '/' . $file ) ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.unlink_unlink -- best effort; the next sweep removes it
			throw new RuntimeException( 'cannot write the state store file ' . $file );
		}
	}

	/**
	 * @throws RuntimeException Outside a transaction.
	 */
	private function need_tx(): void {
		if ( ! $this->in_tx ) {
			throw new RuntimeException( 'the state store is written outside a transaction' );
		}
	}

	/**
	 * @throws RuntimeException When $name is not a valid name.
	 */
	private static function check_name( string $name ): void {
		if ( 1 !== preg_match( self::NAME, $name ) ) {
			throw new RuntimeException( 'invalid state store name' );
		}
	}

	/**
	 * @param mixed $value
	 * @throws RuntimeException When $value cannot be encoded.
	 */
	private static function encode( $value ): string {
		$json = json_encode( $value, JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress-free class
		if ( false === $json ) {
			throw new RuntimeException( 'cannot encode a state store document' );
		}
		return $json;
	}

	/**
	 * A binary string as a document value (base64).
	 */
	public static function bin( string $s ): string {
		return base64_encode( $s );
	}

	/**
	 * The binary string bin() made.
	 *
	 * @param mixed $v
	 */
	public static function unbin( $v ): string {
		return (string) base64_decode( (string) $v, true );
	}

	/**
	 * Flush $fh to the disk where PHP can (fsync() is PHP 8.1+); before,
	 * fflush() gave the bytes to the operating system, which survives the
	 * request being killed but not a power loss.
	 *
	 * @param resource $fh
	 */
	public static function fsync( $fh ): void {
		$fn = 'fsync';
		if ( function_exists( $fn ) ) {
			$fn( $fh );
		}
	}
}
