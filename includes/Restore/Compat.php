<?php
/**
 * Which PHP versions a WordPress core version runs on, for refusing to
 * write back an old core the host's PHP cannot run (WP 2.1; WP 2.2 adds
 * "keep current core" for that case).
 *
 * Source: WordPress's own table "PHP Compatibility and WordPress Versions",
 * https://make.wordpress.org/core/handbook/references/php-compatibility-and-wordpress-versions/
 * (the first WordPress version that supports each PHP version, beta
 * support included), and the "Requires PHP" minimum of each core release
 * (wordpress.org release notes). Maintained here: update both tables when
 * a WordPress or PHP release changes them. A PHP version newer than the
 * table knows needs at least the WordPress of the newest PHP it knows.
 *
 * WP 2.2 (restore onto a fresh WordPress) adds what the compatibility
 * listing reads from a snapshot's plugins and themes: their "Requires PHP"
 * and "Requires at least" headers (plugin main file, theme style.css,
 * readme.txt), parsed the way WordPress's get_file_data() does; and the
 * set of core files "keep current core" leaves to the installed WordPress.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

/**
 * WordPress / PHP compatibility.
 */
final class Compat {

	/** PHP major.minor => the first WordPress (major.minor) that supports it. */
	const FIRST_WP_FOR_PHP = array(
		'7.0' => '4.4',
		'7.1' => '4.7',
		'7.2' => '4.9',
		'7.3' => '5.0',
		'7.4' => '5.3',
		'8.0' => '5.6',
		'8.1' => '5.9',
		'8.2' => '6.1',
		'8.3' => '6.4',
		'8.4' => '6.7',
	);

	/** WordPress (major.minor) from which on => its minimum PHP (Requires PHP). */
	const MIN_PHP_FOR_WP = array(
		'5.2' => '5.6.20',
		'6.3' => '7.0.0',
		'6.6' => '7.2.24',
	);

	/**
	 * Why WordPress $wp cannot run on PHP $php, or '' when it can (or the
	 * tables do not know).
	 */
	public static function problem( string $wp, string $php ): string {
		$wpmm  = self::major_minor( $wp );
		$phpmm = self::major_minor( $php );
		if ( '' === $wpmm || '' === $phpmm ) {
			return '';
		}
		// a PHP newer than the table: at least the WordPress of the newest PHP it knows
		$known = array_keys( self::FIRST_WP_FOR_PHP );
		$top   = (string) end( $known );
		$first = isset( self::FIRST_WP_FOR_PHP[ $phpmm ] ) ? self::FIRST_WP_FOR_PHP[ $phpmm ]
			: ( version_compare( $phpmm, $top, '>' ) ? self::FIRST_WP_FOR_PHP[ $top ] : '' );
		if ( '' !== $first && version_compare( $wpmm, $first, '<' ) ) {
			return sprintf( 'WordPress %s does not support PHP %s (first supported in WordPress %s)', $wp, $phpmm, $first );
		}
		$min = '';
		foreach ( self::MIN_PHP_FOR_WP as $from => $req ) {
			if ( version_compare( $wpmm, $from, '>=' ) ) {
				$min = $req;
			}
		}
		if ( '' !== $min && version_compare( $php, $min, '<' ) ) {
			return sprintf( 'WordPress %s requires PHP %s or newer', $wp, $min );
		}
		return '';
	}

	/** WordPress core's own files in the root (keep-current-core leaves these). */
	const CORE_ROOT = array(
		'index.php',
		'license.txt',
		'readme.html',
		'wp-activate.php',
		'wp-blog-header.php',
		'wp-comments-post.php',
		'wp-config-sample.php',
		'wp-cron.php',
		'wp-links-opml.php',
		'wp-load.php',
		'wp-login.php',
		'wp-mail.php',
		'wp-settings.php',
		'wp-signup.php',
		'wp-trackback.php',
		'xmlrpc.php',
	);

	/**
	 * What the first lines of wp-settings.php hold while the plugin switches
	 * the core (StandIn, #1180): a WordPress with such a file does not run.
	 */
	const STAND_IN = 'kamra-backup-stand-in';

