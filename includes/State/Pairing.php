<?php
/**
 * Pairing with the wpKamra server (PLAN §5.1, INGEST.md "Pairing").
 *
 * The site's secret key is a 0600 file in the state directory, never in
 * wp_options and so never in a database dump. The public facts (site id,
 * server URL and key, our public key, the proven endpoint) are options.
 *
 * pair(): a fresh Ed25519 keypair is written as a pending pairing, then the
 * connect key is sent. While that request is in flight the server fetches
 * <endpoint>/?rest_route=/kamra-backup/v1/pair-proof&challenge=<hex>; proof()
 * answers with a signature by the pending key (its own "WPK2-PAIR" string,
 * so the endpoint is not a general signing oracle), and only for a short
 * time after pair() started. Later the service fetches the same proof, by
 * the site's own key, to see whether it reaches a site that asks for its
 * steps (GitLab #122): proof() answers that one challenge which the service
 * named in its signed answer a moment before.
 *
 * A site that the service cannot reach is connected without the proof
 * (pair() with $unchecked, the route pair/poll) when the administrator says
 * so; with a connect key only.
 *
 * WordPress is needed for the options and the HTTP request; the key file
 * logic is plain PHP.
 *
 * @package KamraBackup
 */

namespace KamraBackup\State;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use RuntimeException;
use KamraBackup\Crypto;
use KamraBackup\Job\PollState;
use KamraBackup\Protocol\Client;
use KamraBackup\Protocol\Transport;
use KamraBackup\Store\NonceStore;
use KamraBackup\Wire;
use KamraBackup\Wire\Ids;
use KamraBackup\Wire\Json;

/**
 * Pairing state and flow.
 */
final class Pairing {

	const OPT_SITE_ID    = 'kamra_backup_site_id';
	const OPT_SERVER_URL = 'kamra_backup_server_url';
	const OPT_SERVER_PK  = 'kamra_backup_server_pk';
	const OPT_SITE_PK    = 'kamra_backup_site_pk';
	const OPT_ENDPOINT   = 'kamra_backup_endpoint';
	const OPT_PAIRED_AT  = 'kamra_backup_paired_at';
	const OPTIONS        = array( self::OPT_SITE_ID, self::OPT_SERVER_URL, self::OPT_SERVER_PK, self::OPT_SITE_PK, self::OPT_ENDPOINT, self::OPT_PAIRED_AT );

	const KEY_FILE     = 'site.key';
	const PENDING_FILE = 'pair-pending.json';
	const PENDING_TTL  = 120;

	/** The connect key of a refused connection, kept for a while for the button that connects without the check. */
	const OFFER_FILE = 'pair-offer.json';
	const OFFER_TTL  = 900;

	/**
	 * How the service's refusals begin that mean it did not reach the site
	 * (Go internal/ingest/pair.go; pinned by its tests), with their codes.
	 */
	const UNREACHABLE = array(
		Wire::E_FORBIDDEN => 'the endpoint proof failed',
		Wire::E_BUSY      => 'sites of this account were connected too often',
	);

	/** @var string */
	private $dir;

	public function __construct( string $state_dir ) {
		$this->dir = rtrim( $state_dir, '/' );
	}

	public static function allow_http(): bool {
		return defined( 'KAMRA_BACKUP_ALLOW_HTTP' ) && KAMRA_BACKUP_ALLOW_HTTP;
	}

	/**
	 * The endpoint the server drives: the home URL (where ?rest_route= is
	 * served), filterable for unusual setups.
	 */
	public static function endpoint(): string {
		return untrailingslashit( (string) apply_filters( 'kamra_backup_endpoint', home_url() ) );
	}

	public function site_id(): string {
		return (string) get_option( self::OPT_SITE_ID, '' );
	}

	public function server_url(): string {
		return (string) get_option( self::OPT_SERVER_URL, '' );
	}

	public function server_pk(): string {
		$raw = base64_decode( (string) get_option( self::OPT_SERVER_PK, '' ), true );
		return false === $raw ? '' : $raw;
	}

	/**
	 * The site's secret key from its file ('' when missing or invalid).
	 */
	public function secret_key(): string {
		$file = $this->dir . '/' . self::KEY_FILE;
		$raw  = is_file( $file ) ? @file_get_contents( $file ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $raw ) {
			return '';
		}
		$sk = base64_decode( trim( $raw ), true );
		return false !== $sk && 64 === strlen( $sk ) ? $sk : '';
	}

