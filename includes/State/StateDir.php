<?php
/**
 * The plugin's state directory: the site key, the SQLite stores and temp
 * files. Its name carries 128 random bits (the real guard on nginx, which
 * ignores .htaccess); it is 0700 with 0600 files and deny files, outside the
 * site's document root when that is known and a place there is writable and
 * not public, else under uploads/, and it is never part of a backup.
 *
 * Fail closed: once created, a missing or unwritable directory is reported,
 * never silently re-created (a new directory has no site key and an empty
 * manifest). repair() makes a new one on the administrator's request; the
 * site must then pair again.
 *
 * The marker file holds the directory's name and a fingerprint of the
 * install it belongs to (home URL without its scheme, ABSPATH, a random
 * install id; a marker with a fingerprint of 1.0.0, which followed the
 * request's scheme, is moved to the current one). A database
 * clone on the same host inherits the path option but not the fingerprint:
 * for it the directory counts as MISSING, so the clone re-pairs with its own
 * directory and never touches the original's files. Its third line, the
 * install print (ABSPATH and the install id, without the home URL), lets
 * repair and uninstall remove the directory after the home URL changed
 * (removable(); GitLab #657), which a clone on the same host still cannot.
 *
 * Plain PHP; the caller keeps the path in the kamra_backup_state_dir option.
 *
 * @package KamraBackup
 */

namespace KamraBackup\State;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use RuntimeException;

/**
 * Locating, creating, checking and removing the state directory.
 */
final class StateDir {

	const OPTION = 'kamra_backup_state_dir';
	const MARKER = '.kamra-backup-state';
	const PREFIX = 'kamra-backup-';

	const OK         = 'ok';
	const NONE       = 'none';
	const MISSING    = 'missing';
	const UNWRITABLE = 'unwritable';

