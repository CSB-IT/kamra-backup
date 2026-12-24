<?php
/**
 * The undo journal of a file store (FileDb): before a transaction changes a
 * page of a data file that existed when it began, the page's original
 * bytes go here, and the first change of a file records its original
 * length. The changed pages reach the data file only after the journal
 * (Pager::flush follows sync()), so a request that dies part way leaves
 * a journal that undo() applies: every page back, every file cut to its
 * original length. A transaction is committed by FileDb's root file
 * naming its id; a journal of a committed transaction is only cleared.
 *
 * Each entry ends with a CRC-32 of its bytes: a torn last entry (the
 * request died while writing it) is ignored, as its page was not written
 * yet.
 *
 * Plain PHP, no WordPress dependency.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Store\Files;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.
// phpcs:disable WordPress.WP.AlternativeFunctions -- private state files under the PHP user, read and written in pages (see FileDb).

use RuntimeException;

/**
 * Undo journal.
 */
final class Journal {

	const MAGIC = "KBJ1\n";

	/** An entry: a page's original bytes. */
	const PAGE = 'P';
	/** An entry: a file's original length. */
	const LENGTH = 'L';

	/** @var string */
	private $path;
	/** @var resource|null */
	private $fh;
	/** @var int the transaction the entries belong to */
	private $txid = 0;
	/** @var bool whether the header is written */
	private $started = false;
	/** @var bool whether entries were written since the last sync() */
	private $unsynced = false;

	public function __construct( string $path ) {
		$this->path = $path;
	}

	/**
	 * A new transaction: entries written from now on belong to $txid.
	 */
	public function begin( int $txid ): void {
		$this->txid     = $txid;
		$this->started  = false;
		$this->unsynced = false;
	}

	/**
	 * Record the original bytes of a page at $off of $file.
	 */
	public function original( string $file, int $off, string $bytes ): void {
		$this->entry( self::PAGE, $file, $off, $bytes );
	}

	/**
	 * Record the original length of $file (its first change in the
	 * transaction).
	 */
	public function length( string $file, int $len ): void {
		$this->entry( self::LENGTH, $file, $len, '' );
	}

	/**
	 * Make the entries durable before the pages they protect are written:
	 * to the operating system always, to the disk where PHP can (fsync,
	 * PHP 8.1).
	 */
	public function sync(): void {
		if ( $this->unsynced && null !== $this->fh ) {
			fflush( $this->fh );
			FileDb::fsync( $this->fh );
		}
		$this->unsynced = false;
	}

	/**
	 * Forget the entries (the transaction committed or was undone).
	 */
	public function clear(): void {
		clearstatcache( true, $this->path );
		if ( null !== $this->fh ) {
			ftruncate( $this->fh, 0 );
			rewind( $this->fh );
		} elseif ( is_file( $this->path ) && filesize( $this->path ) > 0 ) {
			$fh = fopen( $this->path, 'r+b' );
			if ( false !== $fh ) {
				ftruncate( $fh, 0 );
				fclose( $fh );
			}
		}
		$this->started  = false;
		$this->unsynced = false;
	}

	public function close(): void {
		if ( null !== $this->fh ) {
			fclose( $this->fh );
			$this->fh = null;
		}
	}

	private function entry( string $type, string $file, int $num, string $bytes ): void {
		$fh = $this->handle();
		if ( ! $this->started ) {
			ftruncate( $fh, 0 );
			rewind( $fh );
			$head = self::MAGIC . pack( 'J', $this->txid );
			self::put( $fh, $head . pack( 'N', crc32( $head ) ) );
			$this->started = true;
		}
		$e = $type . pack( 'n', strlen( $file ) ) . $file . pack( 'JN', $num, strlen( $bytes ) ) . $bytes;
		self::put( $fh, $e . pack( 'N', crc32( $e ) ) );
		$this->unsynced = true;
	}

	/**
	 * @return resource
	 * @throws RuntimeException When the journal cannot be opened.
	 */
	private function handle() {
		if ( null === $this->fh ) {
			$old = umask( 0077 );
			$fh  = fopen( $this->path, 'c+b' );
			umask( $old );
			if ( false === $fh ) {
				throw new RuntimeException( 'cannot open the state journal' );
			}
			fseek( $fh, 0, SEEK_END );
			$this->fh = $fh;
		}
		return $this->fh;
	}

	/**
	 * @param resource $fh
	 * @throws RuntimeException When the write is short.
	 */
	private static function put( $fh, string $bytes ): void {
		if ( fwrite( $fh, $bytes ) !== strlen( $bytes ) ) {
			throw new RuntimeException( 'cannot write the state journal' );
		}
	}

