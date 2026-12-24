<?php
/**
 * Names of a restore's tables (ported from the spike, Restore/Names). Every
 * restore job gets a random 6-hex token; the table of order n is imported
 * as kbr<tok>_<n> and the live table it replaces is kept as kbo<tok>_<n>
 * until the swap succeeded; the import progress is kbr<tok>__progress;
 * the search-replace lists a key-less table's rows in kbr<tok>__sr<n>;
 * CHECK constraints of the imported tables are named kbc<tok>_<n>_<i> until
 * the swap. Short ordinal names always fit MySQL's 64 characters, and the
 * names never start with the site's table prefix, so a backup leaves them
 * out (TableLister skips them even with "other tables").
 *
 * A token's tables are one set (TableSet), registered in the key-value
 * store, so a later restore cleans up exactly them.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

/**
 * Restore table names.
 */
final class Names {

	public static function new_token(): string {
		return bin2hex( random_bytes( 3 ) );
	}

	public static function temp( string $tok, int $ord ): string {
		return 'kbr' . $tok . '_' . $ord;
	}

	public static function backup( string $tok, int $ord ): string {
		return 'kbo' . $tok . '_' . $ord;
	}

	public static function progress( string $tok ): string {
		return 'kbr' . $tok . '__progress';
	}

	/**
	 * The helper table listing the rows of table $ord that the URL
	 * search-replace changes when the table has no key (DbReplace).
	 */
	public static function replace_rows( string $tok, int $ord ): string {
		return 'kbr' . $tok . '__sr' . $ord;
	}

	public static function check( string $tok, int $ord, int $i ): string {
		return 'kbc' . $tok . '_' . $ord . '_' . $i;
	}

	/**
	 * A snapshot table's name under another table prefix (a restore onto a
	 * fresh WordPress, or the standalone restorer's target prefix): a name
	 * with the snapshot's prefix gets the target's, others keep theirs.
	 */
	public static function final_name( string $name, string $src_prefix, string $dst_prefix ): string {
		return ( '' !== $src_prefix && $src_prefix !== $dst_prefix && 0 === strpos( $name, $src_prefix ) )
			? $dst_prefix . substr( $name, strlen( $src_prefix ) ) : $name;
	}

	/**
	 * A foreign key clause with its referenced table moved to the target
	 * prefix (when it has the snapshot's).
	 */
	public static function repoint( string $fk, string $src_prefix, string $dst_prefix ): string {
		if ( $src_prefix === $dst_prefix ) {
			return $fk;
		}
		return (string) preg_replace_callback(
			'/ REFERENCES `((?:[^`]|``)+)`/',
			static function ( $m ) use ( $src_prefix, $dst_prefix ) {
				$name = self::final_name( str_replace( '``', '`', $m[1] ), $src_prefix, $dst_prefix );
				return ' REFERENCES `' . str_replace( '`', '``', $name ) . '`';
			},
			$fk,
			1
		);
	}

	/**
	 * Whether a table name is a restore's own (temp, backup or progress).
	 */
	public static function is_restore_table( string $name ): bool {
		return 1 === preg_match( '/^kb[ro][0-9a-f]{6}_/', $name );
	}
}
