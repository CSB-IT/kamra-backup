<?php
/**
 * Large values on their way into the database: each is sent in pieces as
 * the parameter of a prepared
 *
 *   SET @kbr_v<n> = ?                          for bytes
 *   SET @kbr_v<n> = CONVERT(? USING <charset>) for text
 *
 * (mysqli_stmt::send_long_data), so that neither PHP nor a statement holds
 * it whole and the server's max_allowed_packet limits the value, not the
 * statement; a statement then names the variable. The variable's SHA-256 is
 * compared with that of what was sent, because CONVERT, unlike a literal in
 * strict mode, replaces a character that the charset does not have.
 * WordPress-free, shared with the standalone restorer (LargeInsert,
 * DbReplace).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use Generator;
use KamraBackup\Db\Connection;
use KamraBackup\Db\SqlError;

/**
 * User variables that hold large values.
 */
final class LongVariables {

	/** Bytes of a value sent at once (far below any server's max_allowed_packet). */
	const SEND = 262144;

	/** @var Connection */
	private $db;
	/** @var string */
	private $charset = '';
	/** @var int */
	private $max = 0;
	/** @var string[] */
	private $names = array();

	public function __construct( Connection $db ) {
		$this->db = $db;
	}

	/** The largest value the server takes. */
	public function max(): int {
		if ( 0 === $this->max ) {
			$this->max = (int) $this->db->scalar( 'SELECT @@max_allowed_packet' );
		}
		return $this->max;
	}

	/**
	 * Put a value of table $table (its name in errors) into a variable.
	 *
	 * @param Generator<int,string> $pieces
	 * @param bool                  $text   a value in the connection's charset, else bytes
	 * @return string the variable's name
	 * @throws ImportError When it is larger than the server takes, or not of the charset.
	 * @throws SqlError When the server refuses it.
	 */
	public function set( string $table, Generator $pieces, bool $text ): string {
		$name = '@kbr_v' . count( $this->names );
		$size = 0;
		$hash = hash_init( 'sha256' );
		$max  = $this->max();
		if ( $text && '' === $this->charset ) {
			$this->charset = (string) $this->db->scalar( 'SELECT @@character_set_client' );
		}
		$data          = ( static function () use ( $pieces, &$size, $hash, $max ): Generator {
			foreach ( $pieces as $piece ) {
				$size += strlen( $piece );
				if ( $size > $max ) {
					continue; // read on for its size
				}
				hash_update( $hash, $piece );
				for ( $o = 0, $n = strlen( $piece ); $o < $n; $o += self::SEND ) {
					yield substr( $piece, $o, self::SEND );
				}
			}
			if ( $size > $max ) {
				throw new ImportError( ImportError::TOO_LARGE, '' );
			}
		} )();
		$this->names[] = $name;
		try {
			$this->db->long_value( 'SET ' . $name . ' = ' . ( $text ? 'CONVERT(? USING ' . $this->charset . ')' : '?' ), $data );
		} catch ( ImportError $e ) {
			throw new ImportError(
				ImportError::TOO_LARGE,
				sprintf(
					'table %s holds a value of %d bytes, and this database server takes at most %d (max_allowed_packet)',
					$table,
					$size,
					$max
				)
			);
		}
		if ( hash_final( $hash ) !== $this->db->scalar( 'SELECT SHA2(' . $name . ', 256)' ) ) {
			throw new ImportError( ImportError::STATEMENT, 'table ' . $table . ': a value of ' . $size . ' bytes did not arrive as it was sent' . ( $text ? ' (not valid in the character set ' . $this->charset . '?)' : '' ) );
		}
		return $name;
	}

	/** Free the variables' memory in the server; their names are used again. */
	public function clear(): void {
		if ( $this->names ) {
			$this->db->try_query( 'SET ' . implode( ' = NULL, ', $this->names ) . ' = NULL' );
			$this->names = array();
		}
	}
}
