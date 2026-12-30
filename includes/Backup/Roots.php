<?php
/**
 * Maps the files area to the file system (REVIEW-PHASE0 §2 M5). The area's
 * root is ABSPATH; two things WordPress uses from elsewhere are mapped in
 * as extra root entries:
 *  - wp-config.php one level above ABSPATH (WordPress loads it when ABSPATH
 *    has none) appears as "wp-config.php";
 *  - a WP_CONTENT_DIR outside ABSPATH (Bedrock) appears as "wp-content", or
 *    "wp-content-external" when ABSPATH has its own wp-content.
 * Anything else outside both (a plugins or uploads directory elsewhere) is
 * reported as left out. The layout goes into wpkamra.json.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Backup;

use KamraBackup\State\StateDir;
use KamraBackup\Wire\Paths;

/**
 * Files-area roots.
 */
final class Roots {

	/** The name of a content directory outside ABSPATH when ABSPATH has a wp-content of its own. */
	const EXTERNAL = 'wp-content-external';

	/** @var string */
	private $abspath;
	/** @var array<string,array{abs:string,dir:bool}> extra root entries */
	private $extra = array();
	/** @var array<string,bool> excluded area paths */
	private $excludes = array();
	/** @var array<string,bool> excluded absolute paths */
	private $excluded_abs = array();
	/** @var array<string,string> */
	private $layout = array();
	/** @var array<string,string> label => absolute path */
	private $left_out = array();

	/**
	 * @param string[] $excludes area-relative paths
	 */
	public static function from_env( Environment $env, array $excludes ): self {
		$r          = new self();
		$r->abspath = rtrim( $env->abspath(), '/' );
		foreach ( $excludes as $e ) {
			$r->excludes[ trim( $e, '/' ) ] = true;
		}
		$r->excluded_abs[ rtrim( $env->state_dir(), '/' ) ] = true;
		$r->layout['abspath']                               = '';

		$above = $env->wp_config_above();
		if ( null !== $above && ! file_exists( $r->abspath . '/wp-config.php' ) && is_file( $above ) ) {
			$r->extra['wp-config.php'] = array(
				'abs' => $above,
				'dir' => false,
			);
			$r->layout['wp_config']    = 'wp-config.php';
			$r->layout['wp_config_at'] = 'above_abspath';
		}

		$content = rtrim( $env->content_dir(), '/' );
		if ( StateDir::inside( $content, $r->abspath ) ) {
			$r->layout['content_dir'] = $r->rel_of( $content );
		} else {
			$name = self::outside_name( $r->abspath );
			if ( file_exists( $r->abspath . '/' . $name ) || ! is_dir( $content ) ) {
				$r->left_out['content_dir'] = $content;
			} else {
				$r->extra[ $name ]           = array(
					'abs' => $content,
					'dir' => true,
				);
				$r->layout['content_dir']    = $name;
				$r->layout['content_dir_at'] = 'outside_abspath';
			}
		}
		foreach ( $env->other_dirs() as $label => $dir ) {
			if ( '' !== $dir && is_dir( $dir ) && null === $r->area_path( $dir ) ) {
				$r->left_out[ $label ] = $dir;
			}
		}
		return $r;
	}

	/**
	 * The area path of the content directory $content, both without a
	 * trailing slash: what layout() calls content_dir.
	 */
	public static function content_name( string $abspath, string $content ): string {
		$r          = new self();
		$r->abspath = $abspath;
		$rel        = StateDir::inside( $content, $abspath ) ? $r->rel_of( $content ) : self::outside_name( $abspath );
		return '' === $rel ? 'wp-content' : $rel;
	}

	private static function outside_name( string $abspath ): string {
		return file_exists( $abspath . '/wp-content' ) ? self::EXTERNAL : 'wp-content';
	}

	/**
	 * Absolute path of an area path.
	 */
	public function abs( string $rel ): string {
		if ( '' === $rel ) {
			return $this->abspath;
		}
		$slash = strpos( $rel, '/' );
		$first = false === $slash ? $rel : substr( $rel, 0, $slash );
		if ( isset( $this->extra[ $first ] ) ) {
			return $this->extra[ $first ]['abs'] . ( false === $slash ? '' : substr( $rel, $slash ) );
		}
		return $this->abspath . '/' . $rel;
	}

	/**
	 * Names of the extra root entries (they shadow nothing: a name present
	 * in ABSPATH is never used for one).
	 *
	 * @return string[]
	 */
	public function extra_names(): array {
		return array_keys( $this->extra );
	}

	/**
	 * Whether $rel is an extra root entry (followed, not lstat-ed).
	 */
	public function is_extra( string $rel ): bool {
		return isset( $this->extra[ $rel ] );
	}

	/**
	 * Whether a listing failure of $rel must abort the run (M3): the area
	 * root and the extra root directories, where a failure would look like
	 * everything below was deleted.
	 */
	public function is_root( string $rel ): bool {
		return '' === $rel || ( isset( $this->extra[ $rel ] ) && $this->extra[ $rel ]['dir'] );
	}

	/**
	 * Configured excludes and the state directory (also any other wpKamra
	 * state directory found by its name and marker, should the configured
	 * path be spelled differently from the scanned one).
	 */
	public function is_excluded( string $rel, string $abs ): bool {
		if ( isset( $this->excludes[ $rel ] ) || isset( $this->excluded_abs[ $abs ] ) ) {
			return true;
		}
		return 1 === preg_match( '/^kamra-backup-[0-9a-f]{32}$/D', basename( $rel ) ) && is_file( $abs . '/' . StateDir::MARKER );
	}

	/**
	 * The configured excludes (area paths).
	 *
	 * @return string[]
	 */
	public function excludes(): array {
		return array_map( 'strval', array_keys( $this->excludes ) );
	}

	/**
	 * @return array<string,string>
	 */
	public function layout(): array {
		return $this->layout;
	}

	/**
	 * @return array<string,string> label => absolute path
	 */
	public function left_out(): array {
		return $this->left_out;
	}

	/**
	 * Whether an absolute path (symlinks resolved) is backed up as part of
	 * the files area.
	 */
	public function covers( string $abs ): bool {
		$real = @realpath( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return false !== $real && null !== $this->area_path( $real );
	}

	/**
	 * The area path of an absolute path, or null when it is outside.
	 */
	private function area_path( string $abs ): ?string {
		$abs = rtrim( $abs, '/' );
		if ( StateDir::inside( $abs, $this->abspath ) ) {
			return $this->rel_of( $abs );
		}
		foreach ( $this->extra as $name => $e ) {
			if ( $e['dir'] && StateDir::inside( $abs, $e['abs'] ) ) {
				$real = @realpath( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				$base = @realpath( $e['abs'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				return ltrim( $name . substr( false === $real ? $abs : $real, strlen( false === $base ? $e['abs'] : $base ) ), '/' );
			}
		}
		return null;
	}

	private function rel_of( string $abs ): string {
		$real = @realpath( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$base = @realpath( $this->abspath ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$real = false === $real ? $abs : $real;
		$base = false === $base ? $this->abspath : $base;
		$rel  = trim( (string) substr( $real, strlen( rtrim( $base, '/' ) ) ), '/' );
		return Paths::validate_rel( $rel ) ? $rel : '';
	}
}
