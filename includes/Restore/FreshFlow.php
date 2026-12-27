<?php
/**
 * The administrator's side of a restore onto a fresh WordPress (WP 2.2,
 * docs/PLUGIN.md "Restore onto a fresh WordPress"): after the pairing with a
 * restore key (Plugin::restore_existing_site) the restore is requested and
 * recorded, started again while it has not completed, routed to when its
 * snapshot is chosen from the list, and decided (the core mode) while its
 * job waits (Status::awaits_decision). The state itself is Fresh's, in the
 * store's key-value table.
 *
 * WordPress glue (messages for the administrator, WordPress UUIDs).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Restore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use RuntimeException;
use KamraBackup\Backup\Environment;
use KamraBackup\Db\Connection;
use KamraBackup\Db\SqlError;
use KamraBackup\Store\Kv;
use KamraBackup\Wire;

/**
 * Fresh-restore workflow.
 */
final class FreshFlow {

	/** @var Kv */
	private $kv;
	/** @var Requests */
	private $requests;

	public function __construct( Kv $kv, Requests $requests ) {
		$this->kv       = $kv;
		$this->requests = $requests;
	}

	/**
	 * Why nothing can be restored onto this WordPress with a restore key, for
	 * the administrator ('' nothing stands in the way): a multisite network
	 * has to be an empty one (FreshNetwork, GitLab #126). Whether the key's
	 * snapshot fits is the service's to say (network() goes with the pairing).
	 */
	public static function problem( Environment $env ): string {
		$net = $env->network();
		if ( null === $net ) {
			return '';
		}
		try {
			$db = Connection::open( $env->db_params() );
			try {
				$problem = FreshNetwork::problem( $net, $db, $env->table_prefix() );
			} finally {
				$db->close();
			}
		} catch ( SqlError $e ) {
			/* translators: %s: error message of the database server */
			return sprintf( __( 'The database of this network cannot be checked: %s', 'kamra-backup' ), $e->getMessage() );
		}
		$texts = array(
			FreshNetwork::SITES   => __( 'This network has other sites already, which a restore would remove. A backed-up network can only be restored onto a new network that has nothing but its main site.', 'kamra-backup' ),
			FreshNetwork::MAIN    => __( 'The main site of this network is not its first site. A backed-up network can only be restored onto a new network, as WordPress sets it up.', 'kamra-backup' ),
			FreshNetwork::ADDRESS => __( 'The main site of this network is not at the address that wp-config.php gives the network, or the address has a port. A backed-up network can only be restored onto a new network, as WordPress sets it up.', 'kamra-backup' ),
			FreshNetwork::TABLES  => __( 'This database also holds the tables of another WordPress whose table prefix begins like this network’s, and a restore could replace them. Use a database of its own for the network.', 'kamra-backup' ),
		);
		return $texts[ $problem ] ?? '';
	}

	/**
	 * What the service has to know of this WordPress to pair it with a
	 * restore key, if it is a multisite network; else null.
	 *
	 * @return array{subdomain:bool,sites:int}|null
	 */
	public static function network( Environment $env ): ?array {
		$net = $env->network();
		return null === $net ? null : array(
			'subdomain' => $net['subdomain'],
			'sites'     => max( 1, $net['sites'] ),
		);
	}

	/**
	 * Record the restore a restore key's pairing answered (Pairing::pair_restore)
	 * and ask the service for it; the restore's job id. The restore job
	 * waits for the administrator's choice of the core mode after its plan
	 * (decide).
	 *
	 * @param array<string,mixed> $restore mode, snapshot_id, source_site_id
	 * @throws RuntimeException With a message for the administrator.
	 */
	public function begin( array $restore ): string {
		Fresh::record( $this->kv, '', $restore['mode'], $restore['snapshot_id'], $restore['source_site_id'], time() );
		try {
			return $this->start();
		} catch ( RuntimeException $e ) {
			// paired already: the restore stays recorded and can be started again from the Restore screen
			throw new RuntimeException(
				sprintf(
					/* translators: %s: error message */
					__( 'The site is connected, but the restore could not be requested: %s Start it again on the Restore screen.', 'kamra-backup' ),
					$e->getMessage()
				)
			);
		}
	}

	/**
	 * The restore of an existing site recorded for this site while it has
	 * not completed (Fresh::pending), or null.
	 *
	 * @return array<string,mixed>|null
	 */
	public function pending(): ?array {
		return Fresh::pending( $this->kv );
	}

	/**
	 * Whether a restore of $snapshot_id must run as the pending restore of
	 * an existing site (Fresh::routes).
	 */
	public function routes( string $snapshot_id ): bool {
		return Fresh::routes( $this->kv, $snapshot_id );
	}

	/**
	 * Ask the service for the recorded fresh restore (again, after a failed
	 * or abandoned one: the pairing stays). The job is recorded as fresh
	 * before the request, under its id, so its plan can never miss it.
	 *
	 * @throws RuntimeException With a message for the administrator.
	 */
	public function start(): string {
		$rec = Fresh::recorded( $this->kv );
		if ( null === $rec || '' === $rec['snapshot_id'] ) {
			throw new RuntimeException( __( 'There is no restore of an existing site to start.', 'kamra-backup' ) );
		}
		$id = wp_generate_uuid4();
		Fresh::record( $this->kv, $id, $rec['mode'], $rec['snapshot_id'], $rec['source_site_id'], time() );
		return $this->requests->request( $rec['snapshot_id'], array( 'kind' => Wire::SCOPE_ALL ), true, $id );
	}

	/**
	 * The administrator's choice of the core mode for the waiting fresh
	 * restore: Fresh::EXACT (refused when this server's PHP cannot run the
	 * snapshot's WordPress) or Fresh::KEEP.
	 *
	 * @throws RuntimeException With a message for the administrator.
	 */
	public function decide( string $core, bool $others = false ): void {
		$st  = $this->requests->status( false );
		$job = null === $st ? null : $st->local();
		if ( null === $job || ! Fresh::waiting( $job ) ) {
			throw new RuntimeException( __( 'No restore is waiting for a decision.', 'kamra-backup' ) );
		}
		$compat = (array) $job->run( 'compat', array() );
		if ( Fresh::EXACT === $core && '' !== (string) ( $compat['core_problem'] ?? '' ) ) {
			throw new RuntimeException(
				sprintf(
					/* translators: 1: WordPress version, 2: PHP version */
					__( 'WordPress %1$s does not run on this server’s PHP %2$s. Keep the current WordPress core instead.', 'kamra-backup' ),
					(string) ( $compat['snap_wp'] ?? '' ),
					PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION
				)
			);
		}
		if ( Fresh::EXACT !== $core && Fresh::KEEP !== $core ) {
			throw new RuntimeException( __( 'Choose how to restore WordPress core.', 'kamra-backup' ) );
		}
		Fresh::decide( $this->kv, $job->id(), $core, $others );
	}

	/**
	 * The last fresh restore's report (RecoverPhase), or null.
	 *
	 * @return array<string,mixed>|null
	 */
	public function report(): ?array {
		$report = json_decode( (string) $this->kv->get( Fresh::KV_REPORT ), true );
		return is_array( $report ) ? $report : null;
	}
}
