<?php
/**
 * The site's root PHP settings files (.user.ini, php.ini, the host's
 * user_ini.filename) and the root .htaccess lines that load a file into
 * every request by an absolute path (auto_prepend_file, auto_append_file:
 * Wordfence's firewall, by the old account's path after a move). Such a
 * file missing on the restore's host stops every PHP request with a fatal
 * error, the restore's own requests included (GitLab #555).
 *
 * WordPress-free, shared by the plugin's restore (FileSwapPhase: placed
 * after every other file, #1132) and the standalone restorer (RootIni:
 * held back until finish).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

/**
 * Root PHP settings rules.
 */
final class RootSettings {

	/** The root PHP settings files (with the host's user_ini.filename, is_ini). */
	const INI_FILES = array( '.user.ini', 'php.ini' );

	/**
	 * An .htaccess line that sets auto_prepend_file / auto_append_file
	 * (LiteSpeed, mod_php: Wordfence writes its firewall there too, by the
	 * old account's absolute path), matched against a logical line
	 * (htaccess_lines: Apache joins a line that ends with a backslash with
	 * the next, #1138): the indent, the line up to the value, the value.
	 */
	const HTACCESS_LOAD = '/^([ \t]*)(php_(?:admin_)?value[ \t]+auto_(?:prepend|append)_file[ \t]+["\']?([^"\'\r\n]*))/i';

	/** A PHP settings file's line that sets auto_prepend_file / auto_append_file: the indent, the line up to the value, the value. */
	const INI_LOAD = '/^([ \t]*)(auto_(?:prepend|append)_file[ \t]*=[ \t]*["\']?([^"\'\r\n;]*))/mi';

	/** Why ini_off and htaccess_off turn a line off by default: the file it loads is missing. */
	const MISSING = 'this file does not exist on this server';

	/** Whether $rel is a root PHP settings file (INI_FILES, the host's user_ini.filename). */
	public static function is_ini( string $rel ): bool {
		if ( false !== strpos( $rel, '/' ) ) {
			return false;
		}
		$user = (string) ini_get( 'user_ini.filename' );
		return in_array( $rel, self::INI_FILES, true ) || ( '' !== $user && $rel === $user );
	}

	/**
	 * The files a PHP settings file loads into every request by an absolute
	 * path (auto_prepend_file, auto_append_file).
	 *
	 * @return string[]
	 */
	public static function ini_loads( string $ini ): array {
		$out = array();
		if ( preg_match_all( self::INI_LOAD, $ini, $m ) ) {
			foreach ( $m[3] as $f ) {
				$f = trim( $f );
				if ( self::absolute_load( $f ) ) {
					$out[] = $f;
				}
			}
		}
		return $out;
	}

	/**
	 * Of ini_loads, the files that do not exist on this host.
	 *
	 * @return string[]
	 */
	public static function ini_missing( string $ini ): array {
		return array_values(
			array_filter(
				self::ini_loads( $ini ),
				array( self::class, 'missing' )
			)
		);
	}

