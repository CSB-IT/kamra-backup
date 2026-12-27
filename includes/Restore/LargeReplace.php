<?php
/**
 * Replacer::value() for one large database value: the same result, byte for
 * byte, without a second copy of the value in memory. The old value is held
 * once and read in place (Replacer passes each part of a serialized value
 * on as a string of its own and builds the new one next to it, about seven
 * times the value with the statement that carries it). What changes is
 * noted as a list of edits: where, how many old bytes, the new ones; a
 * serialized string's new length is known once its content is through, so
 * its edit points into a list of lengths. pieces() then gives the new value
 * piece by piece, for LongVariables.
 *
 * It never uses more memory than it is given (room()): a value for which
 * that is too little is refused with a LengthException, before PHP's limit
 * ends the process. WordPress-free, shared with the standalone restorer.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use Generator;
use LengthException;
use RuntimeException;

/**
 * The change of one large value.
 */
final class LargeReplace {

	/** Bytes looked at and given at once. */
	const PIECE = 262144;
	/** Memory left for all that is not the value or its edits. */
	const MARGIN = 8388608;
	/** An edit whose new bytes are the next of $lens, in decimal. */
	const LENGTH = 0xffffffff;

	/** @var Replacer */
	private $r;
	/** @var string the old value */
	private $s;
	/** @var int bytes the edits may take */
	private $room;
	/** @var string the edits, in order: offset, old length, new length (each 32 bits), the new bytes */
	private $edits = '';
	/** @var int[] the new lengths of the serialized strings that may change, in order */
	private $lens = array();
	/** @var int how much longer the new value is */
	private $delta = 0;
	/** @var bool */
	private $changed = false;

	/**
	 * @param string $s the old value (the caller lets go of its own)
	 * @throws LengthException When its edits take more memory than there is.
	 */
	public function __construct( Replacer $r, string $s ) {
		$this->r = $r;
		$this->s = $s;
		// a string that grows may be copied once more
		$this->room = intdiv( self::room() - self::MARGIN, 2 );
		if ( $this->mentions( 0, strlen( $s ) ) ) {
			$this->value( 0, strlen( $s ), 0 );
		}
	}

	/** The bytes PHP still has below its memory_limit. */
	public static function room(): int {
		$v = trim( (string) ini_get( 'memory_limit' ) );
		$n = (int) $v;
		if ( $n <= 0 ) {
			return PHP_INT_MAX;
		}
		switch ( strtolower( substr( $v, -1 ) ) ) {
			case 'g':
				$n *= 1024;
				// no break
			case 'm':
				$n *= 1024;
				// no break
			case 'k':
				$n *= 1024;
		}
		gc_mem_caches();
		return max( 0, $n - memory_get_usage( true ) );
	}

	/** Whether a value of $bytes can be read (its string is copied once more while it grows). */
	public static function fits( int $bytes ): bool {
		return 2 * $bytes + self::MARGIN <= self::room();
	}

	public function changed(): bool {
		return $this->changed;
	}

	/** The new value's length. */
	public function size(): int {
		return strlen( $this->s ) + $this->delta;
	}

	/**
	 * The new value.
	 *
	 * @return Generator<int,string>
	 */
	public function pieces(): Generator {
		$out = '';
		$pos = 0;
		$at  = 0;
		$n   = 0;
		$len = strlen( $this->edits );
		$all = strlen( $this->s );
		do {
			$end = $all;
			$old = 0;
			$new = '';
			if ( $at < $len ) {
				$e   = unpack( 'Va/Vb/Vc', $this->edits, $at );
				$end = $e['a'];
				$old = $e['b'];
				$at += 12;
				if ( self::LENGTH === $e['c'] ) {
					$new = (string) $this->lens[ $n++ ];
				} else {
					$new = substr( $this->edits, $at, $e['c'] );
					$at += $e['c'];
				}
			}
			while ( $pos < $end ) {
				$take = min( $end - $pos, self::PIECE - strlen( $out ) );
				$out .= substr( $this->s, $pos, $take );
				$pos += $take;
				if ( strlen( $out ) >= self::PIECE ) {
					yield $out;
					$out = '';
				}
			}
			$pos += $old;
			$out .= $new;
			if ( strlen( $out ) >= self::PIECE ) {
				yield $out;
				$out = '';
			}
		} while ( $at < $len || $pos < $all );
		if ( '' !== $out ) {
			yield $out;
		}
	}

