<?php
/**
 * The two renames that put a complete new directory in the place of what
 * stands there (a symbolic link, or the site's old directory): the old one
 * aside, the new one in. Between them the place is empty, also for long
 * when the process is killed there, and WordPress may make a directory in it
 * and take an upload (wp_upload_dir(); GitLab #1282). So:
 *
 * - The new directory carries a mark, an empty file. What is in the place
 *   is the new directory only when it has the mark (holds), never because
 *   something is there. It is removed once the caller has recorded the
 *   switch (settle). An inode number would not do: file systems give one
 *   that became free to the next directory.
 * - What appeared in the place gives way (free): empty directories are
 *   removed (rmdir only), anything else is renamed, beside the place, and
 *   the caller told, who warns. Nothing with a file in it is deleted.
 *
 * WordPress-free: shared with the standalone restorer (restorer/build.php).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.WP.AlternativeFunctions -- see LocalFs
// phpcs:disable WordPress.PHP.NoSilencedErrors -- failures are reported by return value

use KamraBackup\Job\Host;

/**
 * Put a directory, or what stood aside for it, in its place.
 */
final class Place {

	/** What is appended to the name of what appeared in the place. */
	const FOUND = '-made-during-restore';

	/** How often something may appear in the place before the switch fails. */
	const TRIES = 5;

	/** Whether the new directory with the mark $mark is in the place $abs. */
	public static function holds( string $abs, string $mark ): bool {
		return self::is_dir( $abs ) && self::exists( $abs . '/' . $mark );
	}

	/**
	 * Put the complete directory $made in the place $abs. A link there moves
	 * to $aside first, in the same directory (a link renamed to another file
	 * system would be followed); the caller has moved an old directory there
	 * itself. What stands aside is back when the new directory does not get
	 * in; a process killed between the renames leaves all for the next call.
	 *
	 * @param callable $found fn(string $name): void, something that appeared in the place is now at $name
	 * @return bool whether the directory is in its place
	 */
	public static function put( string $made, string $abs, string $aside, string $mark, callable $found ): bool {
		$ok = @touch( $made . '/' . $mark );
		for ( $i = 0; $ok && $i < self::TRIES; $i++ ) {
			if ( is_link( $abs ) && ( ! self::exists( $aside ) || self::same_link( $abs, $aside ) ) && ! @rename( $abs, $aside ) ) {
				break;
			}
			if ( @rename( $made, $abs ) ) {
				clearstatcache();
				return true;
			}
			$ok = self::free( $abs, $found );
		}
		self::back( $abs, $aside, $found );
		return false;
	}

	/**
	 * Put what stands at $aside back in the place $abs.
	 *
	 * @param callable $found as put()'s
	 * @return bool false when it is still at $aside
	 */
	public static function back( string $abs, string $aside, callable $found ): bool {
		$left = self::TRIES;
		while ( $left-- > 0 && self::exists( $aside ) ) {
			if ( self::same_link( $abs, $aside ) ) {
				@unlink( $aside );
			} elseif ( ! self::exists( $abs ) ) {
				@rename( $aside, $abs );
			} elseif ( ! self::free( $abs, $found ) ) {
				break;
			}
		}
		return ! self::exists( $aside );
	}

	/** The switch is recorded: the mark goes, and the link that stood aside. */
	public static function settle( string $abs, string $aside, string $mark ): void {
		if ( is_link( $aside ) ) {
			@unlink( $aside );
		}
		@unlink( $abs . '/' . $mark ); // last: until then it tells what is in the place
	}

	/** Make the place $abs empty; false when nothing was there or it stays. */
	private static function free( string $abs, callable $found ): bool {
		if ( ! self::exists( $abs ) ) {
			return false;
		}
		if ( self::is_dir( $abs ) ) {
			self::remove_empty( $abs );
			if ( ! self::exists( $abs ) ) {
				return true;
			}
		}
		$n = 1;
		do {
			$name = $abs . self::FOUND . ( 1 === $n ? '' : '-' . $n );
			++$n;
		} while ( self::exists( $name ) );
		if ( ! @rename( $abs, $name ) ) {
			return false;
		}
		$found( $name );
		return true;
	}

	/** Remove the empty directories at and below $dir. */
	private static function remove_empty( string $dir ): void {
		$names = @scandir( $dir );
		foreach ( false === $names ? array() : $names as $n ) {
			if ( '.' !== $n && '..' !== $n && self::is_dir( $dir . '/' . $n ) ) {
				self::remove_empty( $dir . '/' . $n );
			}
		}
		@rmdir( $dir );
	}

	private static function same_link( string $a, string $b ): bool {
		return is_link( $a ) && is_link( $b ) && null !== Host::link_target( $a ) && Host::link_target( $a ) === Host::link_target( $b );
	}

	private static function is_dir( string $path ): bool {
		clearstatcache( true, $path );
		return ! is_link( $path ) && is_dir( $path );
	}

	private static function exists( string $path ): bool {
		clearstatcache( true, $path );
		return false !== @lstat( $path );
	}
}
