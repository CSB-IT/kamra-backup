<?php
/**
 * PHP's opcode cache after a restore wrote or removed PHP files (GitLab
 * #108).
 *
 * With opcache.validate_timestamps and a revalidate_freq (the official
 * WordPress images: 2 s), a request right after files were replaced may run
 * the cached compilation of a file that changed or is gone and read the
 * files it includes from disk: a WordPress core of two versions in one
 * request (WordPress 7.1's cached wp-settings.php requiring a 7.1 file
 * whose dependency the downgrade to 6.6 had just removed).
 *
 * So every PHP file a restore writes, renames into place or deletes is
 * invalidated by itself, forced (its cached copy is dropped whatever its
 * timestamp), like WordPress's own updater does (wp_opcache_invalidate(),
 * WordPress 5.5+, used when it is there; otherwise opcache_invalidate()
 * directly, under the same opcache.restrict_api rule). A file to be
 * deleted is invalidated before, while its path still resolves. The whole
 * cache is never reset: on shared hosting it belongs to every site of the
 * PHP pool.
 *
 * WordPress-free: shared with the standalone restorer (restorer/build.php);
 * WordPress's sanitizer is used only where WordPress is loaded.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

/**
 * Per-file opcode cache invalidation.
 */
final class Opcache {

	/** @var bool|null whether this process may invalidate (asked once) */
	private static $can = null;

	/**
	 * Whether opcache_invalidate() is available and allowed for this
	 * script (opcache.restrict_api, as WordPress decides it).
	 */
	public static function available(): bool {
		if ( null === self::$can ) {
			$restrict  = (string) ini_get( 'opcache.restrict_api' );
			$script    = self::script();
			$script    = '' === $script ? false : realpath( $script );
			self::$can = function_exists( 'opcache_invalidate' ) && ( '' === $restrict || ( false !== $script && 0 === stripos( $script, $restrict ) ) );
		}
		return self::$can;
	}

	/**
	 * Whether a PHP file that is replaced runs in its new version, at the
	 * latest after opcache.revalidate_freq: its cached copy can be dropped
	 * (available), PHP looks at the files' times, or nothing is cached.
	 */
	public static function can_replace(): bool {
		return self::available()
			|| ! filter_var( ini_get( 'opcache.enable' ), FILTER_VALIDATE_BOOLEAN ) // also without the extension
			|| filter_var( ini_get( 'opcache.validate_timestamps' ), FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * The running script, whose real path opcache.restrict_api must start
	 * with: inside WordPress SCRIPT_FILENAME through
	 * sanitize_textarea_field(), as every request value is read, which
	 * collapses no runs of spaces in a path without %XX codes (GitLab
	 * #1019, #1020); in the standalone
	 * restorer, which has no WordPress, the first file PHP ran: the
	 * restorer itself, the script SCRIPT_FILENAME names.
	 */
	private static function script(): string {
		if ( function_exists( 'sanitize_textarea_field' ) ) {
			return isset( $_SERVER['SCRIPT_FILENAME'] ) ? sanitize_textarea_field( wp_unslash( $_SERVER['SCRIPT_FILENAME'] ) ) : '';
		}
		$files = get_included_files();
		return isset( $files[0] ) ? (string) $files[0] : '';
	}

	/**
	 * Drop the cached copy of one file (PHP files only; others are not
	 * cached).
	 */
	public static function invalidate( string $abs ): void {
		$ext = strtolower( (string) pathinfo( $abs, PATHINFO_EXTENSION ) );
		if ( 'php' !== $ext && 'phtml' !== $ext && 'inc' !== $ext ) {
			return;
		}
		if ( function_exists( 'wp_opcache_invalidate' ) ) {
			wp_opcache_invalidate( $abs, true );
			return;
		}
		if ( self::available() ) {
			@opcache_invalidate( $abs, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a file that does not resolve
		}
	}

	/**
	 * Drop the cached copies of every PHP file below a directory (or of a
	 * file), never following links; before a tree is removed or swapped
	 * away, after one was put into place.
	 */
	public static function invalidate_tree( string $abs ): void {
		if ( ! function_exists( 'wp_opcache_invalidate' ) && ! self::available() ) {
			return;
		}
		$st = @lstat( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a path that is gone
		if ( false === $st ) {
			return;
		}
		if ( 0040000 !== ( $st['mode'] & 0170000 ) ) {
			if ( 0100000 === ( $st['mode'] & 0170000 ) ) {
				self::invalidate( $abs );
			}
			return;
		}
		$names = @scandir( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- an unreadable directory
		foreach ( false === $names ? array() : $names as $n ) {
			if ( '.' !== $n && '..' !== $n ) {
				self::invalidate_tree( $abs . '/' . $n );
			}
		}
	}
}