	/** Whether the file $abs is the plugin's stand-in for wp-settings.php. */
	public static function is_stand_in( string $abs ): bool {
		return is_file( $abs ) && ! is_link( $abs )
			&& false !== strpos( (string) @file_get_contents( $abs, false, null, 0, 400 ), self::STAND_IN ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file, unreadable or gone: not it
	}

	/** Bytes of a file WordPress reads for its headers (get_file_data). */
	const HEAD_BYTES = 8192;

	/**
	 * The file names a web server runs as PHP by an extension, the last
	 * one or any before it (any letter case; Apache's AddHandler, which
	 * cPanel's MultiPHP writes, runs x.php.css as PHP, #1124): on a core
	 * path that the kept or installed core lacks, such a file of the
	 * snapshot is left out and named, never restored (the package's build,
	 * the push, the standalone restorer and the plugin's keep-current-core
	 * restore; internal/sitepkg PHPName, #1072, #1078, #1091: keep them
	 * equal). Matched against the file's name only (is_php_name).
	 */
	const PHP_RE = '/\.(php[0-9]?|phtml|pht|phps|phar)(\.|$)/i';

	/**
	 * The names of the settings files PHP or the web server reads in a
	 * directory for every request below it (any letter case; the host's
	 * user_ini.filename too): on a core path, the site's own one is
	 * restored beside the kept or installed core only when settings_loads
	 * finds nothing in it (#1124). A package's build and a push check the
	 * same names by the same rules (internal/sitepkg SettingsName,
	 * SettingsLoads, #1131; without the host's user_ini.filename, which the
	 * service does not know): keep them equal.
	 */
	const SETTINGS_NAMES = array( '.user.ini', 'php.ini', '.htaccess' );

	/** The largest such settings file on a core path that is checked and restored (a larger one is left out). */
	const SETTINGS_MAX = 1048576;

	/**
	 * The bytes PHP's trim() removes by default up to PHP 8.4 (TRIM) and
	 * from 8.5 on (TRIM_FF: the form feed too). settings_loads tests a line
	 * trimmed with each and counts it when either counts, so its verdict is
	 * the same on every PHP version (#1135; internal/sitepkg phpTrim,
	 * phpTrim85): "\fextension=x.so" and "auto_prepend_file=none\f" both
	 * count.
	 */
	const TRIM    = " \t\n\r\0\x0B";
	const TRIM_FF = " \t\n\r\0\x0B\f";

	/** How many PHP files left out on core paths are named one by one (then one line with the number of the rest). */
	const PHP_NAMED = 20;

	/**
	 * Whether "keep current core" leaves a files-area path to the installed
	 * WordPress: wp-admin, wp-includes and everything below them, and core's
	 * own root files. Other root files of the site (its own PHP files,
	 * .htaccess, robots.txt) are restored. Below wp-admin and wp-includes
	 * the snapshot's own files that the installed core lacks are restored
	 * too, but for PHP files (PlanPhase, the restorer's FileStage; #1091).
	 */
	public static function kept_by_current_core( string $rel ): bool {
		if ( false === strpos( $rel, '/' ) ) {
			return in_array( $rel, self::CORE_ROOT, true ) || 'wp-admin' === $rel || 'wp-includes' === $rel;
		}
		$first = explode( '/', $rel, 2 )[0];
		return 'wp-admin' === $first || 'wp-includes' === $first;
	}

	/**
	 * Whether a web server runs $rel as PHP by its file's name (PHP_RE; a
	 * directory named x.php.d does not count).
	 */
	public static function is_php_name( string $rel ): bool {
		return 1 === preg_match( self::PHP_RE, self::file_name( $rel ) );
	}

	/**
	 * Whether $rel's file name is one of the settings files PHP or the web
	 * server reads in its directory (SETTINGS_NAMES, the host's
	 * user_ini.filename).
	 */
	public static function is_settings_name( string $rel ): bool {
		$name = strtolower( self::file_name( $rel ) );
		$user = strtolower( (string) ini_get( 'user_ini.filename' ) );
		return in_array( $name, self::SETTINGS_NAMES, true ) || ( '' !== $user && $name === $user );
	}

	/**
	 * What the settings file $rel (is_settings_name) with the content $body
	 * makes PHP load or the web server run, for every request below its
	 * directory: its lines (trimmed, cut to 200 bytes, the first 5) that
	 * set auto_prepend_file or auto_append_file to a file (any path, a
	 * relative one too) or load an extension (a php.ini under CGI), and in
	 * an .htaccess those that set the two by php_value or php_admin_value,
	 * or are an AddHandler, AddType, SetHandler, ForceType, Action or
	 * FcgidWrapper directive, an Options that turns ExecCGI on (ExecCGI,
	 * +ExecCGI, All) or a RewriteRule that sets a handler or a type (H=,
	 * T=), whatever they name (which run other names, such as an uploaded
	 * image, as PHP or a CGI: a handler without "php" in the line too, such
	 * as fcgid-script with FcgidWrapper or proxy:fcgi://…, #1138). An
	 * .htaccess line is read as Apache does: one that ends with a backslash
	 * goes on in the next (RootSettings::htaccess_lines), and the joined
	 * line and each of its parts count. A line counts trimmed with or
	 * without a form feed (TRIM, TRIM_FF). Empty: nothing of the kind. A
	 * planted wp-admin/.user.ini that prepends a file from the uploads
	 * would run it on every request of the kept core (#1124); the root's
	 * own settings files are the site's and are handled apart.
	 *
	 * @return string[]
	 */
	public static function settings_loads( string $rel, string $body ): array {
		$ht    = '.htaccess' === strtolower( self::file_name( $rel ) );
		$lines = array();
		if ( $ht ) {
			foreach ( RootSettings::htaccess_lines( $body ) as $line ) {
				$parts = array();
				foreach ( $line['parts'] as $part ) {
					$parts[] = (string) preg_replace( '/(?:\r\n|\r|\n)$/D', '', $part );
				}
				$lines[] = array( $line['text'], $parts );
			}
		} else {
			foreach ( (array) preg_split( '/\r\n|\r|\n/', $body ) as $line ) {
				$lines[] = array( (string) $line, array( (string) $line ) );
			}
		}
		$out = array();
		foreach ( $lines as list( $text, $parts ) ) {
			if ( ! self::settings_hit( count( $parts ) > 1 ? array_merge( array( $text ), $parts ) : array( $text ), $ht ) ) {
				continue;
			}
			$l     = trim( $text, self::TRIM_FF );
			$out[] = strlen( $l ) > 200 ? rtrim( substr( $l, 0, 200 ), "\x80..\xff" ) . '…' : $l;
			if ( count( $out ) >= 5 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Whether one of the texts of a settings file's line (settings_loads)
	 * makes PHP load or the web server run other files, trimmed with TRIM
	 * or TRIM_FF.
	 *
	 * @param string[] $texts
	 */
	private static function settings_hit( array $texts, bool $ht ): bool {
		foreach ( $texts as $text ) {
			foreach ( array( self::TRIM, self::TRIM_FF ) as $trim ) {
				$l = trim( $text, $trim );
				if ( $ht ) {
					$hit = ( 1 === preg_match( '/^php_(?:admin_)?value\s+auto_(?:prepend|append)_file\s+["\']?([^"\']*)/i', $l, $m ) && self::names_a_file( $m[1], $trim ) )
						|| 1 === preg_match( '/^(?:AddHandler|AddType|SetHandler|ForceType|Action|FcgidWrapper)(?:\s|$)/i', $l )
						|| 1 === preg_match( '/^Options\s(?:.*[\s+])?(?:ExecCGI|All)(?:\s|$)/i', $l )
						|| 1 === preg_match( '/^RewriteRule\s.*\[.*\b(?:H|T|handler|type)=/i', $l );
				} else {
					$hit = ( 1 === preg_match( '/^auto_(?:prepend|append)_file\s*=\s*["\']?([^"\';]*)/i', $l, $m ) && self::names_a_file( $m[1], $trim ) )
						|| 1 === preg_match( '/^(?:zend_)?extension\s*=/i', $l );
				}
				if ( $hit ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Whether a settings value names a file ('' and none do not), trimmed with $trim. */
	private static function names_a_file( string $v, string $trim ): bool {
		$v = trim( $v, $trim );
		return '' !== $v && 'none' !== strtolower( $v );
	}

	/** The last component of the path $rel. */
	private static function file_name( string $rel ): string {
		$slash = strrpos( $rel, '/' );
		return false === $slash ? $rel : substr( $rel, $slash + 1 );
	}

	/**
	 * The headers of a plugin's main file, a theme's style.css or a
	 * readme.txt that the compatibility listing uses, read like WordPress's
	 * get_file_data(): within the first HEAD_BYTES, a line "Name: value"
	 * (case-insensitive, after optional comment characters), the value up to
	 * the end of the line without a comment closer. Versions are kept only
	 * when they look like one (digits and dots).
	 *
	 * @return array{name:string,version:string,requires_php:string,requires_wp:string}
	 */
	public static function headers( string $text, string $name_header ): array {
		$text = str_replace( "\r", "\n", substr( $text, 0, self::HEAD_BYTES ) );
		$get  = static function ( string $h ) use ( $text ): string {
			if ( 1 !== preg_match( '/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote( $h, '/' ) . ':(.*)$/mi', $text, $m ) ) {
				return '';
			}
			return trim( (string) preg_replace( '/\s*(?:\*\/|\?>).*/', '', $m[1] ) );
		};
		$ver  = static function ( string $v ): string {
			return 1 === preg_match( '/^v?(\d+(?:\.\d+){0,3})/', $v, $m ) ? $m[1] : '';
		};
		return array(
			'name'         => substr( $get( $name_header ), 0, 200 ),
			'version'      => substr( $get( 'Version' ), 0, 40 ),
			'requires_php' => $ver( $get( 'Requires PHP' ) ),
			'requires_wp'  => $ver( $get( 'Requires at least' ) ),
		);
	}

	/**
	 * Why an extension with these requirements will not run on PHP $php and
	 * WordPress $wp: 'php' or 'wp' (the first that fails), '' when both are
	 * met or unknown.
	 */
	public static function extension_problem( string $requires_php, string $requires_wp, string $php, string $wp ): string {
		if ( '' !== $requires_php && version_compare( self::numeric( $php ), $requires_php, '<' ) ) {
			return 'php';
		}
		if ( '' !== $requires_wp && '' !== $wp && version_compare( self::numeric( $wp ), $requires_wp, '<' ) ) {
			return 'wp';
		}
		return '';
	}

	/** The numeric head of a version ("8.4.1-dev" => "8.4.1", "6.5-RC1" => "6.5"). */
	private static function numeric( string $v ): string {
		return 1 === preg_match( '/^\d+(?:\.\d+)*/', $v, $m ) ? $m[0] : $v;
	}

	private static function major_minor( string $v ): string {
		return 1 === preg_match( '/^(\d+)\.(\d+)/', $v, $m ) ? $m[1] . '.' . $m[2] : '';
	}
}