	/**
	 * Paired: options present, and the key file holds the secret key of the
	 * registered public key.
	 */
	public function is_paired(): bool {
		$sk = $this->secret_key();
		return '' !== $this->site_id() && 32 === strlen( $this->server_pk() ) && '' !== $sk
			&& base64_encode( sodium_crypto_sign_publickey_from_secretkey( $sk ) ) === (string) get_option( self::OPT_SITE_PK, '' );
	}

	/**
	 * Keys for the tick handler, or null when not paired.
	 *
	 * @return array{site_id:string,secret_key:string,server_pk:string}|null
	 */
	public function keys(): ?array {
		if ( ! $this->is_paired() ) {
			return null;
		}
		return array(
			'site_id'    => $this->site_id(),
			'secret_key' => $this->secret_key(),
			'server_pk'  => $this->server_pk(),
		);
	}

	public function client( Transport $transport ): Client {
		return new Client( $transport, $this->server_url(), $this->site_id(), $this->secret_key(), $this->server_pk(), self::allow_http() );
	}

	/**
	 * Pair with the service: a fresh keypair as a pending pairing (TTL
	 * 120 s), the pair request (the server fetches the proof from us while
	 * it waits), then the key and the facts stored. Returns the site id.
	 * $unchecked: the service does not fetch the proof (pair/poll).
	 *
	 * @throws UnreachableSite  When the service could not reach the site: it may be connected with $unchecked.
	 * @throws RuntimeException With a message for the administrator.
	 */
	public function pair( Transport $transport, string $server_url, string $connect_key, bool $unchecked = false ): string {
		$connect_key = trim( $connect_key );
		if ( '' === $connect_key || strlen( $connect_key ) > 256 ) {
			throw new RuntimeException( __( 'Enter the connect key.', 'kamra-backup' ) );
		}
		$this->drop_offer();
		return (string) $this->register( $transport, $server_url, array( 'connect_key' => $connect_key ), null, $unchecked ? Wire::ENDPOINT_PAIR_POLL : 'pair' )['site_id'];
	}

	/**
	 * Keep what pair() was called with, for the button that connects the
	 * site without the check of its address. In a private file, as every
	 * key: never in the database.
	 */
	public function offer( string $server_url, string $connect_key ): void {
		StateDir::write_private(
			$this->dir . '/' . self::OFFER_FILE,
			Json::encode(
				array(
					'server'  => $server_url,
					'key'     => $connect_key,
					'expires' => time() + self::OFFER_TTL,
				)
			)
		);
	}

