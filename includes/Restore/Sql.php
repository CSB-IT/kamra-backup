<?php
/**
 * The statement shapes the importer runs (REVIEW-PHASE0 §2 M1: statements
 * are parsed, not prefix-checked), all of them the dumper's own
 * (Db/TableDumper):
 *
 *  - comment lines "-- ...";
 *  - the session SETs of a header: SET NAMES <charset> of SAFE_CHARSETS
 *    only, and the pinned sql_mode and time_zone (the connection already
 *    has those);
 *  - one CREATE TABLE `<table>` ( ... ) per schema file, rewritten for its
 *    temp table: FOREIGN KEY constraints stripped (they are re-added after
 *    the swap; constraint names are unique per database, and an FK would
 *    follow its parent through the RENAME, REVIEW-PHASE0 §2 H1) and CHECK
 *    constraints renamed (unique per database on MySQL 8); the statement
 *    must be within check_create's grammar (no CREATE ... SELECT, no
 *    other engine, no comment but a versioned one, no other database);
 *  - INSERT INTO `<table>` (`c`, ...) VALUES (...),(...); one per line,
 *    whose values are only literals the dumper writes: NULL, numbers, 0x
 *    hex, quoted strings. A line is one statement (mysqli::query never runs
 *    more), and nothing else is executed.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use RuntimeException;
use KamraBackup\Db\Connection;
use KamraBackup\Db\SqlError;

/**
 * Statement checks and rewrites.
 */
final class Sql {

	/**
	 * A header line: '' for a comment or a pinned SET the connection has
	 * anyway, the statement for SET NAMES, null when it is not a header line.
	 */
	public static function header_line( string $line ): ?string {
		if ( '' === $line || 0 === strpos( $line, '-- ' ) || "SET SESSION sql_mode = '" . Connection::SQL_MODE . "';" === $line
			|| "SET SESSION time_zone = '" . Connection::TIME_ZONE . "';" === $line ) {
			return '';
		}
		if ( 1 === preg_match( '/^SET NAMES ([a-z0-9_]{1,32});$/D', $line, $m ) && in_array( $m[1], self::SAFE_CHARSETS, true ) ) {
			return 'SET NAMES ' . $m[1];
		}
		return null;
	}

	/**
	 * Session charsets accepted from a dump: no multibyte sequence of them
	 * holds an ASCII byte, so a backslash or a quote is always one, for the
	 * server and for the parsers here (under gbk, "\xbf\x5c" hides the
	 * escape of a quote: WP 2.6 review C2).
	 */
	const SAFE_CHARSETS = array( 'utf8mb4', 'utf8mb3', 'utf8', 'latin1', 'ascii', 'binary' );

	/** Words refused in a CREATE TABLE's definitions and partition clause. */
	const DENIED_WORDS = array( 'SELECT', 'UNION', 'FROM', 'INTO', 'LOAD_FILE', 'SLEEP', 'BENCHMARK', 'DIRECTORY', 'CONNECTION', 'TABLESPACE' );

	/** Table engines allowed. */
	const ENGINES = array( 'INNODB', 'MYISAM', 'ARIA', 'MEMORY' );

	/** Table options with a number (or DEFAULT) value. */
	const NUMBER_OPTIONS = array(
		'AUTO_INCREMENT',
		'AVG_ROW_LENGTH',
		'MAX_ROWS',
		'MIN_ROWS',
		'KEY_BLOCK_SIZE',
		'CHECKSUM',
		'DELAY_KEY_WRITE',
		'PAGE_CHECKSUM',
		'TRANSACTIONAL',
		'STATS_PERSISTENT',
		'STATS_AUTO_RECALC',
		'STATS_SAMPLE_PAGES',
		'PACK_KEYS',
		'PAGE_COMPRESSED',
		'PAGE_COMPRESSION_LEVEL',
	);

	/**
	 * The tokens of a CREATE TABLE statement (without its final ";") as
	 * [kind, text, space before, prefix] arrays: lex()'s tokens spelled out
	 * (kind vo / vc for a versioned comment's start / end), for the tests.
	 * Each array takes a few hundred bytes: the canonicalizer itself works
	 * on lex()'s token strings.
	 *
	 * @return array<int,array{0:string,1:string,2:bool,3:string}>
	 * @throws RuntimeException On anything outside the grammar.
	 */
	public static function lex_create( string $s ): array {
		$out = array();
		foreach ( self::lex( $s ) as $t ) {
			$k     = 'o' === $t[0] ? 'vo' : ( 'c' === $t[0] ? 'vc' : $t[0] );
			$out[] = array( $k, self::text( $t ), '1' === $t[1], self::prefix( $t ) );
		}
		return $out;
	}

