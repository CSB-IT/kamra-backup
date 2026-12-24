<?php
/**
 * The compatibility listing of a restore onto a fresh WordPress (WP 2.2):
 * the "Requires PHP" and "Requires at least" headers of the snapshot's
 * plugins and themes, read from the snapshot itself, before anything is
 * written.
 *
 * Read like WordPress does (Compat::headers): a plugin is a PHP file
 * directly in the plugins directory, or the first PHP file (listing order)
 * directly in a plugin's directory that has a "Plugin Name" header; a
 * theme is a directory with a style.css; readme.txt beside them gives the
 * values the main header leaves empty (WordPress's own precedence). Only
 * the first 8 KiB of a file are read: from the site when the plan found it
 * there unchanged, else from the service (restore/file, signed).
 *
 * The scan walks the plan's items below <content>/plugins/ and
 * <content>/themes/ in batches (cursor: kind, last item id) and keeps its
 * findings in the job's run block ('ext').
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use KamraBackup\Job\Context;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\Job;
use KamraBackup\Store\RestoreState as RS;
use KamraBackup\Wire;

/**
 * Plugin and theme requirements of a snapshot.
 */
final class Extensions {

	/** Items examined per batch. */
	const BATCH = 500;
	/** PHP files read per plugin directory before giving up on a header. */
	const MAX_PHP_PER_PLUGIN = 12;
	/** Plugins and themes recorded at most. */
	const MAX_EXTENSIONS = 500;

	/** @var Context */
	private $ctx;

	public function __construct( Context $ctx ) {
		$this->ctx = $ctx;
	}

	/**
	 * Scan until done (true) or the deadline.
	 */
	public function step( Job $job, LocalFs $fs, Deadline $deadline ): bool {
		$content = Setup::content_rel( $fs->roots() );
		$ext     = (array) $job->run( 'ext', array() );
		while ( ! $deadline->expired() ) {
			$kind = (string) $job->cursor( 'ext_kind', 'plugins' );
			if ( 'done' === $kind ) {
				return true;
			}
			$prefix = $content . '/' . $kind . '/';
			$items  = $this->ctx->restore()->files_below( $prefix, (int) $job->cursor( 'ext_after', 0 ), self::BATCH );
			$cut    = false;
			foreach ( $items as $i => $it ) {
				$job->set_cursor( 'ext_after', $it['id'] );
				$job->work(); // progress the service sees (its no-progress limit)
				$this->consider( $job, $fs, $ext, $kind, substr( $it['path'], strlen( $prefix ) ), $it );
				if ( $deadline->expired() && $i < count( $items ) - 1 ) {
					$cut = true;
					break;
				}
			}
			if ( ! $cut && count( $items ) < self::BATCH ) {
				$job->set_cursor( 'ext_kind', 'plugins' === $kind ? 'themes' : 'done' );
				$job->set_cursor( 'ext_after', 0 );
			}
			$job->set_run( 'ext', $ext );
			$this->ctx->checkpoint( $job );
		}
		return false;
	}

	/**
	 * Look at one file below the plugins or themes directory.
	 *
	 * @param array<string,array<string,mixed>> $ext
	 * @param array<string,mixed>               $it
	 */
	private function consider( Job $job, LocalFs $fs, array &$ext, string $kind, string $rest, array $it ): void {
		$parts = explode( '/', $rest );
		if ( count( $parts ) > 2 || count( $ext ) >= self::MAX_EXTENSIONS ) {
			return;
		}
		if ( 'plugins' === $kind ) {
			if ( 1 === count( $parts ) ) {
				if ( '.php' === strtolower( substr( $rest, -4 ) ) ) {
					$h = Compat::headers( $this->head( $job, $fs, $it ), 'Plugin Name' );
					if ( '' !== $h['name'] ) {
						$this->put( $ext, 'plugin', substr( $rest, 0, -4 ), $rest, $h, false );
					}
				}
				return;
			}
			list( $slug, $file ) = $parts;
			$key                 = 'plugin:' . $slug;
			if ( 'readme.txt' === strtolower( $file ) ) {
				$this->put( $ext, 'plugin', $slug, '', Compat::headers( $this->head( $job, $fs, $it ), 'Plugin Name' ), true );
				return;
			}
			if ( '.php' !== strtolower( substr( $file, -4 ) ) || ( isset( $ext[ $key ] ) && '' !== $ext[ $key ]['file'] ) ) {
				return;
			}
			$e = self::record( $ext, 'plugin', $slug );
			if ( $e['tries'] >= self::MAX_PHP_PER_PLUGIN ) {
				return;
			}
			++$e['tries'];
			$ext[ $key ] = $e;
			$h           = Compat::headers( $this->head( $job, $fs, $it ), 'Plugin Name' );
			if ( '' !== $h['name'] ) {
				$this->put( $ext, 'plugin', $slug, $slug . '/' . $file, $h, false );
			}
			return;
		}
		if ( 2 !== count( $parts ) ) {
			return;
		}
		list( $slug, $file ) = $parts;
		$lower               = strtolower( $file );
		if ( 'style.css' === $lower ) {
			$this->put( $ext, 'theme', $slug, $slug, Compat::headers( $this->head( $job, $fs, $it ), 'Theme Name' ), false );
		} elseif ( 'readme.txt' === $lower ) {
			$this->put( $ext, 'theme', $slug, '', Compat::headers( $this->head( $job, $fs, $it ), 'Theme Name' ), true );
		}
	}

