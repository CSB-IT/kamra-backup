<?php
/**
 * Visitors are kept away while a restore switches a very large network's
 * tables in batches (SwapBatches, GitLab #1233): between two batches some
 * sites run on the snapshot's tables and others on the old ones. The switch
 * takes several steps, and the process of any of them may be killed, so
 * WordPress's own .maintenance file stays in the site's root from before the
 * first batch until after the last one; WordPress answers 503 before it
 * loads a plugin or reads the database.
 *
 * WordPress runs that file to learn since when the maintenance goes on. This
 * one asks includes/db-swap.php each time, which decides per request:
 *  - the requests that bring the restore on go through (the service's ticks,
 *    the site's request to itself, a Backups or Restore page that runs the
 *    steps or shows how the restore goes): their tokens and signatures are
 *    checked by those who take them, in WordPress. Anybody can send one that
 *    looks like them, so nothing else may come of it (GitLab #1259):
 *    asked() takes no cookie into account and no request that names something
 *    else as well, and db-swap.php hands it to the plugin's own code and
 *    ends it;
 *  - when no batch ended for PATIENCE seconds, the restore has probably lost
 *    who drives it (the service gave up, the job was canceled between two
 *    batches). One of the visits goes through each PATIENCE seconds then,
 *    goes on with the switch, or with its way back, before WordPress loads
 *    the site's plugins, and ends (Plugin::finish_swap, SwapVisit), as a
 *    visit does that finds the stand-in of a core switch (SwitchRequest);
 *  - every other request gets WordPress's maintenance page.
 *
 * The file says when the switch got on last (idle()), which decides when the
 * visits give up (SwapVisit), and which restore it belongs to (token(),
 * GitLab #1267). Both are read from the file's text and never from a request.
 * It is there when the database, or this plugin's state, cannot be used.
 *
 * The file names nothing private: a web server may send it as text. Without
 * the plugin's directory it counts for the ten minutes WordPress gives one.
 * Its times are no integers: WordPress lets the request in that knows the
 * integer (wp_is_maintenance_mode(), wp_scrape_key), and anybody knows this
 * second.
 *
 * Loaded alone, before WordPress; only text() asks WordPress for something,
 * when it is there.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.WP.AlternativeFunctions -- see LocalFs
// phpcs:disable WordPress.PHP.NoSilencedErrors -- failures are reported by return value

/**
 * The maintenance file of a switch in batches.
 */
final class SwapGate {

	const FILE = '.maintenance';
	/** What the file runs, below the plugin's directory. */
	const ENTRY = 'includes/db-swap.php';
	/** Tells this file from others. */
	const MARK = 'Kamra Backup is switching the database of a restore';
	/** Seconds without a batch after which a visit goes on with the switch. */
	const PATIENCE = 60;
	/** The answers of judge(). */
	const KEEP_OUT = 'keep_out';
	const LET_IN   = 'let_in';
	const FINISH   = 'finish';
	const GIVEN_UP = 'given_up';
	/** The REST routes (Rest\Routes): the service's two, and the Restore page's. */
	const ROUTES = array( '/kamra-backup/v1/tick', '/kamra-backup/v1/pair-proof', '/kamra-backup/v1/admin/restore' );
	/** The admin-ajax.php actions that run steps (PollHook::ACTION, PageSteps::ACTION). */
	const ACTIONS = array( 'kamra_backup_work', 'kamra_backup_page' );
	/** The header of the site's request to itself by wp-cron.php (PollHook::HEADER). */
	const HEADER = 'HTTP_X_KAMRA_BACKUP_WORK';
	/** What asked() calls that request. */
	const CRON = 'cron';
	/** The line that last_try() adds to the file. */
	const LAST_TRY = "// the last try\n";
	/** The parameters that these requests need; other plugins look for theirs in every request. */
	const PARAMS = array( 'rest_route', 'challenge', '_locale', 'action', 'token' );
	/** What asked() looks at in $_SERVER. */
	const SERVER = array( 'SCRIPT_NAME', 'REQUEST_URI', self::HEADER );

	/** @var string */
	private $root;
	/** @var string */
	private $plugin;

	/**
	 * @param string $root       ABSPATH
	 * @param string $plugin_dir the plugin's directory
	 */
	public function __construct( string $root, string $plugin_dir ) {
		$this->root   = rtrim( $root, '/' );
		$this->plugin = rtrim( $plugin_dir, '/' );
	}

	private function file(): string {
		return $this->root . '/' . self::FILE;
	}

	/**
	 * Whether this file keeps visitors away now.
	 */
	public function closed(): bool {
		return '' !== $this->read();
	}