	/**
	 * Lex a CREATE TABLE statement (without its final ";"), the rules of
	 * the server's internal/sqldump/sqllex.go: whitespace, `identifiers`
	 * (no "/*" or "*\/" inside), quoted strings (decoded; no raw or escaped
	 * raw line break or NUL), numbers, words, the punctuation
	 * ( ) , = + - * / < > ! % & | ^ ~, versioned comments /*!NNNNN ... *\/
	 * (lexed inside, never nested; unwrap() decides what remains of them)
	 * and MariaDB's "/* mariadb-5.3 *\/" after a temporal type (dropped).
	 * Anything else (another comment, a backslash, ";", "@", ".", ":", a
	 * non-ASCII byte outside quotes) is refused.
	 *
	 * A token is one string (see token()), not an array: a statement of the
	 * service's largest schema (1 MiB, sqldump's maxSchemaBytes) can be a
	 * million tokens, and as four-element arrays they took 470 MiB on PHP
	 * 8.4 and 830 MiB on 7.4, the statement's and its re-lexed copy's
	 * (GitLab #569).
	 *
	 * @return string[]
	 * @throws RuntimeException On anything outside the grammar.
	 */
	private static function lex( string $s ): array {
		$out    = array();
		$len    = strlen( $s );
		$inv    = false;
		$space  = false;
		$marker = -1;
		$i      = 0;
		$add    = static function ( string $k, string $text ) use ( &$out, &$space ): void {
			$out[] = self::token( $k, $space, $text );
			$space = false;
		};
		while ( $i < $len ) {
			$c = $s[ $i ];
			if ( false !== strpos( " \t\n\r", $c ) ) {
				$space = true;
				++$i;
			} elseif ( '`' === $c ) {
				$name = '';
				for ( $j = $i + 1; ; $j++ ) {
					if ( $j >= $len ) {
						throw new RuntimeException( 'an unterminated identifier' );
					}
					if ( '`' === $s[ $j ] ) {
						if ( $j + 1 < $len && '`' === $s[ $j + 1 ] ) {
							$name .= '`';
							++$j;
							continue;
						}
						break;
					}
					if ( ord( $s[ $j ] ) < 0x20 || 0x7f === ord( $s[ $j ] ) ) {
						throw new RuntimeException( 'a control character in an identifier' );
					}
					$name .= $s[ $j ];
				}
				if ( '' === $name || strlen( $name ) > 256 || false !== strpos( $name, '/*' ) || false !== strpos( $name, '*/' ) ) {
					throw new RuntimeException( 'an empty, too long or comment-like identifier' );
				}
				$add( 'i', $name );
				$i = $j + 1;
			} elseif ( '\'' === $c || '"' === $c ) {
				$v = '';
				for ( $j = $i + 1; ; $j++ ) {
					if ( $j >= $len ) {
						throw new RuntimeException( 'an unterminated string' );
					}
					$d = $s[ $j ];
					if ( '\\' === $d ) {
						if ( $j + 1 >= $len ) {
							throw new RuntimeException( 'an unterminated string' );
						}
						if ( false !== strpos( "\n\r\0", $s[ $j + 1 ] ) ) {
							throw new RuntimeException( 'a raw line break or NUL in a string' );
						}
						++$j;
						$v .= self::unescape( $s[ $j ] );
					} elseif ( $d === $c ) {
						if ( $j + 1 < $len && $s[ $j + 1 ] === $c ) {
							$v .= $c;
							++$j;
							continue;
						}
						break;
					} elseif ( "\n" === $d || "\r" === $d || "\0" === $d ) {
						throw new RuntimeException( 'a raw line break or NUL in a string' );
					} else {
						$v .= $d;
					}
				}
				// the introducer belongs to the string token: a charset
				// introducer before either quote, a literal prefix (b, x, n)
				// before ' only, x"41" being the column x with an alias for
				// the servers (Go introducerFor, #1080)
				$pre = '';
				$k   = count( $out ) - 1;
				if ( ! $space && $k >= 0 && 'w' === $out[ $k ][0] && self::is_introducer( self::text( $out[ $k ] ) ) && ( '\'' === $c || '_' === self::text( $out[ $k ] )[0] ) ) {
					$pre   = self::text( $out[ $k ] );
					$space = '1' === $out[ $k ][1];
					array_pop( $out );
				}
				$add( 's', $pre . "'" . $v );
				$i = $j + 1;
			} elseif ( '/' === $c && 0 === substr_compare( $s, self::MARIADB_MARKER, $i, strlen( self::MARIADB_MARKER ) ) ) {
				if ( $inv || count( $out ) === $marker || ! self::after_temporal( $out ) ) {
					throw new RuntimeException( 'a comment' );
				}
				$marker = count( $out );
				$i     += strlen( self::MARIADB_MARKER );
			} elseif ( '/' === $c && '*' === ( $s[ $i + 1 ] ?? '' ) ) {
				if ( $inv || 1 !== preg_match( '/\G\/\*![0-9]{5,6}(?![0-9])/', $s, $m, 0, $i ) ) {
					throw new RuntimeException( 'a comment' );
				}
				$add( 'o', $m[0] );
				$inv = true;
				$i  += strlen( $m[0] );
			} elseif ( '*' === $c && '/' === ( $s[ $i + 1 ] ?? '' ) ) {
				if ( ! $inv ) {
					throw new RuntimeException( 'a comment end outside a comment' );
				}
				$add( 'c', '*/' );
				$inv = false;
				$i  += 2;
			} elseif ( '-' === $c && '-' === ( $s[ $i + 1 ] ?? '' ) ) {
				throw new RuntimeException( 'a comment' );
			} elseif ( 1 === preg_match( '/\G(?:0[xX][0-9a-fA-F]+|[0-9]+(?:\.[0-9]+)?(?:[eE][-+]?[0-9]+)?)/', $s, $m, 0, $i ) ) {
				if ( 1 === preg_match( '/\G0[xX](?![0-9a-fA-F])/', $s, $n, 0, $i ) ) {
					throw new RuntimeException( 'a 0x literal without digits' );
				}
				$add( 'n', $m[0] );
				$i += strlen( $m[0] );
			} elseif ( 1 === preg_match( '/\G[A-Za-z_$][A-Za-z0-9_$]*/', $s, $m, 0, $i ) ) {
				$add( 'w', $m[0] );
				$i += strlen( $m[0] );
			} elseif ( false !== strpos( '(),=+-*/<>!%&|^~', $c ) ) {
				$op = $c;
				foreach ( self::MULTI_OPS as $m ) {
					if ( 0 === substr_compare( $s, $m, $i, strlen( $m ) ) ) {
						$op = $m;
						break;
					}
				}
				$add( 'p', $op );
				$i += strlen( $op );
			} else {
				throw new RuntimeException( sprintf( 'the byte 0x%02x outside a quoted string', ord( $c ) ) );
			}
		}
		if ( $inv ) {
			throw new RuntimeException( 'an unterminated comment' );
		}
		return $out;
	}

