<?php
/**
 * Serialization-safe search-replace of URLs (docs/RESTORER.md "URL
 * change"), with no unserialize() anywhere (no object injection):
 *
 *  - every pair old => new URL is applied, in one pass, in its plain form, its other
 *    scheme (http/https of the old URL, so mixed content follows), its
 *    scheme-relative form (//host/path), its JSON-escaped form
 *    (http:\/\/host\/path) and its URL-encoded form (http%3A%2F%2Fhost);
 *  - a match must end at a boundary: not followed by a host or path
 *    character, so http://wp never touches http://wpdb or
 *    http://wp.example.com (a sentence-ending dot is fine);
 *  - of a multisite network whose sites are subdomains, the hosts of its
 *    sites in the same forms (GitLab #126): one expression for "a name below
 *    the old domain" and a lookup, not a pair for each of thousands;
 *  - a value that is PHP-serialized is parsed byte by byte: each string
 *    inside (array values and object properties, recursively, including
 *    strings that are themselves serialized or JSON) is replaced and its
 *    s:<length> is recomputed; array keys, property names, class names
 *    and opaque C: payloads are kept; a value that looks serialized but
 *    does not parse is left untouched (counted in $broken), never
 *    plain-replaced, because that would corrupt its lengths.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use RuntimeException;

/**
 * URL search-replace.
 */
final class Replacer {

	const MAX_DEPTH = 32;

	/** @var string one alternation of every form, longest first ('' when nothing to do) */
	private $regex = '';
	/** @var array<string,string> matched form => replacement */
	private $map = array();
	/** @var array<string,bool> old hosts: cheap substring checks before the regex */
	private $needles = array();
	/** @var int values left untouched because they did not parse */
	public $broken = 0;
	/** @var array<string,string> hosts of a network's subdomains, old => new */
	private $sites = array();
	/** @var string the scheme their URLs get, with its colon */
	private $scheme = '';
	/** @var int bytes of a string that decide on a match (reach()) */
	private $reach = 0;