	/**
	 * Merge what a header or readme says into the extension's record: the
	 * main header's values win, readme.txt fills the empty ones.
	 *
	 * @param array<string,array<string,mixed>>                                         $ext
	 * @param array{name:string,version:string,requires_php:string,requires_wp:string} $h
	 */
	private function put( array &$ext, string $type, string $slug, string $file, array $h, bool $readme ): void {
		$e = self::record( $ext, $type, $slug );
		if ( $readme ) {
			$e['readme_php'] = $h['requires_php'];
			$e['readme_wp']  = $h['requires_wp'];
		} else {
			$e['file']    = $file;
			$e['name']    = $h['name'];
			$e['version'] = $h['version'];
			$e['php']     = $h['requires_php'];
			$e['wp']      = $h['requires_wp'];
		}
		$ext[ $type . ':' . $slug ] = $e;
	}

	/**
	 * An extension's record in $ext, a new one when it has none: what its
	 * header and readme.txt say, and how many of a plugin directory's PHP
	 * files were read for its header ("tries", at most MAX_PHP_PER_PLUGIN).
	 *
	 * @param array<string,array<string,mixed>> $ext
	 * @return array<string,mixed>
	 */
	private static function record( array $ext, string $type, string $slug ): array {
		$key = $type . ':' . $slug;
		return ( isset( $ext[ $key ] ) ? $ext[ $key ] : array() ) + array(
			'type'       => $type,
			'slug'       => $slug,
			'file'       => '',
			'name'       => '',
			'version'    => '',
			'php'        => '',
			'wp'         => '',
			'readme_php' => '',
			'readme_wp'  => '',
			'tries'      => 0,
		);
	}

	/**
	 * The first Compat::HEAD_BYTES of a snapshot file: from the site when
	 * the plan found it unchanged there, else from the service.
	 *
	 * @param array<string,mixed> $it
	 */
	private function head( Job $job, LocalFs $fs, array $it ): string {
		$len = min( (int) $it['size'], Compat::HEAD_BYTES );
		if ( $len <= 0 ) {
			return '';
		}
		if ( RS::SAME === $it['action'] || RS::META === $it['action'] ) {
			$abs = $fs->abs( $it['path'] );
			$st  = LocalFs::lstat( $abs );
			if ( Wire::TYPE_FILE === LocalFs::type_of( $st ) ) {
				$data = @file_get_contents( $abs, false, null, 0, $len ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file's first bytes
				if ( false !== $data ) {
					return $data;
				}
			}
		}
		$job->count( 'restore_compat_reads' );
		return $this->ctx->client()->restore_chunk( Wire::AREA_FILES, $it['path'], $job->id(), 0, $len );
	}

	/**
	 * The compatibility listing: the snapshot's core against this PHP, and
	 * each plugin and theme against this PHP and the WordPress it would
	 * run on in each core mode.
	 *
	 * @return array{php:string,wp_current:string,snap_wp:string,snap_php:string,core_problem:string,current_problem:string,recommended:string,extensions:array<int,array<string,mixed>>}
	 */
	public static function report( Job $job, SnapshotFacts $snap, string $php, string $wp_current ): array {
		$active = array_flip( $snap->active_plugins );
		$theme  = $snap->theme;
		$list   = array();
		foreach ( (array) $job->run( 'ext', array() ) as $e ) {
			if ( '' === $e['file'] ) {
				continue; // a readme.txt without a plugin or theme
			}
			$req_php = '' !== $e['php'] ? $e['php'] : $e['readme_php'];
			$req_wp  = '' !== $e['wp'] ? $e['wp'] : $e['readme_wp'];
			$list[]  = array(
				'type'          => $e['type'],
				'slug'          => $e['slug'],
				'file'          => $e['file'],
				'name'          => '' !== $e['name'] ? $e['name'] : $e['slug'],
				'version'       => $e['version'],
				'active'        => 'theme' === $e['type'] ? $e['slug'] === $theme : isset( $active[ $e['slug'] ] ),
				'requires_php'  => $req_php,
				'requires_wp'   => $req_wp,
				'problem_exact' => Compat::extension_problem( $req_php, $req_wp, $php, $snap->wp_version ),
				'problem_keep'  => Compat::extension_problem( $req_php, $req_wp, $php, $wp_current ),
			);
		}
		usort(
			$list,
			static function ( $a, $b ) {
				return array( $b['active'], $a['type'], $a['slug'] ) <=> array( $a['active'], $b['type'], $b['slug'] );
			}
		);
		$core = '' === $snap->wp_version ? '' : Compat::problem( $snap->wp_version, $php );
		return array(
			'php'             => $php,
			'wp_current'      => $wp_current,
			'snap_wp'         => $snap->wp_version,
			'snap_php'        => $snap->php_version,
			'core_problem'    => $core,
			'current_problem' => Compat::problem( $wp_current, $php ),
			'recommended'     => '' === $core ? Fresh::EXACT : Fresh::KEEP,
			'extensions'      => $list,
		);
	}
}
