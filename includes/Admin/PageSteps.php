<?php
/**
 * An open Backups or Restore page runs the site's steps (GitLab #122,
 * docs/PLUGIN.md "Steps from an open page"), where nothing else can: the
 * site asks for its steps, and its requests to itself do not arrive (a
 * password before the site, a firewall). The administrator's browser has
 * the password and reaches the site, so assets/steps.js calls this
 * admin-ajax.php action every few seconds. Each call is one process of the
 * loop that WP-Cron and the site's own request run too (Job\PollHook).
 *
 * A restore ends the administrator's session when it switches the database,
 * so the calls carry a token in place of a nonce. The page gets it only for
 * somebody who may use Kamra Backup here. It says no more than "look
 * whether a step is due", which every visitor's page view does through
 * WP-Cron on other sites; the service's signed answers say what is done,
 * and poll.lock lets one process at a time do it.
 *
 * Nothing else needs this class: without it such a site waits for its event.
 * The Restore screen asks it only what to say (runs()).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Admin;

use KamraBackup\Job\PollState;
use KamraBackup\Plugin;
use KamraBackup\Wire;

/**
 * Steps from an open page.
 */
final class PageSteps {

	/** The admin-ajax.php action. */
	const ACTION = 'kamra_backup_page';
	/** Seconds a page's token is valid: as long as a job may run. */
	const TTL = 43200;
	/** The service names at most so many seconds while a job of the site runs or waits (docs/INGEST.md, next). */
	const BUSY = 60;

	/** @var Plugin */
	private $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'on_call' ) );
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( $this, 'on_call' ) ); // the restored database ended the session
	}

	/**
	 * The script, on the Backups and the Restore screen of a site that needs
	 * it. Every other site's pages stay as they are.
	 */
	public function enqueue( string $hook ): void {
		if ( 1 !== preg_match( '/_page_(' . Admin::SLUG . '|' . Admin::SLUG_RESTORE . ')$/D', $hook ) || ! Admin::allowed() ) {
			return;
		}
		$state = $this->state();
		if ( null === $state || ! $this->runs() ) {
			return;
		}
		wp_enqueue_script( 'kamra-backup-steps', plugins_url( 'assets/steps.js', $this->plugin->file() ), array( 'wp-a11y' ), KAMRA_BACKUP_VERSION, true );
		wp_localize_script(
			'kamra-backup-steps',
			'kamraBackupSteps',
			array(
				'action' => self::ACTION,
				'token'  => $this->token( time() ),
				'busy'   => self::busy( $state ),
				'text'   => __( 'This site cannot start the next step of a backup or restore by itself, so this page does it. Keep the page open until the backup or restore has finished.', 'kamra-backup' ),
			)
		);
	}

	/**
	 * Whether an open page runs this site's steps.
	 */
	public function runs(): bool {
		return null !== $this->state() && $this->plugin->asking()->cut_off();
	}

	/**
	 * A call of an open page. It is answered before the step runs: when to
	 * call again, and whether a backup or restore is under way. 404: this
	 * page is of no use (any more).
	 */
	public function on_call(): void {
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the token is the check: a restore ends the session a nonce belongs to
		$state = $this->state();
		if ( null === $state || ! $this->check( $token, time() ) ) {
			wp_die( '', '', array( 'response' => 404 ) );
			return;
		}
		$due = $state->due( time() );
		echo wp_json_encode(
			array(
				'next' => $due ? 0 : max( 1, $state->due_at() - time() ),
				'busy' => self::busy( $state ),
			)
		);
		if ( $due ) {
			$this->plugin->asking()->from_page( $state );
		}
		wp_die( '', '', array( 'response' => 200 ) );
	}

	/**
	 * Whether a backup or restore is under way, or may be (the service does
	 * not answer), and its steps come to this copy of the site.
	 */
	private static function busy( PollState $state ): bool {
		$s = $state->read();
		return Wire::COPY_OTHER !== $s['copy'] && ( $s['next'] <= self::BUSY || $s['failures'] > 0 || $state->hurried() );
	}

	/**
	 * The state of a site that asks for its steps and may, else null.
	 */
	private function state(): ?PollState {
		$asking = $this->plugin->asking();
		$state  = $asking->off() ? null : $asking->state();
		return null !== $state && $state->polls() ? $state : null;
	}

	/**
	 * A page's token: a time stamp under an HMAC whose key is derived from
	 * the site key, which is in the state directory and outlasts the restore
	 * of the database. A new connection has another key.
	 */
	public function token( int $now ): string {
		$key = hash_hmac( 'sha256', 'kamra-backup page token', $this->plugin->pairing()->secret_key(), true );
		return $now . '.' . hash_hmac( 'sha256', (string) $now, $key );
	}

	private function check( string $token, int $now ): bool {
		// digits only: (int) reads "17.5e3…" as a number with an exponent
		$at = 1 === preg_match( '/^([1-9][0-9]{0,11})\./', $token, $m ) ? (int) $m[1] : 0;
		return hash_equals( $this->token( $at ), $token ) && $at <= $now + 60 && $now - $at <= self::TTL;
	}
}
