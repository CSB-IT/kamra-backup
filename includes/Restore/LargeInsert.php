<?php
/**
 * Runs one large INSERT of the dump without ever holding it whole: a row
 * with a large value (a BLOB, a serialized option) is a statement of its own
 * that the dumper writes in slices (GitLab #539). Read and sent as one
 * string it took five times its size in PHP memory (ten times the size of a
 * BLOB, whose literal is hexadecimal), and it was larger than the server's
 * max_allowed_packet where the value itself is not: a BLOB of 8 MiB could be
 * backed up and not restored with the 16 MiB that MariaDB allows by default.
 *
 * The statement comes in pieces (at most PIECE bytes each). Each large value
 * is decoded piece by piece and sent into a variable (LongVariables), so the
 * limit is that of the value: a value the server gave to the dump is one it
 * takes. The row is then inserted with its other literals as they stand in
 * the dump and the variables in the place of the large ones.
 *
 * It takes exactly what Sql::parse_insert takes, but for a 0x literal with
 * an odd number of digits, which the dumper never writes. WordPress-free,
 * shared with the standalone restorer.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use Generator;
use UnexpectedValueException;
use KamraBackup\Db\Connection;
use KamraBackup\Db\SqlError;

/**
 * One large INSERT statement.
 */
final class LargeInsert {

	/** A statement's sources give at most this many bytes of it at once. */
	const PIECE = 1048576;
	/**
	 * A statement up to this size is run as one string (Sql::parse_insert).
	 * The dumper ends one at about 1 MiB, so what is larger holds a large
	 * row; and this much fits into the 4 MiB that old servers allow.
	 */
	const WHOLE = 2097152;
	/** A value longer than this is sent through a variable. */
	const INLINE = 65536;
	/** The same for every value over SHORT of a row whose literals are already this long. */
	const INLINE_ROW = 524288;
	const SHORT      = 1024;

	/** @var Connection */
	private $db;
	/** @var string */
	private $table;
	/** @var string */
	private $temp;
	/** @var callable():string */
	private $more;
	/** @var string */
	private $buf = '';
	/** @var int */
	private $at = 0;
	/** @var int */
	private $bytes = 0;
	/** @var LongVariables */
	private $vars;

	/**
	 * @param string            $table the snapshot's table
	 * @param string            $temp  the table the rows go into
	 * @param callable():string $more  the next piece of the statement's line, the last one with its "\n"
	 */
	public function __construct( Connection $db, string $table, string $temp, callable $more ) {
		$this->db    = $db;
		$this->table = $table;
		$this->temp  = $temp;
		$this->more  = $more;
		$this->vars  = new LongVariables( $db );
	}

	/** The bytes of the line read (all of them once run() returned a number). */
	public function bytes(): int {
		return $this->bytes;
	}

	/**
	 * Run the statement that begins with $first (at least its head: WHOLE
	 * bytes). A row refused for a duplicate secondary UNIQUE value is
	 * skipped, as in Sql::insert_rows.
	 *
	 * @return int|null rows skipped, Sql::PRIMARY_TWICE, or null when the line is not exactly the dumper's INSERT shape
	 * @throws ImportError When the server does not take a value of that size.
	 * @throws SqlError When the server refuses a statement.
	 */
	public function run( string $first ): ?int {
		$head = Sql::insert_head( $first, $this->table );
		if ( null === $head ) {
			return null;
		}
		$into        = 'INSERT INTO ' . Connection::ident( $this->temp ) . ' (' . $head['cols'];
		$this->buf   = $first;
		$this->at    = $head['end'];
		$this->bytes = strlen( $first );
		$skipped     = 0;
		try {
			while ( true ) {
				$row = $this->row();
				try {
					$this->db->query( $into . $row );
				} catch ( SqlError $e ) {
					if ( Sql::ER_DUP_ENTRY !== $e->getCode() ) {
						throw $e;
					}
					if ( Sql::duplicate_is_primary( $e->getMessage() ) ) {
						return Sql::PRIMARY_TWICE;
					}
					++$skipped;
				} finally {
					$this->vars->clear();
				}
				if ( ',' !== $this->take() ) {
					--$this->at;
					break;
				}
			}
			$end = $this->ahead( 4 );
			return 1 === preg_match( '/^;\r?\n?$/D', $end ) ? $skipped : null;
		} catch ( UnexpectedValueException $e ) {
			return null;
		}
	}

	/** One tuple: its text with a variable in the place of each large value. */
	private function row(): string {
		$this->expect( '(' );
		$sql = '(';
		while ( true ) {
			$sql .= $this->small( strlen( $sql ) ) ?? $this->large();
			$c    = $this->take();
			if ( ')' === $c ) {
				return $sql . ')';
			}
			if ( ',' !== $c ) {
				throw new UnexpectedValueException( 'not a tuple' );
			}
			$sql .= ',';
		}
	}

