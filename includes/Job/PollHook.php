<?php
/**
 * The WordPress glue of a site that asks the service for its steps (GitLab
 * #122, docs/PLUGIN.md "Asking for work"): the WP-Cron event, the request
 * of the site to itself, the command line and the buttons that start a
 * PollLoop, and what follows when one ends.
 *
 * A site that the service drives itself has the event once an hour. It
 * looks at a file and does nothing more; only when a tick said that the site
 * is to ask, or when the service has sent none for more than a day, does the
 * site ask, once a day, who drives it. A site that is not connected has no event and sends nothing, and
 * neither does one whose administrator chose "Never ask the service for
 * work" (off()).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Job;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use Throwable;
use KamraBackup\Plugin;
use KamraBackup\State\Pairing;
use KamraBackup\State\StateDir;
use KamraBackup\Wire;

/**
 * Asking for work: WP-Cron, loopback, CLI, buttons.
 */
final class PollHook {

	/** The WP-Cron event. */
	const EVENT = 'kamra_backup_poll';
	/** Its schedule while the site asks for its steps; hourly otherwise. */
	const SCHEDULE = 'kamra_backup_poll';
	const EVERY    = 300;
	const HOURLY   = 'hourly';
	/** Seconds: a site that the service drives and that is told to ask again within them waits for the end of the service's probe. */
	const PROBED = 120;
	/** The admin-ajax.php action of the site's request to itself. */
	const ACTION = 'kamra_backup_work';
	/** The header that carries the token of one to wp-cron.php, which ends at once when a request has a body. */
	const HEADER = 'X-Kamra-Backup-Work';
	/** The functions of PHP that end the request while its process goes on: PHP-FPM's and LiteSpeed's. */
	const FINISH = array( 'fastcgi_finish_request', 'litespeed_finish_request' );
	/** Seconds the command line works at most: the service's own limit for a job. */
	const CLI_SECONDS = 43200;

	/** @var Plugin */
	private $plugin;
	/** @var bool|null while an automatic update waits: whether another process works (null: not tried yet) */
	private $kicked;

	/** @var bool|null tests: whether this process counts as one of the web server */
	private static $web;
	/** @var callable():void|null tests: in place of exit */
	private static $leave;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Tests: what kind of process this is, and what ends it.
	 */
	public static function set_process( ?bool $web, ?callable $leave ): void {
		self::$web   = $web;
		self::$leave = $leave;
	}

	/** Whether a request to the web server runs this process. */
	private static function web(): bool {
		return null !== self::$web ? self::$web : Sapi::web();
	}

	/**
	 * How long this process may ask and work before the next one goes on.
	 * Where PHP cannot end the request before its process, the server waits
	 * for a process that prints nothing, and its patience may be short:
	 * Apache's mod_fcgid ends one after 40 seconds (FcgidIOTimeout), CGI and
	 * mod_proxy after 60 (TimeOut). The next process would then never be
	 * started (GitLab #1230).
	 */
	private static function seconds(): int {
		return self::web() && ! array_filter( self::FINISH, 'function_exists' ) ? PollLoop::BRIEF : PollLoop::SECONDS;
	}

	/**
	 * "Never ask the service for work" (Settings).
	 */
	public function off(): bool {
		return $this->plugin->settings()['never_ask'];
	}