	/**
	 * Undo the transaction a journal left behind, unless the root names it
	 * committed: write the original pages back into the files of $dir and
	 * cut each file to its original length. Returns whether it undid
	 * anything. The journal is read entry by entry (it can hold many
	 * pages) and is empty afterwards.
	 *
	 * @param int $committed the id of the last committed transaction
	 * @throws RuntimeException When the journal or a file cannot be restored.
	 */
	public function undo( string $dir, int $committed ): bool {
		$this->close();
		clearstatcache( true, $this->path ); // another process may have written it since this one looked
		if ( ! is_file( $this->path ) || 0 === filesize( $this->path ) ) {
			return false;
		}
		$fh = fopen( $this->path, 'rb' );
		if ( false === $fh ) {
			throw new RuntimeException( 'cannot read the state journal' );
		}
		$undo = false;
		try {
			$head = self::take( $fh, strlen( self::MAGIC ) + 8 );
			$crc  = self::take( $fh, 4 );
			if ( strlen( $head ) === strlen( self::MAGIC ) + 8 && 4 === strlen( $crc ) && 0 === strncmp( $head, self::MAGIC, strlen( self::MAGIC ) )
				&& crc32( $head ) === unpack( 'N', $crc )[1] ) {
				$txid = unpack( 'J', substr( $head, strlen( self::MAGIC ) ) )[1];
				if ( $txid > $committed ) {
					self::apply( $dir, $fh );
					$undo = true;
				}
			}
		} finally {
			fclose( $fh );
		}
		$this->clear();
		return $undo;
	}

	/**
	 * Up to $n bytes of $fh (fewer at its end).
	 *
	 * @param resource $fh
	 */
	private static function take( $fh, int $n ): string {
		$out = '';
		while ( $n > 0 ) {
			$b = fread( $fh, $n );
			if ( false === $b || '' === $b ) {
				break;
			}
			$out .= $b;
			$n   -= strlen( $b );
		}
		return $out;
	}

	/**
	 * Apply the entries of $fh (after the header); a torn or foreign entry
	 * ends them.
	 *
	 * @param resource $fh
	 * @throws RuntimeException When a file cannot be restored.
	 */
	private static function apply( string $dir, $fh ): void {
		$lengths = array();
		$handles = array();
		while ( true ) {
			$e = self::take( $fh, 3 );
			if ( 3 !== strlen( $e ) ) {
				break;
			}
			$type = $e[0];
			$len  = unpack( 'n', substr( $e, 1, 2 ) )[1];
			$file = $len <= 80 ? self::take( $fh, $len ) : '';
			$raw  = self::take( $fh, 12 );
			if ( strlen( $file ) !== $len || 0 === $len || 12 !== strlen( $raw ) ) {
				break; // torn
			}
			$v = unpack( 'Jnum/Nlen', $raw );
			if ( $v['len'] > Pager::PAGE ) {
				break; // not an entry this code wrote
			}
			$bytes = self::take( $fh, $v['len'] );
			$crc   = self::take( $fh, 4 );
			if ( strlen( $bytes ) !== $v['len'] || 4 !== strlen( $crc ) || crc32( $e . $file . $raw . $bytes ) !== unpack( 'N', $crc )[1] ) {
				break; // torn
			}
			if ( 1 !== preg_match( FileDb::NAME, $file ) || ( self::PAGE !== $type && self::LENGTH !== $type ) ) {
				break; // not ours
			}
			if ( self::LENGTH === $type ) {
				if ( ! isset( $lengths[ $file ] ) ) {
					$lengths[ $file ] = $v['num'];
				}
				continue;
			}
			if ( ! isset( $handles[ $file ] ) ) {
				$out = fopen( $dir . '/' . $file, 'c+b' );
				if ( false === $out ) {
					throw new RuntimeException( 'cannot restore ' . $file . ' from the state journal' );
				}
				$handles[ $file ] = $out;
			}
			$out = $handles[ $file ];
			if ( 0 !== fseek( $out, $v['num'] ) || fwrite( $out, $bytes ) !== strlen( $bytes ) ) {
				throw new RuntimeException( 'cannot restore ' . $file . ' from the state journal' );
			}
		}
		foreach ( $lengths as $file => $len ) {
			if ( ! isset( $handles[ $file ] ) ) {
				$out = fopen( $dir . '/' . $file, 'c+b' );
				if ( false === $out ) {
					throw new RuntimeException( 'cannot restore the length of ' . $file . ' from the state journal' );
				}
				$handles[ $file ] = $out;
			}
			if ( ! ftruncate( $handles[ $file ], $len ) ) {
				throw new RuntimeException( 'cannot restore the length of ' . $file . ' from the state journal' );
			}
		}
		foreach ( $handles as $out ) {
			fflush( $out );
			FileDb::fsync( $out );
			fclose( $out );
		}
	}
}