	/**
	 * Create a new state directory in the first usable base directory.
	 * $candidates are tried in order; a candidate inside $docroot (when
	 * known) is used only if nothing outside it works, and $fallback (the
	 * uploads directory) comes last.
	 *
	 * @param string[] $candidates base directories, preferred first
	 * @throws RuntimeException When no candidate can hold the directory.
	 */
	public static function create( array $candidates, string $docroot, string $fallback, string $fingerprint = '', string $install = '' ): string {
		$outside = array();
		foreach ( $candidates as $base ) {
			$base = rtrim( $base, '/' );
			if ( '' !== $base && ! self::inside( $base, $docroot ) ) {
				$outside[] = $base;
			}
		}
		$name = self::PREFIX . bin2hex( random_bytes( 16 ) );
		foreach ( array_merge( $outside, array( rtrim( $fallback, '/' ) ) ) as $base ) {
			if ( '' === $base || ! @is_dir( $base ) || ! @is_writable( $base ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- open_basedir
				continue;
			}
			$dir = $base . '/' . $name;
			$old = umask( 0077 );
			$ok  = @mkdir( $dir, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- private 0700 state directory, see above
			umask( $old );
			if ( ! $ok ) {
				continue;
			}
			@chmod( $dir, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- private state must be 0600/0700 under the PHP user; WP_Filesystem may write via FTP as another owner
			$deny                 = array(
				'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n",
				'index.php'  => "<?php\n// Silence is golden.\n",
				'web.config' => "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
			);
			$deny[ self::MARKER ] = self::marker( $name, $fingerprint, $install );
			foreach ( $deny as $file => $content ) {
				self::write_private( $dir . '/' . $file, $content );
			}
			return $dir;
		}
		throw new RuntimeException( 'no writable place for the Kamra Backup state directory' );
	}

	/**
	 * State of a recorded directory: OK, NONE (never created), MISSING or
	 * UNWRITABLE. The marker file must be there too, so an empty directory
	 * someone re-created by hand does not count as our state. A marker that
	 * holds one of $legacy, an older plugin's fingerprints of the same
	 * install, is rewritten with $fingerprint (GitLab #577); a marker
	 * without the install print $install gets it (GitLab #657).
	 *
	 * @param string[] $legacy
	 */
	public static function check( string $dir, string $fingerprint = '', array $legacy = array(), string $install = '' ): string {
		if ( '' === $dir ) {
			return self::NONE;
		}
		clearstatcache();
		$name = basename( $dir );
		if ( 1 !== preg_match( '/^kamra-backup-[0-9a-f]{32}$/D', $name ) || ! is_dir( $dir ) || is_link( $dir ) ) {
			return self::MISSING;
		}
		if ( ! self::owned( $dir, $fingerprint ) && ! self::adopt( $dir, $fingerprint, $legacy, $install ) ) {
			return self::MISSING;
		}
		if ( ! is_writable( $dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- probing places for the private state directory
			return self::UNWRITABLE;
		}
		if ( '' !== $fingerprint && '' !== $install && self::marker_line( $dir, 2 ) !== $install ) {
			try {
				self::write_private( $dir . '/' . self::MARKER, self::marker( basename( $dir ), $fingerprint, $install ) );
			} catch ( RuntimeException $e ) {
				unset( $e ); // the next check tries again
			}
		}
		return self::OK;
	}

	/**
	 * Whether repair or uninstall may remove $dir: it is owned(), or its
	 * marker names it and holds the install print $install, which stays
	 * when the home URL changes (GitLab #657). A database clone on the same
	 * host has another ABSPATH, so it never removes the original's
	 * directory.
	 *
	 * @param string[] $legacy
	 */
	public static function removable( string $dir, string $fingerprint, array $legacy, string $install ): bool {
		if ( self::owned( $dir, $fingerprint, $legacy ) ) {
			return true;
		}
		if ( '' === $install || ! self::owned( $dir ) ) {
			return false;
		}
		return hash_equals( $install, self::marker_line( $dir, 2 ) );
	}

	/**
	 * The marker of the directory $name.
	 */
	private static function marker( string $name, string $fingerprint, string $install ): string {
		return $name . "\n" . $fingerprint . "\n" . ( '' === $install ? '' : $install . "\n" );
	}

	/**
	 * Line $n of the marker of $dir, trimmed ('' when absent).
	 */
	private static function marker_line( string $dir, int $n ): string {
		$lines = explode( "\n", (string) @file_get_contents( $dir . '/' . self::MARKER ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return isset( $lines[ $n ] ) ? trim( $lines[ $n ] ) : '';
	}

	/**
	 * Whether $dir is a state directory of the install with $fingerprint:
	 * its name has our shape and its marker names it and the fingerprint
	 * or one of the $legacy fingerprints ('' accepts any fingerprint: tests,
	 * tools). Only an owned directory is ever used, and only an owned or
	 * removable() one removed.
	 *
	 * @param string[] $legacy
	 */
	public static function owned( string $dir, string $fingerprint = '', array $legacy = array() ): bool {
		$name = basename( $dir );
		if ( 1 !== preg_match( '/^kamra-backup-[0-9a-f]{32}$/D', $name ) || is_link( $dir ) || ! is_file( $dir . '/' . self::MARKER ) ) {
			return false;
		}
		$lines = explode( "\n", (string) @file_get_contents( $dir . '/' . self::MARKER ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( trim( $lines[0] ) !== $name ) {
			return false;
		}
		if ( '' === $fingerprint ) {
			return true;
		}
		$have = isset( $lines[1] ) ? trim( $lines[1] ) : '';
		foreach ( array_merge( array( $fingerprint ), $legacy ) as $fp ) {
			if ( '' !== $fp && '' !== $have && hash_equals( (string) $fp, $have ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * When the marker of $dir holds one of the $legacy fingerprints, write
	 * $fingerprint (and the install print $install) into it. True when $dir
	 * belongs to the install: also
	 * when the marker could not be rewritten (an unwritable directory; the
	 * next check tries again).
	 *
	 * @param string[] $legacy
	 */
	private static function adopt( string $dir, string $fingerprint, array $legacy, string $install ): bool {
		if ( '' === $fingerprint || array() === $legacy || ! self::owned( $dir, $fingerprint, $legacy ) ) {
			return false;
		}
		try {
			self::write_private( $dir . '/' . self::MARKER, self::marker( basename( $dir ), $fingerprint, $install ) );
		} catch ( RuntimeException $e ) {
			unset( $e ); // still ours; is_writable() reports the directory
		}
		return true;
	}

	/**
	 * Whether this process runs as another user than the owner of $dir (root
	 * on the command line, say): what it would write there, the site's PHP
	 * could not read. False when either cannot be told.
	 */
	public static function foreign( string $dir ): bool {
		if ( '/' !== DIRECTORY_SEPARATOR || '' === $dir || ! is_dir( $dir ) ) {
			return false;
		}
		$owner = @fileowner( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- open_basedir
		$me    = self::euid();
		return false !== $owner && null !== $me && $owner !== $me;
	}

	/**
	 * The process's effective user id: posix_geteuid(), or the owner of a
	 * file it creates.
	 */
	private static function euid(): ?int {
		if ( function_exists( 'posix_geteuid' ) ) {
			return posix_geteuid();
		}
		$probe = tempnam( sys_get_temp_dir(), 'kamra-backup-' );
		if ( false === $probe ) {
			return null;
		}
		$uid = @fileowner( $probe ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- open_basedir
		@unlink( $probe ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		return false === $uid ? null : $uid;
	}

	/**
	 * Whether $path lies inside $root (both absolute; symlinks resolved when
	 * possible). An unknown root contains nothing.
	 */
	public static function inside( string $path, string $root ): bool {
		if ( '' === $root ) {
			return false;
		}
		$p = @realpath( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$r = @realpath( $root ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$p = rtrim( false === $p ? $path : $p, '/' ) . '/';
		$r = rtrim( false === $r ? $root : $r, '/' ) . '/';
		return 0 === strpos( $p, $r );
	}

	/**
	 * Whether $dir seems to be in some site's web root: an addon domain's
	 * document root is often inside the main domain's (public_html/addon),
	 * so its parent is public although it is outside this site's document
	 * root (GitLab #1296). PHP cannot ask for other sites' document roots;
	 * this goes by the usual names and by files that only a web root has,
	 * in $dir and above it. When in doubt it is public: uploads/ is used.
	 */
	public static function looks_public( string $dir ): bool {
		$real = @realpath( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- open_basedir
		foreach ( array_unique( array( $dir, false === $real ? $dir : $real ) ) as $d ) {
			while ( '' !== $d && '.' !== $d && dirname( $d ) !== $d ) {
				if ( in_array( strtolower( basename( $d ) ), array( 'public_html', 'htdocs', 'httpdocs', 'wwwroot' ), true ) ) {
					return true;
				}
				foreach ( array( 'index.php', 'index.html', 'index.htm', '.htaccess', 'wp-load.php' ) as $file ) {
					if ( @is_file( $d . '/' . $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- open_basedir
						return true;
					}
				}
				$d = dirname( $d );
			}
		}
		return false;
	}

	/**
	 * Write a file readable by the owner only (atomic: temp + rename).
	 *
	 * @throws RuntimeException When the file cannot be written.
	 */
	public static function write_private( string $file, string $data ): void {
		$tmp = $file . '.tmp' . bin2hex( random_bytes( 4 ) );
		$old = umask( 0077 );
		$ok  = @file_put_contents( $tmp, $data ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		umask( $old );
		if ( false === $ok || ! @chmod( $tmp, 0600 ) || ! @rename( $tmp, $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
			throw new RuntimeException( 'cannot write ' . basename( $file ) );
		}
	}

	/**
	 * Remove a directory tree (never following symlinks). Used for temp
	 * subdirectories and by uninstall. Each directory is given its owner's
	 * rwx before its entries are deleted: a plugin directory that a restore
	 * moved aside into the temp directory may hold directories without the
	 * owner's write bit, such as 0555 (GitLab #814).
	 */
	public static function remove( string $dir ): void {
		if ( '' === $dir || is_link( $dir ) || ! is_dir( $dir ) ) {
			return;
		}
		self::remove_dir( $dir );
	}

	private static function remove_dir( string $dir ): void {
		clearstatcache( true, $dir );
		$st = @lstat( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false !== $st && 0700 !== ( $st['mode'] & 0700 ) ) {
			@chmod( $dir, ( $st['mode'] & 0777 ) | 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		}
		$names = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		foreach ( false === $names ? array() : $names as $n ) {
			if ( '.' === $n || '..' === $n ) {
				continue;
			}
			$p = $dir . '/' . $n;
			clearstatcache( true, $p );
			$st = @lstat( $p ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false !== $st && 0040000 === ( $st['mode'] & 0170000 ) ) {
				self::remove_dir( $p );
			} else {
				@unlink( $p ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
	}
}
