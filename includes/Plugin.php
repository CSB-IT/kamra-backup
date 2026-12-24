<?php
/**
 * Bootstrap: builds the services on demand and registers the WordPress
 * hooks. One instance, created by kamra-backup.php and captured by the hooks; no
 * static state.
 *
 * @package KamraBackup
 */

namespace KamraBackup;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use RuntimeException;
use KamraBackup\Backup\WpEnvironment;
use KamraBackup\Job\Context;
use KamraBackup\Job\PhaseRegistry;
use KamraBackup\Job\Runner;
use KamraBackup\Job\TickLock;
use KamraBackup\Protocol\WpTransport;
use KamraBackup\Rest\TickHandler;
use KamraBackup\State\Pairing;
use KamraBackup\State\StateDir;
use KamraBackup\Store\Jobs;
use KamraBackup\Store\Kv;
use KamraBackup\Store\Migrations;
use KamraBackup\Store\NonceStore;
use KamraBackup\Store\RemoteState;
use KamraBackup\Store\Store;
use KamraBackup\Store\ToSqlite;

/**
 * The plugin.
 */
final class Plugin {

	const OPT_SETTINGS   = 'kamra_backup_settings';
	const OPT_INSTALL_ID = 'kamra_backup_install_id';
	/** Every option of the plugin (uninstall removes them): its own and the pairing's. */
	const OPTIONS = array( StateDir::OPTION, self::OPT_SETTINGS, self::OPT_INSTALL_ID, ...Pairing::OPTIONS );
	/** Seconds Disconnect waits for the service's answer (GitLab #750). */
	const DISCONNECT_TIMEOUT = 15;
	/** Seconds uninstalling waits for it: nobody sees the outcome. */
	const UNINSTALL_DISCONNECT_TIMEOUT = 10;

	/** @var string */
	private $file;
	/** @var Store|null */
	private $store;
	/** @var string why this request's move of a file store to SQLite failed (GitLab #1070), '' when it did not */
	private $move_error = '';
	/** @var Backup\PreUpdateHook|null */
	private $pre_update;

	public function __construct( string $file ) {
		$this->file = $file;
	}

	public function file(): string {
		return $this->file;
	}

	public function register(): void {
		add_action( 'init', array( $this, 'load_textdomain' ) );
		$this->pre_update()->register();
		add_action( 'rest_api_init', array( new Rest\Routes( $this ), 'register' ) );
		if ( self::site_supported() ) {
			add_filter( 'site_status_tests', array( new Admin\SiteHealth( $this ), 'register' ) );
		}
		if ( is_admin() ) {
			( new Admin\Admin( $this ) )->register();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			// the command class is loaded only here (GitLab #121)
			\WP_CLI::add_command( 'kamra-backup', new Cli\Command( $this ) );
		}
	}

