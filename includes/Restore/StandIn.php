<?php
/**
 * The stand-in for WordPress's wp-settings.php while a restore switches
 * WordPress core (GitLab #1180).
 *
 * While wp-includes is of one version and the root files of the other,
 * WordPress may not start, .maintenance or not (#1171). A PHP process
 * killed at that moment left a site that no tick could reach, so nobody
 * finished the restore. Every way into WordPress (index.php, wp-login.php,
 * wp-cron.php, xmlrpc.php, wp-admin through wp-load.php and wp-config.php,
 * the latter also from one level above the root; checked in 5.3 to 7.2)
 * loads wp-settings.php before any other file of wp-includes. So the core
 * step (FileSwapPhase::core) puts a small file of this plugin there first
 * and the real one last. A request in between gets a 503, and when no
 * process switches any more, it finishes the switch itself (SwitchRequest,
 * includes/core-switch.php).
 *
 * The file is made of constant text and two paths; it does nothing when
 * called directly. It carries the state directory's name, which is private:
 * mode 0600, as it is read by the PHP user alone, who wrote it. The site's
 * own wp-settings.php is kept in the state directory, not in its temp
 * directory (which a failing job empties), with a record of what the
 * WordPress of the tick knew about the site (RecordedEnv).
 *
 * WordPress-free.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.WP.AlternativeFunctions -- see LocalFs
// phpcs:disable WordPress.PHP.NoSilencedErrors -- failures are reported by return value

use RuntimeException;
use KamraBackup\Backup\Environment;
use KamraBackup\State\StateDir;
use KamraBackup\Wire;
use KamraBackup\Wire\Json;

/**
 * Placing and removing the stand-in.
 */
final class StandIn {

	/** The file it stands in for (an area path). */
	const FILE = 'wp-settings.php';
	/** What it runs, below the plugin's directory. */
	const ENTRY = 'includes/core-switch.php';
	/** State files: the site's own wp-settings.php, and the record. */
	const KEPT   = 'core-switch.settings';
	const RECORD = 'core-switch.json';

	/** @var string the site's root */
	private $root;
	/** @var string */
	private $state;

	public function __construct( string $root, string $state_dir ) {
		$this->root  = rtrim( $root, '/' );
		$this->state = rtrim( $state_dir, '/' );
	}

	public function file(): string {
		return $this->root . '/' . self::FILE;
	}

	/**
	 * Whether the stand-in is in place now.
	 */
	public function placed(): bool {
		clearstatcache( true, $this->file() );
		return Compat::is_stand_in( $this->file() );
	}

	/**
	 * Put the stand-in in place, after keeping the site's own file and the
	 * record. False when that is not possible or not safe; nothing of the
	 * site has changed then, and the core step goes on without it:
	 *  - wp-settings.php is missing or a link (a core shared by sites);
	 *  - a file cannot be written (a read-only root);
	 *  - PHP would keep running the cached stand-in after it is gone:
	 *    opcache.validate_timestamps is off and opcache.restrict_api keeps
	 *    this plugin from dropping it.
	 *
	 * @param string[] $excludes the site's configured excludes
	 */
	public function place( Environment $env, array $excludes ): bool {
		$abs   = $this->file();
		$st    = LocalFs::lstat( $abs );
		$entry = rtrim( $env->plugin_dir(), '/' ) . '/' . self::ENTRY;
		if ( Wire::TYPE_FILE !== LocalFs::type_of( $st ) || ! is_file( $entry ) || ! Opcache::can_replace() ) {
			return false;
		}
		$own = @file_get_contents( $abs );
		if ( false === $own || strlen( $own ) !== $st['size'] ) {
			return false;
		}
		try {
			StateDir::write_private( $this->state . '/' . self::KEPT, $own );
			if ( @file_get_contents( $this->state . '/' . self::KEPT ) !== $own ) {
				throw new RuntimeException( 'not kept whole' ); // a full disk
			}
			StateDir::write_private(
				$this->state . '/' . self::RECORD,
				Json::encode(
					array(
						'mode'     => $st['mode'] & 07777,
						'mtime'    => $st['mtime'],
						'excludes' => $excludes,
						'env'      => RecordedEnv::record( $env ),
					)
				)
			);
			$this->write( self::text( $entry, $this->state ), 0600 );
		} catch ( \Throwable $e ) {
			unset( $e ); // the switch goes on without it
		}
		if ( $this->placed() ) {
			return true;
		}
		$this->forget();
		return false;
	}