	/** Note that the $old bytes at $at become $text. */
	private function edit( int $at, int $old, string $text ): void {
		$this->edits  .= pack( 'VVV', $at, $old, strlen( $text ) ) . $text;
		$this->delta  += strlen( $text ) - $old;
		$this->changed = true;
		$this->check();
	}

	private function check(): void {
		if ( strlen( $this->edits ) + 32 * count( $this->lens ) > $this->room ) {
			throw new LengthException( 'too many changes for the memory' );
		}
	}

	/** Whether the bytes from $a to before $b hold an old host (Replacer::mentions). */
	private function mentions( int $a, int $b ): bool {
		$over = $this->r->reach();
		do {
			if ( $this->r->mentions( substr( $this->s, $a, min( self::PIECE + $over, $b - $a ) ) ) ) {
				return true;
			}
			$a += self::PIECE;
		} while ( $a < $b );
		return false;
	}

	/** Replacer::value() of the bytes from $a to before $b, which mention an old host. */
	private function value( int $a, int $b, int $depth ): void {
		$len = $b - $a;
		if ( $depth < Replacer::MAX_DEPTH && Replacer::looks_serialized( $len <= 8 ? substr( $this->s, $a, $len ) : substr( $this->s, $a, 4 ) . substr( $this->s, $b - 4, 4 ) ) ) {
			$edits   = strlen( $this->edits );
			$lens    = count( $this->lens );
			$delta   = $this->delta;
			$changed = $this->changed;
			try {
				$i = $a;
				$this->parse( $i, $b, $depth + 1 );
				if ( $i !== $b ) {
					throw new RuntimeException( 'trailing data' );
				}
			} catch ( RuntimeException $e ) {
				++$this->r->broken;
				$this->edits   = substr( $this->edits, 0, $edits );
				$this->lens    = array_slice( $this->lens, 0, $lens );
				$this->delta   = $delta;
				$this->changed = $changed;
			}
			return;
		}
		$this->plain( $a, $b );
	}

	/** Replacer::plain(), over pieces that share what one match may need. */
	private function plain( int $a, int $b ): void {
		$over = $this->r->reach();
		while ( $a < $b ) {
			$n     = min( self::PIECE + $over, $b - $a );
			$limit = $a + $n < $b ? $n - $over : $n; // a match that begins before it is whole in this piece
			$end   = $this->r->find(
				substr( $this->s, $a, $n ),
				$limit,
				function ( int $at, string $old, string $text ) use ( $a ): void {
					if ( $old !== $text ) {
						$this->edit( $a + $at, strlen( $old ), $text );
					}
				}
			);
			$a    += max( $end, $limit );
		}
	}

