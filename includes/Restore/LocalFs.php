<?php
/**
 * The restore writer's file operations on the files area (PLAN §6.1 writer
 * rules): paths are area paths mapped through Roots, so nothing escapes the
 * site; no write goes through a symlink (every parent is lstat-ed; a file
 * where the snapshot has a directory is replaced by a real directory, and
 * so is a symlink, but only once the directory has all it gets: LinkedDirs;
 * files and links are placed by rename, which replaces a link rather than
 * following it); excluded paths, the state directory and the plugin's own
 * directory are never written or deleted.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.WP.AlternativeFunctions -- the restore writes the site's own files with exact modes and mtimes as the PHP user (WP_Filesystem may write through FTP as another owner), and never follows links
// phpcs:disable WordPress.PHP.NoSilencedErrors -- file system calls report failures by return value; warnings would only reach the log
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use RuntimeException;
use KamraBackup\Backup\Roots;
use KamraBackup\Job\Host;
use KamraBackup\State\StateDir;
use KamraBackup\Wire;
use KamraBackup\Wire\Paths;

/**
 * Safe file operations below the files area.
 */
final class LocalFs {

	/** @var Roots */
	private $roots;
	/** @var string[] absolute directories never touched */
	private $protected;
	/** @var string the plugin's file by the name under which WordPress knows it */
	private $plugin;
	/** @var string[] area paths never written or deleted */
	private $keep;
	/** @var string[] the snapshot's excludes: never written or deleted, nor anything below them */
	private $excludes;
	/** @var array<string,string> directories that are made elsewhere first: area path => absolute path */
	private $built = array();
	/** @var string[] absolute paths at and below which nothing is deleted */
	private $spared = array();
	/** @var array<string,string> what link_above() found: directory => link */
	private $links = array();
	/** @var callable|null (string $rel): bool, whether the restore gives the directory $rel its recorded mode in its last step */
	private $restored;

	/**
	 * @param string[] $guarded absolute paths (state directory, the plugin's directory)
	 * @param string[] $keep      area paths kept as they are (wp-config.php)
	 * @param string[] $excludes  the snapshot's excludes (M1), on top of today's
	 * @param string   $plugin    the plugin's file as WordPress names it: PHP names its directory with the links resolved
	 */
	public function __construct( Roots $roots, array $guarded, array $keep, array $excludes = array(), string $plugin = '' ) {
		$this->excludes  = array_values( array_filter( array_map( 'strval', $excludes ) ) );
		$this->roots     = $roots;
		$this->protected = array_values( array_filter( array_map( 'strval', $guarded ) ) );
		$this->keep      = $keep;
		$this->plugin    = $plugin;
	}

	public function abs( string $rel ): string {
		for ( $dir = $this->built ? $rel : ''; '' !== $dir; $dir = self::parent( $dir ) ) {
			if ( isset( $this->built[ $dir ] ) ) {
				return $this->built[ $dir ] . substr( $rel, strlen( $dir ) );
			}
		}
		return $this->roots->abs( $rel );
	}

	/** The area path of the directory that $rel is in ('' for the root). */
	private static function parent( string $rel ): string {
		return substr( $rel, 0, (int) strrpos( $rel, '/' ) );
	}

	/**
	 * Make these directories elsewhere for now: all that is asked for and
	 * done at and below one of them is there (LinkedDirs::unfinished).
	 *
	 * @param array<string,string> $dirs area path => absolute path
	 */
	public function build_at( array $dirs ): void {
		$this->built = $dirs;
	}

	/**
	 * Delete nothing at and below these paths, although the snapshot lacks
	 * it (LinkedDirs::targets).
	 *
	 * @param string[] $paths absolute, resolved
	 */
	public function spare( array $paths ): void {
		$this->spared = $paths;
	}