	/**
	 * A token: its kind (w word, i identifier, s string, n number, p
	 * punctuation, multi-character operators as one, o / c a versioned
	 * comment's start / end), "1" when whitespace came before it, else "0",
	 * then its text; a string's text is its introducer (b, x, N or
	 * _charset written right before the quote, or none), a "'" and its
	 * decoded value. A punctuation token, and any token of one character
	 * of text, is one string shared by all its occurrences (a few thousand
	 * at most), so the densest statements, of one-byte tokens, cost only
	 * their array slots.
	 */
	private static function token( string $kind, bool $space, string $text ): string {
		static $shared = array();

		$t = $kind . ( $space ? '1' : '0' ) . $text;
		if ( 'p' !== $kind && strlen( $t ) > 3 ) {
			return $t;
		}
		if ( ! isset( $shared[ $t ] ) ) {
			$shared[ $t ] = $t;
		}
		return $shared[ $t ];
	}

	/** A token's text (a string's decoded value). */
	private static function text( string $t ): string {
		return (string) substr( $t, 's' === $t[0] ? (int) strpos( $t, "'", 2 ) + 1 : 2 );
	}

	/** A string token's introducer, '' for any other token. */
	private static function prefix( string $t ): string {
		return 's' === $t[0] ? (string) substr( $t, 2, (int) strpos( $t, "'", 2 ) - 2 ) : '';
	}

	/** Whether the token is the punctuation $op. */
	private static function is_p( string $t, string $op ): bool {
		return 'p' === $t[0] && substr( $t, 2 ) === $op;
	}

	/** MariaDB's mark after an old-format temporal column type. */
	const MARIADB_MARKER = '/* mariadb-5.3 */';

	/**
	 * The value of the escape sequence \$c (MySQL's: \% and \_ keep their
	 * backslash, an unknown one is the character).
	 */
	private static function unescape( string $c ): string {
		$map = array(
			'0' => "\0",
			'b' => "\x08",
			'n' => "\n",
			'r' => "\r",
			't' => "\t",
			'Z' => "\x1a",
			'%' => '\\%',
			'_' => '\\_',
		);
		return $map[ $c ] ?? $c;
	}

	/**
	 * The canonical literal of a value (sqldump.quoteString): single quotes,
	 * NUL, line breaks, Ctrl-Z, the quotes and the backslash escaped.
	 */
	public static function quote_string( string $v ): string {
		return "'" . strtr(
			$v,
			array(
				"\0"   => '\\0',
				"\n"   => '\\n',
				"\r"   => '\\r',
				"\x1a" => '\\Z',
				'\\'   => '\\\\',
				'\''   => '\\\'',
				'"'    => '\\"',
			)
		) . "'";
	}

	/**
	 * Whether the tokens end with datetime, time or timestamp, possibly
	 * with its precision.
	 *
	 * @param string[] $t
	 */
	private static function after_temporal( array $t ): bool {
		$n = count( $t );
		if ( $n >= 4 && self::is_p( $t[ $n - 1 ], ')' ) && 'n' === $t[ $n - 2 ][0] && self::is_p( $t[ $n - 3 ], '(' ) ) {
			$n -= 3;
		}
		return $n >= 1 && 'w' === $t[ $n - 1 ][0] && in_array( strtolower( self::text( $t[ $n - 1 ] ) ), array( 'datetime', 'time', 'timestamp' ), true );
	}

	/**
	 * Keep a token in unwrap's output, $toks[0 .. $w - 1], counting the
	 * parenthesis depth and the indices of the depth-1 "(" and ","
	 * (sqldump.unwrapComments' keep).
	 *
	 * @param string[] $toks
	 * @param int[]    $bounds
	 */
	private static function keep( array &$toks, int &$w, int &$depth, array &$bounds, string $t ): void {
		if ( 'p' === $t[0] ) {
			$p = self::text( $t );
			if ( '(' === $p ) {
				if ( 1 === ++$depth ) {
					$bounds[] = $w;
				}
			} elseif ( ')' === $p ) {
				--$depth;
			} elseif ( ',' === $p && 1 === $depth ) {
				$bounds[] = $w;
			}
		}
		$toks[ $w++ ] = $t;
	}

