<?php
/**
 * Views and triggers (GitLab #857): the rules of the server's
 * internal/sqldump/objects.go and objfile.go, shared by the dump (which
 * writes them), the in-place restore and the standalone restorer (which run
 * them); the parity vectors of internal/sqldump/testdata/object-vectors.txt
 * are checked on both sides (docs/PACKAGE.md "Views and triggers").
 *
 * A view's or trigger's body is SQL a restore runs, a trigger's with its
 * definer's rights, which become the importing user's once the DEFINER is
 * dropped. So nothing of such a statement is passed on as text: it is
 * lexed, checked against a vetted grammar, its table names moved to the
 * target's table prefix, and written again from its tokens, without a
 * comment, on one line. The canonical forms:
 *
 *   CREATE OR REPLACE SQL SECURITY INVOKER VIEW `v` [(`c`, ...)] AS <query>
 *       [WITH [CASCADED | LOCAL] CHECK OPTION]
 *   CREATE TRIGGER `t` BEFORE|AFTER INSERT|UPDATE|DELETE ON `tbl` FOR EACH ROW <body>
 *
 * <query>: SELECT ... [FROM tables] [WHERE] [GROUP BY [WITH ROLLUP]]
 * [HAVING] [ORDER BY] [LIMIT], also joined by UNION, EXCEPT, INTERSECT;
 * tables are the backup's tables and views, joins, derived tables. <body>:
 * one statement or BEGIN ... END of DECLARE, SET NEW.col | local, IF,
 * INSERT, REPLACE, UPDATE and DELETE of one table, SIGNAL. Expressions call
 * only the built-in functions of FUNCS; a word the grammar does not know
 * as a keyword of its place is written as a quoted identifier (a column).
 * Every table name must be one of the backup's (known) and gets its name
 * in the target (Names::final_name); a qualifier must be an alias or such
 * a table. No DEFINER, ALGORITHM, FOLLOWS, PRECEDES, other database, user
 * or system variable, stored function, CALL, PREPARE, loop or SELECT ...
 * INTO.
 *
 * Plain PHP 7.4, no WordPress dependency (the restorer includes it).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use RuntimeException;

/**
 * Canonical views and triggers, and their file.
 */
final class SqlObjects {

	const VIEW    = 'view';
	const TRIGGER = 'trigger';

	/** The first line of an objects file of this version (Go sqldump.ObjectsHeader). */
	const HEADER = '-- wpkamra database objects 1';

	/** The first line's start, any version. */
	const HEADER_ANY = '-- wpkamra database objects ';

	/** Bounds (Go sqldump.MaxObjectBytes, MaxObjectsBytes, MaxObjects). */
	const MAX_OBJECT_BYTES  = 65536;
	const MAX_OBJECTS_BYTES = 8388608;
	const MAX_OBJECTS       = 2000;
	const MAX_DEPTH         = 64;

	/** The message of a file of another format (Go sqldump.ErrObjectsVersion). */
	const NEWER_FORMAT = 'the views and triggers are in a format this release does not know';

	const FUNCS = 'ABS ACOS ADDDATE ADDTIME ASCII ASIN ATAN ATAN2 AVG BIN BIT_AND BIT_COUNT BIT_LENGTH BIT_OR BIT_XOR CAST CEIL CEILING
CHAR CHAR_LENGTH CHARACTER_LENGTH COALESCE CONCAT CONCAT_WS CONV CONVERT CONVERT_TZ COS COT COUNT CRC32 CUME_DIST
CURDATE CURRENT_DATE CURRENT_TIME CURRENT_TIMESTAMP CURTIME DATE DATE_ADD DATE_FORMAT DATE_SUB DATEDIFF DAY DAYNAME
DAYOFMONTH DAYOFWEEK DAYOFYEAR DEFAULT DEGREES DENSE_RANK ELT EXP EXTRACT FIELD FIND_IN_SET FIRST_VALUE FLOOR FORMAT
FROM_BASE64 FROM_DAYS FROM_UNIXTIME GREATEST GROUP_CONCAT HEX HOUR IF IFNULL INET_ATON INET_NTOA INSERT INSTR ISNULL
JSON_ARRAY JSON_ARRAYAGG JSON_CONTAINS JSON_CONTAINS_PATH JSON_DEPTH JSON_EXTRACT JSON_INSERT JSON_KEYS JSON_LENGTH
JSON_MERGE_PATCH JSON_MERGE_PRESERVE JSON_OBJECT JSON_OBJECTAGG JSON_QUOTE JSON_REMOVE JSON_REPLACE JSON_SEARCH
JSON_SET JSON_TYPE JSON_UNQUOTE JSON_VALID LAG LAST_DAY LAST_INSERT_ID LAST_VALUE LCASE LEAD LEAST LEFT LENGTH LN
LOCALTIME LOCALTIMESTAMP LOCATE LOG LOG10 LOG2 LOWER LPAD LTRIM MAKEDATE MAKETIME MAX MD5 MICROSECOND MID MIN MINUTE
MOD MONTH MONTHNAME NOW NTH_VALUE NTILE NULLIF OCT OCTET_LENGTH ORD PERCENT_RANK PERIOD_ADD PERIOD_DIFF PI POSITION
POW POWER QUARTER QUOTE RADIANS RAND RANK REGEXP_INSTR REGEXP_LIKE REGEXP_REPLACE REGEXP_SUBSTR REPEAT REPLACE
REVERSE RIGHT ROUND ROW_NUMBER RPAD RTRIM SEC_TO_TIME SECOND SHA SHA1 SHA2 SIGN SIN SOUNDEX SPACE SQRT STD STDDEV
STDDEV_POP STDDEV_SAMP STR_TO_DATE STRCMP SUBDATE SUBSTR SUBSTRING SUBSTRING_INDEX SUBTIME SUM SYSDATE TAN TIME
TIME_FORMAT TIME_TO_SEC TIMEDIFF TIMESTAMP TIMESTAMPADD TIMESTAMPDIFF TO_BASE64 TO_DAYS TO_SECONDS TRIM TRUNCATE
UCASE UNHEX UNIX_TIMESTAMP UPPER UTC_DATE UTC_TIME UTC_TIMESTAMP UUID VALUES VAR_POP VAR_SAMP VARIANCE WEEK WEEKDAY
WEEKOFYEAR YEAR YEARWEEK';

	const WINDOW_FUNCS = 'AVG BIT_AND BIT_OR BIT_XOR COUNT CUME_DIST DENSE_RANK FIRST_VALUE JSON_ARRAYAGG
JSON_OBJECTAGG LAG LAST_VALUE LEAD MAX MIN NTH_VALUE NTILE PERCENT_RANK RANK ROW_NUMBER STD STDDEV STDDEV_POP
STDDEV_SAMP SUM VAR_POP VAR_SAMP VARIANCE';

	const EXPR_WORDS = '
AND OR NOT XOR IS NULL TRUE FALSE UNKNOWN IN BETWEEN LIKE SOUNDS ESCAPE REGEXP RLIKE DIV MOD BINARY COLLATE EXISTS ALL
INTERVAL DEFAULT
MICROSECOND SECOND MINUTE HOUR DAY WEEK MONTH QUARTER YEAR SECOND_MICROSECOND MINUTE_MICROSECOND MINUTE_SECOND
HOUR_MICROSECOND HOUR_SECOND HOUR_MINUTE DAY_MICROSECOND DAY_SECOND DAY_MINUTE DAY_HOUR YEAR_MONTH
DATE TIME TIMESTAMP
CURRENT_TIMESTAMP CURRENT_DATE CURRENT_TIME LOCALTIME LOCALTIMESTAMP UTC_DATE UTC_TIME UTC_TIMESTAMP';

	/** Values without "(" a body may not use: who runs it (Go bareRefused). */
	const BARE_REFUSED = 'CURRENT_USER CURRENT_ROLE';
	/** Keywords allowed before "(" (Go parenWords). */
	const PAREN_WORDS = 'IN EXISTS NOT AND OR XOR ALL BINARY LIKE BETWEEN REGEXP RLIKE DIV INTERVAL';

	const TYPE_WORDS = 'CHAR NCHAR BINARY SIGNED UNSIGNED INTEGER INT DATE DATETIME TIME TIMESTAMP DECIMAL DOUBLE
FLOAT REAL JSON';

	const DECLARE_TYPES = 'VARCHAR VARBINARY TEXT TINYTEXT MEDIUMTEXT LONGTEXT BLOB TINYINT SMALLINT MEDIUMINT
BIGINT BIT BOOL BOOLEAN YEAR NUMERIC DEC';