	/** What the file says; '' when there is none of ours. */
	private function read(): string {
		clearstatcache( true, $this->file() );
		$text = is_file( $this->file() ) ? (string) @file_get_contents( $this->file(), false, null, 0, 4000 ) : '';
		return false === strpos( substr( $text, 0, 200 ), self::MARK ) ? '' : $text;
	}

	/**
	 * Keep visitors away while the tables of the restore $tok are switched;
	 * repeated after each batch, as the file is written anew then: the
	 * switch has got on. False when it cannot be written.
	 */
	public function close( string $tok ): bool {
		$text = $this->text( $tok, $this->read() );
		$tmp  = $this->file() . '.kbtmp';
		$ok   = strlen( $text ) === @file_put_contents( $tmp, $text ) && @rename( $tmp, $this->file() );
		if ( ! $ok ) {
			@unlink( $tmp );
			// a directory that nobody may write to any more, and our file in it
			$ok = $this->closed() && strlen( $text ) === @file_put_contents( $this->file(), $text );
		}
		$this->uncache();
		return $ok;
	}

	/**
	 * Let visitors in again. Where the file cannot be removed it is
	 * overwritten, also when it is read-only; PHP may have cached it again
	 * before that (GitLab #1272).
	 */
	public function open(): void {
		if ( $this->closed() ) {
			$this->uncache();
			if ( ! @unlink( $this->file() ) ) {
				@chmod( $this->file(), 0644 );
				@file_put_contents( $this->file(), "<?php\n\$upgrading = 0;\n" ); // long ago: no maintenance to WordPress
				$this->uncache();
			}
		}
	}

	/**
	 * Which restore the file belongs to; null without a file of ours, or when
	 * a version before GitLab #1267 wrote it.
	 */
	public function token(): ?string {
		return 1 === preg_match( '~^// restore ([0-9a-f]{6})$~m', $this->read(), $m ) ? $m[1] : null;
	}

	/**
	 * Seconds since the switch got on last: since the file was written, by
	 * what it says, as each visit touches it. A clock that was set back counts
	 * as well, and a file that does not tell is old: neither may keep the site
	 * closed.
	 */
	public function idle(): int {
		return 1 === preg_match( '/^\$upgrading = ([0-9]{1,12})(?:\.0)?;$/m', $this->read(), $m ) ? abs( time() - (int) $m[1] ) : PHP_INT_MAX;
	}

	/**
	 * Note that a visit tries for the last time; false when one did before,
	 * and has not come to its end, or when it cannot be noted. The next batch
	 * writes the file without the note.
	 */
	public function last_try(): bool {
		$text = $this->read();
		return '' !== $text && false === strpos( $text, self::LAST_TRY )
			&& strlen( self::LAST_TRY ) === @file_put_contents( $this->file(), self::LAST_TRY, FILE_APPEND );
	}

	/**
	 * Drop PHP's cached copy, of this file or of the one before it: a cache
	 * that never looks at the files' times would run that one. The name has
	 * no extension that Opcache::invalidate and WordPress would take.
	 */
	private function uncache(): void {
		if ( Opcache::available() ) {
			@opcache_invalidate( $this->file(), true );
		}
	}

	/**
	 * @param string $was the text of the file before this one, or ''
	 */
	private function text( string $tok, string $was ): string {
		$entry = $this->plugin . '/' . self::ENTRY;
		$path  = 0 === strpos( $entry, $this->root . '/' )
			? 'ABSPATH . ' . self::quote( substr( $entry, strlen( $this->root ) + 1 ) )
			: self::quote( $entry );
		$rest  = self::rest_root();
		if ( null !== $rest ) {
			$rest = self::quote( $rest );
		} else { // as it was: a PHP string literal of ours
			$rest = 1 === preg_match( '/^\$kamra_backup_rest = (\'(?:[^\'\\\\]|\\\\.)*\');$/m', $was, $m ) ? $m[1] : "''";
		}
		return "<?php\n// " . self::MARK . "; it removes this file when done.\n"
			. "// restore {$tok}\n"
			. '$upgrading = ' . time() . ".0;\n"
			. '$kamra_backup_rest = ' . $rest . ";\n"
			. "if ( is_file( {$path} ) ) {\n\t\$upgrading = require {$path};\n}\n";
	}

	/**
	 * The path of the site's REST API with permalinks (/wp-json/), '' where
	 * its address is another one: its prefix can be changed, WordPress may
	 * live in a directory. Null when nobody can tell: without WordPress, and
	 * in a visit, which comes before WordPress has made its $wp_rewrite
	 * (get_rest_url() is an Error then with permalinks, GitLab #1267).
	 */
	private static function rest_root(): ?string {
		if ( ! function_exists( 'get_rest_url' ) || ! isset( $GLOBALS['wp_rewrite'] ) ) {
			return null;
		}
		$url  = (string) get_rest_url();
		$path = false === strpos( $url, '?' ) ? parse_url( $url, PHP_URL_PATH ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- an address of WordPress's own
		return is_string( $path ) && '' !== trim( $path, '/' ) ? rtrim( $path, '/' ) . '/' : '';
	}

	/** A PHP string literal (single quotes: nothing in it is expanded). */
	private static function quote( string $s ): string {
		return "'" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $s ) . "'";
	}