	/**
	 * Whether unwrap drops a versioned comment with what it holds: MySQL 8
	 * attributes MariaDB does not have (GitLab #568). An index's INVISIBLE
	 * (80000; the index is visible, MariaDB calls it IGNORED), a spatial
	 * column's SRID (80003; the column takes any SRID) and a FULLTEXT
	 * index's WITH PARSER (50100: ngram, mecab; the built-in parser).
	 *
	 * @param string[] $body
	 * @param string   $def The first token of the depth-1 definition the comment is in, '' when there is none.
	 */
	private static function dropped( string $v, array $body, string $words, string $def ): bool {
		$def_kind = substr( $def, 0, 1 );
		$def_word = 'w' === $def_kind ? strtoupper( self::text( $def ) ) : '';
		if ( '80000' === $v ) {
			return 'INVISIBLE' === $words && in_array( $def_word, array( 'KEY', 'INDEX', 'UNIQUE', 'FULLTEXT', 'SPATIAL' ), true );
		}
		if ( '80003' === $v ) {
			return 2 === count( $body ) && 'w' === $body[0][0] && 'SRID' === strtoupper( self::text( $body[0] ) ) && 'n' === $body[1][0]
				&& 1 === preg_match( '/^[0-9]+$/D', self::text( $body[1] ) ) && 'i' === $def_kind;
		}
		return '50100' === $v && 3 === count( $body ) && "WITH PARSER \0" === $words && 'i' === $body[2][0] && 'FULLTEXT' === $def_word;
	}

	/**
	 * Remove every versioned comment (sqldump.unwrapComments): the
	 * partition clause (50100, 50500) and a column's INVISIBLE (80023) stay
	 * as plain code, a CHECK constraint marked NOT ENFORCED (80016) is
	 * dropped whole, an index's INVISIBLE (80000), a column's SRID (80003)
	 * and a FULLTEXT index's WITH PARSER (50100) are dropped (GitLab #568:
	 * MariaDB has none of them); anything else is refused. So no comment is ever sent to a server (WP
	 * 2.6 review N1: a server skips a newer one with a scan that ignores
	 * quotes). Linear in the tokens (GitLab #569): the depth is counted as
	 * tokens are kept, the depth-1 definitions' starts kept on a stack.
	 * In place: what is kept is never more than what was read, so it is
	 * written over the tokens already read, $toks[0 .. $w - 1], and no
	 * second token list is built (GitLab #569: memory).
	 *
	 * @param string[] $toks
	 * @throws RuntimeException On another comment.
	 */
	private static function unwrap( array &$toks ): void {
		$w      = 0;
		$depth  = 0;
		$bounds = array();
		$n      = count( $toks );
		for ( $i = 0; $i < $n; $i++ ) {
			$t = $toks[ $i ];
			if ( 'c' === $t[0] ) {
				throw new RuntimeException( 'a comment end outside a comment' );
			}
			if ( 'o' !== $t[0] ) {
				self::keep( $toks, $w, $depth, $bounds, $t );
				continue;
			}
			// the comment's tokens (not array_slice: on PHP 7.4 it walks a
			// list from its start, which made this quadratic)
			$body = array();
			for ( $j = $i + 1; $j < $n && 'c' !== $toks[ $j ][0]; $j++ ) {
				$body[] = $toks[ $j ];
			}
			if ( $j >= $n ) {
				throw new RuntimeException( 'an unterminated comment' );
			}
			$words = '';
			foreach ( $body as $x ) {
				$words .= ( '' === $words ? '' : ' ' ) . ( 'w' === $x[0] ? strtoupper( self::text( $x ) ) : "\0" );
			}
			$v = substr( self::text( $t ), 3 );
			// the first token of the depth-1 definition the comment is in
			$def = '';
			if ( 1 === $depth && $bounds && $bounds[ count( $bounds ) - 1 ] + 1 < $w ) {
				$def = $toks[ $bounds[ count( $bounds ) - 1 ] + 1 ];
			}
			if ( ( '50100' === $v || '50500' === $v ) && $body && 'w' === $body[0][0] && 'PARTITION' === strtoupper( self::text( $body[0] ) ) && 0 === $depth ) {
				$body[0] = self::token( 'w', true, self::text( $body[0] ) );
				foreach ( $body as $x ) {
					self::keep( $toks, $w, $depth, $bounds, $x );
				}
			} elseif ( '80023' === $v && 'INVISIBLE' === $words && 1 === $depth ) {
				self::keep( $toks, $w, $depth, $bounds, self::token( 'w', true, 'INVISIBLE' ) );
			} elseif ( self::dropped( $v, $body, $words, $def ) ) {
				$i = $j; // the attribute is left out (GitLab #568)
				continue;
			} elseif ( '80016' === $v && 'NOT ENFORCED' === $words && 1 === $depth ) {
				$start = $bounds ? $bounds[ count( $bounds ) - 1 ] + 1 : -1;
				if ( $start < 1 || $start >= $w || 'w' !== $toks[ $start ][0] || ! in_array( strtoupper( self::text( $toks[ $start ] ) ), array( 'CONSTRAINT', 'CHECK' ), true ) ) {
					throw new RuntimeException( 'NOT ENFORCED outside a CHECK constraint' );
				}
				// only a definition at depth 1 is dropped: the depth stays 1
				$cut = self::is_p( $toks[ $start - 1 ], ',' ) ? $start - 1 : $start;
				if ( $cut === $start && $j + 1 < $n && self::is_p( $toks[ $j + 1 ], ',' ) ) {
					++$j; // the first definition: the "," right after it goes too
				}
				$w = $cut; // the kept tokens from $cut on are dropped
				for ( $b = count( $bounds ); $b > 0 && $bounds[ $b - 1 ] >= $cut; $b-- ) {
					array_pop( $bounds );
				}
			} else {
				throw new RuntimeException( 'the versioned comment ' . self::text( $t ) . ' is not one SHOW CREATE TABLE writes' );
			}
			$i = $j;
		}
		for ( $k = $n; $k > $w; $k-- ) {
			array_pop( $toks ); // the tokens read but not kept
		}
	}

