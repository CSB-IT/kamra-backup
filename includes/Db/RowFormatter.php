<?php
/**
 * Turns text-protocol rows into SQL literals, per column from the result
 * metadata:
 *  - numbers bare (FLOAT and BIT arrive widened, see TableInfo::select_list),
 *    but a negative zero as -0e0: the text protocol prints a FLOAT or DOUBLE
 *    -0 (which MySQL keeps; MariaDB stores 0) as "-0", which a server reads
 *    as the integer 0 (GitLab #853);
 *  - binary strings, BLOBs and spatial values (charset 63) as 0x hex:
 *    binary-safe, no charset conversion on import;
 *  - JSON (MySQL 8 reports charset 63 for it), temporal values and all other
 *    strings quoted and escaped for the utf8mb4 connection; NULL as NULL.
 * Escaping leaves no raw newline in a literal, so every statement of a chunk
 * file is one line.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Db;

use mysqli;
use mysqli_result;

/**
 * Row to SQL literal formatter.
 */
final class RowFormatter {

	const NUM = 1;
	const BIN = 2;
	const STR = 3;

	// Large values are written in slices of this many bytes (stream()).
	const SLICE = 262144;

	/** @var int[] */
	private $kinds = array();
	/** @var mysqli */
	private $db;
	/** @var string how a string may be cut for escaping: 'utf8', 'byte' or '' (not at all) */
	private $cuts;

	public function __construct( mysqli $db, mysqli_result $res ) {
		$this->db = $db;
		$cs       = strtolower( (string) $db->character_set_name() );
		if ( 0 === strpos( $cs, 'utf8' ) ) {
			$this->cuts = 'utf8';
		} elseif ( in_array( $cs, array( 'latin1', 'ascii', 'binary' ), true ) ) {
			$this->cuts = 'byte';
		} else {
			$this->cuts = '';
		}
		$numeric = array( MYSQLI_TYPE_TINY, MYSQLI_TYPE_SHORT, MYSQLI_TYPE_LONG, MYSQLI_TYPE_LONGLONG, MYSQLI_TYPE_INT24, MYSQLI_TYPE_YEAR, MYSQLI_TYPE_DECIMAL, MYSQLI_TYPE_NEWDECIMAL, MYSQLI_TYPE_FLOAT, MYSQLI_TYPE_DOUBLE );
		$text    = array( MYSQLI_TYPE_DATE, MYSQLI_TYPE_NEWDATE, MYSQLI_TYPE_TIME, MYSQLI_TYPE_DATETIME, MYSQLI_TYPE_TIMESTAMP, defined( 'MYSQLI_TYPE_JSON' ) ? MYSQLI_TYPE_JSON : 245 );
		foreach ( $res->fetch_fields() as $f ) {
			if ( in_array( $f->type, $numeric, true ) ) {
				$this->kinds[] = self::NUM;
			} elseif ( MYSQLI_TYPE_BIT === $f->type || ( 63 === (int) $f->charsetnr && ! in_array( $f->type, $text, true ) ) ) {
				$this->kinds[] = self::BIN;
			} else {
				$this->kinds[] = self::STR;
			}
		}
	}

	/** @return int[] */
	public function kinds(): array {
		return $this->kinds;
	}

	/**
	 * @param array<int,string|null> $row
	 */
	public function row( array $row ): string {
		$out = array();
		foreach ( $row as $i => $v ) {
			$out[] = $this->literal( $this->kinds[ $i ], $v );
		}
		return '(' . implode( ',', $out ) . ')';
	}

	/**
	 * Write the same bytes as row() through $out, large values in slices,
	 * so a row's literal is never built whole (GitLab #539). Strings are
	 * escaped in slices only where that gives the same bytes as escaping
	 * them whole: in a UTF-8 connection never before a continuation byte
	 * (escaping decides on each byte by that byte and the continuation
	 * bytes after it, which a cut there never separates), in a single-byte
	 * one anywhere; in any other character set a string is escaped whole.
	 *
	 * @param array<int,string|null> $row
	 * @param callable(string):void  $out
	 * @return int bytes written
	 */
	public function stream( array $row, callable $out ): int {
		$n = 1;
		$out( '(' );
		$first = true;
		foreach ( $row as $i => $v ) {
			if ( ! $first ) {
				$out( ',' );
				++$n;
			}
			$first = false;
			$kind  = $this->kinds[ $i ];
			$len   = null === $v ? 0 : strlen( $v );
			if ( $len <= self::SLICE || self::NUM === $kind || ( self::STR === $kind && '' === $this->cuts ) ) {
				$lit = $this->literal( $kind, $v );
				$n  += strlen( $lit );
				$out( $lit );
				continue;
			}
			$bin = self::BIN === $kind;
			$out( $bin ? '0x' : "'" );
			$n += 2; // "0x", or the two quotes
			for ( $o = 0; $o < $len; $o += $step ) {
				$step = $this->slice( (string) $v, $o, $len, $bin );
				$part = substr( (string) $v, $o, $step );
				$part = $bin ? bin2hex( $part ) : $this->db->real_escape_string( $part );
				$n   += strlen( $part );
				$out( $part );
			}
			if ( ! $bin ) {
				$out( "'" );
			}
		}
		$out( ')' );
		return $n + 1;
	}

	/**
	 * The length of the slice of $v that starts at $o.
	 */
	private function slice( string $v, int $o, int $len, bool $bin ): int {
		$end = min( $o + self::SLICE, $len );
		if ( ! $bin && 'utf8' === $this->cuts ) {
			while ( $end < $len && $end > $o && 0x80 === ( ord( $v[ $end ] ) & 0xc0 ) ) {
				--$end;
			}
			if ( $end === $o ) {
				$end = min( $o + self::SLICE, $len );
			}
		}
		return $end - $o;
	}

	/**
	 * @param string|null $v
	 */
	public function literal( int $kind, $v ): string {
		if ( null === $v ) {
			return 'NULL';
		}
		if ( self::NUM === $kind ) {
			return '-0' === $v ? '-0e0' : (string) $v;
		}
		if ( self::BIN === $kind ) {
			return '' === $v ? "''" : '0x' . bin2hex( $v );
		}
		return "'" . $this->db->real_escape_string( $v ) . "'";
	}
}