	/**
	 * The literal at the position as it stands, or null for a large one.
	 *
	 * @param int $before the length of the row's text before it
	 */
	private function small( int $before ): ?string {
		$s   = $this->ahead( self::SHORT );
		$end = Sql::skip_literal( $s, 0 );
		if ( $end >= 0 && $end < strlen( $s ) ) {
			$this->at += $end;
			return substr( $s, 0, $end );
		}
		if ( "'" !== $s[0] && 0 !== strncmp( $s, '0x', 2 ) ) {
			throw new UnexpectedValueException( 'not a literal' );
		}
		$s   = $this->ahead( self::INLINE + 1 );
		$end = Sql::skip_literal( $s, 0 );
		if ( $end < 0 || $end >= strlen( $s ) || $before + $end > self::INLINE_ROW ) {
			return null;
		}
		$this->at += $end;
		return substr( $s, 0, $end );
	}

	/**
	 * Put the quoted or 0x literal at the position into a variable.
	 *
	 * @return string its name
	 * @throws ImportError When it is larger than the server takes, or not of the charset.
	 */
	private function large(): string {
		$quoted = "'" === $this->take();
		if ( ! $quoted ) {
			$this->expect( 'x' );
		}
		return $this->vars->set( $this->table, $quoted ? $this->text() : $this->hex(), $quoted );
	}

	/**
	 * The value of a quoted literal, from after its opening quote to its end.
	 *
	 * @return Generator<int,string>
	 */
	private function text(): Generator {
		$map = array( "''" => "'" );
		for ( $c = 0; $c < 256; $c++ ) {
			$map[ '\\' . chr( $c ) ] = chr( $c );
		}
		$map = array(
			'\\0' => "\0",
			'\\b' => "\x08",
			'\\n' => "\n",
			'\\r' => "\r",
			'\\t' => "\t",
			'\\Z' => "\x1a",
			'\\%' => '\\%',
			'\\_' => '\\_',
		) + $map;
		while ( true ) {
			$len = strlen( $this->buf );
			$i   = $this->at;
			$end = false;
			while ( $i < $len ) {
				$i += strcspn( $this->buf, "'\\", $i );
				if ( $i + 1 >= $len ) {
					break; // a quote or backslash needs the byte after it
				}
				if ( "'" === $this->buf[ $i ] && "'" !== $this->buf[ $i + 1 ] ) {
					$end = true;
					break;
				}
				$i += 2;
			}
			$part     = substr( $this->buf, $this->at, min( $i, $len ) - $this->at );
			$this->at = min( $i, $len ) + ( $end ? 1 : 0 );
			if ( '' !== $part ) {
				yield strtr( $part, $map );
			}
			if ( $end ) {
				return;
			}
			$this->read_on();
		}
	}

	/**
	 * The value of a 0x literal, from after its "0x" to its end.
	 *
	 * @return Generator<int,string>
	 */
	private function hex(): Generator {
		while ( true ) {
			$n    = strspn( $this->buf, '0123456789abcdef', $this->at );
			$end  = $this->at + $n < strlen( $this->buf );
			$even = $n - $n % 2;
			if ( $end && $even !== $n ) {
				throw new UnexpectedValueException( 'an odd number of digits' );
			}
			if ( $even > 0 ) {
				$part      = substr( $this->buf, $this->at, $even );
				$this->at += $even;
				yield (string) hex2bin( $part );
			}
			if ( $end ) {
				return;
			}
			$this->read_on();
		}
	}

	/** The byte at the position, which moves past it. */
	private function take(): string {
		$c = $this->ahead( 1 );
		++$this->at;
		return $c;
	}

	private function expect( string $c ): void {
		if ( $c !== $this->take() ) {
			throw new UnexpectedValueException( 'not ' . $c );
		}
	}

	/** Up to $n bytes from the position (fewer at the end of the line, never none). */
	private function ahead( int $n ): string {
		while ( ! isset( $this->buf[ $this->at + $n - 1 ] ) && "\n" !== substr( $this->buf, -1 ) ) {
			if ( ! $this->read() ) {
				break; // a last line without its "\n"
			}
		}
		$s = (string) substr( $this->buf, $this->at, $n );
		if ( '' === $s ) {
			throw new UnexpectedValueException( 'the statement is cut' );
		}
		return $s;
	}

	/** Read the next piece, if there is one; what lies before the position is dropped. */
	private function read(): bool {
		$piece = "\n" === substr( $this->buf, -1 ) ? '' : call_user_func( $this->more );
		if ( '' === $piece ) {
			return false;
		}
		$this->bytes += strlen( $piece );
		$this->buf    = substr( $this->buf, $this->at ) . $piece;
		$this->at     = 0;
		return true;
	}

	/** read() inside a literal, which cannot end the line. */
	private function read_on(): void {
		if ( ! $this->read() ) {
			throw new UnexpectedValueException( 'the statement is cut' );
		}
	}
}