	/** Operators of more than one character, longest first (sqldump.multiOps). */
	const MULTI_OPS = array( '<=>', '>=', '<=', '<>', '!=', '||', '&&', '<<', '>>' );

	/** A word that, written right before a quote, belongs to the string (sqldump.isIntroducer). */
	private static function is_introducer( string $w ): bool {
		return in_array( $w, array( 'b', 'B', 'x', 'X', 'n', 'N' ), true ) || 1 === preg_match( '/^_[A-Za-z0-9]+$/D', $w );
	}

	/**
	 * Whether two output tokens are separated by a space (sqldump.spaced),
	 * decided from the pair alone (WP 2.6 review N4: a missing space in the
	 * source must never glue "/" and "*" into a comment, or "-" and "-"):
	 * one space, except after "(", before ")" or ",", and between a word
	 * or identifier and "(", where the source's choice is kept (both safe;
	 * built-in functions need the "(" right after the name).
	 */
	private static function spaced( string $a, string $b ): bool {
		if ( self::is_p( $a, '(' ) ) {
			return false;
		}
		if ( self::is_p( $b, ')' ) || self::is_p( $b, ',' ) ) {
			return false;
		}
		if ( self::is_p( $b, '(' ) && ( 'w' === $a[0] || 'i' === $a[0] ) ) {
			return '1' === $b[1];
		}
		return true;
	}

	/**
	 * Write tokens back canonically (sqldump.emitTokens): one line, or,
	 * $pretty, each top-level definition on a line of its own the way
	 * SHOW CREATE TABLE lays them out (for the line-based rewrite).
	 *
	 * @param string[] $toks
	 */
	private static function emit( array $toks, bool $pretty ): string {
		$out = '';
		$d   = 0;
		foreach ( $toks as $k => $t ) {
			$kind = $t[0];
			$raw  = self::text( $t );
			$text = 'i' === $kind ? Connection::ident( $raw ) : ( 's' === $kind ? self::prefix( $t ) . self::quote_string( $raw ) : $raw );
			if ( $pretty && 'p' === $kind && ')' === $raw && 1 === $d ) {
				$out .= "\n";
			} elseif ( $pretty && $k > 0 && ( self::is_p( $toks[ $k - 1 ], ',' ) || self::is_p( $toks[ $k - 1 ], '(' ) ) && 1 === $d ) {
				$out .= "\n  ";
			} elseif ( $k > 0 && self::spaced( $toks[ $k - 1 ], $t ) ) {
				$out .= ' ';
			}
			$out .= $text;
			if ( 'p' === $kind && '(' === $raw ) {
				++$d;
			} elseif ( 'p' === $kind && ')' === $raw ) {
				--$d;
			}
		}
		return $out;
	}

	/**
	 * The tokens' kinds and texts (introducers included), each length-
	 * prefixed, without the spacing: equal for two token lists exactly when
	 * they hold the same tokens (canonical_create's guard compares them, so
	 * that only one token list is ever held, GitLab #569).
	 *
	 * @param string[] $toks
	 */
	private static function signature( array $toks ): string {
		$sig = '';
		foreach ( $toks as $t ) {
			$sig .= $t[0] . ( strlen( $t ) - 2 ) . ':' . substr( $t, 2 );
		}
		return $sig;
	}

	/**
	 * The canonical text of a CREATE TABLE of $table (without its final
	 * ";"): lexed, its comments unwrapped or dropped, checked against
	 * check_tokens' grammar and written again from its tokens. Only this
	 * text is ever sent to a server (WP 2.6 review N1). $pretty: one
	 * definition per line (for rewrite_schema); otherwise one line, equal
	 * to the server's sqldump output. Guarded: the text must lex back to
	 * exactly the tokens emitted, without a comment (review N4).
	 *
	 * @throws RuntimeException When the statement is outside the grammar.
	 */
	public static function canonical_create( string $stmt, string $table, bool $pretty = false ): string {
		$toks = self::lex( $stmt );
		self::unwrap( $toks );
		self::check_tokens( $toks, $table );
		$out  = self::emit( $toks, $pretty );
		$want = self::signature( $toks ); // no comment token: unwrap removed them all
		$toks = array(); // freed before the text is lexed again
		if ( self::signature( self::lex( $out ) ) !== $want || ( ! $pretty && false !== strpbrk( $out, "\r\n" ) ) ) {
			throw new RuntimeException( 'the CREATE TABLE of ' . $table . ' does not survive its own re-emission' );
		}
		return $out;
	}

	/**
	 * Check a CREATE TABLE of $table (without its final ";").
	 *
	 * @throws RuntimeException When the statement is outside the grammar.
	 */
	public static function check_create( string $stmt, string $table ): void {
		self::canonical_create( $stmt, $table );
	}

