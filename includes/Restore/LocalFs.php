<?php
/**
 * The restore writer's file operations on the files area (PLAN §6.1 writer
 * rules): paths are area paths mapped through Roots, so nothing escapes the
 * site; no write goes through a symlink (every parent is lstat-ed; a
 * symlink or file where the snapshot has a directory is replaced by a real
 * directory; files and links are placed by rename, which replaces a link
 * rather than following it); excluded paths, the state directory and the
 * plugin's own directory are never written or deleted.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.WP.AlternativeFunctions -- the restore writes the site's own files with exact modes and mtimes as the PHP user (WP_Filesystem may write through FTP as another owner), and never follows links
// phpcs:disable WordPress.PHP.NoSilencedErrors -- file system calls report failures by return value; warnings would only reach the log
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use RuntimeException;
use KamraBackup\Backup\Roots;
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
	/** @var string[] area paths never written or deleted */
	private $keep;
	/** @var string[] the snapshot's excludes: never written or deleted, nor anything below them */
	private $excludes;
	/** @var callable|null (string $rel): bool, whether the restore gives the directory $rel its recorded mode in its last step */
	private $restored;

	/**
	 * @param string[] $guarded absolute paths (state directory, the plugin's directory)
	 * @param string[] $keep      area paths kept as they are (wp-config.php)
	 * @param string[] $excludes  the snapshot's excludes (M1), on top of today's
	 */
	public function __construct( Roots $roots, array $guarded, array $keep, array $excludes = array() ) {
		$this->excludes  = array_values( array_filter( array_map( 'strval', $excludes ) ) );
		$this->roots     = $roots;
		$this->protected = array_values( array_filter( array_map( 'strval', $guarded ) ) );
		$this->keep      = $keep;
	}

	public function abs( string $rel ): string {
		return $this->roots->abs( $rel );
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
		foreach ( array_merge( $this->roots->excludes(), $this->excludes ) as $e ) {
			if ( 0 === strpos( $rel, $e . '/' ) ) {
				return true;
			}
		}
		foreach ( $this->protected as $p ) {
			if ( StateDir::inside( $abs, $p ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a directory holds something untouchable below it (so it may
	 * not be replaced or removed whole).
	 */
	public function holds_untouchable( string $rel ): bool {
		$abs = $this->abs( $rel );
		foreach ( $this->protected as $p ) {
			if ( StateDir::inside( $p, $abs ) ) {
				return true;
			}
		}
		foreach ( array_merge( $this->roots->excludes(), $this->excludes ) as $e ) {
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
	 * Make every parent of $rel a real directory: a symlink or file in the
	 * way is replaced (never followed), an existing one opened (open). The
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
		if ( $this->untouchable( $rel ) ) {
			throw new RuntimeException( 'restore: ' . Paths::display_path( $rel ) . ' is protected' );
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
	 * Place a symlink at $rel (target verbatim).
	 *
	 * @throws RuntimeException When the link cannot be placed.
	 */
	public function link( string $rel, string $target ): void {
		$this->parents( $rel );
		$this->clear( $rel );
		$abs = $this->abs( $rel );
		if ( Wire::TYPE_SYMLINK === self::type_of( self::lstat( $abs ) ) && @readlink( $abs ) === $target ) {
			return;
		}
		$tmp = dirname( $abs ) . '/.kamra-restore-' . bin2hex( random_bytes( 6 ) );
		if ( ! @symlink( $target, $tmp ) || ! @rename( $tmp, $abs ) ) {
			@unlink( $tmp );
			throw new RuntimeException( 'restore: cannot create the link ' . Paths::display_path( $rel ) );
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
		if ( $this->untouchable( $rel ) ) {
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
		return Wire::TYPE_FILE === self::type_of( $st ) && $st['size'] === $size && hash_file( 'sha256', $abs ) === $sha;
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
