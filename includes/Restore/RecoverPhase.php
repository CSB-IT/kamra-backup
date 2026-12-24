<?php
/**
 * After a restore onto a fresh WordPress (WP 2.2; Restore\Fresh): the
 * database upgrade, the loopback health check and the recovery-mode style
 * reactivation of the snapshot's theme and plugins. Nothing else restores
 * do: an in-place restore returns at once. Nothing is updated: the
 * administrator updates core, plugins and themes in WordPress afterwards.
 *
 * Steps (cursor "step"):
 *  - enter: the earlier phases of this request switched the files and the
 *    tables under a WordPress whose code and options were loaded before, so
 *    the work starts in the next tick (a new request);
 *  - upgrade: WordPress's database upgrade (wp_upgrade()) when the
 *    database is older than the core: always after "keep current core", a
 *    no-op after an exact restore;
 *  - base: a loopback round with nothing of the snapshot switched on (the
 *    db_swap phase left only this plugin active and no theme). No answer at
 *    all: the check cannot run here, so the snapshot's theme and plugins
 *    are switched on as they were, unverified, and the report says so; an
 *    error: the site is broken without any extension, nothing is switched
 *    on and the report says so;
 *  - theme: the snapshot's theme switched back on and checked; when it is
 *    missing or breaks the site, WordPress's default theme (if installed)
 *    takes its place and it is listed;
 *  - plugins: the snapshot's active plugins one by one in their order, each
 *    switched on and checked; one that breaks the site (an error status of
 *    the front page or admin-ajax.php) is switched off again and listed,
 *    like WordPress's recovery mode pauses it; this plugin itself is never
 *    touched;
 *  - report: the listing into the job (warnings, the tick's final message)
 *    and into the key-value store for the admin screens (Fresh::KV_REPORT).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

use KamraBackup\Job\Context;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\Job;
use KamraBackup\Job\Phase;
use KamraBackup\Wire\Paths;

/**
 * The fresh restore's recover phase.
 */
final class RecoverPhase implements Phase {

	/** Health verdicts. */
	const OK         = 'ok';
	const FAILED     = 'failed';
	const UNVERIFIED = 'unverified';

	/** Why an extension was left switched off. */
	const REASON_FATAL   = 'fatal';
	const REASON_MISSING = 'missing';
	const REASON_DOWN    = 'site_down';

	/** @var string this request's token ('' until asked) */
	private static $request = '';

	/** @var Context */
	private $ctx;

	public function __construct( Context $ctx ) {
		$this->ctx = $ctx;
	}

	/**
	 * A random token of the current request (PHP state lives one request).
	 */
	public static function request_token(): string {
		if ( '' === self::$request ) {
			self::$request = bin2hex( random_bytes( 8 ) );
		}
		return self::$request;
	}

	/**
	 * Tests: behave as if a new request started.
	 */
	public static function new_request(): void {
		self::$request = '';
	}

	public function step( Job $job, Deadline $deadline ): bool {
		if ( ! RestoreTarget::of( $job )->recovers() ) {
			return true;
		}
		while ( ! $deadline->expired() ) {
			switch ( $job->cursor( 'step', 'enter' ) ) {
				case 'enter':
					$req = (string) $job->cursor( 'req', '' );
					if ( '' === $req || self::request_token() === $req ) {
						$job->set_cursor( 'req', self::request_token() );
						return false;
					}
					$job->set_cursor( 'step', 'upgrade' );
					break;
				case 'upgrade':
					$up = $this->ctx->env->upgrade_database();
					$job->set_run( 'db_upgrade', $up );
					if ( $up['from'] !== $up['to'] ) {
						$job->count( 'restore_db_upgraded' );
					}
					$job->set_cursor( 'step', 'base' );
					break;
				case 'base':
					$this->base( $job );
					break;
				case 'theme':
					$this->theme( $job );
					$job->set_cursor( 'step', 'plugins' );
					break;
				case 'plugins':
					$this->plugin( $job );
					break;
				case 'report':
					$this->report( $job );
					$job->set_cursor( 'step', 'done' );
					break;
				default:
					return true;
			}
			$this->ctx->checkpoint( $job );
		}
		return false;
	}

	/**
	 * One loopback round: ok, failed (an error status) or unverified (no
	 * answer from the front page).
	 */
	private function probe( Job $job ): string {
		$r = $this->ctx->env->loopback();
		$job->count( 'restore_health_checks' );
		if ( $r['front'] >= 500 || $r['admin'] >= 500 ) {
			return self::FAILED;
		}
		if ( $r['front'] <= 0 ) {
			$job->set_run( 'health_error', substr( $r['error'], 0, 300 ) );
			return self::UNVERIFIED;
		}
		return self::OK;
	}

