<?php
/**
 * The dumper's own mysqli connection, separate from $wpdb: unbuffered
 * result sets, its own consistent snapshot and pinned session settings
 * (REVIEW-PHASE0 §2 M1), none of which may leak into WordPress's
 * connection:
 *  - sql_mode 'NO_AUTO_VALUE_ON_ZERO': no ANSI_QUOTES (identifier quoting
 *    and SHOW CREATE TABLE stay as written), no NO_BACKSLASH_ESCAPES
 *    (real_escape_string's backslash escaping is what the chunk header
 *    restores with the same sql_mode);
 *  - time_zone '+00:00': TIMESTAMP values are read in UTC, and the chunk
 *    header sets the same zone;
 *  - information_schema_stats_expiry = 0 (MySQL 8): live UPDATE_TIME;
 *  - max_sort_length = 65536: ORDER BY compares whole VARCHAR values, not
 *    only their first 1024 bytes (OffsetPolicy orders by every column).
 *
 * Errors become SqlError whether mysqli reports them by return value or by
 * exception (the default since PHP 8.1); mysqli_report() is process-global
 * and is not touched.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Db;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use mysqli;
use mysqli_result;

/**
 * mysqli connection.
 */
final class Connection {

	const SQL_MODE  = 'NO_AUTO_VALUE_ON_ZERO';
	const TIME_ZONE = '+00:00';

	/** @var mysqli */
	private $db;
	/** @var string connection character set (utf8mb4 unless the server lacks it) */
	private $charset = 'utf8mb4';

	private function __construct( mysqli $db ) {
		$this->db = $db;
	}

