<?php
/**
 * The restore this site asked the service for (WP 2.1, docs/PLUGIN.md
 * "Requests"): the request, the record of its job id in the store (not in
 * wp_options, which the restore replaces; SQLite survives the database
 * swap), and its Status for the Restore screen and its REST route.
 *
 * WordPress glue (the request id is a WordPress UUID).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Protocol\Client;
use KamraBackup\Store\Jobs;
use KamraBackup\Store\Kv;
use KamraBackup\Wire\Scope;

/**
 * Restore requests.
 */
final class Requests {

	/** Kv key of the restore this site asked for. */
	const KV = 'restore_request';

	/** @var Kv */
	private $kv;
	/** @var Jobs */
	private $jobs;
	/** @var callable():Client the signed client of the paired service; throws \RuntimeException when not paired */
	private $client;
	/** @var bool false on a file store: restores need pdo_sqlite (GitLab #120) */
	private $supported;
	/** @var string why not, when not supported ('' for unavailable_message()) */
	private $why_not;
	/** @var callable():void|null told when the service took a restore (PollHook::soon(), GitLab #122) */
	private $asked;

	public function __construct( Kv $kv, Jobs $jobs, callable $client, bool $supported = true, string $why_not = '', ?callable $asked = null ) {
		$this->kv        = $kv;
		$this->jobs      = $jobs;
		$this->client    = $client;
		$this->supported = $supported;
		$this->why_not   = $why_not;
		$this->asked     = $asked;
	}

	/**
	 * Why restores cannot run on a file store without pdo_sqlite (GitLab #120).
	 */
	public static function unavailable_message(): string {
		return __( 'Restoring needs the PHP extension pdo_sqlite, which this server does not have. Backups work without it. Ask your host to enable it before you restore.', 'kamra-backup' );
	}

	/**
	 * Why restores cannot run yet where pdo_sqlite is there and the state
	 * is still in a file store (GitLab #1070): it moves to SQLite on a web
	 * request while no job runs (Store\ToSqlite, Plugin::store()).
	 */
	public static function move_pending_message(): string {
		return __( 'Restoring needs the plugin’s backup state in SQLite, but it is still in the file store that the plugin uses without pdo_sqlite. The plugin moves it to SQLite by itself on the next page load or backup request while no backup is running (WP-CLI does not move it). Try again after the current backup has finished.', 'kamra-backup' );
	}

	/**
	 * Why restores cannot run where the move of the state to SQLite failed
	 * in this request (GitLab #1070).
	 *
	 * @param string $reason the technical reason
	 */
	public static function move_failed_message( string $reason ): string {
		/* translators: %s: technical reason, e.g. "the state store is locked" */
		return sprintf( __( 'Restoring needs the plugin’s backup state in SQLite, but moving it there from the file store that the plugin uses without pdo_sqlite failed: %s. The plugin tries again on the next page load; backups keep working meanwhile.', 'kamra-backup' ), $reason );
	}

	/**
	 * Ask the service to restore one of the site's snapshots into this site;
	 * the job id (remembered for the Restore screen).
	 *
	 * @param array<string,mixed> $scope array('kind' => all|files|db|selected, 'tables' => string[], 'paths' => string[])
	 * @param bool                $allow_core_change confirms core files of another WordPress version
	 * @param string              $request_id the request (and job) id; '' for a new one
	 * @throws \RuntimeException With a message for the administrator.
	 * @throws \InvalidArgumentException When the scope is invalid.
	 */
	public function request( string $snapshot_id, array $scope, bool $allow_core_change = false, string $request_id = '' ): string {
		$scope = Scope::check( $scope );
		if ( ! $this->supported ) {
			throw new \RuntimeException( '' === $this->why_not ? self::unavailable_message() : $this->why_not );
		}
		$r = $this->client()->request_restore( '' === $request_id ? wp_generate_uuid4() : $request_id, $snapshot_id, $scope, $allow_core_change );
		$this->kv->set(
			self::KV,
			(string) wp_json_encode(
				array(
					'job_id' => $r['job_id'],
					'at'     => time(),
				)
			)
		);
		if ( null !== $this->asked ) {
			( $this->asked )();
		}
		return (string) $r['job_id'];
	}

	/**
	 * The restore this site asked for last (its service state when
	 * $ask_service, the plugin's own job, the administrator's decision of a
	 * fresh restore); null when there is none. A service that cannot be
	 * reached, or a site that is no longer paired, leaves the service's
	 * state out: the local job tells.
	 */
	public function status( bool $ask_service = true ): ?Status {
		$req = json_decode( (string) $this->kv->get( self::KV ), true );
		if ( ! is_array( $req ) || empty( $req['job_id'] ) ) {
			return null;
		}
		$job_id  = (string) $req['job_id'];
		$local   = $this->jobs->get( $job_id );
		$service = null;
		$unknown = false;
		if ( $ask_service ) {
			try {
				$service = $this->client()->job_if_known( $job_id );
				$unknown = null === $service; // GitLab #658: asked for under an earlier pairing, or removed
			} catch ( \RuntimeException $e ) {
				$service = null;
			}
		}
		$decision = null !== $local && Fresh::waiting( $local ) ? Fresh::decision( $this->kv, $job_id ) : '';
		return new Status( $job_id, isset( $req['at'] ) ? (int) $req['at'] : 0, $local, $service, $unknown, $decision );
	}

	public function forget(): void {
		$this->kv->delete( self::KV );
	}

	private function client(): Client {
		return ( $this->client )();
	}
}
