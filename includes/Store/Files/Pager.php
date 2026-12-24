<?php
/**
 * A data file of the file store (FileDb), read and written in 4 KiB pages
 * within one transaction. The file's length is logical: the root records
 * it at the commit, and every byte at or past it reads as zero, whatever
 * an earlier, undone transaction left in the file.
 *
 * The first change of a page the last commit holds saves its original to
 * the undo journal; changed pages stay in memory until there are
 * MAX_DIRTY of them or the transaction commits, and reach the file only
 * after the journal is synced. So the memory a transaction needs is
 * bounded whatever the size of the table.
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
 * Paged file.
 */
final class Pager {

	const PAGE = 4096;

	/** Changed pages kept in memory before they are written. */
	const MAX_DIRTY = 256;

	/** Unchanged pages kept in memory. */
	const MAX_CLEAN = 64;

	/** @var FileDb */
	private $db;
	/** @var Journal */
	private $journal;
	/** @var string */
	private $name;
	/** @var string */
	private $path;
	/** @var resource|null */
	private $fh;
	/** @var int the committed length */
	private $base;
	/** @var int the length */
	private $len;
	/** @var int every byte from here on that no page of $written holds is zero */
	private $low;
	/** @var array<int,string> page => bytes */
	private $pages = array();
	/** @var array<int,true> pages changed since the last flush */
	private $dirty = array();
	/** @var array<int,true> pages changed in this transaction (in memory or written) */
	private $written = array();
	/** @var array<int,true> pages whose original is in the journal */
	private $saved = array();
	/** @var bool */
	private $changed = false;

	public function __construct( FileDb $db, Journal $journal, string $name, string $path, int $len ) {
		$this->db      = $db;
		$this->journal = $journal;
		$this->name    = $name;
		$this->path    = $path;
		$this->base    = $len;
		$this->len     = $len;
		$this->low     = $len;
	}

	public function length(): int {
		return $this->len;
	}

	/**
	 * $n bytes at $off; zeros past the length.
	 */
	public function read( int $off, int $n ): string {
		$out = '';
		while ( $n > 0 ) {
			$p    = intdiv( $off, self::PAGE );
			$at   = $off - $p * self::PAGE;
			$take = min( $n, self::PAGE - $at );
			$out .= substr( $this->page( $p ), $at, $take );
			$off += $take;
			$n   -= $take;
		}
		return $out;
	}

	/**
	 * Write $bytes at $off, growing the file when it ends past the length.
	 *
	 * @throws RuntimeException When the journal or the file cannot be written.
	 */
	public function write( int $off, string $bytes ): void {
		$n = strlen( $bytes );
		if ( 0 === $n ) {
			return;
		}
		$this->change();
		$done = 0;
		while ( $done < $n ) {
			$p    = intdiv( $off + $done, self::PAGE );
			$at   = $off + $done - $p * self::PAGE;
			$take = min( $n - $done, self::PAGE - $at );
			$page = $this->page( $p );
			$this->save( $p );
			$this->pages[ $p ]   = substr_replace( $page, substr( $bytes, $done, $take ), $at, $take );
			$this->dirty[ $p ]   = true;
			$this->written[ $p ] = true;
			$done               += $take;
		}
		$this->len = max( $this->len, $off + $n );
		if ( count( $this->dirty ) >= self::MAX_DIRTY ) {
			$this->flush( false );
		}
	}

	/**
	 * Append $bytes; returns the offset they start at.
	 */
	public function append( string $bytes ): int {
		$off = $this->len;
		$this->write( $off, $bytes );
		return $off;
	}

	/**
	 * Set the length: shorter drops the end (it reads as zeros again),
	 * longer adds zeros.
	 */
	public function truncate( int $len ): void {
		if ( $len === $this->len ) {
			return;
		}
		$this->change();
		if ( $len < $this->len ) {
			$p  = intdiv( $len, self::PAGE );
			$at = $len - $p * self::PAGE;
			if ( $at > 0 ) {
				$page = $this->page( $p );
				$this->save( $p );
				$this->pages[ $p ]   = substr( $page, 0, $at ) . str_repeat( "\0", self::PAGE - $at );
				$this->dirty[ $p ]   = true;
				$this->written[ $p ] = true;
				++$p;
			}
			foreach ( array_keys( $this->pages ) as $q ) {
				if ( $q >= $p ) {
					unset( $this->pages[ $q ], $this->dirty[ $q ] );
				}
			}
			foreach ( array_keys( $this->written ) as $q ) {
				if ( $q >= $p ) {
					unset( $this->written[ $q ], $this->dirty[ $q ] );
				}
			}
			$this->low = min( $this->low, $p * self::PAGE );
		}
		$this->len = $len;
	}