	public function register(): void {
		add_filter( 'cron_schedules', array( $this, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval -- five minutes: only a site that the service cannot reach uses it
		add_action( self::EVENT, array( $this, 'on_event' ) );
		add_action( 'init', array( $this, 'keep_event' ) );
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( $this, 'on_kick' ) );
		add_action( 'wp_loaded', array( $this, 'on_cron_kick' ), PHP_INT_MAX );
	}

	/**
	 * @param mixed $schedules
	 * @return array<string,array{interval:int,display:string}>
	 */
	public function schedules( $schedules ): array {
		$schedules                   = is_array( $schedules ) ? $schedules : array();
		$schedules[ self::SCHEDULE ] = array(
			'interval' => self::EVERY,
			'display'  => 'Kamra Backup', // a name: the filter runs before translations may be loaded
		);
		return $schedules;
	}

	// -- the event -------------------------------------------------------------

	/**
	 * The event is there (action init): a connection made by an older version
	 * has none, and a restored database brings the cron list of its
	 * snapshot. Looked at where it costs no visitor anything; wp-cron.php
	 * runs for WordPress's own events every hour. A site that asks for its
	 * steps goes on when it said it would, which may be now: a restore's
	 * process that was killed right after the database was switched. A site
	 * that is never to ask has none.
	 */
	public function keep_event(): void {
		if ( ! wp_doing_cron() && ! is_admin() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$there = false !== wp_next_scheduled( self::EVENT );
		if ( $there && $this->off() ) {
			self::unschedule();
		} elseif ( ! $there && '' !== (string) get_option( Pairing::OPT_SITE_ID, '' ) ) {
			$state = $this->state();
			$this->schedule( null !== $state && $state->polls() ? max( time(), $state->due_at() ) : 0 );
		}
	}

	/**
	 * The event at $at (0: soon, at a random time, so that many sites updated
	 * together do not come together), at the interval that fits who drives
	 * the site.
	 */
	public function schedule( int $at = 0 ): void {
		if ( $this->off() ) {
			return;
		}
		$state    = $this->state();
		$schedule = null !== $state && $state->polls() ? self::SCHEDULE : self::HOURLY;
		$next     = wp_next_scheduled( self::EVENT );
		if ( false !== $next && wp_get_schedule( self::EVENT ) === $schedule && ( 0 === $at || abs( $next - $at ) <= 10 ) ) {
			return;
		}
		if ( 0 === $at ) {
			$at = time() + wp_rand( 60, self::SCHEDULE === $schedule ? self::EVERY : HOUR_IN_SECONDS );
		}
		self::unschedule();
		wp_schedule_event( $at, $schedule, self::EVENT );
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::EVENT );
	}

	/**
	 * The event: start the loop in a request of its own, so that the site's
	 * other events are not held up, or run it here when such a request does
	 * not arrive. After a restore's step this process ends here: wp-cron.php
	 * would go on with other plugins' events, on code from before the step.
	 */
	public function on_event(): void {
		$cron  = get_transient( 'doing_cron' );
		$state = $this->off() ? null : $this->state();
		if ( null === $state || ( ! self::web() && ! $state->polls() && StateDir::foreign( $this->plugin->state_dir() ) ) ) {
			return; // php wp-cron.php by root, say: even looking would leave its files here
		}
		if ( ! $state->due( time() ) ) {
			return;
		}
		if ( ! $state->polls() ) {
			$this->question( $state );
			return;
		}
		if ( $this->kick( $state ) || ! $this->may_work() ) {
			return;
		}
		$loop = $this->loop( $state );
		$this->follow( $state, $loop->run( 'cron', self::seconds() ), $loop->restored() );
		if ( $loop->restored() ) {
			if ( false !== $cron && get_transient( 'doing_cron' ) === $cron ) {
				delete_transient( 'doing_cron' ); // as wp-cron.php does at its end: the next call need not wait a minute
			}
			self::leave();
		}
	}

	/**
	 * End this process.
	 */
	private static function leave(): void {
		if ( null !== self::$leave ) {
			call_user_func( self::$leave );
			return;
		}
		exit;
	}

	/**
	 * The daily question of a site that has heard nothing of the service:
	 * who drives it. It takes no step with it; when the answer is that the
	 * site has to ask, that begins now. When the service first looks whether
	 * it reaches the site, the question is asked again after that.
	 */
	private function question( PollState $state ): void {
		if ( ! $this->may_work() ) {
			return;
		}
		$this->loop( $state )->run( 'cron', self::seconds(), INF, true );
		if ( $state->polls() ) {
			$this->start( $state );
		} else {
			$this->schedule_next( $state );
		}
	}

	/**
	 * The event when the service said to ask again; for a site that it
	 * drives, some time in the next hour unless it is about to say more.
	 */
	private function schedule_next( PollState $state ): void {
		$this->schedule( $state->polls() || self::probed( $state ) ? max( time(), $state->due_at() ) : 0 );
	}

	/**
	 * Whether the service, when it was asked last, was looking at the site's
	 * address or about to: it names a time that short to a site it drives
	 * itself only then.
	 */
	private static function probed( PollState $state ): bool {
		$next = $state->read()['next'];
		return $next > 0 && $next <= self::PROBED;
	}

	// -- the site's request to itself ----------------------------------------------

	/**
	 * The request arrived (admin-ajax.php). Without a valid token it is a 404.
	 */
	public function on_kick(): void {
		$state = $this->off() ? null : $this->state();
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the token is the check: this request has no session
		$id    = null === $state ? '' : $this->kicker( $state )->check( $token, time() );
		if ( null === $state || '' === $id ) {
			wp_die( '', '', array( 'response' => 404 ) );
			return;
		}
		$this->take_kick( $state, $id, Kicker::AJAX );
		wp_die( '', '', array( 'response' => 200 ) );
	}

	/**
	 * The request arrived at wp-cron.php (action wp_loaded): nothing of the
	 * site's cron runs in it. Without a valid token wp-cron.php goes on as
	 * if the header were not there.
	 */
	public function on_cron_kick(): void {
		if ( ! isset( $_SERVER['HTTP_X_KAMRA_BACKUP_WORK'] ) || ! wp_doing_cron() ) {
			return;
		}
		$state = $this->off() ? null : $this->state();
		$id    = null === $state ? '' : $this->kicker( $state )->check( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_KAMRA_BACKUP_WORK'] ) ), time() );
		if ( null === $state || '' === $id ) {
			return;
		}
		$this->take_kick( $state, $id, Kicker::CRON );
		self::leave();
	}

	/**
	 * What a request with a valid token does, by either way.
	 */
	private function take_kick( PollState $state, string $id, string $way ): void {
		$kicker = $this->kicker( $state );
		$kicker->arrived( $id, $way ); // first: the sender waits two seconds for it
		try {
			self::detach();
			if ( $state->due( time() ) ) {
				$loop = $this->loop( $state );
				$r    = $loop->run( 'loopback', self::seconds() );
				$this->follow( $state, $r, $loop->restored() );
			}
		} catch ( Throwable $e ) {
			$kicker->broke( $id, $way );
			throw $e; // into the host's error log
		}
	}

	/**
	 * The sender has its answer and does not wait for this process.
	 */
	private static function detach(): void {
		Host::outlive_client();
		Plugin::raise_memory(); // as for a tick (Rest\Routes)
		foreach ( self::FINISH as $finish ) {
			if ( function_exists( $finish ) ) {
				$finish(); // as wp-cron.php does
				break;
			}
		}
	}

	// -- an open page of wp-admin ----------------------------------------------------

	/**
	 * Whether the site's requests to itself do not arrive, so that an open
	 * page is of use (Admin\PageSteps).
	 */
	public function cut_off(): bool {
		$state = $this->state();
		return null !== $state && $this->kicker( $state )->lost();
	}

	/**
	 * A call of an open page, which is answered already: the loop runs here.
	 * The page's next call goes on, in a new process and after a few
	 * seconds, so none is started and the service is not told that nobody
	 * follows; should the page be closed, the event does. The copy of a site
	 * that is not driven only asks who is.
	 */
	public function from_page( PollState $state ): void {
		self::detach();
		$loop  = $this->loop( $state );
		$other = Wire::COPY_OTHER === $state->read()['copy'];
		if ( $other ) {
			$state->hurry_done(); // the last question leaves it, and every call would ask
		}
		$r = $loop->run( Wire::WORK_VIA_ADMIN, self::seconds(), INF, $other );
		if ( PollLoop::GOES_ON === $r['outcome'] ) {
			$this->schedule( $loop->restored() ? $this->event_in_a_restore() : 0 );
		} elseif ( PollLoop::LOCKED !== $r['outcome'] ) {
			$this->schedule_next( $state );
		}
	}

	/**
	 * What follows a loop that ended, its lock released: the next process
	 * when there is or may be another step (also one that somebody asked for
	 * while it ended), else the event when the site has to ask again.
	 *
	 * @param array{outcome:string,steps:int,error:string} $r
	 * @param bool                                          $restored whether this process ran a restore's step
	 * @return bool whether the work goes on in another process
	 */
	private function follow( PollState $state, array $r, bool $restored = false ): bool {
		if ( PollLoop::LOCKED === $r['outcome'] ) {
			return true; // the process that holds the lock goes on
		}
		if ( PollLoop::GOES_ON === $r['outcome'] || $state->hurried() ) {
			$this->schedule( $restored ? $this->event_in_a_restore() : 0 ); // should the next process be killed
			if ( $this->kick( $state ) ) {
				return true;
			}
			// No process follows this one before the next event: the service
			// gets the answer now and gives no step with it.
			if ( null !== $state->answer() ) {
				$this->loop( $state )->run( self::web() ? 'cron' : 'cli', self::seconds(), INF, true );
			}
			$state->hurry();
			$this->schedule( time() );
			return false;
		}
		$this->schedule_next( $state );
		return false;
	}

	/**
	 * When the event has to come while a restore runs: in a minute, not in
	 * five. When its next process is killed, the site may be half restored
	 * until somebody asks. An event that comes within 90 seconds stays where
	 * it is, so that not every step writes the cron list.
	 */
	private function event_in_a_restore(): int {
		$next = wp_next_scheduled( self::EVENT );
		return false !== $next && $next > time() && $next <= time() + 90 ? $next : time() + 60;
	}

	/**
	 * Ask at once: a backup or a restore was asked for on this site. Nothing
	 * happens on a site that the service drives itself.
	 */
	public function soon(): void {
		try {
			$state = $this->off() ? null : $this->state();
			if ( null !== $state && ( $state->polls() || $state->wanted( time() ) ) ) {
				$this->start( $state );
			}
		} catch ( Throwable $e ) {
			unset( $e ); // the request was accepted; the event asks later
		}
	}

	/**
	 * The site was connected without the check of its address: from now on it
	 * asks for its steps.
	 */
	public function begin(): void {
		$state = $this->state();
		if ( null !== $state ) {
			$state->write(
				array(
					'drive'      => Wire::DRIVE_POLL,
					'unverified' => true,
				)
			);
			$this->start( $state );
		}
	}

	private function start( PollState $state ): void {
		$state->hurry();
		$this->schedule();
		if ( ! $this->kick( $state ) ) {
			$this->schedule( time() );
		}
	}

	private function kick( PollState $state ): bool {
		$kicker = $this->kicker( $state );
		return $kicker->works() && $kicker->kick();
	}

	// -- the command line ------------------------------------------------------------

	/**
	 * wp kamra-backup work: ask and work in this process, whoever drives the
	 * site and whether or not asking is due. $wait: until the site has no
	 * job, else until there is no step for a while. goes_on: a restore's next
	 * step, which this process may not run, runs in one of the web server.
	 * looks: the service drives the site, but looks at its address or is about to.
	 *
	 * @return array{outcome:string,steps:int,error:string,goes_on:bool,looks:bool}
	 * @throws \RuntimeException When the site is not paired or its state cannot be opened.
	 */
	public function work( bool $wait ): array {
		$state = $this->state();
		if ( null === $state ) {
			throw new \RuntimeException( __( 'This site is not connected to wpKamra.', 'kamra-backup' ) );
		}
		if ( $this->plugin->store_missing() ) {
			throw new \RuntimeException( 'no state store' ); // never made here, by a PHP that may lack pdo_sqlite (GitLab #1070)
		}
		$this->plugin->store();
		$r = $this->loop( $state )->run( 'cli', self::CLI_SECONDS, $wait ? INF : PollLoop::SECONDS );
		return $r + array(
			'looks'   => PollLoop::PUSH === $r['outcome'] && self::probed( $state ),
			'goes_on' => $this->follow( $state, $r ),
		);
	}

	/**
	 * Whether this process may run steps. One of the command line (php
	 * wp-cron.php, wp cron event run) may be another user, whose files the
	 * site could not read, or a PHP that cannot open the site's store.
	 */
	private function may_work(): bool {
		if ( self::web() ) {
			return true;
		}
		try {
			if ( StateDir::foreign( $this->plugin->state_dir() ) || $this->plugin->store_missing() ) {
				return false;
			}
			$this->plugin->store();
			return true;
		} catch ( Throwable $e ) {
			return false;
		}
	}

	// -- before an automatic update ----------------------------------------------------

	/**
	 * The wait for the backup before an automatic update (PreUpdate): $seconds
	 * pass. On a site that asks for its steps somebody has to ask meanwhile:
	 * a process of its own, or this one, for at most $left seconds, but
	 * never a restore's step, which would replace files under the update.
	 * Whether this process did.
	 */
	public function while_waiting( float $seconds, float $left ): bool {
		$start = microtime( true );
		$here  = false;
		try {
			$state = $this->off() ? null : $this->state();
			if ( null !== $state && $state->polls() ) {
				if ( null === $this->kicked ) {
					$state->hurry();
					$this->kicked = $this->kick( $state );
				}
				if ( ! $this->kicked && $left >= 1 && $this->may_work() ) {
					$here = true;
					$loop = $this->loop( $state, false );
					$loop->run( 'cron', $left );
					if ( null !== $state->answer() ) {
						$loop->run( 'cron', self::seconds(), INF, true );
					}
				}
			}
		} catch ( Throwable $e ) {
			unset( $e ); // the update goes ahead whatever happens
		}
		Host::pause( $seconds - ( microtime( true ) - $start ) );
		return $here;
	}

	// -- parts ---------------------------------------------------------------------------

	/**
	 * The state of a connected site, else null: a site that is not connected,
	 * or whose state directory is not usable, asks for nothing.
	 */
	public function state(): ?PollState {
		if ( ! $this->plugin->state_ok() ) {
			return null;
		}
		$pairing = $this->plugin->pairing();
		return $pairing->is_paired() ? new PollState( $this->plugin->state_dir(), $pairing->site_id() ) : null;
	}

	private function kicker( PollState $state ): Kicker {
		return new Kicker( $state, $this->plugin->pairing()->secret_key(), array( $this, 'send' ), array( Host::class, 'pause' ) );
	}

	/**
	 * Send the site's request to itself, without waiting for its answer
	 * (WordPress's HTTP API still takes about a second).
	 */
	public function send( string $token, string $way ): void {
		$ajax = Kicker::AJAX === $way;
		wp_remote_post(
			$ajax ? add_query_arg( array( 'action' => self::ACTION ), admin_url( 'admin-ajax.php' ) ) : site_url( 'wp-cron.php' ),
			array(
				'timeout'     => 0.01,
				'blocking'    => false,
				'redirection' => 0,
				'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own loopback setting, as wp-cron's
			) + ( $ajax ? array( 'body' => array( 'token' => $token ) ) : array( 'headers' => array( self::HEADER => $token ) ) )
		);
	}

	private function loop( PollState $state, bool $restores = true ): PollLoop {
		$dir = $this->plugin->state_dir();
		return new PollLoop(
			$state,
			new TickLock( $dir . '/poll.lock' ),
			new TickLock( $dir . '/tick.lock' ),
			function () {
				return $this->plugin->client();
			},
			function () {
				return $this->plugin->runner();
			},
			$this->instance( $dir ),
			function ( int $version ) {
				$this->plugin->note_service( $version );
			},
			$restores && self::web(),
			array( Host::class, 'pause' ),
			null,
			isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : null
		);
	}

	/**
	 * This installation among copies of the site: the install print, the host
	 * and the site key's file. Where the host's name changes with every
	 * deployment, the filter kamra_backup_instance gives a name that stays.
	 * Every way of asking comes through here, so nothing in it may throw; a
	 * host that hides its name (GitLab #1226) is told from another by the
	 * rest.
	 */
	private function instance( string $dir ): string {
		$inode = function_exists( 'fileinode' ) ? @fileinode( $dir . '/' . Pairing::KEY_FILE ) : 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$own   = Host::name() . "\n" . (int) $inode;
		try {
			$name = (string) apply_filters( 'kamra_backup_instance', $own );
		} catch ( Throwable $e ) {
			$name = $own;
		}
		return substr( hash( 'sha256', $this->plugin->install_print() . "\n" . $name ), 0, 32 );
	}
}