	/**
	 * Check a CREATE TABLE of $table (without its final ";") against the
	 * grammar of internal/sqldump/sqllex.go: CREATE TABLE `<table>` (
	 * definitions without SELECT, UNION, FROM, INTO, LOAD_FILE, SLEEP,
	 * BENCHMARK, ENGINE, DIRECTORY, CONNECTION, TABLESPACE ) then only the
	 * options ENGINE (InnoDB, MyISAM, Aria, MEMORY), [DEFAULT] CHARSET /
	 * CHARACTER SET / COLLATE, ROW_FORMAT, COMMENT, the numeric ones, and a
	 * partition clause without the refused words or another engine. No
	 * CREATE ... SELECT, LIKE, DATA DIRECTORY, CONNECTION, FEDERATED or
	 * another database's name (WP 2.6 review H1). Works on the unwrapped
	 * tokens (no comment left).
	 *
	 * @param string[] $g
	 * @throws RuntimeException When the statement is outside the grammar.
	 */
	private static function check_tokens( array $g, string $table ): void {
		$n     = count( $g );
		$word  = static function ( int $i, string $w ) use ( $g, $n ): bool {
			return $i < $n && 'w' === $g[ $i ][0] && 0 === strcasecmp( self::text( $g[ $i ] ), $w );
		};
		$punct = static function ( int $i, string $p ) use ( $g, $n ): bool {
			return $i < $n && self::is_p( $g[ $i ], $p );
		};
		if ( ! $word( 0, 'CREATE' ) || ! $word( 1, 'TABLE' ) || $n < 4 || 'i' !== $g[2][0] || self::text( $g[2] ) !== $table || ! $punct( 3, '(' ) ) {
			throw new RuntimeException( 'not the CREATE TABLE of ' . $table );
		}
		$depth = 0;
		$end   = -1;
		for ( $i = 3; $i < $n; $i++ ) {
			if ( $punct( $i, '(' ) ) {
				++$depth;
			} elseif ( $punct( $i, ')' ) && 0 === --$depth ) {
				$end = $i;
				break;
			}
		}
		if ( $end < 0 ) {
			throw new RuntimeException( 'unbalanced parentheses in the CREATE TABLE of ' . $table );
		}
		for ( $i = 4; $i < $end; $i++ ) {
			$w = 'w' === $g[ $i ][0] ? strtoupper( self::text( $g[ $i ] ) ) : '';
			if ( in_array( $w, self::DENIED_WORDS, true ) || 'ENGINE' === $w ) {
				throw new RuntimeException( $w . ' in the definitions of ' . $table );
			}
		}
		$i = $end + 1;
		while ( $i < $n ) {
			if ( $punct( $i, ',' ) ) {
				++$i;
				continue;
			}
			if ( 'w' !== $g[ $i ][0] ) {
				throw new RuntimeException( 'a table option of ' . $table . ' is not allowed' );
			}
			$opt = strtoupper( self::text( $g[ $i ] ) );
			++$i;
			if ( 'DEFAULT' === $opt ) {
				$opt = $i < $n && 'w' === $g[ $i ][0] ? strtoupper( self::text( $g[ $i ] ) ) : '';
				++$i;
				if ( ! in_array( $opt, array( 'CHARSET', 'CHARACTER', 'COLLATE' ), true ) ) {
					throw new RuntimeException( 'the table option DEFAULT ' . $opt . ' of ' . $table . ' is not allowed' );
				}
			}
			if ( 'CHARACTER' === $opt ) {
				if ( ! $word( $i, 'SET' ) ) {
					throw new RuntimeException( 'a table option of ' . $table . ' is not allowed' );
				}
				++$i;
				$opt = 'CHARSET';
			}
			if ( 'PARTITION' === $opt ) {
				for ( ; $i < $n; $i++ ) {
					$w = 'w' === $g[ $i ][0] ? strtoupper( self::text( $g[ $i ] ) ) : '';
					if ( in_array( $w, self::DENIED_WORDS, true ) ) {
						throw new RuntimeException( $w . ' in the partitions of ' . $table );
					}
					if ( 'ENGINE' === $w ) {
						$j = $punct( $i + 1, '=' ) ? $i + 2 : $i + 1;
						if ( $j >= $n || 'w' !== $g[ $j ][0] || ! in_array( strtoupper( self::text( $g[ $j ] ) ), self::ENGINES, true ) ) {
							throw new RuntimeException( 'a partition engine of ' . $table . ' is not allowed' );
						}
					}
				}
				break;
			}
			if ( $punct( $i, '=' ) ) {
				++$i;
			}
			$vk = $i < $n ? $g[ $i ][0] : '';
			$vt = $i < $n ? self::text( $g[ $i ] ) : '';
			if ( 'ENGINE' === $opt ) {
				$ok = 'w' === $vk && in_array( strtoupper( $vt ), self::ENGINES, true );
			} elseif ( in_array( $opt, array( 'CHARSET', 'COLLATE', 'ROW_FORMAT' ), true ) ) {
				$ok = 'w' === $vk;
			} elseif ( 'COMMENT' === $opt ) {
				$ok = 's' === $vk;
			} elseif ( in_array( $opt, self::NUMBER_OPTIONS, true ) ) {
				$ok = 'n' === $vk || ( 'w' === $vk && 0 === strcasecmp( $vt, 'DEFAULT' ) );
			} else {
				$ok = false;
			}
			if ( ! $ok ) {
				throw new RuntimeException( 'the table option ' . $opt . ' of ' . $table . ' is not allowed' );
			}
			++$i;
		}
	}

