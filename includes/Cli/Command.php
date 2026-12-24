<?php
/**
 * WP-CLI commands (GitLab #121): pair the site, ask for a backup, list the
 * snapshots and ask for a restore, through the same calls as the admin
 * screens (Plugin, Restore\Requests, Restore\FreshFlow) and with the same
 * checks, except the capability, which WP-CLI does not have: the main site
 * of the main network only, no pairing over a pairing, no restore while
 * one runs or waits for its decision, the scope checked by Wire\Scope, and
 * the overwrite confirmed (--yes). Loaded only when WP_CLI is defined
 * (Plugin::register).
 *
 * The commands refuse to run as another user than the state directory's
 * owner: what they write there (the site key, the pairing, the store and
 * its journal) would be unreadable to the site's PHP afterwards.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Cli;

use WP_CLI;
use KamraBackup\Admin\Status;
use KamraBackup\Job\Job;
use KamraBackup\Plugin;
use KamraBackup\State\StateDir;
use KamraBackup\Wire;
use KamraBackup\Wire\Ids;

/**
 * Back up, list snapshots, restore and pair the site with the wpKamra service.
 */
final class Command {

	/** @var Plugin */
	private $plugin;
	/** @var callable():(string|false) reads one line of the standard input */
	private $read_line;

	/**
	 * @param callable|null $read_line one line of the standard input (tests pass their own)
	 */
	public function __construct( Plugin $plugin, ?callable $read_line = null ) {
		$this->plugin    = $plugin;
		$this->read_line = null === $read_line ? static function () {
			return fgets( STDIN );
		} : $read_line;
	}