	private function base( Job $job ): void {
		$h = $this->probe( $job );
		$job->set_run( 'health', $h );
		if ( self::OK === $h ) {
			$job->set_cursor( 'step', 'theme' );
			return;
		}
		$theme   = $this->theme_values( $job );
		$plugins = (array) $job->run( 'fresh_plugins', array() );
		if ( self::UNVERIFIED === $h ) {
			// the check cannot run on this host: as the snapshot had it
			if ( '' !== $theme['stylesheet'] ) {
				$this->ctx->env->set_option( 'template', $theme['template'] );
				$this->ctx->env->set_option( 'stylesheet', $theme['stylesheet'] );
			}
			$active = array();
			foreach ( $plugins as $p ) {
				if ( (string) $p === $this->ctx->env->plugin_basename() ) {
					continue;
				}
				if ( $this->installed_plugin( (string) $p ) ) {
					$active[] = (string) $p;
				} else {
					$this->left_off( $job, 'plugin', (string) $p, self::REASON_MISSING );
				}
			}
			$this->set_active( $active );
			$job->warn( 'restore_health_unverified', '', (string) $job->run( 'health_error', '' ) );
		} else {
			if ( '' !== $theme['stylesheet'] ) {
				$this->left_off( $job, 'theme', $theme['stylesheet'], self::REASON_DOWN );
			}
			foreach ( $plugins as $p ) {
				if ( (string) $p !== $this->ctx->env->plugin_basename() ) {
					$this->left_off( $job, 'plugin', (string) $p, self::REASON_DOWN );
				}
			}
			$job->warn( 'restore_health_failed', '', 'the site answers with an error without any of the snapshot\'s plugins or themes' );
		}
		$job->set_cursor( 'step', 'report' );
	}

	/**
	 * @return array{template:string,stylesheet:string}
	 */
	private function theme_values( Job $job ): array {
		$t   = (array) $job->run( 'fresh_theme', array() );
		$tpl = isset( $t['template'] ) ? (string) $t['template'] : '';
		$css = isset( $t['stylesheet'] ) && '' !== $t['stylesheet'] ? (string) $t['stylesheet'] : $tpl;
		return array(
			'template'   => '' === $tpl ? $css : $tpl,
			'stylesheet' => $css,
		);
	}

	private function theme( Job $job ): void {
		$t = $this->theme_values( $job );
		if ( '' === $t['stylesheet'] ) {
			return;
		}
		$env = $this->ctx->env;
		if ( ! $env->extension_exists( 'theme', $t['stylesheet'] ) || ! $env->extension_exists( 'theme', $t['template'] ) ) {
			$this->left_off( $job, 'theme', $t['stylesheet'], self::REASON_MISSING );
			$this->fall_back( $job );
			return;
		}
		// noted before the switch, so a tick that dies before the verdict
		// leads to this step again (the cursor is still 'theme')
		$env->set_option( 'template', $t['template'] );
		$env->set_option( 'stylesheet', $t['stylesheet'] );
		$h = $this->probe( $job );
		if ( self::FAILED === $h ) {
			$this->left_off( $job, 'theme', $t['stylesheet'], self::REASON_FATAL );
			$this->fall_back( $job );
		} elseif ( self::UNVERIFIED === $h ) {
			$job->warn( 'restore_health_unverified', 'theme ' . $t['stylesheet'], (string) $job->run( 'health_error', '' ) );
		}
	}

	/**
	 * WordPress's default theme instead of a missing or broken one, when it
	 * is installed and works; else no theme (an empty front page, but a
	 * working wp-admin to pick one).
	 */
	private function fall_back( Job $job ): void {
		$env = $this->ctx->env;
		$fb  = $env->fallback_theme();
		$env->set_option( 'template', $fb );
		$env->set_option( 'stylesheet', $fb );
		if ( '' !== $fb && self::FAILED === $this->probe( $job ) ) {
			$env->set_option( 'template', '' );
			$env->set_option( 'stylesheet', '' );
			$fb = '';
		}
		$job->set_run( 'fallback_theme', $fb );
	}

	/**
	 * Switch on the next of the snapshot's plugins and check it. The
	 * plugin is noted as being probed (checkpointed) before it is switched
	 * on: a tick that dies between the switch and the verdict leaves the
	 * note, and the next tick probes it again instead of leaving it on
	 * unchecked.
	 */
	private function plugin( Job $job ): void {
		$probing = $job->cursor( 'probing' );
		if ( null !== $probing ) {
			$this->verdict( $job, (string) $probing ); // the tick that switched it on died before its verdict
			return;
		}
		$list = (array) $job->run( 'fresh_plugins', array() );
		$i    = (int) $job->cursor( 'i', 0 );
		if ( $i >= count( $list ) ) {
			$job->set_cursor( 'step', 'report' );
			return;
		}
		$p = (string) $list[ $i ];
		$job->set_cursor( 'i', $i + 1 );
		$job->work();
		if ( $p === $this->ctx->env->plugin_basename() ) {
			return; // never touched (db_swap left it active)
		}
		if ( ! $this->installed_plugin( $p ) ) {
			$this->left_off( $job, 'plugin', $p, self::REASON_MISSING );
			return;
		}
		$job->set_cursor( 'probing', $p );
		$this->ctx->checkpoint( $job );
		$this->set_active( array_merge( $this->active(), array( $p ) ) );
		$this->verdict( $job, $p );
	}