	/**
	 * Rewrite a schema file for the temp table.
	 *
	 * @return array{names:string,create:string,engine:string,fks:string[],checks:array<int,array{name:string,temp:string,expr:string}>}
	 *   fks: the original constraint clauses ("CONSTRAINT `n` FOREIGN KEY ..."); checks: original name, temp name, the
	 *   clause after the name ("CHECK (...)"); names: the header's SET NAMES statement, if any
	 * @throws RuntimeException When the file is not a schema file of $table.
	 */
	public static function rewrite_schema( string $file, string $table, string $temp, string $tok, int $ord ): array {
		// the file is walked line by line in place, never split into an
		// array of lines (GitLab #569: a 1 MiB schema can be half a million
		// lines, each array slot and line string tens of bytes)
		$file  = rtrim( $file, "\n" );
		$len   = strlen( $file );
		$names = '';
		$at    = 0;
		while ( $at < $len ) {
			$end = strpos( $file, "\n", $at );
			$end = false === $end ? $len : $end;
			$h   = self::header_line( substr( $file, $at, $end - $at ) );
			if ( null === $h ) {
				break;
			}
			if ( '' !== $h ) {
				$names = $h;
			}
			$at = $end + 1;
		}
		$head = 'CREATE TABLE ' . Connection::ident( $table ) . ' (';
		if ( $at >= $len || 0 !== substr_compare( $file, $head . "\n", $at, strlen( $head ) + 1 ) || ';' !== substr( $file, -1 ) ) {
			throw new RuntimeException( 'not a schema file of ' . $table );
		}
		// the dump's statement is never used as text: its canonical form (no
		// comment, re-quoted, one definition per line) is what the
		// line-based rewrite below works on, and what runs
		$body   = self::canonical_create( substr( $file, $at, -1 ), $table, true ) . ';';
		$create = 'CREATE TABLE ' . Connection::ident( $temp ) . ' (';
		$defs   = 0;
		$fks    = array();
		$checks = array();
		$len    = strlen( $body );
		$close  = -1;
		$end    = strpos( $body, "\n" );
		$at     = false === $end ? $len : $end + 1; // the first line is the head
		while ( $at < $len ) {
			$end  = strpos( $body, "\n", $at );
			$end  = false === $end ? $len : $end;
			$line = substr( $body, $at, $end - $at );
			if ( 0 === strpos( $line, ')' ) ) {
				$close = $at;
				break;
			}
			$at  = $end + 1;
			$def = rtrim( $line, ',' );
			if ( 1 === preg_match( '/^  CONSTRAINT (`(?:[^`]|``)+`) FOREIGN KEY\b/', $def ) ) {
				$fks[] = ltrim( $def );
				continue;
			}
			if ( 1 === preg_match( '/^  CONSTRAINT `((?:[^`]|``)+)` (CHECK\b.*)$/', $def, $m ) ) {
				$tmp      = Names::check( $tok, $ord, count( $checks ) + 1 );
				$checks[] = array(
					'name' => str_replace( '``', '`', $m[1] ),
					'temp' => $tmp,
					'expr' => $m[2],
				);
				$def      = '  CONSTRAINT ' . Connection::ident( $tmp ) . ' ' . $m[2];
			}
			$create .= ( $defs++ > 0 ? ",\n" : "\n" ) . $def;
		}
		if ( $close < 0 || 0 === $defs ) {
			throw new RuntimeException( 'malformed CREATE TABLE of ' . $table );
		}
		$tail   = substr( $body, $close, -1 ); // the final ";" (one statement: mysqli::query runs no second)
		$body   = '';
		$engine = 1 === preg_match( '/\bENGINE\s*=?\s*(\w+)/', $tail, $m ) ? $m[1] : '';
		$create = self::canonical_create( $create . "\n" . $tail, $temp, true ); // and what runs
		return array(
			'names'  => $names,
			'create' => $create,
			'engine' => $engine,
			'fks'    => $fks,
			'checks' => $checks,
		);
	}

	/**
	 * Check an INSERT line of $table and return it for $temp, or null when
	 * the line is not exactly the dumper's INSERT shape.
	 */
	public static function insert_for( string $line, string $table, string $temp ): ?string {
		$p = self::parse_insert( $line, $table, $temp );
		return null === $p ? null : $p['head'] . implode( ',', $p['rows'] );
	}

	/**
	 * The INSERT line of $table split for $temp: the statement head
	 * ("INSERT INTO `temp` (...) VALUES ") and each row's tuple, or null
	 * when the line is not exactly the dumper's INSERT shape.
	 *
	 * @return array{head:string,rows:string[]}|null
	 */
	public static function parse_insert( string $line, string $table, string $temp ): ?array {
		$head = self::insert_head( $line, $table );
		if ( null === $head ) {
			return null;
		}
		$i    = $head['end'];
		$len  = strlen( $line );
		$rows = array();
		// tuples of literals
		while ( true ) {
			if ( $i >= $len || '(' !== $line[ $i ] ) {
				return null;
			}
			$start = $i;
			++$i;
			while ( true ) {
				$i = self::skip_literal( $line, $i );
				if ( $i < 0 || $i >= $len ) {
					return null;
				}
				if ( ')' === $line[ $i ] ) {
					++$i;
					break;
				}
				if ( ',' !== $line[ $i ] ) {
					return null;
				}
				++$i;
			}
			$rows[] = substr( $line, $start, $i - $start );
			if ( $i === $len - 1 && ';' === $line[ $i ] ) {
				break;
			}
			if ( $i >= $len || ',' !== $line[ $i ] ) {
				return null;
			}
			++$i;
		}
		return array(
			'head' => 'INSERT INTO ' . Connection::ident( $temp ) . ' (' . $head['cols'],
			'rows' => $rows,
		);
	}