	/**
	 * What to do with this request: KEEP_OUT, LET_IN, or FINISH the switch
	 * with it. The latter touches the file, so the next ones wait again. When
	 * that cannot be done, no visit can be told from the next, and none could
	 * open the site: GIVEN_UP, for every request, once the visits would have.
	 *
	 * @param string $asked asked()
	 * @param bool   $web   whether a request to the web server runs this process
	 */
	public static function judge( string $file, string $asked, bool $web ): string {
		if ( ! $web ) {
			return self::KEEP_OUT; // the command line runs no step of a restore
		}
		if ( '' !== $asked ) {
			return self::LET_IN;
		}
		clearstatcache( true, $file );
		$at  = @filemtime( $file );
		$for = abs( time() - (int) $at ); // also for a clock that was set back
		if ( false === $at || $for < self::PATIENCE ) {
			return self::KEEP_OUT;
		}
		if ( @touch( $file ) ) {
			return self::FINISH;
		}
		return $for > SwapVisit::GIVE_UP ? self::GIVEN_UP : self::KEEP_OUT;
	}

	/**
	 * Which of the requests that run a restore's steps, or tell the Restore
	 * screen how it goes, this is: one of ROUTES or ACTIONS, CRON, or ''.
	 * WordPress reads a REST route from the body, the query and the path; a
	 * request that names two different ones, or anything else in one of
	 * these places, is none of them. Never $_REQUEST: with some settings of
	 * PHP cookies are in it.
	 *
	 * @param array<string,mixed> $server $_SERVER
	 * @param array<string,mixed> $get    $_GET
	 * @param array<string,mixed> $post   $_POST
	 * @param string              $rest   the path of the site's REST API, '' when it has none (rest_root())
	 */
	public static function asked( array $server, array $get, array $post, string $rest ): string {
		$script = self::text_of( $server, 'SCRIPT_NAME' );
		switch ( basename( $script ) ) {
			case 'index.php':
				if ( false !== strpos( $script, '/wp-admin/' ) ) {
					return ''; // the dashboard
				}
				$route = self::route_in_path( self::text_of( $server, 'REQUEST_URI' ), $rest );
				return self::only( 'rest_route', $get, $post, null === $route ? array() : array( $route ), self::ROUTES );
			case 'admin-ajax.php':
				return self::only( 'action', $get, $post, array(), self::ACTIONS );
			case 'wp-cron.php':
				return '' !== self::text_of( $server, self::HEADER ) ? self::CRON : '';
		}
		return '';
	}

	/**
	 * @param array<string,mixed> $a
	 */
	private static function text_of( array $a, string $k ): string {
		return isset( $a[ $k ] ) && is_string( $a[ $k ] ) ? $a[ $k ] : '';
	}

	/**
	 * The one name that the query, the body and $names give, when it is one
	 * of $known; else ''.
	 *
	 * @param array<string,mixed> $get
	 * @param array<string,mixed> $post
	 * @param string[]            $names
	 * @param string[]            $known
	 */
	private static function only( string $param, array $get, array $post, array $names, array $known ): string {
		foreach ( array( $get, $post ) as $from ) {
			if ( array_key_exists( $param, $from ) ) {
				$names[] = $from[ $param ];
			}
		}
		foreach ( $names as $name ) {
			if ( $name !== $names[0] || ! in_array( $name, $known, true ) ) {
				return '';
			}
		}
		return $names ? $names[0] : '';
	}

	/**
	 * The REST route that the path of a request names: null when it names
	 * none, '' when it names one that is not at its place in the main site's
	 * REST API or is written in another way.
	 */
	private static function route_in_path( string $uri, string $rest ): ?string {
		$path   = explode( '?', $uri )[0];
		$prefix = '' === $rest ? 'wp-json' : basename( $rest );
		$home   = (string) substr( $rest, 0, -strlen( $prefix ) - 1 ); // a directory of the prefix's name is no route
		$below  = '' !== $home && 0 === strpos( $path, $home ) ? (string) substr( $path, strlen( $home ) ) : $path;
		if ( ! in_array( strtolower( $prefix ), explode( '/', strtolower( rawurldecode( $below ) ) ), true ) ) {
			return null;
		}
		return '' !== $rest && 0 === strpos( $path, $rest ) ? substr( $path, strlen( $rest ) - 1 ) : '';
	}
}