	/** Whether what is at $rel is spared (a link to such a path is not). */
	public function spared( string $rel ): bool {
		if ( ! $this->spared || is_link( $this->abs( $rel ) ) ) {
			return false;
		}
		foreach ( $this->spared as $p ) {
			if ( StateDir::inside( $this->abs( $rel ), $p ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The first directory on the way to $rel that is a symlink on the site,
	 * or ''. The area root and the extra roots (followed by design, Roots)
	 * do not count.
	 */
	public function link_above( string $rel ): string {
		$dir = self::parent( $rel );
		if ( '' === $dir ) {
			return '';
		}
		if ( ! isset( $this->links[ $dir ] ) ) {
			$link = $this->link_above( $dir );
			if ( count( $this->links ) >= 10000 ) {
				$this->links = array();
			}
			$this->links[ $dir ] = '' === $link && $this->is_link( $dir ) ? $dir : $link;
		}
		return $this->links[ $dir ];
	}

	/** The directory $rel is a link now, which it was not when the plan was made. */
	public static function became_link( string $rel ): RuntimeException {
		return new RuntimeException( 'restore: ' . Paths::display_path( $rel ) . ' has become a symbolic link since the restore began' );
	}

	/** Whether $rel is a symlink on the site (no extra root). */
	public function is_link( string $rel ): bool {
		return ! $this->roots->is_extra( $rel ) && Wire::TYPE_SYMLINK === self::type_of( self::lstat( $this->abs( $rel ) ) );
	}

	/**
	 * The state directory, or the plugin's own, when it is behind the link
	 * $rel, else '': at its target, or reached through it by the name it is known by
	 * (behind a second link, too). A target that contains the link is no way
	 * to them: they have one without it, unless WordPress goes through the
	 * link (GitLab #1288).
	 */
	public function own_behind( string $rel ): string {
		$link = $this->abs( $rel );
		$ways = ! StateDir::inside( dirname( $link ), $link );
		$at   = realpath( dirname( $link ) ) . '/' . basename( $link );
		foreach ( array_filter( array_merge( $this->protected, array( $this->plugin ) ) ) as $p ) {
			if ( $ways && StateDir::inside( $p, $link ) ) {
				return $p;
			}
			$dir = $p;
			do {
				$name = $dir;
				$dir  = dirname( $name );
				if ( is_link( $name ) && realpath( $dir ) . '/' . basename( $name ) === $at ) {
					return $p;
				}
			} while ( $dir !== $name );
		}
		return '';
	}

	/**
	 * The area paths left alone, today's excludes and the snapshot's.
	 *
	 * @return string[]
	 */
	public function excludes(): array {
		return array_merge( $this->roots->excludes(), $this->excludes );
	}

	/**
	 * The site's roots the writer resolves paths in (resolved once).
	 */
	public function roots(): Roots {
		return $this->roots;
	}

	/**
	 * Whether the restore leaves $rel alone: excluded, kept, or inside the
	 * state directory or the plugin's directory (or one of them is inside it,
	 * for a directory).
	 */
	public function untouchable( string $rel ): bool {
		$abs = $this->abs( $rel );
		if ( in_array( $rel, $this->excludes, true ) ) {
			return true;
		}
		if ( in_array( $rel, $this->keep, true ) || $this->roots->is_excluded( $rel, $abs ) ) {
			return true;
		}
		foreach ( $this->excludes() as $e ) {
			if ( 0 === strpos( $rel, $e . '/' ) ) {
				return true;
			}
		}
		$real = self::resolved( $abs );
		foreach ( $this->protected as $p ) {
			if ( StateDir::inside( $real, $p ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * $abs with the links on its way resolved, also when there is nothing
	 * there yet: a file that only the snapshot's Kamra Backup has must not
	 * count as outside of the plugin's directory because that, or the site,
	 * is reached through a link (GitLab #122).
	 */
	public static function resolved( string $abs ): string {
		$rest = '';
		$path = $abs;
		while ( '' !== $path ) {
			$real = @realpath( $path );
			if ( false !== $real ) {
				return $real . $rest;
			}
			$cut  = (int) strrpos( $path, '/' ); // not basename(), which drops bytes in some locales
			$rest = substr( $path, $cut ) . $rest;
			$path = substr( $path, 0, $cut );
		}
		return $abs;
	}

	/**
	 * Whether a directory holds something untouchable below it (so it may
	 * not be replaced or removed whole). What a link points to is not below
	 * it: it stays when the link goes.
	 */
	public function holds_untouchable( string $rel ): bool {
		$abs = $this->abs( $rel );
		foreach ( is_link( $abs ) ? array() : array_merge( $this->protected, $this->spared ) as $p ) {
			if ( StateDir::inside( $p, $abs ) ) {
				return true;
			}
		}
		foreach ( $this->excludes() as $e ) {
			if ( $e === $rel || 0 === strpos( $e, $rel . '/' ) ) {
				return true;
			}
		}
		foreach ( $this->keep as $k ) {
			if ( 0 === strpos( $k, $rel . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Let open() give a directory its owner's rwx when $restored( $rel )
	 * says that the restore sets the directory's recorded mode after
	 * everything below it (FileSwapPhase's last step). Without it no
	 * existing directory is opened.
	 *
	 * @param callable $restored (string $rel): bool
	 */
	public function opens_restored_dirs( callable $restored ): void {
		$this->restored = $restored;
	}

	/**
	 * Give the existing directory $rel its owner's rwx when its mode lacks
	 * them (such as 0555), so that the restore can write into it, delete
	 * below it or move it aside (moving a directory to another parent
	 * needs write permission on it, as its ".." changes); GitLab #814. Only
	 * a directory that the restore gives its recorded mode in its last step
	 * (opens_restored_dirs) is opened, never an untouchable one, a link
	 * (chmod would follow it), the area root or an extra root (Roots).
	 */
	public function open( string $rel ): void {
		if ( $this->opens( $rel ) ) {
			$abs = $this->abs( $rel );
			$st  = self::lstat( $abs );
			@chmod( $abs, ( (int) $st['mode'] & 0777 ) | 0700 );
		}
	}

	/**
	 * Whether open( $rel ) would change the directory's mode.
	 */
	public function opens( string $rel ): bool {
		if ( null === $this->restored || '' === $rel || $this->roots->is_extra( $rel ) ) {
			return false;
		}
		$st = self::lstat( $this->abs( $rel ) );
		if ( Wire::TYPE_DIR !== self::type_of( $st ) || 0700 === ( $st['mode'] & 0700 ) ) {
			return false;
		}
		return ! $this->untouchable( $rel ) && call_user_func( $this->restored, $rel );
	}

	/**
	 * lstat without warnings; null when the entry is missing.
	 *
	 * @return array<string,int>|null
	 */
	public static function lstat( string $abs ): ?array {
		clearstatcache( true, $abs );
		$st = @lstat( $abs );
		return false === $st ? null : $st;
	}

	public static function type_of( ?array $st ): string {
		if ( null === $st ) {
			return '';
		}
		switch ( $st['mode'] & 0170000 ) {
			case 0040000:
				return Wire::TYPE_DIR;
			case 0100000:
				return Wire::TYPE_FILE;
			case 0120000:
				return Wire::TYPE_SYMLINK;
		}
		return '?';
	}

	/**
	 * Make every parent of $rel a real directory: a file in the way is
	 * replaced, a symlink never followed (dir), an existing one opened (open). The
	 * area root and the extra roots (followed by design, Roots) are not
	 * checked.
	 *
	 * @throws RuntimeException When a parent cannot be made a directory.
	 */
	public function parents( string $rel ): void {
		$parts = explode( '/', $rel );
		array_pop( $parts );
		$cur = '';
		foreach ( $parts as $p ) {
			$cur = '' === $cur ? $p : $cur . '/' . $p;
			if ( $this->roots->is_extra( $cur ) ) {
				continue;
			}
			$this->dir( $cur, 0755 );
		}
	}

	/**
	 * Make $rel a real directory (its parents too). A new one is open to
	 * the owner (rwx) whatever its recorded mode, so that its children can
	 * be written; the recorded mode is set after them (FileSwapPhase's last
	 * step; GitLab #782). An existing one is opened (open, GitLab #814).
	 * A symlink stays: an empty directory in its place would hide all that
	 * is behind it (GitLab #1273). Those the plan found are made elsewhere
	 * (build_at).
	 *
	 * @throws RuntimeException When it cannot be made a directory.
	 */
	public function dir( string $rel, int $mode ): void {
		$abs = $this->abs( $rel );
		$st  = self::lstat( $abs );
		$t   = self::type_of( $st );
		if ( Wire::TYPE_DIR === $t ) {
			$this->open( $rel );
			return;
		}
		if ( $this->roots->is_extra( $rel ) && is_dir( $abs ) ) {
			return; // a content directory that is a link, followed by design
		}
		if ( $this->untouchable( $rel ) ) {
			throw new RuntimeException( 'restore: ' . Paths::display_path( $rel ) . ' is protected' );
		}
		if ( Wire::TYPE_SYMLINK === $t ) {
			throw self::became_link( $rel );
		}
		if ( '' !== $t && ! @unlink( $abs ) ) {
			throw new RuntimeException( 'restore: cannot replace ' . Paths::display_path( $rel ) . ' with a directory' );
		}
		$old = umask( 0 );
		$ok  = @mkdir( $abs, self::fill_mode( $mode ) );
		umask( $old );
		if ( ! $ok && ! is_dir( $abs ) ) {
			throw new RuntimeException( 'restore: cannot create ' . Paths::display_path( $rel ) );
		}
	}

	/**
	 * Remove whatever is at $rel so a file or link can take its place: a
	 * directory is removed with everything below it, except what is
	 * untouchable (then it fails).
	 *
	 * @throws RuntimeException When the entry cannot be cleared.
	 */
	public function clear( string $rel ): void {
		$abs = $this->abs( $rel );
		if ( Wire::TYPE_DIR !== self::type_of( self::lstat( $abs ) ) ) {
			return;
		}
		if ( ! $this->remove_tree( $rel ) ) {
			throw new RuntimeException( 'restore: ' . Paths::display_path( $rel ) . ' holds protected entries and cannot be replaced' );
		}
	}

	/**
	 * Place a downloaded file at $rel: rename when $src is on the same file
	 * system, else copy next to the target and rename. The rename replaces
	 * a file or link at the target, never following it.
	 *
	 * @throws RuntimeException When the file cannot be placed.
	 */
	public function place( string $src, string $rel, int $mode, int $mtime ): void {
		$this->parents( $rel );
		$this->clear( $rel );
		$abs = $this->abs( $rel );
		if ( ! @rename( $src, $abs ) ) {
			$tmp = dirname( $abs ) . '/.kamra-restore-' . bin2hex( random_bytes( 6 ) );
			if ( ! @copy( $src, $tmp ) || ! @rename( $tmp, $abs ) ) {
				@unlink( $tmp );
				throw new RuntimeException( 'restore: cannot write ' . Paths::display_path( $rel ) );
			}
			@unlink( $src );
		}
		$this->meta( $rel, $mode, $mtime );
	}

	/**
	 * Place a symlink at $rel (target verbatim); a directory in its place
	 * goes once the link is made.
	 *
	 * @throws RuntimeException When the link cannot be placed.
	 */
	public function link( string $rel, string $target ): void {
		$this->parents( $rel );
		$abs = $this->abs( $rel );
		if ( Wire::TYPE_SYMLINK === self::type_of( self::lstat( $abs ) ) && Host::link_target( $abs ) === $target ) {
			return;
		}
		$tmp = dirname( $abs ) . '/.kamra-restore-' . bin2hex( random_bytes( 6 ) );
		try {
			$made = Host::link( $target, $tmp );
			if ( $made ) {
				$this->clear( $rel );
			}
			if ( ! $made || ! @rename( $tmp, $abs ) ) {
				throw new RuntimeException( 'restore: cannot create the link ' . Paths::display_path( $rel ) );
			}
		} finally {
			@unlink( $tmp ); // gone when it is in its place
		}
	}

	/**
	 * Set mode and mtime of a file or directory (not of a symlink: PHP
	 * would follow it).
	 */
	public function meta( string $rel, int $mode, int $mtime ): void {
		$abs = $this->abs( $rel );
		$t   = self::type_of( self::lstat( $abs ) );
		if ( Wire::TYPE_FILE !== $t && Wire::TYPE_DIR !== $t ) {
			return;
		}
		if ( $mode > 0 ) {
			@chmod( $abs, self::file_mode( $mode ) );
		}
		@touch( $abs, $mtime );
	}

	/**
	 * Delete $rel (a directory with everything below it that is not
	 * untouchable). Returns whether it is gone. A directory is given its
	 * owner's rwx while its entries are deleted, its mode put back when it
	 * cannot be removed (GitLab #814); its parent, a directory of the
	 * snapshot, was opened when its item was applied (dir, before any
	 * deletion) or by parents().
	 */
	public function remove_tree( string $rel ): bool {
		if ( $this->untouchable( $rel ) || $this->spared( $rel ) ) {
			return false;
		}
		$abs = $this->abs( $rel );
		$st  = self::lstat( $abs );
		$t   = self::type_of( $st );
		if ( '' === $t ) {
			return true;
		}
		if ( Wire::TYPE_DIR !== $t ) {
			return @unlink( $abs );
		}
		$perm = $st['mode'] & 0777;
		if ( 0700 !== ( $perm & 0700 ) ) {
			@chmod( $abs, $perm | 0700 );
		}
		$names = @scandir( $abs );
		$all   = false !== $names;
		foreach ( false === $names ? array() : $names as $n ) {
			if ( '.' !== $n && '..' !== $n ) {
				$all = $this->remove_tree( $rel . '/' . $n ) && $all;
			}
		}
		if ( $all && @rmdir( $abs ) ) {
			return true;
		}
		if ( 0700 !== ( $perm & 0700 ) ) {
			@chmod( $abs, $perm ); // not removed (something untouchable is below it): its own mode again
		}
		return false;
	}

	/**
	 * Whether the file at $rel has $size bytes and the sha256 $sha.
	 */
	public function same_content( string $rel, int $size, string $sha ): bool {
		$abs = $this->abs( $rel );
		$st  = self::lstat( $abs );
		return Wire::TYPE_FILE === self::type_of( $st ) && $st['size'] === $size && @hash_file( 'sha256', $abs ) === $sha;
	}

	/**
	 * The mode a directory has while the restore fills it: its recorded
	 * permission bits (0755 when none are recorded), open to the owner
	 * (rwx) so that its children can be written and it can be moved; its
	 * recorded mode is set after them (FileSwapPhase's last step, meta;
	 * GitLab #782).
	 */
	public static function fill_mode( int $mode ): int {
		return self::perm( $mode, 0755 ) | 0700;
	}

	/**
	 * The mode a file or directory gets from its recorded mode (meta): its
	 * permission bits, 0644 when none are recorded.
	 */
	public static function file_mode( int $mode ): int {
		return self::perm( $mode, 0644 );
	}

	/**
	 * Permission bits only (setuid, setgid and sticky are not restored); 0
	 * gives the default.
	 */
	private static function perm( int $mode, int $fallback ): int {
		$p = $mode & 0777;
		return 0 === $p ? $fallback : $p;
	}
}