	/**
	 * Connects the site to the wpKamra service with a one-time connect key.
	 *
	 * The key is read from the standard input (one line) unless --connect-key
	 * gives it: an option is visible in the shell history and the process list.
	 *
	 * ## OPTIONS
	 *
	 * <server-url>
	 * : The wpKamra service address, starting with https://.
	 *
	 * [--connect-key=<key>]
	 * : The one-time connect key from the wpKamra dashboard or your provider's client area.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp kamra-backup pair https://backup.example.com < connect-key.txt
	 *     Success: The site is connected to wpKamra.
	 *
	 * @param string[]             $args       positional arguments
	 * @param array<string,string> $assoc_args options
	 */
	public function pair( $args, $assoc_args ): void {
		$this->usable();
		if ( $this->plugin->pairing()->is_paired() ) {
			WP_CLI::error( __( 'This site is already connected to wpKamra. Disconnect it in Kamra Backup → Settings first.', 'kamra-backup' ) );
		}
		$key = isset( $assoc_args['connect-key'] ) ? (string) $assoc_args['connect-key'] : $this->secret( __( 'Connect key:', 'kamra-backup' ) );
		try {
			$this->plugin->pair( esc_url_raw( (string) $args[0], array( 'https', 'http' ) ), $key );
		} catch ( \RuntimeException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		WP_CLI::success( __( 'The site is connected to wpKamra.', 'kamra-backup' ) );
	}

	/**
	 * Asks the wpKamra service for a backup now.
	 *
	 * The service queues the backup and drives it; it then appears in the
	 * list of runs (Kamra Backup → Backups, or wp kamra-backup status).
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp kamra-backup backup
	 *     Success: The backup is queued. Once it starts, it appears in the list of runs.
	 */
	public function backup(): void {
		$this->paired();
		try {
			$r = $this->plugin->request_backup();
		} catch ( \RuntimeException $e ) {
			WP_CLI::error( __( 'The backup could not be requested:', 'kamra-backup' ) . ' ' . $e->getMessage() );
		}
		WP_CLI::log( sprintf( /* translators: %s: job ID */ __( 'Job ID: %s', 'kamra-backup' ), $r['job_id'] ) );
		if ( $r['after_pull'] ) {
			WP_CLI::success( __( 'The backup is queued. The wpKamra service first fetches the large files from this site’s server; then the backup starts and appears in the list of runs.', 'kamra-backup' ) );
		} else {
			WP_CLI::success( __( 'The backup is queued. Once it starts, it appears in the list of runs.', 'kamra-backup' ) );
		}
	}

	/**
	 * Lists the site's snapshots on the wpKamra service, newest first.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<number>]
	 * : How many snapshots to list, from 1 to 100.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--cursor=<cursor>]
	 * : Continue with the older snapshots after a listing that named this cursor.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp kamra-backup snapshots --limit=5
	 *
	 * @param string[]             $args       positional arguments
	 * @param array<string,string> $assoc_args options
	 */
	public function snapshots( $args, $assoc_args ): void {
		$limit  = isset( $assoc_args['limit'] ) ? (string) $assoc_args['limit'] : '20';
		$cursor = isset( $assoc_args['cursor'] ) ? (string) $assoc_args['cursor'] : '';
		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
		if ( 1 !== preg_match( '/^[0-9]{1,3}$/D', $limit ) || (int) $limit < 1 || (int) $limit > Wire::MAX_SNAPSHOT_PAGE ) {
			WP_CLI::error( sprintf( /* translators: %d: the largest number of snapshots in one listing */ __( 'The limit must be a number from 1 to %d.', 'kamra-backup' ), Wire::MAX_SNAPSHOT_PAGE ) );
		}
		if ( '' !== $cursor && ! Ids::is_cursor( $cursor ) ) {
			WP_CLI::error( __( 'Use a cursor that an earlier listing named.', 'kamra-backup' ) );
		}
		$this->paired();
		try {
			$page = $this->plugin->client()->snapshots( $cursor, (int) $limit );
		} catch ( \RuntimeException $e ) {
			WP_CLI::error( __( 'The snapshots could not be loaded from the wpKamra service:', 'kamra-backup' ) . ' ' . $e->getMessage() );
		}
		$rows = array();
		foreach ( $page['items'] as $it ) {
			$rows[] = array(
				'id'          => $it['id'],
				'time'        => gmdate( 'Y-m-d\TH:i:s\Z', (int) $it['time'] ),
				'trigger'     => $it['trigger'],
				'wp_version'  => $it['wp_version'],
				'php_version' => $it['php_version'],
				'size'        => $it['size'],
				'files'       => $it['files'],
			);
		}
		\WP_CLI\Utils\format_items( $format, $rows, array( 'id', 'time', 'trigger', 'wp_version', 'php_version', 'size', 'files' ) );
		if ( '' !== $page['next'] && 'table' === $format ) {
			WP_CLI::log( sprintf( /* translators: %s: the cursor of the next page */ __( 'Older snapshots: --cursor=%s', 'kamra-backup' ), $page['next'] ) );
		}
	}

	/**
	 * Restores one of the site's snapshots into this site.
	 *
	 * The service queues the restore and drives it; Kamra Backup → Restore
	 * shows its progress. The restore overwrites this site: files and
	 * database tables in the chosen scope are replaced with the snapshot's
	 * content, and files added since then are deleted. wp-config.php,
	 * excluded folders and the Kamra Backup plugin with its connection are
	 * kept.
	 *
	 * ## OPTIONS
	 *
	 * <snapshot>
	 * : The snapshot's ID (wp kamra-backup snapshots lists them).
	 *
	 * [--scope=<scope>]
	 * : What to restore.
	 * ---
	 * default: all
	 * options:
	 *   - all
	 *   - files
	 *   - db
	 *   - selected
	 * ---
	 *
	 * [--tables=<tables>]
	 * : With --scope=selected: comma-separated table names, e.g. wp_posts,wp_postmeta.
	 *
	 * [--paths=<paths>]
	 * : With --scope=selected: comma-separated folders and files relative to the WordPress folder, e.g. wp-content/uploads. A name that contains a comma cannot be given: select the folder that holds it.
	 *
	 * [--allow-core-change]
	 * : Replace WordPress itself with the snapshot's version where the restore includes core files.
	 *
	 * [--yes]
	 * : Confirm that the site's current content will be overwritten.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp kamra-backup restore 0f8e2b51-7c1d-4a3e-9b6f-2d4c8a1e5f70 --scope=selected --tables=wp_posts,wp_postmeta --yes
	 *     Success: The restore is queued.
	 *
	 * @param string[]             $args       positional arguments
	 * @param array<string,string> $assoc_args options
	 */
	public function restore( $args, $assoc_args ): void {
		$snapshot = (string) $args[0];
		$kind     = isset( $assoc_args['scope'] ) ? (string) $assoc_args['scope'] : Wire::SCOPE_ALL;
		if ( ! Ids::is_run_id( $snapshot ) ) {
			WP_CLI::error( __( 'Use a snapshot ID that wp kamra-backup snapshots lists.', 'kamra-backup' ) );
		}
		$scope = array( 'kind' => $kind );
		foreach ( array( 'tables', 'paths' ) as $opt ) {
			if ( isset( $assoc_args[ $opt ] ) ) {
				$scope[ $opt ] = self::names( (string) $assoc_args[ $opt ] );
			}
		}
		try {
			$scope = Wire\Scope::check( $scope );
		} catch ( \InvalidArgumentException $e ) {
			WP_CLI::error( __( 'Check the selection: the table names and paths must be exact, without wildcards, and “Selected tables and folders” needs at least one.', 'kamra-backup' ) );
		}
		$this->paired();
		if ( $this->plugin->restores_unavailable() ) {
			WP_CLI::error( $this->plugin->restores_unavailable_message() ); // a file store (GitLab #120)
		}
		try {
			$status = $this->plugin->restores()->status();
		} catch ( \RuntimeException $e ) {
			WP_CLI::error( __( 'The restore could not be requested:', 'kamra-backup' ) . ' ' . $e->getMessage() );
		}
		if ( null !== $status && ! $status->finished() ) {
			WP_CLI::error( __( 'A restore of this site is still running or waits for a decision in Kamra Backup → Restore. Start another one when it has finished.', 'kamra-backup' ) );
		}
		WP_CLI::confirm( __( 'The restore overwrites this site.', 'kamra-backup' ) . ' ' . __( 'Files and database tables in the chosen scope are replaced with the snapshot’s content, and files added since then are deleted. wp-config.php, excluded folders and the Kamra Backup plugin with its connection are kept. Logged-in users may have to log in again.', 'kamra-backup' ), $assoc_args );
		try {
			if ( $this->plugin->fresh()->routes( $snapshot ) ) {
				// the snapshot this fresh site is being restored from: only a
				// restore of an existing site adapts the tables and addresses
				$job = $this->plugin->fresh()->start();
				WP_CLI::log( sprintf( /* translators: %s: job ID */ __( 'Job ID: %s', 'kamra-backup' ), $job ) );
				WP_CLI::success( __( 'This is the snapshot this site is being restored from, so it is restored as an existing site: everything, with the addresses and table prefix adapted. The restore is queued.', 'kamra-backup' ) );
				return;
			}
			$job = $this->plugin->restores()->request( $snapshot, $scope, ! empty( $assoc_args['allow-core-change'] ) );
		} catch ( \RuntimeException $e ) {
			WP_CLI::error( __( 'The restore could not be requested:', 'kamra-backup' ) . ' ' . $e->getMessage() );
		}
		WP_CLI::log( sprintf( /* translators: %s: job ID */ __( 'Job ID: %s', 'kamra-backup' ), $job ) );
		WP_CLI::success( __( 'The restore is queued.', 'kamra-backup' ) );
	}

	/**
	 * Shows the connection and the latest runs.
	 *
	 * The store field says how the plugin keeps its state: sqlite, or files
	 * where PHP has no pdo_sqlite (backups only; restoring needs SQLite), or
	 * none before the site's first connection. The command never creates a
	 * store.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp kamra-backup status --format=json
	 *
	 * @param string[]             $args       positional arguments
	 * @param array<string,string> $assoc_args options
	 */
	public function status( $args, $assoc_args ): void {
		$this->supported();
		$this->owner();
		$state  = $this->plugin->state_status();
		$fields = array(
			'state_directory' => $state,
			'store'           => '',
			'connected'       => 'no',
			'service'         => '',
			'site_id'         => '',
			'last_backup'     => '',
			'current_run'     => '',
			'current_kind'    => '',
			'current_state'   => '',
			'current_phase'   => '',
		);
		if ( StateDir::OK === $state ) {
			try {
				// sqlite, or files without pdo_sqlite (GitLab #120); none
				// is created here, where the PHP may lack pdo_sqlite while
				// the site's has it (GitLab #1070)
				$fields['store'] = $this->plugin->store_missing() ? 'none' : $this->plugin->store()->kind();
			} catch ( \RuntimeException $e ) {
				WP_CLI::warning( $e->getMessage() );
			}
			$p = $this->plugin->pairing();
			if ( $p->is_paired() ) {
				$fields['connected'] = 'yes';
				$fields['service']   = $p->server_url();
				$fields['site_id']   = $p->site_id();
			}
			$o = Status::overview( $this->plugin );
			if ( '' !== $o['error'] ) {
				WP_CLI::warning( $o['error'] );
			}
			if ( $o['last_done'] instanceof Job ) {
				$fields['last_backup'] = gmdate( 'Y-m-d\TH:i:s\Z', $o['last_done']->finished_at() );
			}
			if ( $o['current'] instanceof Job ) {
				$fields['current_run']   = $o['current']->id();
				$fields['current_kind']  = $o['current']->kind();
				$fields['current_state'] = $o['current']->state();
				$fields['current_phase'] = $o['current']->phase();
			}
		}
		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
		if ( 'table' === $format ) {
			$rows = array();
			foreach ( $fields as $k => $v ) {
				$rows[] = array(
					'field' => $k,
					'value' => $v,
				);
			}
			\WP_CLI\Utils\format_items( 'table', $rows, array( 'field', 'value' ) );
			return;
		}
		\WP_CLI\Utils\format_items( $format, array( $fields ), array_keys( $fields ) );
	}

	/**
	 * The names of a comma-separated list, trimmed as the Restore screen
	 * trims its lines (spaces and tabs, then slashes), empty ones and
	 * repeats left out.
	 *
	 * @return string[]
	 */
	private static function names( string $csv ): array {
		$out = array();
		foreach ( explode( ',', $csv ) as $n ) {
			$n = trim( trim( $n, " \t" ), '/' );
			if ( '' !== $n ) {
				$out[ $n ] = true;
			}
		}
		return array_map( 'strval', array_keys( $out ) );
	}

	/**
	 * The site may use the plugin and its state directory is usable.
	 */
	private function usable(): void {
		$this->supported();
		$this->owner();
		if ( ! $this->plugin->state_ok() ) {
			WP_CLI::error( __( 'The state directory is not usable; repair it first.', 'kamra-backup' ) );
		}
	}

	/**
	 * As usable(), and the site is paired.
	 */
	private function paired(): void {
		$this->usable();
		if ( ! $this->plugin->pairing()->is_paired() ) {
			WP_CLI::error( __( 'This site is not connected to wpKamra.', 'kamra-backup' ) );
		}
	}

	/**
	 * Only the main site of the main network (GitLab #532), as in the admin.
	 */
	private function supported(): void {
		if ( ! Plugin::site_supported() ) {
			WP_CLI::error( __( 'Kamra Backup works on the main site of the main network only.', 'kamra-backup' ) );
		}
	}

	/**
	 * Refuse another user than the state directory's owner (root, say):
	 * the files it would create there would be unreadable to the site.
	 */
	private function owner(): void {
		$dir = $this->plugin->state_dir();
		if ( '/' !== DIRECTORY_SEPARATOR || '' === $dir || ! is_dir( $dir ) ) {
			return;
		}
		$owner = @fileowner( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- open_basedir
		$me    = self::euid();
		if ( false !== $owner && null !== $me && $owner !== $me ) {
			WP_CLI::error( __( 'Run this command as the user that owns the Kamra Backup state directory (the user the site’s PHP runs as), for example with sudo -u: files it would create there could not be read by the site.', 'kamra-backup' ) );
		}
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
		wp_delete_file( $probe );
		return false === $uid ? null : $uid;
	}

	/**
	 * A secret from the standard input; on a terminal, asked for first.
	 */
	private function secret( string $prompt ): string {
		if ( defined( 'STDIN' ) && function_exists( 'stream_isatty' ) && stream_isatty( STDIN ) ) {
			WP_CLI::log( $prompt );
		}
		$line = ( $this->read_line )();
		return false === $line ? '' : trim( (string) $line );
	}
}
