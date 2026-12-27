<?php
/**
 * REST routes: POST /kamra-backup/v1/tick and GET /kamra-backup/v1/pair-proof, also
 * reachable as ?rest_route=/kamra-backup/v1/... (works without pretty permalinks;
 * the server always uses that form). Authentication is the Ed25519 envelope,
 * not WordPress cookies. The tick answer is written raw: its signature
 * covers the exact body bytes, which WP_REST_Server's encoder must not
 * touch.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use KamraBackup\Admin\Admin;
use KamraBackup\Admin\RestoreText;
use KamraBackup\Job\Host;
use KamraBackup\Plugin;

/**
 * WordPress glue of the endpoints.
 */
final class Routes {

	/** @var Plugin */
	private $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	public function register(): void {
		register_rest_route(
			'kamra-backup/v1',
			'/tick',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'tick' ),
				'permission_callback' => '__return_true', // authenticated by signature in TickHandler
			)
		);
		register_rest_route(
			'kamra-backup/v1',
			'/admin/restore',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'restore_status' ),
				'permission_callback' => array( Admin::class, 'allowed' ), // as the Restore screen (GitLab #532)
			)
		);
		register_rest_route(
			'kamra-backup/v1',
			'/pair-proof',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'pair_proof' ),
				'permission_callback' => '__return_true', // answers only while a pairing is pending
				'args'                => array(
					'challenge' => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^[0-9a-f]{64}$',
					),
				),
			)
		);
	}

	/**
	 * The Restore screen's progress (assets/restore.js): administrators
	 * only, through the logged-in user's cookie and REST nonce. The answer
	 * is Admin\RestoreText::rest's (state queued, running, done, failed or
	 * none).
	 */
	public function restore_status() {
		try {
			$s = $this->plugin->restores()->status();
		} catch ( \RuntimeException $e ) {
			return new WP_Error( 'kamra_backup_state', 'the state directory is not usable', array( 'status' => 503 ) );
		}
		$r = new WP_REST_Response( RestoreText::rest( $s ), 200 );
		$r->header( 'Cache-Control', 'no-store' );
		return $r;
	}

	public function tick( WP_REST_Request $request ) {
		list( $method, $uri, $host, $changed ) = self::signed_request();
		Host::outlive_client(); // a step the driver stopped waiting for runs to its checkpoint
		Plugin::raise_memory(); // as wp-admin does: a large row of the dump needs it (GitLab #539)
		$reply = $this->plugin->tick_handler()->handle( $method, $uri, $host, $request->get_headers(), (string) $request->get_body(), $changed );
		status_header( $reply['status'] );
		foreach ( $reply['headers'] as $k => $v ) {
			header( $k . ': ' . $v );
		}
		header( 'Content-Length: ' . strlen( $reply['body'] ) );
		echo $reply['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- signed JSON
		exit;
	}

	/**
	 * The tick's method, request target and Host, which its signature covers
	 * exactly as sent (not WordPress's parsed route), read through core's
	 * sanitizers (GitLab #1019), and which of them the sanitizers changed
	 * (GitLab #1020; compared with the slashed $_SERVER value). esc_url_raw()
	 * leaves every target the service sends as it is: an origin-form path
	 * with its %XX escapes and the literal tick query, also /wp-json/...
	 * (docs/PLUGIN.md "Protocol"); a value that was changed (by the
	 * sanitizer or a clean_url or sanitize_text_field filter) is verified as
	 * changed and fails, and the failure says so (TickHandler).
	 *
	 * @return array{0:string,1:string,2:string,3:string[]} method, request target, Host, the changed ones' names
	 */
	public static function signed_request(): array {
		$method  = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$uri     = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$host    = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$changed = array();
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && wp_slash( $method ) !== $_SERVER['REQUEST_METHOD'] ) {
			$changed[] = 'method';
		}
		if ( isset( $_SERVER['REQUEST_URI'] ) && wp_slash( $uri ) !== $_SERVER['REQUEST_URI'] ) {
			$changed[] = 'request target';
		}
		if ( isset( $_SERVER['HTTP_HOST'] ) && wp_slash( $host ) !== $_SERVER['HTTP_HOST'] ) {
			$changed[] = 'Host';
		}
		return array( $method, $uri, $host, $changed );
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public function pair_proof( WP_REST_Request $request ) {
		try {
			$sig = $this->plugin->pairing()->proof( (string) $request->get_param( 'challenge' ) );
		} catch ( \RuntimeException $e ) {
			$sig = null;
		}
		if ( null === $sig ) {
			return new WP_Error( 'kamra_backup_no_pairing', 'no pairing in progress', array( 'status' => 404 ) );
		}
		$r = new WP_REST_Response( array( 'signature' => $sig ), 200 );
		$r->header( 'Cache-Control', 'no-store' );
		return $r;
	}
}