	/**
	 * Replacer::parse(): go through the serialized value at $i, which ends
	 * before $b, and advance $i.
	 *
	 * @throws RuntimeException When the data is not well-formed.
	 */
	private function parse( int &$i, int $b, int $depth ): void {
		if ( $depth > Replacer::MAX_DEPTH ) {
			throw new RuntimeException( 'too deep' );
		}
		switch ( $i < $b ? $this->s[ $i ] : '' ) {
			case 'N':
				$this->take( $i, $b, '/\GN;/' );
				return;
			case 'b':
				$this->take( $i, $b, '/\Gb:[01];/' );
				return;
			case 'i':
				$this->take( $i, $b, '/\Gi:[+-]?[0-9]+;/' );
				return;
			case 'd':
				$this->take( $i, $b, '/\Gd:(?:[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?|NAN|-?INF);/' );
				return;
			case 'r':
			case 'R':
				$this->take( $i, $b, '/\G[rR]:[0-9]+;/' );
				return;
			case 's':
				$this->text( $i, $b, $depth );
				return;
			case 'E':
				$this->string( $i, $b, 'E' );
				return;
			case 'a':
				$m = $this->take( $i, $b, '/\Ga:([0-9]+):\{/' );
				$this->members( $i, $b, (int) $m[1], $depth );
				return;
			case 'O':
				$m = $this->take( $i, $b, '/\GO:([0-9]+):"/' );
				$this->skip( $i, $b, (int) $m[1] );
				$m = $this->take( $i, $b, '/\G":([0-9]+):\{/' );
				$this->members( $i, $b, (int) $m[1], $depth );
				return;
			case 'C':
				// custom serialization: the payload's format is the class's own; kept as it is
				$m = $this->take( $i, $b, '/\GC:([0-9]+):"/' );
				$this->skip( $i, $b, (int) $m[1] );
				$m = $this->take( $i, $b, '/\G":([0-9]+):\{/' );
				$this->skip( $i, $b, (int) $m[1] );
				$this->take( $i, $b, '/\G\}/' );
				return;
		}
		throw new RuntimeException( 'unknown type' );
	}

	/** The $n keys (kept as they are) and values of an array or object, and its end. */
	private function members( int &$i, int $b, int $n, int $depth ): void {
		for ( ; $n > 0; $n-- ) {
			$c = $i < $b ? $this->s[ $i ] : '';
			if ( 'i' === $c ) {
				$this->take( $i, $b, '/\Gi:[+-]?[0-9]+;/' );
			} elseif ( 's' === $c ) {
				$this->string( $i, $b );
			} else {
				throw new RuntimeException( 'bad key' );
			}
			$this->parse( $i, $b, $depth + 1 );
		}
		$this->take( $i, $b, '/\G\}/' );
	}

	/** A string value: its content replaced, its length edited. */
	private function text( int &$i, int $b, int $depth ): void {
		$at                  = $i + 2;
		list( $digits, $in ) = $this->string( $i, $b );
		$len                 = (int) $digits;
		$has                 = $this->mentions( $in, $in + $len );
		if ( ! $has && (string) $len === $digits ) {
			return;
		}
		$n            = count( $this->lens );
		$this->lens[] = $len;
		$this->edits .= pack( 'VVV', $at, strlen( $digits ), self::LENGTH );
		$before       = $this->delta;
		$this->check();
		if ( $has ) {
			$this->value( $in, $in + $len, $depth );
		}
		$new              = $len + $this->delta - $before;
		$this->lens[ $n ] = $new;
		$this->delta     += strlen( (string) $new ) - strlen( $digits );
		$this->changed    = $this->changed || (string) $new !== $digits;
	}

	/**
	 * Pass the <t>:<len>:"..."; at $i.
	 *
	 * @return array{0:string,1:int} the length as it is written, and where the content begins
	 */
	private function string( int &$i, int $b, string $t = 's' ): array {
		$m  = $this->take( $i, $b, '/\G' . $t . ':([0-9]+):"/' );
		$in = $i;
		$this->skip( $i, $b, (int) $m[1] );
		$this->take( $i, $b, '/\G";/' );
		return array( $m[1], $in );
	}

	private function skip( int &$i, int $b, int $n ): void {
		if ( $n > $b - $i ) {
			throw new RuntimeException( 'bad length' );
		}
		$i += $n;
	}

	/**
	 * @return string[] the match
	 */
	private function take( int &$i, int $b, string $re ): array {
		if ( 1 !== preg_match( $re, $this->s, $m, 0, $i ) || $i + strlen( $m[0] ) > $b ) {
			throw new RuntimeException( 'malformed' );
		}
		$i += strlen( $m[0] );
		return $m;
	}
}