	public function load_textdomain(): void {
		// Bundled catalogues: partners install the plugin outside WordPress.org too.
		load_plugin_textdomain( 'kamra-backup', false, dirname( plugin_basename( $this->file ) ) . '/languages' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- see above
	}

	/**
	 * Activation: refuse 32-bit PHP; create the state directory the first
	 * time. A recorded directory that went missing is not re-created here
	 * (fail closed: the admin notice offers a repair).
	 */
	public function activate(): void {
		if ( PHP_INT_SIZE < 8 ) {
			deactivate_plugins( plugin_basename( $this->file ) );
			wp_die( esc_html__( 'Kamra Backup requires a 64-bit PHP build. Ask your host to switch to 64-bit PHP.', 'kamra-backup' ) );
		}
		if ( self::site_supported() && StateDir::NONE === $this->state_status() ) {
			try {
				$this->create_state_dir();
			} catch ( RuntimeException $e ) {
				unset( $e ); // the admin notice reports it
			}
		}
	}

	// -- state ---------------------------------------------------------------

	/**
	 * Whether the plugin works on the current site (GitLab #532). A backup
	 * holds the whole installation: every site's tables under the base
	 * prefix and every file, wp-config.php among them; a restore writes them
	 * all. So on a multisite network only the main site of the main network
	 * has a state directory, a pairing, backups and restores (for super
	 * admins, Admin::cap()); on every other site the plugin does nothing:
	 * no screens, no state directory, ticks refused. Network-wide pairing is
	 * not designed yet.
	 */
	public static function site_supported(): bool {
		return ! is_multisite() || ( is_main_site() && is_main_network() );
	}

	public function state_dir(): string {
		return (string) get_option( StateDir::OPTION, '' );
	}

	public function state_status(): string {
		return StateDir::check( $this->state_dir(), $this->fingerprint(), $this->legacy_fingerprints(), $this->install_print() );
	}

	/**
	 * Identity of this install for the state directory's marker (StateDir):
	 * the home URL without its scheme, ABSPATH and a random install id.
	 */
	public function fingerprint(): string {
		return self::install_fingerprint( (string) get_option( 'home' ), ABSPATH, $this->install_id() );
	}

	/**
	 * The fingerprints 1.0.0 wrote for this install (StateDir::check moves
	 * such a marker to fingerprint()): the home option with either scheme,
	 * and 1.0.0's own computation for this request, which also follows a
	 * 'home_url' filter that rewrites the URL (a domain or path mapping).
	 *
	 * @return string[]
	 */
	public function legacy_fingerprints(): array {
		$id     = $this->install_id();
		$prints = self::legacy_install_fingerprints( (string) get_option( 'home' ), ABSPATH, $id );
		$live   = hash( 'sha256', untrailingslashit( home_url() ) . "\n" . ABSPATH . "\n" . $id );
		if ( ! in_array( $live, $prints, true ) ) {
			$prints[] = $live;
		}
		return $prints;
	}

	/**
	 * The install print of the state directory's marker: ABSPATH and the
	 * install id without the home URL, so that repair and uninstall still
	 * remove this install's directory after the home URL changed
	 * (StateDir::removable, GitLab #657).
	 */
	public function install_print(): string {
		return self::install_print_of( ABSPATH, $this->install_id() );
	}

	public static function install_print_of( string $abspath, string $id ): string {
		return hash( 'sha256', "kamra-backup-install\n" . $abspath . "\n" . $id );
	}

	private function install_id(): string {
		$id = (string) get_option( self::OPT_INSTALL_ID, '' );
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $id ) ) {
			$id = bin2hex( random_bytes( 16 ) );
			update_option( self::OPT_INSTALL_ID, $id, false );
		}
		return $id;
	}

	/**
	 * The fingerprint of an install from its home option, ABSPATH and
	 * install id. The home URL counts without its scheme (GitLab #577):
	 * home_url() takes https whenever the request came over https, so a
	 * site whose home option says http:// but that also answers on https
	 * had a fingerprint per scheme, and its state directory counted as
	 * missing in the requests of the other scheme (wp-cron, WP-CLI, an
	 * admin page over http).
	 */
	public static function install_fingerprint( string $home, string $abspath, string $id ): string {
		return hash( 'sha256', self::home_without_scheme( $home ) . "\n" . $abspath . "\n" . $id );
	}

	/**
	 * The fingerprints 1.0.0 computed for the same install: from
	 * untrailingslashit( home_url() ), with the https or the http scheme
	 * of the request that wrote the marker.
	 *
	 * @return string[]
	 */
	public static function legacy_install_fingerprints( string $home, string $abspath, string $id ): array {
		$rest = self::home_without_scheme( $home );
		return array(
			hash( 'sha256', 'https://' . $rest . "\n" . $abspath . "\n" . $id ),
			hash( 'sha256', 'http://' . $rest . "\n" . $abspath . "\n" . $id ),
		);
	}

	/**
	 * The home URL without its scheme and trailing slash, as set_url_scheme()
	 * and untrailingslashit() cut it.
	 */
	private static function home_without_scheme( string $home ): string {
		return rtrim( (string) preg_replace( '#^\w+://#', '', trim( $home ) ), '/\\' );
	}

	public function state_ok(): bool {
		return self::site_supported() && StateDir::OK === $this->state_status();
	}

	/**
	 * Create a state directory and record it.
	 *
	 * @throws RuntimeException When no place is writable.
	 */
	public function create_state_dir(): string {
		if ( ! self::site_supported() ) {
			throw new RuntimeException( 'Kamra Backup works on the main site of a multisite network only' );
		}
		// sanitize_textarea_field(), not sanitize_text_field(): it collapses
		// no runs of spaces in a path without %XX codes (GitLab #1020)
		$docroot    = isset( $_SERVER['DOCUMENT_ROOT'] ) ? sanitize_textarea_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : '';
		$docroot    = '' === $docroot ? ABSPATH : $docroot;
		$candidates = array();
		if ( defined( 'KAMRA_BACKUP_STATE_DIR' ) ) {
			$candidates[] = (string) KAMRA_BACKUP_STATE_DIR;
		}
		$candidates[] = dirname( rtrim( $docroot, '/' ) );
		$candidates[] = dirname( rtrim( ABSPATH, '/' ) );
		$uploads      = wp_upload_dir(); // creates uploads/ on a fresh site
		$dir          = StateDir::create( $candidates, $docroot, (string) $uploads['basedir'], $this->fingerprint(), $this->install_print() );
		update_option( StateDir::OPTION, $dir, false );
		$this->store = null;
		return $dir;
	}

	/**
	 * The administrator's repair: a new state directory. The site key was in
	 * the old one, so the pairing is dropped and the site must pair again.
	 * The service is not told (GitLab #750): the old directory is missing
	 * or not this install's by its fingerprint, and its key may be a copy's
	 * (a database clone, or a copy of the site under another address, which
	 * the plugin cannot tell from a site that moved), whose disconnect would
	 * cut off the site it was copied from; an unwritable directory that is
	 * this install's keeps the connection when it is fixed instead. Returns
	 * whether a pairing was dropped: its site stays connected on the
	 * service until it is disconnected there.
	 *
	 * @throws RuntimeException When no place is writable.
	 */
	public function repair_state(): bool {
		$dropped = '' !== (string) get_option( Pairing::OPT_SITE_ID, '' );
		foreach ( Pairing::OPTIONS as $o ) {
			delete_option( $o );
		}
		// The old directory goes too (its key, its store, a failed restore's
		// tables), but only if it is ours: a clone's option may point at
		// another install's directory. Ours also after a change of the home
		// URL, which changes the fingerprint (GitLab #657).
		$old = $this->state_dir();
		if ( '' !== $old && $this->removable( $old ) ) {
			$this->drop_restore_tables( $old );
			StateDir::remove( $old );
		}
		$this->create_state_dir();
		return $dropped;
	}

	private function removable( string $dir ): bool {
		return StateDir::removable( $dir, $this->fingerprint(), $this->legacy_fingerprints(), $this->install_print() );
	}

	/**
	 * Drop the restore table sets registered in the store of the state
	 * directory $dir before it goes (GitLab #659): a failed or canceled
	 * restore keeps its kbr tables (a copy of the snapshot's tables) until
	 * the next restore, a swap whose later step failed its kbo tables (the
	 * previous live tables), and once the store is gone nothing knows them.
	 * Only the registered sets: another install sharing the database may
	 * have tables of the same shape. Best effort: a store or a database
	 * that cannot be opened leaves them.
	 */
	private function drop_restore_tables( string $dir ): void {
		try {
			if ( ! Store::exists( $dir . '/state.sqlite' ) || ! Store::openable( $dir . '/state.sqlite' ) ) {
				return;
			}
			$kv = new Kv( Store::open( $dir . '/state.sqlite', Migrations::main() ) );
			if ( array() === Restore\TableSet::tokens( $kv ) ) {
				return;
			}
			$db = Db\Connection::open( ( new WpEnvironment( $dir ) )->db_params() );
			try {
				$db->query( 'SET SESSION foreign_key_checks = 0' ); // as the restore's own connection: a kbo table may still be referenced
				Restore\TableSet::drop_all( $db, $kv );
			} finally {
				$db->close();
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // the directory goes all the same
		}
	}

	/**
	 * The state directory, when it is usable.
	 *
	 * @throws RuntimeException When the state directory is not usable.
	 */
	public function require_state(): string {
		if ( ! self::site_supported() ) {
			throw new RuntimeException( 'Kamra Backup works on the main site of a multisite network only' );
		}
		if ( ! $this->state_ok() ) {
			throw new RuntimeException( 'the Kamra Backup state directory is ' . $this->state_status() );
		}
		return $this->state_dir();
	}

	public function pairing(): Pairing {
		return new Pairing( $this->require_state() );
	}

	/**
	 * Uninstall for the current site: the site disconnected on the service
	 * when the state directory is this install's and paired (best effort,
	 * GitLab #750), the state directory (only if it is this install's,
	 * also after a change of the home URL) with the restore table sets its
	 * store registered, and the options.
	 */
	public function uninstall_site(): void {
		$dir = $this->state_dir();
		if ( '' !== $dir && $this->state_ok() ) {
			// disconnect on the service first, best effort (GitLab #750):
			// only from this install's own directory by its full
			// fingerprint, never with the key a copy of the site carried
			// along (a clone, or a copy under another address), which
			// would disconnect the site it was copied from
			$this->tell_disconnect( new Pairing( $dir ), self::UNINSTALL_DISCONNECT_TIMEOUT );
		}
		if ( '' !== $dir && $this->removable( $dir ) ) {
			$this->drop_restore_tables( $dir );
			StateDir::remove( $dir );
		}
		foreach ( self::OPTIONS as $o ) {
			delete_option( $o );
		}
	}

	/**
	 * The main store (opened once per request). A file store moves to
	 * SQLite first where pdo_sqlite is there and no job runs
	 * (Store\ToSqlite, GitLab #1070); a move that fails leaves the file
	 * store, which is opened, and its reason for the restore's message.
	 *
	 * @throws RuntimeException When the state or pdo_sqlite is unavailable.
	 */
	public function store(): Store {
		if ( null === $this->store ) {
			$file = $this->require_state() . '/state.sqlite';
			if ( self::moves_stores() ) {
				try {
					ToSqlite::move( $file, Migrations::main() );
					$this->move_error = '';
				} catch ( \Throwable $e ) {
					$this->move_error = $e->getMessage();
				}
			}
			$this->store = Store::open( $file, Migrations::main() );
		}
		return $this->store;
	}

	/**
	 * Whether this request may move a file store to SQLite: the site's own
	 * PHP (web requests: the admin screens, the service's ticks), not
	 * WP-CLI by default, whose PHP may have pdo_sqlite where the site's
	 * has not (a SQLite store would then be blocked for the site). The
	 * filter kamra_backup_move_store changes it (true lets WP-CLI move it
	 * where its PHP is the site's).
	 */
	private static function moves_stores(): bool {
		return (bool) apply_filters( 'kamra_backup_move_store', 'cli' !== PHP_SAPI );
	}

	/**
	 * Whether the state directory is usable and has no main store yet: the
	 * read-only paths (the overview, wp kamra-backup status) then create
	 * none, so a WP-CLI PHP without pdo_sqlite never makes a file store
	 * for the site (GitLab #1070).
	 */
	public function store_missing(): bool {
		return null === $this->store && $this->state_ok() && ! Store::exists( $this->state_dir() . '/state.sqlite' );
	}

	public function jobs(): Jobs {
		return new Jobs( $this->store() );
	}

	/**
	 * Whether a store of the state directory exists as SQLite and cannot
	 * be opened, pdo_sqlite being missing (GitLab #120: a new store is a
	 * file store then, an existing one keeps its kind). The admin notice,
	 * Settings and Site Health say so.
	 */
	public function store_blocked(): bool {
		if ( Store::available() || ! self::site_supported() || ! $this->state_ok() ) {
			return false;
		}
		$dir = $this->state_dir();
		return ! Store::openable( $dir . '/state.sqlite' ) || ! Store::openable( $dir . '/nonces.sqlite' );
	}

	/**
	 * Whether restores cannot run here: the main store is a file store,
	 * and the restore's tables need SQLite (GitLab #120); without a store
	 * yet, whether a new one would be one (none is created). False when
	 * the store cannot be opened at all (that says so itself). The message
	 * is restores_unavailable_message().
	 */
	public function restores_unavailable(): bool {
		try {
			if ( $this->store_missing() ) {
				return Store::uses_files( $this->state_dir() . '/state.sqlite' );
			}
			return $this->store()->is_files();
		} catch ( \Throwable $e ) {
			unset( $e );
			return false;
		}
	}

	/**
	 * Why restores cannot run here (restores_unavailable(), GitLab #1070):
	 * pdo_sqlite is missing; or it is there and the state is still in a
	 * file store, which moves to SQLite once no job runs, or whose move
	 * failed in this request.
	 */
	public function restores_unavailable_message(): string {
		if ( ! Store::makes_sqlite() ) {
			return Restore\Requests::unavailable_message();
		}
		if ( '' !== $this->move_error ) {
			return Restore\Requests::move_failed_message( $this->move_error );
		}
		return Restore\Requests::move_pending_message();
	}



	/**
	 * After a (new) pairing the server holds nothing for this site: forget
	 * the committed manifest and table state, so the next backup is full,
	 * and the backup before automatic updates' record and fence, which
	 * name the earlier pairing's jobs (#477). Chunk ranges and the job
	 * history stay.
	 */
	public function forget_remote_state(): void {
		RemoteState::forget( $this->store() );
		$this->pre_update()->file()->forget();
	}

	/**
	 * Pair the site with a connect key (Settings → Connect).
	 *
	 * @throws RuntimeException With a message for the administrator.
	 */
	public function pair( string $server_url, string $connect_key ): void {
		$this->open_store_to_pair();
		$this->pairing()->pair( new WpTransport(), $server_url, $connect_key );
		$this->forget_remote_state();
		$this->forget_pairing_records();
	}

	/**
	 * Open the main store before a pairing reaches the service (GitLab
	 * #578): the service commits the pairing, and uses up the one-time
	 * key, before the site stores it, so a store that cannot be opened
	 * (pdo_sqlite missing, an unreadable file, a schema newer than the
	 * plugin) must stop the pairing first. Pairing opens the nonce store.
	 *
	 * @throws RuntimeException With a message for the administrator.
	 */
	private function open_store_to_pair(): void {
		$this->require_state();
		try {
			$this->store();
		} catch ( \Throwable $e ) {
			throw new RuntimeException( Pairing::store_error( $e ) );
		}
	}

	// -- settings ----------------------------------------------------------

	/**
	 * The settings; pre_update (a backup before automatic updates) is on
	 * until it is switched off.
	 *
	 * @return array{excludes:string,other_tables:bool,pre_update:bool}
	 */
	public function settings(): array {
		$s = get_option( self::OPT_SETTINGS, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'excludes'     => isset( $s['excludes'] ) ? (string) $s['excludes'] : '',
			'other_tables' => ! empty( $s['other_tables'] ),
			'pre_update'   => ! array_key_exists( 'pre_update', $s ) || ! empty( $s['pre_update'] ),
		);
	}

	public function config(): Config {
		$s        = $this->settings();
		$defaults = Config::defaults();
		$extra    = preg_split( '/\R/', $s['excludes'] );
		$values   = array(
			'excludes'        => array_merge( $defaults['excludes'], false === $extra ? array() : $extra ),
			'db_other_tables' => $s['other_tables'],
		);
		return new Config( (array) apply_filters( 'kamra_backup_config', $values + $defaults ) );
	}

	// -- backup before automatic updates (#115) ------------------------------

	/**
	 * The backup before automatic updates: its hooks and state, one per
	 * request (Backup\PreUpdateHook).
	 */
	public function pre_update(): Backup\PreUpdateHook {
		if ( null === $this->pre_update ) {
			$this->pre_update = new Backup\PreUpdateHook( $this );
		}
		return $this->pre_update;
	}

	// -- requests to the service (WP 2.1) -------------------------------------

	/**
	 * The signed client of the paired service.
	 *
	 * @throws RuntimeException When the site is not paired.
	 */
	public function client(): Protocol\Client {
		$pairing = $this->pairing();
		if ( ! $pairing->is_paired() ) {
			throw new RuntimeException( __( 'This site is not connected to wpKamra.', 'kamra-backup' ) );
		}
		return $pairing->client( new WpTransport() );
	}

	/**
	 * Ask the service for a backup now ("Back up now"): the job id, and
	 * whether the backup waits for the service to fetch the large files
	 * from the site's server first (GitLab #949; false from a service
	 * before 1.1.2, which does not say).
	 *
	 * @return array{job_id:string,after_pull:bool}
	 * @throws RuntimeException With a message for the administrator.
	 */
	public function request_backup(): array {
		$r = $this->client()->request_backup( wp_generate_uuid4() );
		return array(
			'job_id'     => (string) $r['job_id'],
			'after_pull' => (bool) $r['after_pull'],
		);
	}

	/**
	 * Whether the service serves archive requests (GitLab #124): its last
	 * authentic tick carried Wire::ARCHIVE_TICK_VERSION or later (1.1.0).
	 * Until a tick of the service came, or with a service before 1.1.0,
	 * the plugin does not offer them.
	 */
	public function archives_served(): bool {
		try {
			return $this->state_ok() && $this->pairing()->is_paired()
				&& ( new Kv( $this->store() ) )->int( Kv::SERVICE_TICK_VERSION ) >= Wire::ARCHIVE_TICK_VERSION;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Ask the service for a portable package or a raw download of a
	 * snapshot (Protocol\Client::request_archive): the link, shown once.
	 *
	 * @return array{id:string,kind:string,url:string,setup_code:string,ttl:int,max_downloads:int}
	 */
	public function request_archive( string $snapshot_id, string $kind, string $format, bool $include_restorer, string $path ): array {
		return $this->client()->request_archive( $snapshot_id, $kind, $format, $include_restorer, $path );
	}

	/**
	 * The restore this site asked for (Restore\Requests).
	 *
	 * @throws RuntimeException When the state directory or the store is not usable.
	 */
	public function restores(): Restore\Requests {
		return new Restore\Requests(
			new Kv( $this->store() ),
			$this->jobs(),
			function () {
				return $this->client();
			},
			! $this->store()->is_files(),
			$this->restores_unavailable_message()
		);
	}

	/**
	 * The restore of an existing site onto this fresh WordPress
	 * (Restore\FreshFlow).
	 *
	 * @throws RuntimeException When the state directory or the store is not usable.
	 */
	public function fresh(): Restore\FreshFlow {
		return new Restore\FreshFlow( new Kv( $this->store() ), $this->restores() );
	}

	/**
	 * Forget what belongs to the pairing that ends (GitLab #658): the
	 * restore this site asked for, the restore of an existing site with its
	 * decision and report, and the backup before automatic updates. The
	 * service of a new pairing knows none of their jobs (another site id):
	 * the Restore screen would wait for the old restore for good, or offer
	 * to start the old site's restore again.
	 *
	 * @throws RuntimeException When the state directory or the store is not usable.
	 */
	public function forget_pairing_records(): void {
		$kv = new Kv( $this->store() );
		foreach ( array( Restore\Requests::KV, Restore\Fresh::KV_JOB, Restore\Fresh::KV_DECISION, Restore\Fresh::KV_REPORT, Kv::SERVICE_TICK_VERSION ) as $key ) {
			$kv->delete( $key );
		}
		$file = $this->require_state() . '/' . Backup\PreUpdate::FILE;
		if ( file_exists( $file ) ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * Disconnect the site (Settings): first on the service (tell_disconnect,
	 * GitLab #750), then here, whatever the service answered: the site key,
	 * the pairing options and the pairing's records
	 * (forget_pairing_records). The backups on the service stay.
	 *
	 * @return array{paired:bool,service:bool,reason:string} as tell_disconnect()
	 * @throws RuntimeException When the state directory is not usable.
	 */
	public function disconnect(): array {
		$pairing = $this->pairing();
		$told    = $this->tell_disconnect( $pairing, self::DISCONNECT_TIMEOUT );
		$pairing->disconnect();
		try {
			$this->forget_pairing_records();
		} catch ( \Throwable $e ) {
			unset( $e ); // a store that cannot be opened: the next pairing, which needs it, forgets them
		}
		return $told;
	}

	/**
	 * Ask the service to disconnect this site (the signed disconnect, GitLab
	 * #750), so that it no longer counts against the account's sites and
	 * gets no more backups; best effort, never thrown. paired: there was a
	 * pairing to tell about. service: the service disconnected the site (or
	 * had already). Otherwise reason says why not, or is '' when the service
	 * is not known to take the request: no tick of
	 * Wire::DISCONNECT_TICK_VERSION or later came (a service before 1.1.0
	 * answers an unsigned not_found, which says no more than a proxy's
	 * error page; so it is tried all the same).
	 *
	 * @return array{paired:bool,service:bool,reason:string}
	 */
	private function tell_disconnect( Pairing $pairing, int $timeout ): array {
		if ( ! $pairing->is_paired() ) {
			return array(
				'paired'  => false,
				'service' => false,
				'reason'  => '',
			);
		}
		try {
			$known = ( new Kv( $this->store() ) )->int( Kv::SERVICE_TICK_VERSION ) >= Wire::DISCONNECT_TICK_VERSION;
		} catch ( \Throwable $e ) {
			$known = false;
		}
		try {
			$pairing->client( new WpTransport() )->disconnect( $timeout );
			return array(
				'paired'  => true,
				'service' => true,
				'reason'  => '',
			);
		} catch ( \Throwable $e ) {
			return array(
				'paired'  => true,
				'service' => false,
				'reason'  => $known ? $e->getMessage() : '',
			);
		}
	}

	// -- restore onto a fresh WordPress (WP 2.2) -------------------------------

	/**
	 * "Restore an existing site": pair this (fresh) WordPress with a restore
	 * key, as the key's site (repair) or as a new site (clone), and ask the
	 * service to restore the key's snapshot here (Restore\FreshFlow::begin).
	 * Returns the restore's job id.
	 *
	 * @throws RuntimeException With a message for the administrator.
	 */
	public function restore_existing_site( string $server_url, string $restore_key ): string {
		if ( is_multisite() ) {
			throw new RuntimeException( __( 'A site cannot be restored onto a multisite network. Install a single WordPress site for it.', 'kamra-backup' ) );
		}
		if ( $this->pairing()->is_paired() ) {
			throw new RuntimeException( __( 'This site is already connected to wpKamra. Disconnect it first to restore another site onto it.', 'kamra-backup' ) );
		}
		$this->open_store_to_pair();
		if ( $this->restores_unavailable() ) {
			// before the restore key is used up on the service (GitLab #120)
			throw new RuntimeException( $this->restores_unavailable_message() );
		}
		$r = $this->pairing()->pair_restore( new WpTransport(), $server_url, $restore_key );
		$this->forget_remote_state();
		$this->forget_pairing_records();
		return $this->fresh()->begin( $r['restore'] );
	}

	// -- ticks -------------------------------------------------------------

	public function context(): Context {
		$dir     = $this->require_state();
		$pairing = new Pairing( $dir );
		return new Context(
			$this->store(),
			$this->config(),
			new WpEnvironment( $dir ),
			static function () use ( $pairing ) {
				return $pairing->client( new WpTransport() );
			},
			$dir . '/tmp'
		);
	}

	public function tick_handler(): TickHandler {
		$dir = $this->state_ok() ? $this->state_dir() : '';
		return new TickHandler(
			function () {
				return $this->pairing()->keys();
			},
			static function () use ( $dir ) {
				if ( '' === $dir ) {
					throw new RuntimeException( 'no state directory' );
				}
				return NonceStore::open( $dir . '/nonces.sqlite' );
			},
			new TickLock( ( '' === $dir ? sys_get_temp_dir() : $dir ) . '/tick.lock' ),
			function () {
				return new Runner( $this->context(), PhaseRegistry::standard() );
			},
			function ( int $version ) {
				$kv = new Kv( $this->store() );
				if ( $kv->int( Kv::SERVICE_TICK_VERSION ) !== $version ) {
					$kv->set( Kv::SERVICE_TICK_VERSION, (string) $version );
				}
			}
		);
	}
}