	/**
	 * Write the changed pages to the file, after the journal that holds
	 * their originals; with $sync also to the disk (the commit).
	 *
	 * @throws RuntimeException When the file cannot be written.
	 */
	public function flush( bool $sync ): void {
		if ( $this->dirty ) {
			$this->journal->sync();
			$fh = $this->handle();
			ksort( $this->dirty );
			foreach ( $this->dirty as $p => $t ) {
				if ( 0 !== fseek( $fh, $p * self::PAGE ) || fwrite( $fh, $this->pages[ $p ] ) !== self::PAGE ) {
					throw new RuntimeException( 'cannot write the state store file ' . $this->name );
				}
			}
			$this->dirty = array();
			fflush( $fh );
		}
		if ( $sync && $this->changed && null !== $this->fh ) {
			FileDb::fsync( $this->fh );
		}
		if ( count( $this->pages ) > self::MAX_CLEAN ) {
			$this->pages = array();
		}
	}

	/**
	 * After the commit: cut the file to its length.
	 */
	public function trim(): void {
		clearstatcache( true, $this->path );
		if ( $this->changed && is_file( $this->path ) && filesize( $this->path ) > $this->len ) {
			$fh = $this->handle();
			ftruncate( $fh, $this->len );
		}
		$this->close();
	}

	public function close(): void {
		if ( null !== $this->fh ) {
			fclose( $this->fh );
			$this->fh = null;
		}
		$this->pages = array();
		$this->dirty = array();
	}

	private function change(): void {
		if ( ! $this->changed ) {
			$this->journal->length( $this->name, $this->base );
			$this->changed = true;
			$this->db->touched();
		}
	}

	/**
	 * Save the original of page $p to the journal before its first change,
	 * when the last commit holds any of it.
	 *
	 * @throws RuntimeException When the file cannot be read.
	 */
	private function save( int $p ): void {
		$start = $p * self::PAGE;
		if ( isset( $this->saved[ $p ] ) || $start >= $this->base ) {
			return;
		}
		$this->saved[ $p ] = true;
		$this->journal->original( $this->name, $start, $this->disk( $p, min( self::PAGE, $this->base - $start ) ) );
	}

	/**
	 * The bytes of page $p as this transaction sees them.
	 */
	private function page( int $p ): string {
		if ( isset( $this->pages[ $p ] ) ) {
			return $this->pages[ $p ];
		}
		$start = $p * self::PAGE;
		if ( isset( $this->written[ $p ] ) ) {
			$page = $this->disk( $p, self::PAGE );
		} elseif ( $start >= $this->low ) {
			$page = str_repeat( "\0", self::PAGE );
		} else {
			$page = $this->disk( $p, min( self::PAGE, $this->low - $start ) );
		}
		$page = str_pad( $page, self::PAGE, "\0" );
		if ( count( $this->pages ) >= self::MAX_CLEAN + self::MAX_DIRTY ) {
			$this->flush( false );
			$this->pages = array();
		}
		$this->pages[ $p ] = $page;
		return $page;
	}

	/**
	 * Up to $n bytes of the file at page $p.
	 *
	 * @throws RuntimeException When the file cannot be read.
	 */
	private function disk( int $p, int $n ): string {
		if ( null === $this->fh ) {
			clearstatcache( true, $this->path ); // another process may have made it since this one looked
			if ( ! is_file( $this->path ) ) {
				return '';
			}
		}
		$fh = $this->handle();
		if ( 0 !== fseek( $fh, $p * self::PAGE ) ) {
			throw new RuntimeException( 'cannot read the state store file ' . $this->name );
		}
		$out  = '';
		$left = $n;
		while ( $left > 0 ) {
			$b = fread( $fh, $left );
			if ( false === $b || '' === $b ) {
				break; // past the end of the file: zeros
			}
			$out  .= $b;
			$left -= strlen( $b );
		}
		return $out;
	}

	/**
	 * @return resource
	 * @throws RuntimeException When the file cannot be opened.
	 */
	private function handle() {
		if ( null === $this->fh ) {
			$old = umask( 0077 );
			$fh  = fopen( $this->path, 'c+b' );
			umask( $old );
			if ( false === $fh ) {
				throw new RuntimeException( 'cannot open the state store file ' . $this->name );
			}
			$this->fh = $fh;
		}
		return $this->fh;
	}
}