	/**
	 * Put the site's own wp-settings.php back, with its mode and mtime.
	 *
	 * @throws RuntimeException When it was not kept or cannot be written.
	 */
	public function put_back(): void {
		$own = @file_get_contents( $this->state . '/' . self::KEPT );
		$rec = $this->record();
		if ( false === $own || '' === $own || null === $rec ) {
			throw new RuntimeException( 'restore: the kept wp-settings.php is gone' );
		}
		$this->write( $own, (int) $rec['mode'], (int) $rec['mtime'] );
	}

	/**
	 * Remove the kept file and the record, once the stand-in is gone.
	 */
	public function forget(): void {
		@unlink( $this->state . '/' . self::KEPT );
		@unlink( $this->state . '/' . self::RECORD );
	}

	/**
	 * The record place() wrote, or null.
	 *
	 * @return array{mode:int,mtime:int,excludes:string[],env:array<string,mixed>}|null
	 */
	public function record(): ?array {
		$r = json_decode( (string) @file_get_contents( $this->state . '/' . self::RECORD ), true );
		return is_array( $r ) && isset( $r['mode'], $r['mtime'], $r['excludes'], $r['env'] ) && is_array( $r['excludes'] ) && is_array( $r['env'] ) ? $r : null;
	}

	/**
	 * Replace wp-settings.php in one rename and drop its cached copy.
	 *
	 * @throws RuntimeException When it cannot be written.
	 */
	private function write( string $data, int $mode, ?int $mtime = null ): void {
		$abs = $this->file();
		$tmp = $this->root . '/.kamra-restore-' . bin2hex( random_bytes( 6 ) );
		$old = umask( 0077 );
		$n   = @file_put_contents( $tmp, $data );
		umask( $old );
		if ( strlen( $data ) !== $n || ! @chmod( $tmp, $mode ) || ( null !== $mtime && ! @touch( $tmp, $mtime ) ) || ! @rename( $tmp, $abs ) ) {
			@unlink( $tmp );
			throw new RuntimeException( 'restore: cannot write ' . self::FILE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a constant
		}
		Opcache::invalidate( $abs );
	}

	/**
	 * The stand-in's content. What it says when the plugin is gone must not
	 * name a path.
	 */
	private static function text( string $entry, string $state ): string {
		return "<?php\n"
			. "/*\n"
			. ' * ' . Compat::STAND_IN . "\n"
			. " *\n"
			. " * The Kamra Backup plugin put this file here while a restore switches\n"
			. " * WordPress to another version. When the switch is finished, WordPress's own\n"
			. " * wp-settings.php takes its place again; if the switch was interrupted, the\n"
			. " * next visit of the site finishes it.\n"
			. " *\n"
			. " * If this file stays: replace it with the wp-settings.php of the WordPress\n"
			. " * version that wp-includes/version.php names (from wordpress.org).\n"
			. " */\n"
			. "if ( ! defined( 'ABSPATH' ) ) {\n"
			. "\texit;\n"
			. "}\n"
			. "if ( function_exists( 'ini_set' ) ) {\n"
			. "\t@ini_set( 'display_errors', '0' );\n"
			. "}\n"
			. '$kamra_backup_state = ' . self::quote( $state ) . ";\n"
			. '$kamra_backup_entry = ' . self::quote( $entry ) . ";\n"
			. "if ( is_file( \$kamra_backup_entry ) ) {\n"
			. "\trequire \$kamra_backup_entry; // answers and ends the request\n"
			. "}\n"
			. "if ( ! headers_sent() ) {\n"
			. "\thttp_response_code( 503 );\n"
			. "\theader( 'Content-Type: text/plain; charset=utf-8' );\n"
			. "\theader( 'Cache-Control: no-store' );\n"
			. "\theader( 'Retry-After: 60' );\n"
			. "}\n"
			. "echo \"This site is being restored from a backup, and the restore was interrupted.\\n\";\n"
			. "echo \"Its owner finds the next step in the first lines of the file wp-settings.php.\\n\";\n"
			. "exit( 1 );\n";
	}

	/** A PHP string literal (single quotes: nothing in it is expanded). */
	private static function quote( string $s ): string {
		return "'" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $s ) . "'";
	}
}