	/**
	 * $p['flags'] is MYSQL_CLIENT_FLAGS (MYSQLI_CLIENT_SSL turns on TLS as
	 * for $wpdb); $p['charset'] is DB_CHARSET, used only when the server has
	 * no utf8mb4.
	 *
	 * @param array{host:string,user:string,password:string,name:string,flags?:int,charset?:string} $p DB_HOST-style host
	 * @throws SqlError When the connection fails.
	 */
	public static function open( array $p ): self {
		list( $host, $port, $socket ) = self::parse_host( $p['host'] );
		$db                           = mysqli_init(); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_init -- the dump needs its own connection: unbuffered reads, its own snapshot and session (docs/PLUGIN.md)
		if ( ! $db ) {
			throw new SqlError( 'mysqli_init failed' );
		}
		$flags = isset( $p['flags'] ) ? (int) $p['flags'] : 0;
		if ( $flags & MYSQLI_CLIENT_SSL ) {
			$db->ssl_set( null, null, null, null, null );
		}
		try {
			$ok = @$db->real_connect( $host, $p['user'], $p['password'], $p['name'], $port, $socket, $flags ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		} catch ( \mysqli_sql_exception $e ) {
			throw new SqlError( 'database connection failed: ' . $e->getMessage(), (int) $e->getCode() );
		}
		if ( ! $ok ) {
			throw new SqlError( 'database connection failed: ' . mysqli_connect_error(), (int) mysqli_connect_errno() ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_connect_errno,WordPress.DB.RestrictedFunctions.mysql_mysqli_connect_error -- error of the dump connection above
		}
		$c = new self( $db );
		if ( ! $db->set_charset( 'utf8mb4' ) ) {
			$fallback = isset( $p['charset'] ) && 1 === preg_match( '/^[a-z0-9_]{1,32}$/D', $p['charset'] ) ? $p['charset'] : 'utf8';
			if ( ! $db->set_charset( $fallback ) ) {
				throw new SqlError( 'cannot set the connection character set' );
			}
			$c->charset = $fallback;
		}
		$c->query( "SET SESSION sql_mode = '" . self::SQL_MODE . "'" );
		$c->query( "SET SESSION time_zone = '" . self::TIME_ZONE . "'" );
		$c->try_query( 'SET SESSION information_schema_stats_expiry = 0' ); // MySQL 8 only
		$c->try_query( 'SET SESSION max_sort_length = 65536' );
		$c->query( 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
		return $c;
	}

	/**
	 * DB_HOST forms: "host", "host:port", "host:/path/to.sock", "[::1]:port".
	 *
	 * @return array{0:string,1:int,2:?string}
	 */
	public static function parse_host( string $host ): array {
		$port = 3306;
		if ( 1 === preg_match( '/^\[(.+)\](?::(\d+))?$/D', $host, $m ) ) {
			return array( $m[1], isset( $m[2] ) ? (int) $m[2] : $port, null );
		}
		$socket = null;
		$parts  = explode( ':', $host, 2 );
		if ( isset( $parts[1] ) ) {
			if ( ctype_digit( $parts[1] ) ) {
				$port = (int) $parts[1];
			} elseif ( '' !== $parts[1] ) {
				$socket = $parts[1];
			}
		}
		return array( '' === $parts[0] ? 'localhost' : $parts[0], $port, $socket );
	}

	public function charset(): string {
		return $this->charset;
	}

	/**
	 * lower_case_table_names is set: table names compare case-insensitively.
	 */
	public function case_insensitive_names(): bool {
		return 0 !== (int) $this->scalar( 'SELECT @@lower_case_table_names' );
	}

	public function raw(): mysqli {
		return $this->db;
	}

	/**
	 * @return mysqli_result|true
	 * @throws SqlError On an SQL error.
	 */
	public function query( string $sql, int $mode = MYSQLI_STORE_RESULT ) {
		try {
			$res = $this->db->query( $sql, $mode );
		} catch ( \mysqli_sql_exception $e ) {
			throw new SqlError( 'SQL error ' . $e->getCode() . ': ' . $e->getMessage(), (int) $e->getCode() );
		}
		if ( false === $res ) {
			throw new SqlError( 'SQL error ' . $this->db->errno . ': ' . $this->db->error, (int) $this->db->errno );
		}
		return $res;
	}

	/**
	 * Run $sql with its one "?" given in pieces, so that a large value is
	 * never held whole: the server takes it as a binary string of up to its
	 * max_allowed_packet.
	 *
	 * @param iterable<string> $pieces at least one
	 * @throws SqlError On an SQL error.
	 */
	public function long_value( string $sql, iterable $pieces ): void {
		$st = null;
		try {
			$st   = $this->db->prepare( $sql );
			$none = null;
			$ok   = false !== $st && $st->bind_param( 'b', $none );
			if ( $ok ) {
				foreach ( $pieces as $piece ) {
					if ( ! @$st->send_long_data( 0, $piece ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a lost connection is reported below
						$ok = false;
						break;
					}
				}
			}
			if ( ! $ok || ! $st->execute() ) {
				$errno = $st ? $st->errno : 0;
				throw new SqlError( 'SQL error ' . ( $errno ? $errno : $this->db->errno ) . ': ' . ( $errno ? $st->error : $this->db->error ), (int) ( $errno ? $errno : $this->db->errno ) );
			}
		} catch ( \mysqli_sql_exception $e ) {
			throw new SqlError( 'SQL error ' . $e->getCode() . ': ' . $e->getMessage(), (int) $e->getCode() );
		} finally {
			if ( $st ) {
				$st->close();
			}
		}
	}

	/**
	 * A statement whose failure is acceptable (a variable only one server
	 * flavour knows).
	 */
	public function try_query( string $sql ): bool {
		try {
			return false !== $this->db->query( $sql );
		} catch ( \mysqli_sql_exception $e ) {
			return false;
		}
	}

	/**
	 * @return array<int,array<string,mixed>>
	 * @throws SqlError On an SQL error.
	 */
	public function all( string $sql ): array {
		$res  = $this->query( $sql );
		$rows = $res->fetch_all( MYSQLI_ASSOC );
		$res->free();
		return $rows;
	}

	/**
	 * The first rows of $sql, up to the one that reaches $bytes in all, so
	 * that PHP never holds more; $cut: there may be further rows.
	 *
	 * @return array<int,array<string,mixed>>
	 * @throws SqlError On an SQL error.
	 */
	public function some( string $sql, int $bytes, ?bool &$cut = null ): array {
		$res  = $this->query( $sql, MYSQLI_USE_RESULT );
		$rows = array();
		$cut  = false;
		try {
			while ( ! $cut ) {
				$row = $res->fetch_assoc();
				if ( ! $row ) {
					break;
				}
				$rows[] = $row;
				foreach ( $row as $v ) {
					$bytes -= strlen( (string) $v );
				}
				$cut = $bytes <= 0;
			}
			$errno = $this->db->errno;
			$error = $this->db->error;
		} catch ( \mysqli_sql_exception $e ) {
			$errno = (int) $e->getCode();
			$error = $e->getMessage();
		} finally {
			$res->free(); // passes what was not read
		}
		if ( $errno ) {
			throw new SqlError( "SQL error {$errno}: {$error}", $errno );
		}
		return $rows;
	}

	/**
	 * @return mixed first column of the first row, or null
	 * @throws SqlError On an SQL error.
	 */
	public function scalar( string $sql ) {
		$res = $this->query( $sql );
		$row = $res->fetch_row();
		$res->free();
		return $row ? $row[0] : null;
	}

	public function quote( string $value ): string {
		return "'" . $this->db->real_escape_string( $value ) . "'";
	}

	public static function ident( string $name ): string {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	public function server_info(): string {
		$v = (string) $this->scalar( 'SELECT VERSION()' );
		return ( false !== stripos( $v, 'mariadb' ) ? 'MariaDB ' : 'MySQL ' ) . preg_replace( '/-MariaDB.*$/i', '', $v );
	}

	public function close(): void {
		try {
			$this->db->close();
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}
}