	/**
	 * The head of an INSERT line of $table: its column list up to and with
	 * ") VALUES " and the position after it, or null when it is not the
	 * dumper's.
	 *
	 * @return array{cols:string,end:int}|null
	 */
	public static function insert_head( string $line, string $table ): ?array {
		$head = 'INSERT INTO ' . Connection::ident( $table ) . ' (';
		if ( 0 !== strncmp( $line, $head, strlen( $head ) ) ) {
			return null;
		}
		$i   = strlen( $head );
		$len = strlen( $line );
		// the column list (backquoted names, comma separated)
		while ( true ) {
			if ( $i >= $len || '`' !== $line[ $i ] ) {
				return null;
			}
			$i = self::skip_quoted( $line, $i, '`' );
			if ( $i < 0 || $i >= $len ) {
				return null;
			}
			if ( ')' === $line[ $i ] ) {
				break;
			}
			if ( 0 !== substr_compare( $line, ', ', $i, 2 ) && ',' !== $line[ $i ] ) {
				return null;
			}
			$i += ',' === $line[ $i ] && ' ' === ( $line[ $i + 1 ] ?? '' ) ? 2 : 1;
		}
		if ( 0 !== substr_compare( $line, ') VALUES ', $i, 9 ) ) {
			return null;
		}
		$i += 9;
		return array(
			'cols' => substr( $line, strlen( $head ), $i - strlen( $head ) ),
			'end'  => $i,
		);
	}

	/** MySQL error: duplicate entry. */
	const ER_DUP_ENTRY = 1062;

	/** insert_rows(): the snapshot holds a primary key twice. */
	const PRIMARY_TWICE = -1;

	/**
	 * Run one INSERT of parse_insert() on the import's connection. A
	 * duplicate key (REVIEW-PHASE0 §2 L4: a dump read in several ticks can
	 * hold a UNIQUE value twice) on the PRIMARY key is PRIMARY_TWICE; on a
	 * secondary UNIQUE key the rows are run one by one and only the
	 * duplicate ones are skipped (never INSERT IGNORE: that would also let a
	 * truncation through).
	 *
	 * A refused statement leaves nothing behind only on a transactional
	 * table (InnoDB rolls the statement back). A non-transactional one
	 * (MyISAM, Aria, MEMORY: $transactional false) keeps the rows before the
	 * refused one (GitLab #552): their number is the table's row count after
	 * the refusal less the count before the statement (exact and cheap on
	 * those engines), and the row-by-row run starts after them, so they are
	 * neither inserted again (a false PRIMARY duplicate) nor counted as
	 * skipped.
	 *
	 * @param array{head:string,rows:string[]} $ins
	 * @return int rows skipped for a duplicate secondary UNIQUE value, or PRIMARY_TWICE
	 * @throws SqlError On any other refusal.
	 */
	public static function insert_rows( Connection $db, string $temp, array $ins, bool $transactional ): int {
		$count  = 'SELECT COUNT(*) FROM ' . Connection::ident( $temp );
		$before = $transactional ? 0 : (int) $db->scalar( $count );
		try {
			$db->query( $ins['head'] . implode( ',', $ins['rows'] ) );
			return 0;
		} catch ( SqlError $e ) {
			if ( self::ER_DUP_ENTRY !== $e->getCode() ) {
				throw $e;
			}
			if ( self::duplicate_is_primary( $e->getMessage() ) ) {
				return self::PRIMARY_TWICE;
			}
		}
		$kept    = $transactional ? 0 : max( 0, min( count( $ins['rows'] ), (int) $db->scalar( $count ) - $before ) );
		$skipped = 0;
		foreach ( array_slice( $ins['rows'], $kept ) as $row ) {
			try {
				$db->query( $ins['head'] . $row );
			} catch ( SqlError $e ) {
				if ( self::ER_DUP_ENTRY !== $e->getCode() ) {
					throw $e;
				}
				if ( self::duplicate_is_primary( $e->getMessage() ) ) {
					return self::PRIMARY_TWICE;
				}
				++$skipped;
			}
		}
		return $skipped;
	}

	/**
	 * Whether a duplicate-key error (1062) names the primary key: MariaDB
	 * "... for key 'PRIMARY'", MySQL 8 "... for key 'table.PRIMARY'".
	 */
	public static function duplicate_is_primary( string $message ): bool {
		return 1 === preg_match( "/for key '(?:[^']*\\.)?PRIMARY'/", $message );
	}

	/**
	 * Position after the quoted run starting at $i ($q quotes, doubled to
	 * escape; backslash escapes inside '...' strings), or -1.
	 */
	private static function skip_quoted( string $s, int $i, string $q ): int {
		$len = strlen( $s );
		++$i;
		$stop = '\'' === $q ? "'\\" : $q;
		while ( $i < $len ) {
			$i += strcspn( $s, $stop, $i );
			if ( $i >= $len ) {
				return -1;
			}
			if ( '\\' === $s[ $i ] ) {
				$i += 2;
				continue;
			}
			if ( $i + 1 < $len && $s[ $i + 1 ] === $q ) {
				$i += 2;
				continue;
			}
			return $i + 1;
		}
		return -1;
	}

	/**
	 * Position after the literal at $i (NULL, a number, 0x hex, a quoted
	 * string), or -1.
	 */
	public static function skip_literal( string $s, int $i ): int {
		$c = $s[ $i ] ?? '';
		if ( '\'' === $c ) {
			return self::skip_quoted( $s, $i, '\'' );
		}
		if ( 0 === substr_compare( $s, 'NULL', $i, 4 ) ) {
			return $i + 4;
		}
		if ( 1 === preg_match( '/\G(?:0x[0-9a-f]*|-?[0-9]+(?:\.[0-9]+)?(?:[eE][-+]?[0-9]+)?)/', $s, $m, 0, $i ) ) {
			return $i + strlen( $m[0] );
		}
		return -1;
	}
}