	/**
	 * Probe with $p switched on; switch it off again and list it when it
	 * breaks the site.
	 */
	private function verdict( Job $job, string $p ): void {
		if ( ! in_array( $p, $this->active(), true ) ) {
			$this->set_active( array_merge( $this->active(), array( $p ) ) );
		}
		$h = $this->probe( $job );
		if ( self::FAILED === $h ) {
			$this->set_active(
				array_values(
					array_filter(
						$this->active(),
						static function ( $x ) use ( $p ) {
							return $x !== $p;
						}
					)
				)
			);
			$this->left_off( $job, 'plugin', $p, self::REASON_FATAL );
		} elseif ( self::UNVERIFIED === $h ) {
			$job->warn( 'restore_health_unverified', 'plugin ' . $p, (string) $job->run( 'health_error', '' ) );
		} else {
			$job->count( 'restore_plugins_reactivated' );
		}
		$job->set_cursor( 'probing', null );
	}

	private function installed_plugin( string $p ): bool {
		return Paths::validate_rel( $p ) && '.php' === substr( $p, -4 ) && $this->ctx->env->extension_exists( 'plugin', $p );
	}

	/**
	 * @return string[]
	 */
	private function active(): array {
		$v = $this->ctx->env->get_option( 'active_plugins', array() );
		return array_values( array_filter( is_array( $v ) ? $v : array(), 'is_string' ) );
	}

	/**
	 * Store the active plugins: this plugin always among them, sorted as
	 * WordPress keeps them.
	 *
	 * @param string[] $plugins
	 */
	private function set_active( array $plugins ): void {
		$mine = $this->ctx->env->plugin_basename();
		if ( '' !== $mine && ! in_array( $mine, $plugins, true ) ) {
			$plugins[] = $mine;
		}
		$plugins = array_values( array_unique( $plugins ) );
		sort( $plugins );
		$this->ctx->env->set_option( 'active_plugins', $plugins );
	}

	private function left_off( Job $job, string $type, string $id, string $reason ): void {
		$list   = (array) $job->run( 'left_off', array() );
		$list[] = array(
			'type'   => $type,
			'id'     => $id,
			'reason' => $reason,
		);
		$job->set_run( 'left_off', $list );
		$job->count( 'restore_extensions_left_off' );
		$job->warn( 'restore_extension_left_off', $type . ' ' . $id, $reason );
	}

	/**
	 * The outcome for the administrator: the job's final message and the
	 * report the admin screens show (with the names from the compatibility
	 * listing).
	 */
	private function report( Job $job ): void {
		$names = array();
		foreach ( (array) ( ( (array) $job->run( 'compat', array() ) )['extensions'] ?? array() ) as $e ) {
			$names[ $e['type'] . ':' . $e['file'] ] = (string) $e['name'];
		}
		$left = array();
		$text = array();
		foreach ( (array) $job->run( 'left_off', array() ) as $e ) {
			$key    = $e['type'] . ':' . $e['id'];
			$name   = isset( $names[ $key ] ) ? $names[ $key ] : $e['id'];
			$left[] = $e + array( 'name' => $name );
			$text[] = $name;
		}
		$fresh = Fresh::recorded( $this->ctx->kv() );
		$this->ctx->kv()->set(
			Fresh::KV_REPORT,
			(string) json_encode(
				array(
					'job_id'         => $job->id(),
					'at'             => $this->ctx->now(),
					'mode'           => null === $fresh ? '' : $fresh['mode'],
					'core'           => Fresh::core( $job ),
					'db_upgrade'     => $job->run( 'db_upgrade', null ),
					'health'         => (string) $job->run( 'health', '' ),
					'fallback_theme' => (string) $job->run( 'fallback_theme', '' ),
					'left_off'       => $left,
				),
				JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
			)
		);
		if ( $text ) {
			$prev = (string) $job->run( 'notice', '' );
			$job->set_run( 'notice', ( '' === $prev ? '' : $prev . '; ' ) . 'switched off after the restore (missing or breaking the site): ' . implode( ', ', $text ) );
		}
	}
}