	const FUNC_ARG_WORDS = array(
		'CAST'         => 'AS CHAR NCHAR BINARY SIGNED UNSIGNED INTEGER INT DATE DATETIME TIME DECIMAL DOUBLE FLOAT REAL JSON CHARSET CHARACTER',
		'CONVERT'      => 'USING CHAR NCHAR BINARY SIGNED UNSIGNED INTEGER INT DATE DATETIME TIME DECIMAL DOUBLE FLOAT REAL JSON CHARSET CHARACTER',
		'CHAR'         => 'USING',
		'EXTRACT'      => 'FROM',
		'TRIM'         => 'LEADING TRAILING BOTH FROM',
		'SUBSTRING'    => 'FROM FOR',
		'SUBSTR'       => 'FROM FOR',
		'GROUP_CONCAT' => 'DISTINCT ORDER BY ASC DESC SEPARATOR',
		'COUNT'        => 'DISTINCT ALL',
		'SUM'          => 'DISTINCT ALL',
		'AVG'          => 'DISTINCT ALL',
		'MIN'          => 'DISTINCT ALL',
		'MAX'          => 'DISTINCT ALL',
	);

	const WINDOW_WORDS = 'PARTITION BY ORDER ASC DESC ROWS RANGE BETWEEN AND UNBOUNDED PRECEDING FOLLOWING CURRENT ROW';

	const NAME_AFTER = 'COLLATE CHARSET USING';

	const CLAUSE_WORDS = '
SELECT FROM WHERE GROUP HAVING ORDER LIMIT OFFSET UNION EXCEPT INTERSECT AS ON USING JOIN INNER LEFT RIGHT CROSS
NATURAL STRAIGHT_JOIN OUTER WITH THEN ELSE ELSEIF END WHEN SET VALUES VALUE ASC DESC SEPARATOR DISTINCT DISTINCTROW
FOR INTO OVER PARTITION ROLLUP CASCADED LOCAL CHECK OPTION DUAL DUPLICATE KEY UPDATE DELETE INSERT REPLACE IGNORE
BEGIN DECLARE IF SIGNAL LOW_PRIORITY QUICK LEADING TRAILING BOTH CHARACTER CASE';

	/**
	 * Words the servers never read as a bare name where the grammar reads
	 * one (Go serverKeywords, #1069): reserved by both MariaDB 11.4 and
	 * MySQL 8.4, the SELECT modifiers SQL_NO_CACHE, SQL_BUFFER_RESULT and
	 * SQL_CACHE, RETURNING and OF.
	 */
	const SERVER_KEYWORDS = '
ACCESSIBLE ADD ALL ALTER ANALYZE AND AS ASC ASENSITIVE BEFORE BETWEEN BIGINT BINARY BLOB BOTH BY CALL CASCADE CASE
CHANGE CHAR CHARACTER CHECK COLLATE COLUMN CONDITION CONSTRAINT CONTINUE CONVERT CREATE CROSS CURRENT_DATE
CURRENT_TIME CURRENT_TIMESTAMP CURRENT_USER CURSOR DATABASES DAY_HOUR DAY_MICROSECOND DAY_MINUTE DAY_SECOND DEC
DECIMAL DECLARE DEFAULT DELAYED DELETE DESC DESCRIBE DETERMINISTIC DISTINCT DISTINCTROW DIV DOUBLE DROP DUAL EACH
ELSE ELSEIF ENCLOSED ESCAPED EXCEPT EXISTS EXIT EXPLAIN FALSE FETCH FLOAT FLOAT4 FLOAT8 FOR FORCE FOREIGN FROM
FULLTEXT GRANT GROUP HAVING HIGH_PRIORITY HOUR_MICROSECOND HOUR_MINUTE HOUR_SECOND IF IGNORE IN INDEX INFILE INNER
INOUT INSENSITIVE INSERT INT INT1 INT2 INT3 INT4 INT8 INTEGER INTERSECT INTERVAL INTO IS ITERATE JOIN KEY KEYS KILL
LEADING LEAVE LEFT LIKE LIMIT LINEAR LINES LOAD LOCALTIME LOCALTIMESTAMP LOCK LONG LONGBLOB LONGTEXT LOOP
LOW_PRIORITY MATCH MAXVALUE MEDIUMBLOB MEDIUMINT MEDIUMTEXT MIDDLEINT MINUTE_MICROSECOND MINUTE_SECOND MOD MODIFIES
NATURAL NOT NO_WRITE_TO_BINLOG NULL NUMERIC OF ON OPTIMIZE OPTIONALLY OR ORDER OUT OUTER OUTFILE OVER PARTITION
PRECISION PRIMARY PROCEDURE PURGE RANGE READ READS READ_WRITE REAL RECURSIVE REFERENCES REGEXP RELEASE RENAME
REPEAT REPLACE REQUIRE RESIGNAL RESTRICT RETURN RETURNING REVOKE RIGHT RLIKE ROWS ROW_NUMBER SCHEMAS
SECOND_MICROSECOND SELECT SENSITIVE SEPARATOR SET SHOW SIGNAL SMALLINT SOUNDS SPATIAL SPECIFIC SQL SQLEXCEPTION
SQLSTATE SQLWARNING SQL_BIG_RESULT SQL_BUFFER_RESULT SQL_CACHE SQL_CALC_FOUND_ROWS SQL_NO_CACHE SQL_SMALL_RESULT
SSL STARTING STRAIGHT_JOIN TABLE TERMINATED THEN TINYBLOB TINYINT TINYTEXT TO TRAILING TRIGGER TRUE UNDO UNION
UNIQUE UNLOCK UNSIGNED UPDATE USAGE USE USING UTC_DATE UTC_TIME UTC_TIMESTAMP VALUES VARBINARY VARCHAR VARCHARACTER
VARYING WHEN WHERE WHILE WITH WRITE XOR YEAR_MONTH ZEROFILL';

	const SIGNAL_ITEMS = 'MESSAGE_TEXT MYSQL_ERRNO CLASS_ORIGIN SUBCLASS_ORIGIN CONSTRAINT_CATALOG CONSTRAINT_SCHEMA
CONSTRAINT_NAME CATALOG_NAME SCHEMA_NAME TABLE_NAME COLUMN_NAME CURSOR_NAME';

	/** Operators of more than one character, longest first (Sql::MULTI_OPS). */
	const MULTI_OPS = array( '<=>', '>=', '<=', '<>', '!=', '||', '&&', '<<', '>>' );

	/** @var array<string,array<string,bool>> the word lists as sets */
	private static $sets = array();

	/** @var array<int,array{0:string,1:string,2:bool,3:string,4:bool}> kind, text, space before, string prefix, function name */
	private $t = array();
	/** @var int */
	private $i = 0;
	/** @var int */
	private $depth = 0;
	/** @var bool */
	private $trigger = false;
	/** @var int */
	private $name = 0;
	/** @var string */
	private $table_src = '';
	/** @var int[] */
	private $tables = array();
	/** @var int[] */
	private $quals = array();
	/** @var string[] */
	private $aliases = array();
	/** @var array<string,bool> */
	private $locals = array();
	/** @var bool read from the server: a laxer trigger head */
	private $dump = false;
	/** @var array<int,bool> tokens left out of the canonical statement */
	private $drop = array();

	/**
	 * A word list as a set.
	 *
	 * @return array<string,bool>
	 */
	private static function set( string $words ): array {
		if ( ! isset( self::$sets[ $words ] ) ) {
			self::$sets[ $words ] = array_fill_keys( preg_split( '/\s+/', trim( $words ) ), true );
		}
		return self::$sets[ $words ];
	}

	private static function in( string $words, string $w ): bool {
		return isset( self::set( $words )[ $w ] );
	}