	/**
	 * What offer() kept, null when there is nothing or it is too old.
	 *
	 * @return array{server:string,key:string}|null
	 */
	public function offered(): ?array {
		$file = $this->dir . '/' . self::OFFER_FILE;
		$raw  = is_file( $file ) ? @file_get_contents( $file ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$o    = false === $raw ? null : json_decode( $raw, true );
		if ( ! is_array( $o ) || ! isset( $o['server'], $o['key'], $o['expires'] ) || ! is_string( $o['server'] ) || ! is_string( $o['key'] )
			|| (int) $o['expires'] < time() ) {
			if ( false !== $raw ) {
				$this->drop_offer();
			}
			return null;
		}
		return array(
			'server' => $o['server'],
			'key'    => $o['key'],
		);
	}

	private function drop_offer(): void {
		@unlink( $this->dir . '/' . self::OFFER_FILE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
	}

	/**
	 * Pair a fresh WordPress with a restore key ("Restore an existing site",
	 * WP 2.2): the same proof and storage as pair(); the key decides
	 * whether this site takes over the key's site (repair: its site id, the
	 * old installation's key stops working) or becomes a new site (clone).
	 * Returns the site id and what to restore. $network: this WordPress is
	 * an empty multisite network, onto which a network's snapshot is restored
	 * (FreshFlow::network, GitLab #126); a service before 1.4.0 refuses it.
	 *
	 * @param array{subdomain:bool,sites:int}|null $network
	 * @return array{site_id:string,restore:array{mode:string,snapshot_id:string,snapshot_time:int,wp_version:string,php_version:string,source_site_id:string}}
	 * @throws RuntimeException With a message for the administrator.
	 */
	public function pair_restore( Transport $transport, string $server_url, string $restore_key, ?array $network = null ): array {
		$restore_key = trim( $restore_key );
		if ( 1 !== preg_match( '/^wpkr_[A-Za-z0-9_-]{1,250}$/D', $restore_key ) ) {
			throw new RuntimeException( __( 'Enter the restore key (it starts with wpkr_).', 'kamra-backup' ) );
		}
		$valid = static function ( array $data ): bool {
			$r = isset( $data['restore'] ) && is_array( $data['restore'] ) ? $data['restore'] : null;
			return null !== $r && isset( $r['mode'], $r['snapshot_id'], $r['source_site_id'] ) && in_array( $r['mode'], array( 'repair', 'clone' ), true )
				&& is_string( $r['snapshot_id'] ) && Ids::is_run_id( $r['snapshot_id'] ) && is_string( $r['source_site_id'] ) && Crypto::is_key_id( $r['source_site_id'] );
		};
		$key   = array( 'restore_key' => $restore_key ) + ( null === $network ? array() : array( 'network' => $network ) );
		try {
			$data = $this->register( $transport, $server_url, $key, $valid );
		} catch ( UnreachableSite $e ) {
			throw new RuntimeException( rtrim( $e->getMessage(), '.' ) . '. ' . __( 'A restore key works only for a site that the service can reach. Remove what keeps the service out and try again, or restore the site with the standalone restorer.', 'kamra-backup' ) );
		}
		$r = $data['restore'];
		return array(
			'site_id' => (string) $data['site_id'],
			'restore' => array(
				'mode'           => (string) $r['mode'],
				'snapshot_id'    => (string) $r['snapshot_id'],
				'snapshot_time'  => isset( $r['snapshot_time'] ) && is_int( $r['snapshot_time'] ) ? $r['snapshot_time'] : 0,
				'wp_version'     => isset( $r['wp_version'] ) && is_string( $r['wp_version'] ) ? substr( $r['wp_version'], 0, 32 ) : '',
				'php_version'    => isset( $r['php_version'] ) && is_string( $r['php_version'] ) ? substr( $r['php_version'], 0, 32 ) : '',
				'source_site_id' => (string) $r['source_site_id'],
			),
		);
	}

	/**
	 * The pairing exchange shared by pair() and pair_restore().
	 *
	 * @param array<string,mixed> $key   connect_key or restore_key (with network)
	 * @param callable|null       $valid extra check of the decoded answer
	 * @param string              $route pair, or Wire::ENDPOINT_PAIR_POLL
	 * @return array<string,mixed> the decoded answer
	 * @throws UnreachableSite  When the service could not reach the site.
	 * @throws RuntimeException With a message for the administrator.
	 */
	private function register( Transport $transport, string $server_url, array $key, ?callable $valid = null, string $route = 'pair' ): array {
		$server_url = untrailingslashit( trim( $server_url ) );
		try {
			list( $origin, $base ) = Client::split_url( $server_url, self::allow_http() );
		} catch ( \InvalidArgumentException $e ) {
			throw new RuntimeException( __( 'Enter a valid https address for the wpKamra service.', 'kamra-backup' ) );
		}
		$endpoint = self::endpoint();
		$scheme   = strtolower( (string) wp_parse_url( $endpoint, PHP_URL_SCHEME ) );
		if ( 'https' !== $scheme && ! ( 'http' === $scheme && self::allow_http() ) ) {
			throw new RuntimeException( __( 'This site must be served over https to connect.', 'kamra-backup' ) );
		}
		// Create the nonce store before the request (GitLab #578): ticks
		// signed before it existed are refused, so it must predate the
		// first tick; and the service commits the pairing (the one-time key
		// is used up) before it answers, so a store that cannot be opened
		// must stop the pairing here, not after the service committed it.
		self::open_local( $this->dir . '/nonces.sqlite' );
		list( $sk, $pk ) = Crypto::keypair();
		$pk64            = base64_encode( $pk );
		StateDir::write_private(
			$this->dir . '/' . self::PENDING_FILE,
			Json::encode(
				array(
					'sk'       => base64_encode( $sk ),
					'pk'       => $pk64,
					'endpoint' => $endpoint,
					'expires'  => time() + self::PENDING_TTL,
				)
			)
		);
		try {
			$r = $transport->send(
				'POST',
				$origin . $base . Client::PREFIX . $route,
				array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				Json::encode(
					$key + array(
						'site_public_key' => $pk64,
						'site_url'        => untrailingslashit( home_url() ),
						'endpoint'        => $endpoint,
					)
				),
				45
			);
		} catch ( \Throwable $e ) {
			throw new RuntimeException( sprintf( /* translators: %s: error message */ __( 'The wpKamra service could not be reached: %s', 'kamra-backup' ), $e->getMessage() ) );
		} finally {
			@unlink( $this->dir . '/' . self::PENDING_FILE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		}
		try {
			$data = Json::decode( $r['body'] );
		} catch ( \InvalidArgumentException $e ) {
			$data = null;
		}
		if ( 200 !== $r['status'] || ! is_array( $data ) ) {
			$msg  = is_array( $data ) && isset( $data['message'] ) && is_string( $data['message'] ) ? $data['message'] : 'HTTP ' . $r['status'];
			$code = is_array( $data ) && isset( $data['code'] ) && is_string( $data['code'] ) ? $data['code'] : '';
			if ( 404 === $r['status'] && 'pair' !== $route ) {
				throw new RuntimeException( __( 'This wpKamra service cannot connect a site without checking its address yet. Ask your provider to update it, or remove what keeps the service out of this site.', 'kamra-backup' ) );
			}
			$text = sprintf( /* translators: %s: reason given by the service */ __( 'The wpKamra service refused the connection: %s', 'kamra-backup' ), sanitize_text_field( $msg ) );
			if ( 'pair' === $route && isset( self::UNREACHABLE[ $code ] ) && 0 === strpos( $msg, self::UNREACHABLE[ $code ] ) ) {
				throw new UnreachableSite( $text );
			}
			throw new RuntimeException( $text );
		}
		$site_id = isset( $data['site_id'] ) && is_string( $data['site_id'] ) ? $data['site_id'] : '';
		$spk     = isset( $data['server_public_key'] ) && is_string( $data['server_public_key'] ) ? base64_decode( $data['server_public_key'], true ) : false;
		if ( ! Crypto::is_key_id( $site_id ) || false === $spk || 32 !== strlen( $spk ) || ( null !== $valid && ! $valid( $data ) ) ) {
			throw new RuntimeException( __( 'The wpKamra service sent an invalid answer.', 'kamra-backup' ) );
		}
		StateDir::write_private( $this->dir . '/' . self::KEY_FILE, base64_encode( $sk ) . "\n" );
		update_option( self::OPT_SERVER_URL, $server_url, false );
		update_option( self::OPT_SITE_ID, $site_id, false );
		update_option( self::OPT_SERVER_PK, base64_encode( $spk ), false );
		update_option( self::OPT_SITE_PK, $pk64, false );
		update_option( self::OPT_ENDPOINT, $endpoint, false );
		update_option( self::OPT_PAIRED_AT, time(), false );
		return $data;
	}

	/**
	 * Open the nonce store before a pairing request.
	 *
	 * @throws RuntimeException With a message for the administrator.
	 */
	private static function open_local( string $file ): void {
		try {
			NonceStore::open( $file );
		} catch ( \Throwable $e ) {
			throw new RuntimeException( self::store_error( $e ) );
		}
	}

	/**
	 * The message for a local store that cannot be opened before a pairing
	 * (pdo_sqlite missing, a file that cannot be read or is newer than the
	 * plugin): nothing reached the service, the key is still valid.
	 */
	public static function store_error( \Throwable $e ): string {
		/* translators: %s: technical reason, e.g. "pdo_sqlite is not available" */
		return sprintf( __( 'The site was not connected, because the plugin’s local backup state cannot be opened: %s. The key was not used; fix the problem and try again.', 'kamra-backup' ), $e->getMessage() );
	}

	/**
	 * Answer a challenge, only while a pairing is pending or when the service
	 * named it a moment ago (its probe).
	 *
	 * @return string|null base64 signature
	 */
	public function proof( string $challenge ): ?string {
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/D', $challenge ) ) {
			return null;
		}
		$file = $this->dir . '/' . self::PENDING_FILE;
		$raw  = is_file( $file ) ? @file_get_contents( $file ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$p    = false === $raw ? null : json_decode( $raw, true );
		if ( ! is_array( $p ) || ! isset( $p['sk'], $p['pk'], $p['endpoint'], $p['expires'] ) || (int) $p['expires'] < time() ) {
			return $this->probe_proof( $challenge );
		}
		$sk = base64_decode( (string) $p['sk'], true );
		if ( false === $sk || 64 !== strlen( $sk ) ) {
			return null;
		}
		return Crypto::sign_pair( $sk, $challenge, (string) $p['endpoint'], (string) $p['pk'] );
	}

	/**
	 * The proof for the service's probe: by the site's key, over the address
	 * the site was connected with.
	 */
	private function probe_proof( string $challenge ): ?string {
		if ( ! $this->is_paired() || ! ( new PollState( $this->dir, $this->site_id() ) )->announced( $challenge, time() ) ) {
			return null;
		}
		return Crypto::sign_pair( $this->secret_key(), $challenge, (string) get_option( self::OPT_ENDPOINT, '' ), (string) get_option( self::OPT_SITE_PK, '' ) );
	}

	/**
	 * Forget the pairing (the key file and the options).
	 */
	public function disconnect(): void {
		@unlink( $this->dir . '/' . self::KEY_FILE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		foreach ( self::OPTIONS as $o ) {
			delete_option( $o );
		}
	}
}
