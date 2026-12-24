<?php
/**
 * UTF-8 rules shared by paths and messages: validity as Go's utf8.Valid
 * and cutting at a character boundary.
 *
 * Plain PHP 7.4, no WordPress dependency; checked against Go's vectors by
 * tests/vectors-test.php.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Wire;

/**
 * UTF-8 helpers.
 */
final class Text {

	/**
	 * Whether $s is valid UTF-8 (no overlongs, surrogates or code points
	 * above U+10FFFF), the same rule as Go's utf8.Valid.
	 */
	public static function is_utf8( string $s ): bool {
		return 1 === preg_match( '//u', $s );
	}

	/**
	 * The longest prefix of the UTF-8 string $s of at most $max bytes that
	 * ends at a character boundary (what mb_strcut() gives, without needing
	 * mbstring, which the plugin does not require; GitLab #598).
	 */
	public static function cut_utf8( string $s, int $max ): string {
		if ( strlen( $s ) <= $max ) {
			return $s;
		}
		// Drop a lead byte at the end that lost some of its continuation bytes.
		return (string) preg_replace( '/(?:[\xc0-\xdf]|[\xe0-\xef][\x80-\xbf]?|[\xf0-\xf7][\x80-\xbf]{0,2})\z/', '', substr( $s, 0, max( 0, $max ) ) );
	}
}