	/**
	 * The canonical form of one CREATE VIEW or CREATE TRIGGER statement
	 * (without its final ";"), the names of $known (source names, as keys)
	 * moved from the prefix $src to $dst (Go sqldump.CanonicalObject). $dump:
	 * a trigger's original text as the dump reads it (plain comments are
	 * dropped, raw line breaks in strings re-escaped).
	 *
	 * @param array<string,bool> $known
	 * @return array{kind:string,name:string,final:string,table:string,refs:string[],sql:string,compound:bool}
	 * @throws RuntimeException When the statement is outside the grammar.
	 */
	public static function canonical( string $stmt, array $known, string $src, string $dst, bool $dump = false ): array {
		if ( strlen( $stmt ) > self::MAX_OBJECT_BYTES ) {
			throw new RuntimeException( 'the statement is longer than ' . self::MAX_OBJECT_BYTES . ' bytes' );
		}
		$p       = new self();
		$p->t    = self::lex( $stmt, $dump );
		$p->dump = $dump;
		$o       = $p->create();
		$fold    = array();
		foreach ( $known as $n => $unused ) {
			$fold[ strtolower( (string) $n ) ] = true;
		}
		$refs = array();
		foreach ( $p->tables as $k ) {
			$n = $p->t[ $k ][1];
			if ( ! isset( $known[ $n ] ) ) {
				throw new RuntimeException( 'it names ' . self::quote_name( $n ) . ', which is not a table or view of the backup' );
			}
			$refs[ $n ]    = true;
			$p->t[ $k ][1] = Names::final_name( $n, $src, $dst );
			$p->t[ $k ][0] = 'i';
		}
		foreach ( $p->quals as $k ) {
			$q     = $p->t[ $k ][1];
			$alias = false;
			foreach ( $p->aliases as $a ) {
				if ( 0 === strcasecmp( $a, $q ) ) {
					$alias = true;
				}
			}
			if ( $alias && isset( $fold[ strtolower( $q ) ] ) ) {
				throw new RuntimeException( 'the qualifier ' . self::quote_name( $q ) . ' is both an alias and a table' );
			}
			if ( $alias ) {
				continue;
			}
			if ( ! isset( $known[ $q ] ) ) {
				throw new RuntimeException( 'the qualifier ' . self::quote_name( $q ) . ' is neither an alias nor a table of the backup' );
			}
			$refs[ $q ]    = true;
			$p->t[ $k ][1] = Names::final_name( $q, $src, $dst );
		}
		$o['name']           = $p->t[ $p->name ][1];
		$o['final']          = Names::final_name( $o['name'], $src, $dst );
		$p->t[ $p->name ][1] = $o['final'];
		if ( self::TRIGGER === $o['kind'] ) {
			$o['table'] = $p->table_src;
		}
		$refs = array_map( 'strval', array_keys( $refs ) );
		sort( $refs, SORT_STRING );
		$o['refs'] = $refs;
		$kept      = array();
		foreach ( $p->t as $k => $t ) {
			if ( ! isset( $p->drop[ $k ] ) ) {
				$kept[] = $t;
			}
		}
		$out  = self::emit( $kept );
		$back = self::lex( $out, false );
		if ( self::signature( $back ) !== self::signature( $kept ) || false !== strpbrk( $out, "\r\n" ) ) {
			throw new RuntimeException( self::quote_name( $o['name'] ) . ' does not survive its own re-emission' );
		}
		$o['sql'] = $out . ';';
		return $o;
	}

	/** A name for a message: printable ASCII, at most 64 bytes (Go quoteName). */
	public static function quote_name( string $n ): string {
		if ( strlen( $n ) > 64 ) {
			$n = substr( $n, 0, 64 ) . '...';
		}
		return '`' . (string) preg_replace( '/[^\x20-\x5b\x5d-\x7e]/', '?', $n ) . '`';
	}

	/**
	 * The tokens' kinds, texts and prefixes, length-prefixed (Go sameTokens).
	 *
	 * @param array<int,array{0:string,1:string,2:bool,3:string,4:bool}> $toks
	 */
	private static function signature( array $toks ): string {
		$sig = '';
		foreach ( $toks as $t ) {
			$sig .= $t[0] . strlen( $t[3] ) . ':' . $t[3] . strlen( $t[1] ) . ':' . $t[1];
		}
		return $sig;
	}