	/**
	 * @param array<int,array{0:string,1:string}>                                                  $pairs old URL => new URL
	 * @param array{base:string,hosts:array<string,string>,names?:array<string,string>}|null $sites a network's (NetworkAddress::hosts): its subdomains, which get the scheme of the first pair's new URL, and further pairs
	 */
	public function __construct( array $pairs, ?array $sites = null ) {
		foreach ( $sites['names'] ?? array() as $from => $to ) {
			$pairs[] = array( $from, $to );
		}
		foreach ( $pairs as $p ) {
			$old = rtrim( $p[0], '/' );
			$new = rtrim( $p[1], '/' );
			if ( '' === $old || $old === $new ) {
				continue;
			}
			$forms = array( array( $old, $new ) );
			if ( 1 === preg_match( '#^(https?):(//.+)$#D', $old, $m ) ) {
				$forms[] = array( ( 'http' === $m[1] ? 'https:' : 'http:' ) . $m[2], $new );
				$forms[] = array( $m[2], (string) preg_replace( '#^https?:#', '', $new ) );
			}
			foreach ( $forms as $f ) {
				$this->add( $f[0], $f[1] );
				$this->add( str_replace( '/', '\\/', $f[0] ), str_replace( '/', '\\/', $f[1] ) );
				$this->add( rawurlencode( $f[0] ), rawurlencode( $f[1] ) );
			}
			$host = parse_url( $old, PHP_URL_HOST ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- shared with the standalone restorer (no WordPress); only the host is used
			if ( is_string( $host ) && '' !== $host ) {
				$this->needles[ $host ] = true;
			}
		}
		if ( $this->map ) {
			$froms = array_keys( $this->map );
			usort(
				$froms,
				static function ( $a, $b ) {
					return strlen( (string) $b ) - strlen( (string) $a );
				}
			);
			$q = array_map(
				static function ( $f ) {
					return preg_quote( (string) $f, '~' );
				},
				$froms
			);
			if ( null !== $sites && $sites['hosts'] ) {
				$this->sites                     = $sites['hosts'];
				$this->scheme                    = 0 === strpos( $pairs[0][1], 'https:' ) ? 'https:' : 'http:';
				$this->needles[ $sites['base'] ] = true;
				// the scheme or none, the slashes in the form's spelling, the host
				$q[] = '(?:(https?)(:|%3A))?(//|\\\\/\\\\/|%2F%2F)((?:[A-Za-z0-9_\-]+\.)+' . preg_quote( $sites['base'], '~' ) . ')';
			}
			// a site's host is at most 253 bytes (a longer one is no site's, whatever ends it)
			$this->reach = max( strlen( (string) $froms[0] ), $this->sites ? 1024 : 0 ) + 2;
			$this->regex = '~(?:' . implode( '|', $q ) . ')(?![A-Za-z0-9_\-]|\.[A-Za-z0-9])~';
		}
	}

	private function add( string $from, string $to ): void {
		if ( ! isset( $this->map[ $from ] ) ) {
			$this->map[ $from ] = $to;
		}
	}

	/** The old hosts: a row without one of them needs no look. */
	public function hosts(): array {
		return array_keys( $this->needles );
	}

	public function active(): bool {
		return '' !== $this->regex;
	}

	/**
	 * Replace inside a plain (not serialized) string, in one pass (a
	 * replacement is never matched again, also when the new URL contains
	 * the old one).
	 */
	public function plain( string $s ): string {
		if ( '' === $this->regex || ! $this->may_match( $s ) ) {
			return $s;
		}
		$out = preg_replace_callback(
			$this->regex,
			function ( $m ) {
				return $this->map[ $m[0] ] ?? $this->site( $m );
			},
			$s
		);
		return null === $out ? $s : $out;
	}

	/**
	 * The URL of a host below the old domain: moved when it is one of the
	 * network's sites, else as it is.
	 *
	 * @param string[] $m the match: all, the scheme, its colon, the slashes, the host
	 */
	private function site( array $m ): string {
		$to = $this->sites[ strtolower( $m[4] ) ] ?? null;
		if ( null === $to ) {
			return $m[0];
		}
		return ( '' === $m[1] ? '' : rtrim( $this->scheme, ':' ) . $m[2] ) . $m[3] . $to;
	}

	/** At most this many bytes from where a match begins tell whether it is one: its longest form and what must not follow. */
	public function reach(): int {
		return $this->reach;
	}

	/** Whether value() looks further than the old hosts in $s. */
	public function mentions( string $s ): bool {
		return '' !== $this->regex && $this->may_match( $s );
	}

	/**
	 * The matches of plain() in a part of a larger string that begin before
	 * $limit, in order; returns where the last one ends (0: there is none).
	 *
	 * @param callable(int,string,string):void $on where it begins, the old text, the new one
	 */
	public function find( string $s, int $limit, callable $on ): int {
		$end = 0;
		while ( 1 === preg_match( $this->regex, $s, $m, PREG_OFFSET_CAPTURE, $end ) && $m[0][1] < $limit ) {
			$end = $m[0][1] + strlen( $m[0][0] );
			$on( $m[0][1], $m[0][0], $this->map[ $m[0][0] ] ?? $this->site( array_column( $m, 0 ) ) );
		}
		return $end;
	}

	private function may_match( string $s ): bool {
		foreach ( $this->needles as $h => $_ ) {
			if ( false !== strpos( $s, $h ) || false !== strpos( $s, rawurlencode( $h ) ) ) {
				return true;
			}
		}
		return ! $this->needles;
	}

	/**
	 * Replace inside a database value: serialized data is rewritten
	 * structurally, anything else as a plain string.
	 */
	public function value( string $s, int $depth = 0 ): string {
		if ( '' === $this->regex || ! $this->may_match( $s ) ) {
			return $s;
		}
		if ( $depth < self::MAX_DEPTH && self::looks_serialized( $s ) ) {
			try {
				$i   = 0;
				$out = $this->parse( $s, $i, $depth + 1 );
				if ( strlen( $s ) !== $i ) {
					throw new RuntimeException( 'trailing data' );
				}
				return $out;
			} catch ( RuntimeException $e ) {
				++$this->broken;
				return $s;
			}
		}
		return $this->plain( $s );
	}

	/**
	 * Whether $s is a whole serialized value by its shape (WordPress's
	 * is_serialized() rules, strict: no surrounding whitespace).
	 */
	public static function looks_serialized( string $s ): bool {
		if ( 'N;' === $s ) {
			return true;
		}
		if ( strlen( $s ) < 4 || ':' !== $s[1] ) {
			return false;
		}
		$last = substr( $s, -1 );
		switch ( $s[0] ) {
			case 's':
				return '"' === substr( $s, -2, 1 ) && ';' === $last;
			case 'a':
			case 'O':
			case 'C':
				return '}' === $last;
			case 'b':
			case 'i':
			case 'd':
				return ';' === $last;
			case 'E':
				return ';' === $last;
		}
		return false;
	}

	/**
	 * Parse the serialized value at $i, return it rewritten, advance $i.
	 *
	 * @throws RuntimeException When the data is not well-formed.
	 */
	private function parse( string $s, int &$i, int $depth ): string {
		if ( $depth > self::MAX_DEPTH ) {
			throw new RuntimeException( 'too deep' );
		}
		$c = $s[ $i ] ?? '';
		switch ( $c ) {
			case 'N':
				return $this->take( $s, $i, '/\GN;/' );
			case 'b':
				return $this->take( $s, $i, '/\Gb:[01];/' );
			case 'i':
				return $this->take( $s, $i, '/\Gi:[+-]?[0-9]+;/' );
			case 'd':
				return $this->take( $s, $i, '/\Gd:(?:[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?|NAN|-?INF);/' );
			case 'r':
			case 'R':
				return $this->take( $s, $i, '/\G[rR]:[0-9]+;/' );
			case 's':
				$inner = $this->string( $s, $i );
				$new   = $this->value( $inner, $depth );
				return 's:' . strlen( $new ) . ':"' . $new . '";';
			case 'E':
				$start = $i;
				$this->string( $s, $i, 'E' );
				return substr( $s, $start, $i - $start );
			case 'a':
				if ( 1 !== preg_match( '/\Ga:([0-9]+):\{/', $s, $m, 0, $i ) ) {
					throw new RuntimeException( 'bad array' );
				}
				$i  += strlen( $m[0] );
				$out = $m[0];
				for ( $n = (int) $m[1]; $n > 0; $n-- ) {
					$out .= $this->key( $s, $i );
					$out .= $this->parse( $s, $i, $depth + 1 );
				}
				return $out . $this->take( $s, $i, '/\G\}/' );
			case 'O':
				if ( 1 !== preg_match( '/\GO:([0-9]+):"/', $s, $m, 0, $i ) ) {
					throw new RuntimeException( 'bad object' );
				}
				$len = (int) $m[1];
				$i  += strlen( $m[0] );
				$cls = substr( $s, $i, $len );
				$i  += $len;
				if ( strlen( $cls ) !== $len || 1 !== preg_match( '/\G":([0-9]+):\{/', $s, $m2, 0, $i ) ) {
					throw new RuntimeException( 'bad object' );
				}
				$i  += strlen( $m2[0] );
				$out = 'O:' . $len . ':"' . $cls . $m2[0];
				for ( $n = (int) $m2[1]; $n > 0; $n-- ) {
					$out .= $this->key( $s, $i );
					$out .= $this->parse( $s, $i, $depth + 1 );
				}
				return $out . $this->take( $s, $i, '/\G\}/' );
			case 'C':
				// custom serialization: the payload's format is the class's own; kept as it is
				if ( 1 !== preg_match( '/\GC:([0-9]+):"/', $s, $m, 0, $i ) ) {
					throw new RuntimeException( 'bad custom object' );
				}
				$start = $i;
				$i    += strlen( $m[0] );
				// a length past the end is refused before it is added (GitLab #1250: the sum may be no integer)
				if ( (int) $m[1] > strlen( $s ) - $i || 1 !== preg_match( '/\G":([0-9]+):\{/', $s, $m2, 0, $i + (int) $m[1] ) ) {
					throw new RuntimeException( 'bad custom object' );
				}
				$i += (int) $m[1] + strlen( $m2[0] );
				if ( (int) $m2[1] > strlen( $s ) - $i ) {
					throw new RuntimeException( 'bad custom object' );
				}
				$i += (int) $m2[1];
				if ( '}' !== ( $s[ $i ] ?? '' ) ) {
					throw new RuntimeException( 'bad custom object' );
				}
				++$i;
				return substr( $s, $start, $i - $start );
		}
		throw new RuntimeException( 'unknown type' );
	}

	/** An array key or property name (i: or s:), kept as it is. */
	private function key( string $s, int &$i ): string {
		$c = $s[ $i ] ?? '';
		if ( 'i' === $c ) {
			return $this->take( $s, $i, '/\Gi:[+-]?[0-9]+;/' );
		}
		if ( 's' === $c ) {
			$start = $i;
			$this->string( $s, $i );
			return substr( $s, $start, $i - $start );
		}
		throw new RuntimeException( 'bad key' );
	}

	/** The bytes of a <t>:<len>:"...";  at $i. */
	private function string( string $s, int &$i, string $t = 's' ): string {
		if ( 1 !== preg_match( '/\G' . $t . ':([0-9]+):"/', $s, $m, 0, $i ) ) {
			throw new RuntimeException( 'bad string' );
		}
		$len   = (int) $m[1];
		$i    += strlen( $m[0] );
		$inner = substr( $s, $i, $len );
		if ( strlen( $inner ) !== $len || '";' !== substr( $s, $i + $len, 2 ) ) {
			throw new RuntimeException( 'bad string length' );
		}
		$i += $len + 2;
		return $inner;
	}

	private function take( string $s, int &$i, string $re ): string {
		if ( 1 !== preg_match( $re, $s, $m, 0, $i ) ) {
			throw new RuntimeException( 'malformed' );
		}
		$i += strlen( $m[0] );
		return $m[0];
	}

	/**
	 * The URL pairs for a move from the snapshot's home and siteurl to the
	 * target URL: home => target; siteurl => target plus the siteurl's path
	 * below home (WordPress in a subdirectory), or target when it has none.
	 *
	 * @return array<int,array{0:string,1:string}>
	 */
	public static function url_pairs( string $home, string $siteurl, string $target ): array {
		$home    = rtrim( $home, '/' );
		$siteurl = rtrim( $siteurl, '/' );
		$target  = rtrim( $target, '/' );
		$pairs   = array();
		if ( '' !== $home && $home !== $target ) {
			$pairs[] = array( $home, $target );
		}
		if ( '' !== $siteurl && $siteurl !== $home ) {
			$new = 0 === strpos( $siteurl, $home . '/' ) ? $target . substr( $siteurl, strlen( $home ) ) : $target;
			if ( $new !== $siteurl ) {
				$pairs[] = array( $siteurl, $new );
			}
		}
		return $pairs;
	}
}