	/** Whether the file $f does not exist on this host (open_basedir: a path outside it does not exist for this site either). */
	public static function missing( string $f ): bool {
		return ! @is_file( $f ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see above
	}

	/**
	 * The PHP settings file with every line that loads by an absolute path
	 * a file for which $gone says so (default: missing) commented out
	 * after a line that says so in the name of $by ($why: the reason).
	 *
	 * @param string[]                 $off  the files of the lines turned off (out)
	 * @param (callable(string):bool)|null $gone
	 */
	public static function ini_off( string $ini, array &$off, string $by, ?callable $gone = null, string $why = self::MISSING ): string {
		$gone = $gone ?? array( self::class, 'missing' );
		$out  = preg_replace_callback(
			self::INI_LOAD,
			static function ( array $m ) use ( &$off, $by, $gone, $why ): string {
				$f = trim( $m[3] );
				if ( ! self::absolute_load( $f ) || ! $gone( $f ) ) {
					return $m[0];
				}
				$off[] = $f;
				return $m[1] . '; ' . $by . ': turned off, ' . $why . "\n" . $m[1] . '; ' . $m[2];
			},
			$ini
		);

		$off = array_values( array_unique( $off ) );
		return null === $out ? $ini : $out;
	}

	/**
	 * The files an .htaccess loads into every request by an absolute path
	 * (php_value / php_admin_value auto_prepend_file, auto_append_file;
	 * also on a line continued with a backslash, #1138).
	 *
	 * @return string[]
	 */
	public static function htaccess_loads( string $ht ): array {
		$out = array();
		foreach ( self::htaccess_lines( $ht ) as $line ) {
			if ( 1 === preg_match( self::HTACCESS_LOAD, $line['text'], $m ) ) {
				$f = trim( $m[3] );
				if ( self::absolute_load( $f ) ) {
					$out[] = $f;
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * The .htaccess with every line that loads by an absolute path a file
	 * for which $gone says so (default: missing; otherwise every request to
	 * the site stops with a fatal error) commented out, every physical line
	 * of a continued one, after a line that says so in the name of $by
	 * ($why: the reason); the rest (rewrite rules) stays.
	 *
	 * @param string[]                 $off  the files of the lines turned off (out)
	 * @param (callable(string):bool)|null $gone
	 */
	public static function htaccess_off( string $ht, array &$off, string $by, ?callable $gone = null, string $why = self::MISSING ): string {
		$gone = $gone ?? array( self::class, 'missing' );
		$out  = '';
		foreach ( self::htaccess_lines( $ht ) as $line ) {
			$f = 1 === preg_match( self::HTACCESS_LOAD, $line['text'], $m ) ? trim( $m[3] ) : '';
			if ( ! self::absolute_load( $f ) || ! $gone( $f ) ) {
				$out .= implode( '', $line['parts'] );
				continue;
			}
			$off[] = $f;
			$out  .= $m[1] . '# ' . $by . ': turned off, ' . $why . "\n";
			foreach ( $line['parts'] as $part ) {
				$out .= (string) preg_replace( '/^[ \t]*/', '$0# ', $part, 1 );
			}
		}
		$off = array_values( array_unique( $off ) );
		return $out;
	}

	/**
	 * The logical lines of an .htaccess as Apache reads them: a physical
	 * line that ends with a backslash goes on in the next one, the
	 * backslash and the line end dropped (#1138; internal/sitepkg
	 * settingsLines). Each with its physical lines (their line ends kept)
	 * and its text (without line ends).
	 *
	 * @return array<int,array{parts:string[],text:string}>
	 */
	public static function htaccess_lines( string $ht ): array {
		$bits  = (array) preg_split( '/(\r\n|\r|\n)/', $ht, -1, PREG_SPLIT_DELIM_CAPTURE );
		$lines = array();
		$cur   = null;
		for ( $i = 0, $n = count( $bits ); $i < $n; $i += 2 ) {
			$text = (string) $bits[ $i ];
			$eol  = isset( $bits[ $i + 1 ] ) ? (string) $bits[ $i + 1 ] : '';
			if ( null === $cur ) {
				$cur = array(
					'parts' => array(),
					'text'  => '',
				);
			}
			$cur['parts'][] = $text . $eol;
			$more           = '' !== $eol && '\\' === substr( $text, -1 ) && $i + 2 < $n;
			$cur['text']   .= $more ? substr( $text, 0, -1 ) : $text;
			if ( ! $more ) {
				if ( '' !== $text || '' !== $eol || count( $cur['parts'] ) > 1 ) {
					$lines[] = $cur;
				}
				$cur = null;
			}
		}
		return $lines;
	}

	/** Whether a settings value names a file by an absolute path. */
	private static function absolute_load( string $f ): bool {
		return '' !== $f && 'none' !== strtolower( $f ) && ( '/' === $f[0] || 1 === preg_match( '#^[A-Za-z]:[\\\\/]#', $f ) );
	}
}