	/**
	 * Lex a view's or trigger's statement (Go lexObject).
	 *
	 * @return array<int,array{0:string,1:string,2:bool,3:string,4:bool}>
	 * @throws RuntimeException On anything outside the lexical rules.
	 */
	private static function lex( string $s, bool $dump ): array {
		$out   = array();
		$len   = strlen( $s );
		$space = false;
		$i     = 0;
		while ( $i < $len ) {
			$c = $s[ $i ];
			if ( ' ' === $c || "\t" === $c || "\n" === $c || "\r" === $c ) {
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
				$out[] = array( 'i', $name, $space, '', false );
				$space = false;
				$i     = $j + 1;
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
						$n = $s[ $j + 1 ];
						if ( "\0" === $n || ( ! $dump && ( "\n" === $n || "\r" === $n ) ) ) {
							throw new RuntimeException( 'a raw line break or NUL in a string' );
						}
						++$j;
						$v .= self::unescape( $n );
					} elseif ( $d === $c ) {
						if ( $j + 1 < $len && $s[ $j + 1 ] === $c ) {
							$v .= $c;
							++$j;
							continue;
						}
						break;
					} elseif ( "\0" === $d || ( ! $dump && ( "\n" === $d || "\r" === $d ) ) ) {
						throw new RuntimeException( 'a raw line break or NUL in a string' );
					} else {
						$v .= $d;
					}
				}
				// A charset introducer belongs to the string before either
				// quote, a literal prefix (x, b, n) before ' only; an
				// introducer apart from its string is refused (Go lexObject,
				// #1069).
				$pre = '';
				$k   = count( $out ) - 1;
				if ( $k >= 0 && 'w' === $out[ $k ][0] && self::is_introducer( $out[ $k ][1] ) ) {
					$charset = '_' === $out[ $k ][1][0];
					if ( $charset && $space ) {
						throw new RuntimeException( 'the charset introducer ' . self::clean_text( $out[ $k ][1] ) . ' apart from its string' );
					}
					if ( ! $space && ( $charset || '\'' === $c ) ) {
						$pre   = $out[ $k ][1];
						$space = $out[ $k ][2];
						array_pop( $out );
					}
				}
				$out[] = array( 's', $v, $space, $pre, false );
				$space = false;
				$i     = $j + 1;
			} elseif ( '/' === $c && '*' === ( $s[ $i + 1 ] ?? '' ) ) {
				if ( ! $dump || '!' === ( $s[ $i + 2 ] ?? '' ) || 'M!' === substr( $s, $i + 2, 2 ) ) {
					throw new RuntimeException( 'a comment' );
				}
				$j = strpos( $s, '*/', $i + 2 );
				if ( false === $j ) {
					throw new RuntimeException( 'an unterminated comment' );
				}
				$space = true;
				$i     = $j + 2;
			} elseif ( '*' === $c && '/' === ( $s[ $i + 1 ] ?? '' ) ) {
				throw new RuntimeException( 'a comment end outside a comment' );
			} elseif ( '-' === $c && '-' === ( $s[ $i + 1 ] ?? '' ) ) {
				if ( ! $dump || ( $i + 2 < $len && ord( $s[ $i + 2 ] ) > 0x20 ) ) {
					throw new RuntimeException( 'a comment' );
				}
				$i     = self::skip_line( $s, $i );
				$space = true;
			} elseif ( '#' === $c ) {
				if ( ! $dump ) {
					throw new RuntimeException( 'a comment' );
				}
				$i     = self::skip_line( $s, $i );
				$space = true;
			} elseif ( ctype_digit( $c ) ) {
				if ( 1 === preg_match( '/\G0[xX](?![0-9a-fA-F])/', $s, $m, 0, $i ) ) {
					throw new RuntimeException( 'a 0x literal without digits' );
				}
				preg_match( '/\G(?:0[xX][0-9a-fA-F]+|[0-9]+(?:\.[0-9]+)?(?:[eE][-+]?[0-9]+)?)/', $s, $m, 0, $i );
				// MySQL reads 1abc, 12_3, 0x1g or 1$ as one name and 0b101
				// as a bit literal, 1e5x and 1.5abc as a number with an
				// alias; this grammar reads none of them so (#1054).
				$after = $s[ $i + strlen( $m[0] ) ] ?? '';
				if ( '' !== $after && ( 1 === preg_match( '/^[A-Za-z0-9_$]$/D', $after ) || ord( $after ) >= 0x80 ) ) {
					if ( 1 === preg_match( '/^[0-9]+[.eE]/', $m[0] ) ) {
						throw new RuntimeException( 'a number with a name right after it' );
					}
					throw new RuntimeException( 'a name that starts with a digit' );
				}
				// the servers read _binary 0x41 as the introducer's (#1069).
				$k = count( $out ) - 1;
				if ( $k >= 0 && 'w' === $out[ $k ][0] && self::is_introducer( $out[ $k ][1] ) && '_' === $out[ $k ][1][0] ) {
					throw new RuntimeException( 'the charset introducer ' . self::clean_text( $out[ $k ][1] ) . ' before a number' );
				}
				$out[] = array( 'n', $m[0], $space, '', false );
				$space = false;
				$i    += strlen( $m[0] );
			} elseif ( 1 === preg_match( '/\G[A-Za-z_$][A-Za-z0-9_$]*/', $s, $m, 0, $i ) ) {
				$out[] = array( 'w', $m[0], $space, '', false );
				$space = false;
				$i    += strlen( $m[0] );
			} elseif ( '.' === $c || ';' === $c ) {
				$out[] = array( 'p', $c, $space, '', false );
				$space = false;
				++$i;
			} elseif ( '-' === $c && '>' === substr( $s, $i + 1, 1 ) ) {
				throw new RuntimeException( 'the operator "->"' );
			} elseif ( false !== strpos( '(),=+-*/<>!%&|^~', $c ) ) {
				$op = $c;
				foreach ( self::MULTI_OPS as $mo ) {
					if ( 0 === substr_compare( $s, $mo, $i, strlen( $mo ) ) ) {
						$op = $mo;
						break;
					}
				}
				$out[] = array( 'p', $op, $space, '', false );
				$space = false;
				$i    += strlen( $op );
			} else {
				throw new RuntimeException( sprintf( 'the byte 0x%02x outside a quoted string', ord( $c ) ) );
			}
		}
		return $out;
	}

	private static function skip_line( string $s, int $i ): int {
		$j = strpos( $s, "\n", $i );
		return false === $j ? strlen( $s ) : $j + 1;
	}

	/** The value of the escape sequence \$c (Sql's rules). */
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

	private static function is_introducer( string $w ): bool {
		return in_array( $w, array( 'b', 'B', 'x', 'X', 'n', 'N' ), true ) || 1 === preg_match( '/^_[A-Za-z0-9]+$/D', $w );
	}

	/**
	 * The separator between two output tokens (Go objSpaced).
	 *
	 * @param array{0:string,1:string,2:bool,3:string,4:bool} $a
	 * @param array{0:string,1:string,2:bool,3:string,4:bool} $b
	 */
	private static function spaced( array $a, array $b ): bool {
		if ( 'p' === $a[0] && ( '(' === $a[1] || '.' === $a[1] ) ) {
			return false;
		}
		if ( 'p' === $b[0] && in_array( $b[1], array( ')', ',', ';', '.' ), true ) ) {
			return false;
		}
		if ( 'p' === $b[0] && '(' === $b[1] && $a[4] ) {
			return false;
		}
		return true;
	}

	/**
	 * @param array<int,array{0:string,1:string,2:bool,3:string,4:bool}> $toks
	 */
	private static function emit( array $toks ): string {
		$out = '';
		foreach ( $toks as $k => $t ) {
			if ( $k > 0 && self::spaced( $toks[ $k - 1 ], $t ) ) {
				$out .= ' ';
			}
			if ( 'i' === $t[0] ) {
				$out .= '`' . str_replace( '`', '``', $t[1] ) . '`';
			} elseif ( 's' === $t[0] ) {
				$out .= $t[3] . Sql::quote_string( $t[1] );
			} else {
				$out .= $t[1];
			}
		}
		return $out;
	}

	// ---- the parser (Go objParser) ----

	private function kind( int $k ): string {
		return isset( $this->t[ $k ] ) ? $this->t[ $k ][0] : '';
	}

	private function word_at( int $k, string $w ): bool {
		return isset( $this->t[ $k ] ) && 'w' === $this->t[ $k ][0] && 0 === strcasecmp( $this->t[ $k ][1], $w );
	}

	private function word( string $w ): bool {
		return $this->word_at( $this->i, $w );
	}

	private function punct_at( int $k, string $s ): bool {
		return isset( $this->t[ $k ] ) && 'p' === $this->t[ $k ][0] && $this->t[ $k ][1] === $s;
	}

	private function punct( string $s ): bool {
		return $this->punct_at( $this->i, $s );
	}

	private function upper(): string {
		return 'w' === $this->kind( $this->i ) ? strtoupper( $this->t[ $this->i ][1] ) : '';
	}

	private function what(): string {
		if ( ! isset( $this->t[ $this->i ] ) ) {
			return 'the end';
		}
		$t = $this->t[ $this->i ];
		if ( 's' === $t[0] ) {
			return 'a string';
		}
		if ( 'i' === $t[0] ) {
			return 'an identifier';
		}
		$x = strlen( $t[1] ) > 32 ? substr( $t[1], 0, 32 ) . '...' : $t[1];
		return (string) preg_replace( '/[^\x20-\x5b\x5d-\x7e]/', '?', $x );
	}

	private function unexpected(): RuntimeException {
		return new RuntimeException( 'unexpected ' . $this->what() );
	}

	private function expect( string ...$ws ): void {
		foreach ( $ws as $w ) {
			if ( ! $this->word( $w ) ) {
				throw new RuntimeException( $w . ' expected, not ' . $this->what() );
			}
			++$this->i;
		}
	}

	private function expect_punct( string $s ): void {
		if ( ! $this->punct( $s ) ) {
			throw new RuntimeException( '"' . $s . '" expected, not ' . $this->what() );
		}
		++$this->i;
	}

	private function enter(): void {
		if ( ++$this->depth > self::MAX_DEPTH ) {
			throw new RuntimeException( 'nested deeper than ' . self::MAX_DEPTH . ' levels' );
		}
	}

	private function leave(): void {
		--$this->depth;
	}

	/**
	 * @return array{kind:string,name:string,final:string,table:string,refs:string[],sql:string,compound:bool}
	 */
	private function create(): array {
		$o = array(
			'kind'     => self::VIEW,
			'name'     => '',
			'final'    => '',
			'table'    => '',
			'refs'     => array(),
			'sql'      => '',
			'compound' => false,
		);
		$this->expect( 'CREATE' );
		if ( $this->word( 'TRIGGER' ) ) {
			$this->trigger = true;
			$o['kind']     = self::TRIGGER;
			$this->trigger_head();
			$this->stmt();
			foreach ( $this->t as $t ) {
				$o['compound'] = $o['compound'] || ( 'p' === $t[0] && ';' === $t[1] );
			}
		} else {
			$this->view_head();
			$this->query();
			if ( $this->word( 'WITH' ) ) {
				++$this->i;
				if ( $this->word( 'CASCADED' ) || $this->word( 'LOCAL' ) ) {
					++$this->i;
				}
				$this->expect( 'CHECK', 'OPTION' );
			}
		}
		if ( count( $this->t ) !== $this->i ) {
			throw $this->unexpected();
		}
		return $o;
	}

	private function view_head(): void {
		$this->expect( 'OR', 'REPLACE', 'SQL', 'SECURITY', 'INVOKER', 'VIEW' );
		if ( 'i' !== $this->kind( $this->i ) ) {
			throw new RuntimeException( "the view's name is not a quoted identifier" );
		}
		$this->name = $this->i;
		++$this->i;
		if ( $this->punct( '(' ) ) {
			++$this->i;
			while ( true ) {
				$this->column();
				if ( ! $this->punct( ',' ) ) {
					break;
				}
				++$this->i;
			}
			$this->expect_punct( ')' );
		}
		$this->expect( 'AS' );
	}

	private function trigger_head(): void {
		++$this->i; // TRIGGER.
		if ( $this->dump && $this->word( 'IF' ) && $this->word_at( $this->i + 1, 'NOT' ) && $this->word_at( $this->i + 2, 'EXISTS' ) ) {
			$this->drop_run( 3 ); // MariaDB keeps it in SHOW CREATE TRIGGER.
		}
		$this->head_name( 'name' );
		$this->name = $this->i;
		++$this->i;
		if ( ! $this->word( 'BEFORE' ) && ! $this->word( 'AFTER' ) ) {
			throw new RuntimeException( 'BEFORE or AFTER expected, not ' . $this->what() );
		}
		++$this->i;
		if ( ! $this->word( 'INSERT' ) && ! $this->word( 'UPDATE' ) && ! $this->word( 'DELETE' ) ) {
			throw new RuntimeException( 'INSERT, UPDATE or DELETE expected, not ' . $this->what() );
		}
		++$this->i;
		$this->expect( 'ON' );
		$this->head_name( 'table' );
		$this->table_src = $this->t[ $this->i ][1];
		$this->tables[]  = $this->i;
		++$this->i;
		$this->expect( 'FOR', 'EACH', 'ROW' );
		if ( $this->dump && ( $this->word( 'FOLLOWS' ) || $this->word( 'PRECEDES' ) ) && in_array( $this->kind( $this->i + 1 ), array( 'i', 'w' ), true ) ) {
			$this->drop_run( 2 ); // The dump writes a table's triggers in their order.
		}
	}

	/**
	 * A trigger's name or table (Go objParser.headName): restored, a quoted
	 * identifier; read from the server (dump), also a plain word and with a
	 * schema qualifier, which is dropped.
	 */
	private function head_name( string $what ): void {
		if ( $this->dump ) {
			if ( in_array( $this->kind( $this->i ), array( 'i', 'w' ), true ) && $this->punct_at( $this->i + 1, '.' ) ) {
				$this->drop_run( 2 );
			}
			if ( 'w' === $this->kind( $this->i ) ) {
				$u = strtoupper( $this->t[ $this->i ][1] );
				if ( ! self::in( self::FUNCS, $u ) && ! self::in( self::CLAUSE_WORDS, $u ) && ! self::in( self::EXPR_WORDS, $u ) ) {
					$this->t[ $this->i ][0] = 'i';
				}
			}
		}
		if ( 'i' !== $this->kind( $this->i ) ) {
			throw new RuntimeException( "the trigger's " . $what . ' is not a quoted identifier' );
		}
	}

	/** Leaves the next $n tokens out of the canonical statement. */
	private function drop_run( int $n ): void {
		for ( ; $n > 0; --$n ) {
			$this->drop[ $this->i ] = true;
			++$this->i;
		}
	}

	/** An unqualified column name (a word becomes an identifier). */
	private function column(): void {
		if ( ! isset( $this->t[ $this->i ] ) ) {
			throw $this->unexpected();
		}
		$t = $this->t[ $this->i ];
		if ( ( 'i' !== $t[0] && 'w' !== $t[0] ) || ( 'w' === $t[0] && self::in( self::CLAUSE_WORDS, strtoupper( $t[1] ) ) ) ) {
			throw new RuntimeException( 'a column name expected, not ' . $this->what() );
		}
		$this->keyword_at( $this->i );
		$this->t[ $this->i ][0] = 'i';
		++$this->i;
		if ( $this->punct( '.' ) || $this->punct( '(' ) ) {
			throw $this->unexpected();
		}
	}

	/** A table reference (checked against the backup's names). */
	private function table_name(): void {
		if ( ! isset( $this->t[ $this->i ] ) ) {
			throw $this->unexpected();
		}
		$t = $this->t[ $this->i ];
		$w = strtoupper( $t[1] );
		if ( 'i' !== $t[0] && ( 'w' !== $t[0] || self::in( self::CLAUSE_WORDS, $w ) || self::in( self::EXPR_WORDS, $w ) ) ) {
			throw new RuntimeException( 'a table name expected, not ' . $this->what() );
		}
		$this->keyword_at( $this->i );
		$this->t[ $this->i ][0] = 'i';
		$this->tables[]         = $this->i;
		++$this->i;
		if ( $this->punct( '.' ) ) {
			throw new RuntimeException( 'a table of another database' );
		}
	}

	private function alias( bool $required ): void {
		$as = $this->word( 'AS' );
		if ( $as ) {
			++$this->i;
		}
		$k = $this->kind( $this->i );
		$w = $this->upper();
		if ( 'i' === $k || ( 'w' === $k && ! self::in( self::CLAUSE_WORDS, $w ) && ! self::in( self::EXPR_WORDS, $w ) && ! self::in( self::SERVER_KEYWORDS, $w ) ) ) {
			$this->t[ $this->i ][0] = 'i';
			$this->aliases[]        = $this->t[ $this->i ][1];
			++$this->i;
			return;
		}
		if ( $as || $required ) {
			throw new RuntimeException( 'an alias expected, not ' . $this->what() );
		}
	}

	private function query(): void {
		$this->query_term();
		while ( $this->word( 'UNION' ) || $this->word( 'EXCEPT' ) || $this->word( 'INTERSECT' ) ) {
			++$this->i;
			if ( $this->word( 'ALL' ) || $this->word( 'DISTINCT' ) ) {
				++$this->i;
			}
			$this->query_term();
		}
		$this->order_limit();
	}

	private function query_term(): void {
		if ( $this->punct( '(' ) ) {
			$this->enter();
			++$this->i;
			$this->query();
			$this->expect_punct( ')' );
			$this->leave();
			return;
		}
		$this->select_core();
	}

	private function order_limit(): void {
		if ( $this->word( 'ORDER' ) ) {
			++$this->i;
			$this->expect( 'BY' );
			$this->order_list( false );
		}
		if ( $this->word( 'LIMIT' ) ) {
			++$this->i;
			$this->digits();
			if ( $this->punct( ',' ) || $this->word( 'OFFSET' ) ) {
				++$this->i;
				$this->digits();
			}
		}
	}

	private function digits(): void {
		if ( 'n' !== $this->kind( $this->i ) || ! ctype_digit( $this->t[ $this->i ][1] ) ) {
			throw new RuntimeException( 'a number expected, not ' . $this->what() );
		}
		++$this->i;
	}

	private function select_core(): void {
		$this->expect( 'SELECT' );
		if ( $this->word( 'DISTINCT' ) || $this->word( 'ALL' ) || $this->word( 'DISTINCTROW' ) ) {
			++$this->i;
		}
		while ( true ) {
			if ( $this->punct( '*' ) ) {
				++$this->i;
			} else {
				$this->expr( array() );
				if ( $this->word( 'AS' ) ) {
					++$this->i;
					if ( 's' === $this->kind( $this->i ) ) {
						++$this->i;
					} else {
						$this->column();
					}
				}
			}
			if ( ! $this->punct( ',' ) ) {
				break;
			}
			++$this->i;
		}
		if ( $this->word( 'FROM' ) ) {
			++$this->i;
			$this->table_refs();
		}
		if ( $this->word( 'WHERE' ) ) {
			++$this->i;
			$this->expr( array() );
		}
		if ( $this->word( 'GROUP' ) ) {
			++$this->i;
			$this->expect( 'BY' );
			$this->order_list( true );
		}
		if ( $this->word( 'HAVING' ) ) {
			++$this->i;
			$this->expr( array() );
		}
		$this->order_limit();
	}

	private function order_list( bool $rollup ): void {
		while ( true ) {
			$this->expr( array() );
			if ( $this->word( 'ASC' ) || $this->word( 'DESC' ) ) {
				++$this->i;
			}
			if ( ! $this->punct( ',' ) ) {
				break;
			}
			++$this->i;
		}
		if ( $rollup && $this->word( 'WITH' ) && $this->word_at( $this->i + 1, 'ROLLUP' ) ) {
			$this->i += 2;
		}
	}

	private function table_refs(): void {
		while ( true ) {
			$this->table_ref();
			if ( ! $this->punct( ',' ) ) {
				return;
			}
			++$this->i;
		}
	}

	private function table_ref(): void {
		$this->table_factor();
		while ( true ) {
			if ( $this->word( 'JOIN' ) || $this->word( 'STRAIGHT_JOIN' ) ) {
				++$this->i;
			} elseif ( $this->word( 'INNER' ) || $this->word( 'CROSS' ) ) {
				++$this->i;
				$this->expect( 'JOIN' );
			} elseif ( $this->word( 'LEFT' ) || $this->word( 'RIGHT' ) ) {
				++$this->i;
				if ( $this->word( 'OUTER' ) ) {
					++$this->i;
				}
				$this->expect( 'JOIN' );
			} elseif ( $this->word( 'NATURAL' ) ) {
				++$this->i;
				if ( $this->word( 'LEFT' ) || $this->word( 'RIGHT' ) ) {
					++$this->i;
					if ( $this->word( 'OUTER' ) ) {
						++$this->i;
					}
				} elseif ( $this->word( 'INNER' ) ) {
					++$this->i;
				}
				$this->expect( 'JOIN' );
			} else {
				return;
			}
			$this->table_factor();
			if ( $this->word( 'ON' ) ) {
				++$this->i;
				$this->expr( array() );
			} elseif ( $this->word( 'USING' ) ) {
				++$this->i;
				$this->expect_punct( '(' );
				while ( true ) {
					$this->column();
					if ( ! $this->punct( ',' ) ) {
						break;
					}
					++$this->i;
				}
				$this->expect_punct( ')' );
			}
		}
	}

	private function table_factor(): void {
		if ( $this->punct( '(' ) ) {
			if ( $this->paren_query( $this->i ) ) {
				$this->query_term();
				$this->alias( true );
				return;
			}
			$this->enter();
			++$this->i;
			$this->table_refs();
			$this->expect_punct( ')' );
			$this->leave();
			return;
		}
		if ( $this->word( 'DUAL' ) ) {
			++$this->i;
			return;
		}
		$this->table_name();
		$this->alias( false );
	}

	/**
	 * Whether the "(" at $k opens a query (a derived table), not a group of
	 * joined tables (Go objParser.parenQuery).
	 */
	private function paren_query( int $k ): bool {
		for ( $d = 0; $d <= self::MAX_DEPTH; $d++ ) {
			if ( $this->word_at( $k + 1, 'SELECT' ) ) {
				return true;
			}
			if ( ! $this->punct_at( $k + 1, '(' ) ) {
				return false;
			}
			$m = $this->closing( $k + 1 );
			if ( $m < 0 ) {
				return false;
			}
			if ( $this->punct_at( $m + 1, ')' ) ) {
				++$k;
				continue;
			}
			foreach ( array( 'UNION', 'EXCEPT', 'INTERSECT', 'ORDER', 'LIMIT' ) as $w ) {
				if ( $this->word_at( $m + 1, $w ) ) {
					return true;
				}
			}
			return false;
		}
		return false;
	}

	/** The index of the ")" that closes the "(" at $k, or -1. */
	private function closing( int $k ): int {
		$d = 0;
		for ( $n = count( $this->t ); $k < $n; $k++ ) {
			if ( $this->punct_at( $k, '(' ) ) {
				++$d;
			} elseif ( $this->punct_at( $k, ')' ) ) {
				--$d;
				if ( 0 === $d ) {
					return $k;
				}
			}
		}
		return -1;
	}

	/**
	 * One expression; stops before ",", ")", ";" or a clause keyword
	 * (Go objParser.expr).
	 *
	 * @param array<string,bool> $extra keywords allowed at this level
	 */
	private function expr( array $extra ): void {
		$start = $this->i;
		$n     = count( $this->t );
		while ( $this->i < $n ) {
			$t = $this->t[ $this->i ];
			if ( 'n' === $t[0] || 's' === $t[0] ) {
				++$this->i;
				continue;
			}
			if ( 'i' === $t[0] ) {
				$this->name_ref();
				continue;
			}
			if ( 'p' === $t[0] ) {
				if ( ',' === $t[1] || ')' === $t[1] || ';' === $t[1] ) {
					break;
				}
				if ( '(' === $t[1] ) {
					$this->group();
				} elseif ( '.' === $t[1] ) {
					throw $this->unexpected();
				} else {
					++$this->i;
				}
				continue;
			}
			$w     = strtoupper( $t[1] );
			$paren = $this->punct_at( $this->i + 1, '(' );
			if ( $this->punct_at( $this->i + 1, '.' ) ) {
				if ( $this->trigger && ( 'NEW' === $w || 'OLD' === $w ) ) {
					$this->i += 2;
					$this->column();
					continue;
				}
				$this->name_ref();
			} elseif ( $paren && self::in( self::FUNCS, $w ) ) {
				$this->func_call( $w );
			} elseif ( 'CASE' === $w ) {
				$this->case_expr();
			} elseif ( self::in( self::EXPR_WORDS, $w ) || isset( $extra[ $w ] ) ) {
				++$this->i;
				if ( $paren && isset( $extra[ $w ] ) && self::in( self::TYPE_WORDS, $w ) ) {
					$this->precision();
				} elseif ( $paren && ! self::in( self::PAREN_WORDS, $w ) ) {
					throw new RuntimeException( $this->clean( $t[1] ) . ' before "("' );
				} elseif ( self::in( self::NAME_AFTER, $w ) ) {
					$this->charset_name();
				} elseif ( 'CHARACTER' === $w ) {
					$this->expect( 'SET' );
					$this->charset_name();
				}
			} elseif ( $this->trigger && isset( $this->locals[ strtolower( $t[1] ) ] ) ) {
				if ( $paren ) {
					throw new RuntimeException( 'the local ' . $this->clean( $t[1] ) . ' before "("' );
				}
				++$this->i;
			} elseif ( self::in( self::CLAUSE_WORDS, $w ) ) {
				break;
			} elseif ( self::in( self::BARE_REFUSED, $w ) ) {
				throw new RuntimeException( $this->clean( $t[1] ) . ' is not allowed' );
			} elseif ( $paren ) {
				throw new RuntimeException( 'the function ' . self::quote_name( $t[1] ) . ' is not allowed' );
			} else {
				$this->keyword_at( $this->i );
				$this->t[ $this->i ][0] = 'i'; // a column.
				++$this->i;
			}
		}
		if ( $this->i === $start ) {
			throw new RuntimeException( 'an expression expected, not ' . $this->what() );
		}
	}

	private function clean( string $s ): string {
		return self::clean_text( $s );
	}

	/** Printable ASCII but "\\" (Go CommentSafe). */
	private static function clean_text( string $s ): string {
		return (string) preg_replace( '/[^\x20-\x5b\x5d-\x7e]/', '?', $s );
	}

	/**
	 * Refuse the bare word at $k when the servers read it as a keyword
	 * where the grammar wants a name (Go objParser.keywordAt).
	 *
	 * @throws RuntimeException On such a word.
	 */
	private function keyword_at( int $k ): void {
		if ( 'w' === $this->kind( $k ) && self::in( self::SERVER_KEYWORDS, strtoupper( $this->t[ $k ][1] ) ) && ( 0 === $k || ! $this->punct_at( $k - 1, '.' ) ) ) {
			throw new RuntimeException( 'the keyword ' . $this->clean( $this->t[ $k ][1] ) . ' where a name is expected' );
		}
	}

	private function charset_name(): void {
		if ( 'w' !== $this->kind( $this->i ) || 1 !== preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $this->t[ $this->i ][1] ) ) {
			throw new RuntimeException( 'a charset or collation name expected, not ' . $this->what() );
		}
		++$this->i;
	}

	private function precision(): void {
		++$this->i; // (.
		$this->digits();
		if ( $this->punct( ',' ) ) {
			++$this->i;
			$this->digits();
		}
		$this->expect_punct( ')' );
	}

	private function name_ref(): void {
		$first = $this->i;
		$this->keyword_at( $first );
		$this->t[ $this->i ][0] = 'i';
		++$this->i;
		if ( $this->punct( '.' ) ) {
			++$this->i;
			$k = $this->kind( $this->i );
			if ( $this->punct( '*' ) ) {
				++$this->i;
			} elseif ( 'i' === $k || 'w' === $k ) {
				$this->t[ $this->i ][0] = 'i';
				++$this->i;
			} else {
				throw $this->unexpected();
			}
			if ( $this->punct( '.' ) ) {
				throw new RuntimeException( 'a name of another database' );
			}
			$this->quals[] = $first;
		}
		if ( $this->punct( '(' ) ) {
			throw new RuntimeException( 'a call of a stored function' );
		}
	}

	private function group(): void {
		$this->enter();
		++$this->i; // (.
		if ( $this->word( 'SELECT' ) ) {
			$this->query();
		} else {
			$this->expr_list( array() );
		}
		$this->expect_punct( ')' );
		$this->leave();
	}

	/**
	 * @param array<string,bool> $extra
	 */
	private function expr_list( array $extra ): void {
		while ( true ) {
			$this->expr( $extra );
			if ( ! $this->punct( ',' ) ) {
				return;
			}
			++$this->i;
		}
	}

	private function func_call( string $w ): void {
		$this->enter();
		$this->t[ $this->i ][4] = true;
		$this->i               += 2; // The name and "(".
		if ( $this->punct( ')' ) ) {
			++$this->i;
		} else {
			$this->expr_list( array_key_exists( $w, self::FUNC_ARG_WORDS ) ? self::set( self::FUNC_ARG_WORDS[ $w ] ) : array() );
			$this->expect_punct( ')' );
		}
		$this->leave();
		if ( self::in( self::WINDOW_FUNCS, $w ) && $this->word( 'OVER' ) ) {
			++$this->i;
			if ( ! $this->punct( '(' ) ) {
				throw new RuntimeException( 'a named window' );
			}
			$this->enter();
			++$this->i;
			if ( ! $this->punct( ')' ) ) {
				$this->expr_list( self::set( self::WINDOW_WORDS ) );
			}
			$this->expect_punct( ')' );
			$this->leave();
		}
	}

	private function case_expr(): void {
		$this->enter();
		++$this->i; // CASE.
		if ( ! $this->word( 'WHEN' ) ) {
			$this->expr( array() );
		}
		if ( ! $this->word( 'WHEN' ) ) {
			throw new RuntimeException( 'WHEN expected, not ' . $this->what() );
		}
		while ( $this->word( 'WHEN' ) ) {
			++$this->i;
			$this->expr( array() );
			$this->expect( 'THEN' );
			$this->expr( array() );
		}
		if ( $this->word( 'ELSE' ) ) {
			++$this->i;
			$this->expr( array() );
		}
		$this->expect( 'END' );
		$this->leave();
	}

	// ---- trigger bodies ----

	private function stmt(): void {
		if ( $this->word( 'BEGIN' ) ) {
			$this->enter();
			++$this->i;
			$this->stmts( 'END' );
			++$this->i; // END.
			$this->leave();
		} elseif ( $this->word( 'DECLARE' ) ) {
			$this->declare_locals();
		} elseif ( $this->word( 'SET' ) ) {
			++$this->i;
			$this->assignments( true );
		} elseif ( $this->word( 'IF' ) ) {
			$this->if_stmt();
		} elseif ( $this->word( 'INSERT' ) || $this->word( 'REPLACE' ) ) {
			$this->insert();
		} elseif ( $this->word( 'UPDATE' ) ) {
			$this->update();
		} elseif ( $this->word( 'DELETE' ) ) {
			$this->delete();
		} elseif ( $this->word( 'SIGNAL' ) ) {
			$this->signal();
		} else {
			throw new RuntimeException( 'the statement ' . $this->what() . ' is not allowed in a trigger' );
		}
	}

	private function stmts( string ...$until ): void {
		while ( true ) {
			foreach ( $until as $w ) {
				if ( $this->word( $w ) ) {
					return;
				}
			}
			if ( $this->i >= count( $this->t ) ) {
				throw $this->unexpected();
			}
			$this->stmt();
			$this->expect_punct( ';' );
		}
	}

	private function declare_locals(): void {
		++$this->i; // DECLARE.
		while ( true ) {
			$w = $this->upper();
			if ( 'w' !== $this->kind( $this->i ) || 1 !== preg_match( '/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $this->t[ $this->i ][1] )
				|| self::in( self::CLAUSE_WORDS, $w ) || self::in( self::EXPR_WORDS, $w ) || self::in( self::TYPE_WORDS, $w )
				|| self::in( self::DECLARE_TYPES, $w ) || self::in( self::FUNCS, $w ) || self::in( self::SERVER_KEYWORDS, $w ) || 'NEW' === $w || 'OLD' === $w ) {
				throw new RuntimeException( "a local variable's name expected, not " . $this->what() );
			}
			$this->locals[ strtolower( $this->t[ $this->i ][1] ) ] = true;
			++$this->i;
			if ( ! $this->punct( ',' ) ) {
				break;
			}
			++$this->i;
		}
		$w = $this->upper();
		if ( ! self::in( self::TYPE_WORDS, $w ) && ! self::in( self::DECLARE_TYPES, $w ) ) {
			throw new RuntimeException( 'the type ' . $this->what() . ' is not allowed for a local' );
		}
		++$this->i;
		if ( $this->punct( '(' ) ) {
			$this->precision();
		}
		while ( $this->word( 'UNSIGNED' ) || $this->word( 'SIGNED' ) || $this->word( 'ZEROFILL' ) ) {
			++$this->i;
		}
		if ( $this->word( 'CHARSET' ) ) {
			++$this->i;
			$this->charset_name();
		} elseif ( $this->word( 'CHARACTER' ) ) {
			++$this->i;
			$this->expect( 'SET' );
			$this->charset_name();
		}
		if ( $this->word( 'COLLATE' ) ) {
			++$this->i;
			$this->charset_name();
		}
		if ( $this->word( 'DEFAULT' ) ) {
			++$this->i;
			$this->expr( array() );
		}
	}

	private function assignments( bool $set ): void {
		while ( true ) {
			$k = $this->kind( $this->i );
			if ( $set && $this->word( 'NEW' ) && $this->punct_at( $this->i + 1, '.' ) ) {
				$this->i += 2;
				$this->column();
			} elseif ( $set && 'w' === $k && isset( $this->locals[ strtolower( $this->t[ $this->i ][1] ) ] ) ) {
				++$this->i;
			} elseif ( $set ) {
				throw new RuntimeException( 'SET of ' . $this->what() . ': only NEW.<column> and declared locals' );
			} elseif ( 'i' === $k || ( 'w' === $k && ! self::in( self::CLAUSE_WORDS, $this->upper() ) ) ) {
				$this->name_ref();
			} else {
				throw new RuntimeException( 'a column expected, not ' . $this->what() );
			}
			$this->expect_punct( '=' );
			$this->expr( array() );
			if ( ! $this->punct( ',' ) ) {
				return;
			}
			++$this->i;
		}
	}

	private function if_stmt(): void {
		$this->enter();
		++$this->i; // IF.
		while ( true ) {
			$this->expr( array() );
			$this->expect( 'THEN' );
			$this->stmts( 'ELSEIF', 'ELSE', 'END' );
			if ( ! $this->word( 'ELSEIF' ) ) {
				break;
			}
			++$this->i;
		}
		if ( $this->word( 'ELSE' ) ) {
			++$this->i;
			$this->stmts( 'END' );
		}
		$this->expect( 'END', 'IF' );
		$this->leave();
	}

	private function insert(): void {
		$ins = $this->word( 'INSERT' );
		++$this->i;
		if ( $this->word( 'IGNORE' ) ) {
			++$this->i;
		}
		if ( $this->word( 'INTO' ) ) {
			++$this->i;
		}
		$this->table_name();
		if ( $this->punct( '(' ) && ! $this->word_at( $this->i + 1, 'SELECT' ) ) {
			++$this->i;
			while ( true ) {
				$this->column();
				if ( ! $this->punct( ',' ) ) {
					break;
				}
				++$this->i;
			}
			$this->expect_punct( ')' );
		}
		if ( $this->word( 'VALUES' ) || $this->word( 'VALUE' ) ) {
			++$this->i;
			while ( true ) {
				$this->expect_punct( '(' );
				$this->expr_list( array() );
				$this->expect_punct( ')' );
				if ( ! $this->punct( ',' ) ) {
					break;
				}
				++$this->i;
			}
		} elseif ( $this->word( 'SET' ) ) {
			++$this->i;
			$this->assignments( false );
		} elseif ( $this->word( 'SELECT' ) || $this->punct( '(' ) ) {
			$this->query();
		} else {
			throw $this->unexpected();
		}
		if ( $ins && $this->word( 'ON' ) ) {
			++$this->i;
			$this->expect( 'DUPLICATE', 'KEY', 'UPDATE' );
			$this->assignments( false );
		}
	}

	private function update(): void {
		++$this->i; // UPDATE.
		if ( $this->word( 'LOW_PRIORITY' ) ) {
			++$this->i;
		}
		if ( $this->word( 'IGNORE' ) ) {
			++$this->i;
		}
		$this->table_name();
		$this->alias( false );
		$this->expect( 'SET' );
		$this->assignments( false );
		$this->where_order_limit();
	}

	private function delete(): void {
		++$this->i; // DELETE.
		while ( $this->word( 'LOW_PRIORITY' ) || $this->word( 'QUICK' ) || $this->word( 'IGNORE' ) ) {
			++$this->i;
		}
		$this->expect( 'FROM' );
		$this->table_name();
		$this->alias( false );
		$this->where_order_limit();
	}

	private function where_order_limit(): void {
		if ( $this->word( 'WHERE' ) ) {
			++$this->i;
			$this->expr( array() );
		}
		if ( $this->word( 'ORDER' ) ) {
			++$this->i;
			$this->expect( 'BY' );
			$this->order_list( false );
		}
		if ( $this->word( 'LIMIT' ) ) {
			++$this->i;
			$this->digits();
		}
	}

	private function signal(): void {
		++$this->i; // SIGNAL.
		$this->expect( 'SQLSTATE' );
		if ( $this->word( 'VALUE' ) ) {
			++$this->i;
		}
		if ( 's' !== $this->kind( $this->i ) || '' !== $this->t[ $this->i ][3] || 1 !== preg_match( '/^[0-9A-Z]{5}$/D', $this->t[ $this->i ][1] ) ) {
			throw new RuntimeException( 'an SQLSTATE of five characters expected' );
		}
		++$this->i;
		if ( ! $this->word( 'SET' ) ) {
			return;
		}
		++$this->i;
		while ( true ) {
			if ( ! self::in( self::SIGNAL_ITEMS, $this->upper() ) ) {
				throw new RuntimeException( 'the condition item ' . $this->what() . ' is not allowed' );
			}
			++$this->i;
			$this->expect_punct( '=' );
			$this->expr( array() );
			if ( ! $this->punct( ',' ) ) {
				return;
			}
			++$this->i;
		}
	}

	// ---- the dump's side ----

	/**
	 * SHOW CREATE VIEW's text with the view's header made canonical: its
	 * ALGORITHM, DEFINER and SQL SECURITY replaced by OR REPLACE SQL
	 * SECURITY INVOKER (the view then runs with the rights of who queries
	 * it); the rest is left to canonical(). '' when the header is not the
	 * one MySQL and MariaDB write.
	 */
	public static function view_from_show_create( string $create ): string {
		$re = '/^CREATE (?:ALGORITHM=(?:UNDEFINED|MERGE|TEMPTABLE) )?(?:DEFINER=(?:`(?:[^`]|``)*`(?:@`(?:[^`]|``)*`)?|CURRENT_USER(?:\(\))?) )?(?:SQL SECURITY (?:DEFINER|INVOKER) )?VIEW (?=`)/';
		if ( 1 !== preg_match( $re, $create, $m ) ) {
			return '';
		}
		return 'CREATE OR REPLACE SQL SECURITY INVOKER VIEW ' . substr( $create, strlen( $m[0] ) );
	}

	/**
	 * SHOW CREATE TRIGGER's "SQL Original Statement" without its DEFINER,
	 * for canonical() with $dump (which also drops IF NOT EXISTS, FOLLOWS,
	 * PRECEDES and a schema qualifier). Not information_schema.TRIGGERS'
	 * ACTION_STATEMENT: MySQL 8.0 writes its string literals there with their
	 * escapes taken out, so 'a \'b\'' reads as other tokens. '' when the
	 * header is not the one MySQL and MariaDB write.
	 */
	public static function trigger_from_show_create( string $create ): string {
		$re = '/^CREATE (?:DEFINER=(?:`(?:[^`]|``)*`(?:@`(?:[^`]|``)*`)?|CURRENT_USER(?:\(\))?) )?TRIGGER /';
		if ( 1 !== preg_match( $re, $create, $m ) ) {
			return '';
		}
		return 'CREATE TRIGGER ' . substr( $create, strlen( $m[0] ) );
	}

	/**
	 * The modes of a trigger's sql_mode that change what it does and that a
	 * restore does not carry (#1071): it creates every statement under
	 * sql_mode '' (ObjectApplier::session, the package's SET SQL_MODE = ''),
	 * and a trigger runs under the mode it was created under. The strict
	 * modes (a value too long, out of range or not a date refused instead
	 * of cut or zeroed), and with them ERROR_FOR_DIVISION_BY_ZERO and
	 * NO_ZERO_DATE (warnings only without one), NO_ZERO_IN_DATE and
	 * ALLOW_INVALID_DATES (a date's value), NO_UNSIGNED_SUBTRACTION,
	 * NO_AUTO_VALUE_ON_ZERO, PAD_CHAR_TO_FULL_LENGTH, REAL_AS_FLOAT, the
	 * fractional-seconds modes, MariaDB's EMPTY_STRING_IS_NULL and
	 * SIMULTANEOUS_ASSIGNMENT; each checked on MariaDB 11.4 and MySQL 8.4.
	 * Not those that only refuse what the trigger never ran
	 * (ONLY_FULL_GROUP_BY) or touch no trigger (NO_ENGINE_SUBSTITUTION,
	 * NO_AUTO_CREATE_USER, the SHOW CREATE options); those that change
	 * parsing are foreign_mode()'s. In the order of $sql_mode, upper case.
	 *
	 * @return string[]
	 */
	public static function dropped_modes( string $sql_mode ): array {
		$modes  = array_map( 'trim', explode( ',', strtoupper( $sql_mode ) ) );
		$strict = in_array( 'STRICT_TRANS_TABLES', $modes, true ) || in_array( 'STRICT_ALL_TABLES', $modes, true );
		$always = array( 'STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES', 'NO_ZERO_IN_DATE', 'ALLOW_INVALID_DATES', 'NO_UNSIGNED_SUBTRACTION', 'NO_AUTO_VALUE_ON_ZERO', 'PAD_CHAR_TO_FULL_LENGTH', 'REAL_AS_FLOAT', 'TIME_TRUNCATE_FRACTIONAL', 'TIME_ROUND_FRACTIONAL', 'EMPTY_STRING_IS_NULL', 'SIMULTANEOUS_ASSIGNMENT' );
		$out    = array();
		foreach ( $modes as $m ) {
			if ( in_array( $m, $always, true ) || ( $strict && ( 'ERROR_FOR_DIVISION_BY_ZERO' === $m || 'NO_ZERO_DATE' === $m ) ) ) {
				$out[ $m ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * The SQL modes under which a trigger's text is not read the way
	 * canonical() reads it: '"' an identifier (ANSI_QUOTES), "\\" no
	 * escape (NO_BACKSLASH_ESCAPES), "||" a concatenation (PIPES_AS_CONCAT),
	 * NOT's precedence (HIGH_NOT_PRECEDENCE), another dialect (ORACLE,
	 * MSSQL, DB2, POSTGRESQL, MAXDB, ANSI, which include some of these).
	 * A trigger created under one of them is not dumped; '' when none.
	 */
	public static function foreign_mode( string $sql_mode ): string {
		$bad = array( 'ANSI_QUOTES', 'NO_BACKSLASH_ESCAPES', 'PIPES_AS_CONCAT', 'HIGH_NOT_PRECEDENCE', 'ANSI', 'ORACLE', 'MSSQL', 'DB2', 'POSTGRESQL', 'MAXDB' );
		foreach ( explode( ',', strtoupper( $sql_mode ) ) as $m ) {
			if ( in_array( trim( $m ), $bad, true ) ) {
				return trim( $m );
			}
		}
		return '';
	}

	// ---- the objects file (Go objfile.go) ----

	/**
	 * Read an objects file: its charset and its statements without ";".
	 *
	 * @return array{charset:string,stmts:string[]}
	 * @throws RuntimeException On a file that is not one of this version.
	 */
	public static function parse_file( string $data ): array {
		if ( strlen( $data ) > self::MAX_OBJECTS_BYTES ) {
			throw new RuntimeException( 'the objects file is larger than ' . self::MAX_OBJECTS_BYTES . ' bytes' );
		}
		if ( "\n" !== substr( $data, -1 ) ) {
			throw new RuntimeException( 'the objects file does not end with a line break (cut)' );
		}
		$lines = explode( "\n", substr( $data, 0, -1 ) );
		if ( self::HEADER !== $lines[0] ) {
			throw new RuntimeException( 0 === strpos( $lines[0], self::HEADER_ANY ) ? self::NEWER_FORMAT : 'not an objects file' );
		}
		if ( count( $lines ) < 3 ) {
			throw new RuntimeException( 'the objects file is cut' );
		}
		$cs = Sql::header_line( $lines[1] );
		if ( null === $cs || 0 !== strpos( $cs, 'SET NAMES ' ) ) {
			throw new RuntimeException( "the objects file's second line is not SET NAMES of a safe charset" );
		}
		if ( 1 !== preg_match( '/^-- end: ([0-9]{1,5}) statements$/D', (string) end( $lines ), $m ) ) {
			throw new RuntimeException( 'the objects file has no end line (cut)' );
		}
		$body = array_slice( $lines, 2, -1 );
		if ( count( $body ) !== (int) $m[1] || count( $body ) > self::MAX_OBJECTS ) {
			throw new RuntimeException( 'the objects file names ' . $m[1] . ' statements and holds ' . count( $body ) );
		}
		$stmts = array();
		foreach ( $body as $l ) {
			if ( ';' !== substr( $l, -1 ) || 1 === strlen( $l ) || false !== strpos( $l, "\r" ) ) {
				throw new RuntimeException( 'a line of the objects file is not one statement' );
			}
			$stmts[] = substr( $l, 0, -1 );
		}
		return array(
			'charset' => substr( $cs, strlen( 'SET NAMES ' ) ),
			'stmts'   => $stmts,
		);
	}

	/**
	 * Write an objects file (Go FormatObjects).
	 *
	 * @param string[] $stmts canonical statements without ";"
	 */
	public static function format_file( string $charset, array $stmts ): string {
		$out = self::HEADER . "\nSET NAMES " . $charset . ";\n";
		foreach ( $stmts as $s ) {
			$out .= $s . ";\n";
		}
		return $out . '-- end: ' . count( $stmts ) . " statements\n";
	}

	/**
	 * A refused statement's kind and name for the report (Go objectHead).
	 *
	 * @return array{0:string,1:string}
	 */
	public static function head( string $stmt ): array {
		if ( 1 !== preg_match( '/^CREATE (OR REPLACE SQL SECURITY INVOKER VIEW|TRIGGER) `((?:[^`]|``){1,256})`/', $stmt, $m ) ) {
			return array( '', '' );
		}
		return array( 'TRIGGER' === $m[1] ? self::TRIGGER : self::VIEW, str_replace( '``', '`', $m[2] ) );
	}

	/**
	 * Which statements of an objects file a restore runs, in their order
	 * (Go PlanObjects): $tables are the restored tables (source names),
	 * named Names::final_name( $src, $dst ) in the target. A view reads only
	 * those and the views accepted before it, and takes no restored name; a
	 * trigger is on a restored table and has a name of its own.
	 *
	 * @param string[] $stmts
	 * @param string[] $tables
	 * @return array{ok:array<int,array{kind:string,name:string,final:string,table:string,refs:string[],sql:string,compound:bool}>,refused:array<int,array{kind:string,name:string,reason:string}>}
	 */
	public static function plan( array $stmts, array $tables, string $src, string $dst ): array {
		$known    = array();
		$finals   = array();
		$views    = array();
		$triggers = array();
		foreach ( $tables as $t ) {
			$known[ $t ] = true;
			$finals[ strtolower( Names::final_name( $t, $src, $dst ) ) ] = true;
		}
		$ok      = array();
		$refused = array();
		foreach ( $stmts as $s ) {
			try {
				$o = self::canonical( $s, $known, $src, $dst, false );
			} catch ( RuntimeException $e ) {
				list( $kind, $name ) = self::head( $s );
				$refused[]           = array(
					'kind'   => $kind,
					'name'   => $name,
					'reason' => $e->getMessage(),
				);
				continue;
			}
			$reason = '';
			if ( self::VIEW === $o['kind'] && ( isset( $known[ $o['name'] ] ) || isset( $finals[ strtolower( $o['final'] ) ] ) ) ) {
				$reason = 'a table or view of that name is restored already';
			} elseif ( self::TRIGGER === $o['kind'] && isset( $views[ $o['table'] ] ) ) {
				$reason = 'it is on a view';
			} elseif ( self::TRIGGER === $o['kind'] && isset( $triggers[ strtolower( $o['final'] ) ] ) ) {
				$reason = 'a trigger of that name is restored already';
			}
			if ( '' !== $reason ) {
				$refused[] = array(
					'kind'   => $o['kind'],
					'name'   => $o['name'],
					'reason' => $reason,
				);
				continue;
			}
			if ( self::VIEW === $o['kind'] ) {
				$known[ $o['name'] ]                 = true;
				$views[ $o['name'] ]                 = true;
				$finals[ strtolower( $o['final'] ) ] = true;
			} else {
				$triggers[ strtolower( $o['final'] ) ] = true;
			}
			$ok[] = $o;
		}
		return array(
			'ok'      => $ok,
			'refused' => $refused,
		);
	}
}
