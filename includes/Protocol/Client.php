<?php
/**
 * Signed client of the site protocol (INGEST.md): every request is signed
 * for audience "server" with the site id as key id and asks for a WPK3
 * answer, and every answer must carry the server's signature over the
 * digest of exactly this request (Crypto::verify_bound_response(), #570),
 * else it counts as a transport failure. Server URLs are https unless
 * KAMRA_BACKUP_ALLOW_HTTP.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Protocol;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use InvalidArgumentException;
use KamraBackup\Crypto;
use KamraBackup\Wire;
use KamraBackup\Wire\Json;
use KamraBackup\Wire\Queries;
use KamraBackup\Wire\Requests;
use KamraBackup\Wire\Responses;

/**
 * Server client.
 */
final class Client {

	const PREFIX        = '/site/v1/';
	const SERVER_KEY_ID = 'server';
	/**
	 * Seconds to wait for an answer, delta and commit included although
	 * the service gives them 10 minutes (#639): a tick waiting longer would
	 * outlast the worker's patience (its budget + 15 s, then some 35 s of
	 * busy retries) and fail the attempt, where a delta or commit that
	 * finishes on the service after the plugin hung up is found done by the
	 * retry (docs/INGEST.md, #779).
	 */
	const DEFAULT_TIMEOUT = 60;

	/** @var Transport */
	private $transport;
	/** @var string scheme://host[:port] */
	private $origin;
	/** @var string path prefix of the server URL, without trailing slash */
	private $base_path;
	/** @var string */
	private $site_id;
	/** @var string */
	private $secret_key;
	/** @var string */
	private $server_pk;

	/** @var array{requests:int,bytes_out:int} */
	public $stats = array(
		'requests'  => 0,
		'bytes_out' => 0,
	);

	/**
	 * @throws InvalidArgumentException When the server URL or a key is invalid.
	 */
	public function __construct( Transport $transport, string $server_url, string $site_id, string $secret_key, string $server_pk, bool $allow_http = false ) {
		list( $this->origin, $this->base_path ) = self::split_url( $server_url, $allow_http );
		if ( ! Crypto::is_key_id( $site_id ) || 64 !== strlen( $secret_key ) || 32 !== strlen( $server_pk ) ) {
			throw new InvalidArgumentException( 'invalid site id or keys' );
		}
		$this->transport  = $transport;
		$this->site_id    = $site_id;
		$this->secret_key = $secret_key;
		$this->server_pk  = $server_pk;
	}

	/**
	 * Origin and path prefix of a server URL.
	 *
	 * @return array{0:string,1:string}
	 * @throws InvalidArgumentException When the URL is not an acceptable server URL.
	 */
	public static function split_url( string $url, bool $allow_http ): array {
		$p = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- WordPress-free protocol class; only scheme, host, port and path are used
		if ( ! is_array( $p ) || empty( $p['scheme'] ) || empty( $p['host'] ) || isset( $p['user'] ) || isset( $p['pass'] ) || isset( $p['query'] ) || isset( $p['fragment'] ) ) {
			throw new InvalidArgumentException( 'invalid server URL' );
		}
		$scheme = strtolower( $p['scheme'] );
		if ( 'https' !== $scheme && ( 'http' !== $scheme || ! $allow_http ) ) {
			throw new InvalidArgumentException( 'the server URL must use https' );
		}
		$path = isset( $p['path'] ) ? rtrim( $p['path'], '/' ) : '';
		if ( '' !== $path && 1 !== preg_match( '#^(/[A-Za-z0-9._~-]+)+$#D', $path ) ) {
			throw new InvalidArgumentException( 'unsupported characters in the server URL path' );
		}
		$host = strtolower( $p['host'] );
		$port = isset( $p['port'] ) ? ':' . (int) $p['port'] : '';
		return array( $scheme . '://' . $host . $port, $path );
	}

	/**
	 * Signed request to endpoint $endpoint (e.g. "run/start").
	 *
	 * @throws TransportError When the server cannot be reached or the answer is not authentic.
	 */
	public function call( string $method, string $endpoint, string $query, string $body, string $content_type = 'application/json', int $timeout = self::DEFAULT_TIMEOUT ): Response {
		$path                     = $this->base_path . self::PREFIX . $endpoint;
		list( $headers, $digest ) = Crypto::bound_request_headers( $this->site_id, $this->secret_key, Crypto::AUDIENCE_SERVER, $method, $path, $query, $body );
		$headers['Content-Type']  = $content_type;
		$headers['Accept']        = 'application/json';
		$url                      = $this->origin . $path . ( '' === $query ? '' : '?' . $query );
		++$this->stats['requests'];
		$this->stats['bytes_out'] += strlen( $body );
		$r                         = $this->transport->send( $method, $url, $headers, $body, $timeout );
		return $this->verify( $r, $digest, $method . ' ' . $endpoint );
	}

	/**
	 * POST a JSON payload.
	 *
	 * @param array<string,mixed> $payload
	 * @throws TransportError When the server cannot be reached or the answer is not authentic.
	 */
	public function post( string $endpoint, array $payload, string $query = '', int $timeout = self::DEFAULT_TIMEOUT ): Response {
		return $this->call( 'POST', $endpoint, $query, Json::encode( (object) $payload ), 'application/json', $timeout );
	}

	/**
	 * GET a signed JSON answer.
	 *
	 * @throws TransportError When the server cannot be reached or the answer is not authentic.
	 */
	public function get( string $endpoint, string $query, int $timeout = self::DEFAULT_TIMEOUT ): Response {
		return $this->call( 'GET', $endpoint, $query, '', 'application/json', $timeout );
	}

	/**
	 * Decode a successful answer with $decoder (a Wire\Responses::decode_* function);
	 * error answers map to job outcomes (Response::expect_ok).
	 *
	 * @param callable(string):array<string,mixed> $decoder
	 * @return array<string,mixed>
	 * @throws \KamraBackup\Job\Failure|\KamraBackup\Job\Transient|TransportError On an error answer or a malformed one.
	 */
	private function decoded( Response $r, string $what, callable $decoder ): array {
		$r->expect_ok( $what );
		try {
			return call_user_func( $decoder, Json::encode( (object) $r->data() ) );
		} catch ( InvalidArgumentException $e ) {
			throw new TransportError( "{$what}: malformed answer: " . $e->getMessage() );
		}
	}

	/**
	 * Open, or resume, the backup run $run_id (run/start; idempotent), with
	 * the last commit the service acknowledged ($base, GitLab #505; '' for
	 * none). A service from before #505 refuses the key (bad_request on the
	 * field base): the start is sent again without it.
	 *
	 * @return array{run_id:string,resumed:bool,reset:bool}
	 * @throws \RuntimeException On failure.
	 */
	public function run_start( string $run_id, string $base = '' ): array {
		$r = $this->post( 'run/start', Requests::run_start_request( $run_id, $base ) );
		if ( '' !== $base && Wire::E_BAD_REQUEST === $r->code() && 'base' === $r->detail( 'field' ) ) {
			$r = $this->post( 'run/start', Requests::run_start_request( $run_id ) );
		}
		return $this->decoded( $r, 'run/start', array( Responses::class, 'decode_run_start' ) );
	}

	/**
	 * Disconnect this site on the service (GitLab #750), as the dashboard
	 * does; the service answers the same for a site that is disconnected
	 * already. A service before 1.1.0 has no such route: its unsigned
	 * not_found is a TransportError.
	 *
	 * @throws \RuntimeException On failure.
	 */
	public function disconnect( int $timeout = self::DEFAULT_TIMEOUT ): void {
		$d = $this->decoded( $this->post( 'disconnect', Requests::disconnect_request(), '', $timeout ), 'disconnect', array( Responses::class, 'decode_disconnected' ) );
		if ( $d['site_id'] !== $this->site_id ) {
			throw new TransportError( 'disconnect: answer for another site' );
		}
	}

	/**
	 * Ask for the site's next step (GitLab #122): $request is made by
	 * Wire\Work::request(). The answer is left as it is, a refusal too:
	 * Job\PollLoop decides on its code. A service before 1.4.0 has no such
	 * route: its unsigned not_found is a TransportError with that status.
	 *
	 * @param array<string,mixed> $request
	 * @throws TransportError When the server cannot be reached or the answer is not authentic.
	 */
	public function work( array $request, int $timeout ): Response {
		return $this->post( Wire::ENDPOINT_WORK, $request, '', $timeout );
	}

	/**
	 * One page of the site's snapshots, newest first.
	 *
	 * @return array{items:array<int,array<string,mixed>>,next:string}
	 * @throws \RuntimeException On failure.
	 */
	public function snapshots( string $cursor, int $limit ): array {
		return $this->decoded( $this->get( 'snapshots', Queries::snapshot_list_query( $cursor, $limit ) ), 'snapshots', array( Responses::class, 'decode_snapshot_list' ) );
	}

	/**
	 * Ask for a backup now: "Back up now" (no trigger), or before an
	 * automatic update (Wire::BACKUP_PRE_UPDATE). "Back up now" asks to be
	 * told whether the backup waits for the service to fetch the large
	 * files first (after_pull, GitLab #949); a service before 1.1.2
	 * refuses the key (bad_request on the field accept_after_pull, nothing
	 * queued): the request is sent again without it, and after_pull is
	 * false.
	 *
	 * @return array{job_id:string,created:bool,after_pull:bool}
	 * @throws \RuntimeException On failure.
	 */
	public function request_backup( string $request_id, string $trigger = '', int $timeout = self::DEFAULT_TIMEOUT ): array {
		$accept = '' === $trigger;
		$r      = $this->post( 'backup/request', Requests::backup_request( $request_id, $trigger, $accept ), '', $timeout );
		if ( $accept && Wire::E_BAD_REQUEST === $r->code() && 'accept_after_pull' === $r->detail( 'field' ) ) {
			$r = $this->post( 'backup/request', Requests::backup_request( $request_id, $trigger ), '', $timeout );
		}
		return $this->decoded( $r, 'backup/request', array( Responses::class, 'decode_job_accepted' ) );
	}

	/**
	 * Ask for a restore of one of the site's snapshots; the request id is
	 * the job id.
	 *
	 * @param array<string,mixed> $scope
	 * @return array{job_id:string,created:bool}
	 * @throws \RuntimeException On failure.
	 */
	/**
	 * Ask for a portable package or a raw download of a snapshot (GitLab
	 * #124; a service whose ticks carry Wire::ARCHIVE_TICK_VERSION). The
	 * answer's link is the only copy: there is no request id to ask again.
	 *
	 * @return array{id:string,kind:string,url:string,setup_code:string,ttl:int,max_downloads:int}
	 */
	public function request_archive( string $snapshot_id, string $kind, string $format, bool $include_restorer = false, string $path = '' ): array {
		return $this->decoded(
			$this->post( 'archive/request', Requests::archive_request( $snapshot_id, $kind, $format, $include_restorer, $path ) ),
			'archive/request',
			array( Responses::class, 'decode_archive_issued' )
		);
	}

	public function request_restore( string $request_id, string $snapshot_id, array $scope, bool $allow_core_change = false ): array {
		return $this->decoded(
			$this->post( 'restore/request', Requests::restore_request( $request_id, $snapshot_id, $scope, $allow_core_change ) ),
			'restore/request',
			array( Responses::class, 'decode_job_accepted' )
		);
	}

	/**
	 * The service-side state of one of the site's jobs.
	 *
	 * @return array<string,mixed>
	 * @throws \RuntimeException On failure.
	 */
	public function job( string $job_id, int $timeout = self::DEFAULT_TIMEOUT ): array {
		return $this->decoded( $this->get( 'job', Queries::job_query( $job_id ), $timeout ), 'job', array( Responses::class, 'decode_job_status' ) );
	}

	/**
	 * Like job(), but null when the service answers not_found: it knows no
	 * job of this site with that id (one asked for under an earlier
	 * pairing, which had another site id, or one it removed; GitLab #658).
	 *
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException On any other failure.
	 */
	public function job_if_known( string $job_id, int $timeout = self::DEFAULT_TIMEOUT ): ?array {
		$r = $this->get( 'job', Queries::job_query( $job_id ), $timeout );
		if ( Wire::E_NOT_FOUND === $r->code() ) {
			return null;
		}
		return $this->decoded( $r, 'job', array( Responses::class, 'decode_job_status' ) );
	}

	/**
	 * The prepared restore of a job (snapshot, scope, sizes).
	 *
	 * @return array<string,mixed>
	 * @throws \RuntimeException On failure.
	 */
	public function restore_info( string $job_id ): array {
		return $this->decoded( $this->get( 'restore/info', Queries::restore_info_query( $job_id ) ), 'restore/info', array( Responses::class, 'decode_restore_info' ) );
	}

	/**
	 * One page of a prepared restore's listing.
	 *
	 * @return array{items:array<int,array<string,mixed>>,next:string}
	 * @throws \RuntimeException On failure.
	 */
	public function restore_list( string $area, string $cursor, string $job_id ): array {
		return $this->decoded( $this->get( 'restore/list', Queries::restore_list_query( $area, $cursor, $job_id ) ), 'restore/list', array( Responses::class, 'decode_restore_list' ) );
	}

	/**
	 * One page of what the backup of the prepared restore's snapshot could
	 * not take up (GitLab #1264), or null when the service has no such list:
	 * one before 1.4.0 refuses the name as an unknown area.
	 *
	 * @return array{items:string[],next:string}|null
	 * @throws \RuntimeException On failure.
	 */
	public function restore_failed( string $cursor, string $job_id ): ?array {
		$r = $this->get( 'restore/list', Queries::restore_list_query( Wire::LIST_FAILED, $cursor, $job_id ) );
		if ( Wire::E_BAD_REQUEST === $r->code() && 'area' === $r->detail( 'field' ) ) {
			return null;
		}
		return $this->decoded( $r, 'restore/list', array( Responses::class, 'decode_restore_failed' ) );
	}

	/**
	 * Up to $len bytes at $off of a file of a prepared restore. The answer
	 * is signed over exactly these bytes (checked here); the caller checks
	 * the assembled file against the listing's sha256.
	 *
	 * @throws \RuntimeException On failure.
	 */
	public function restore_chunk( string $area, string $path, string $job_id, int $off, int $len ): string {
		$query                    = Queries::restore_file_query( $area, $path, $job_id, $off, $len );
		$rpath                    = $this->base_path . self::PREFIX . 'restore/file';
		list( $headers, $digest ) = Crypto::bound_request_headers( $this->site_id, $this->secret_key, Crypto::AUDIENCE_SERVER, 'GET', $rpath, $query, '' );
		$headers['Accept']        = 'application/octet-stream';
		++$this->stats['requests'];
		$r = $this->transport->send( 'GET', $this->origin . $rpath . '?' . $query, $headers, '', self::DEFAULT_TIMEOUT );
		if ( 200 !== $r['status'] ) {
			$this->verify( $r, $digest, 'GET restore/file' )->expect_ok( 'restore/file' );
			throw new TransportError( 'restore/file: HTTP ' . $r['status'] );
		}
		try {
			$env = Crypto::parse_response_envelope( $r['headers'] );
		} catch ( \RuntimeException $e ) {
			throw new TransportError( 'restore/file: unsigned answer' );
		}
		if ( self::SERVER_KEY_ID !== $env['key_id'] || ! Crypto::verify_bound_response( $env, $digest, 200, $this->server_pk )
			|| ! Crypto::check_body( $r['body'], $env['body_sha256'] ) || strlen( $r['body'] ) > $len ) {
			throw new TransportError( 'restore/file: invalid answer signature' );
		}
		return $r['body'];
	}

	/**
	 * @param array{status:int,headers:array<string,string>,body:string} $r
	 * @throws TransportError When the answer is not signed by the server for this request.
	 */
	private function verify( array $r, string $digest, string $what ): Response {
		try {
			$env = Crypto::parse_response_envelope( $r['headers'] );
		} catch ( \RuntimeException $e ) {
			throw new TransportError( "{$what}: unsigned answer (HTTP {$r['status']})", $r['status'] );
		}
		if ( self::SERVER_KEY_ID !== $env['key_id'] || ! Crypto::verify_bound_response( $env, $digest, $r['status'], $this->server_pk )
			|| ! Crypto::check_body( $r['body'], $env['body_sha256'] ) ) {
			throw new TransportError( "{$what}: invalid answer signature (HTTP {$r['status']})" );
		}
		try {
			$data = Json::decode( $r['body'] );
		} catch ( InvalidArgumentException $e ) {
			throw new TransportError( "{$what}: malformed answer: " . $e->getMessage() );
		}
		if ( ! is_array( $data ) ) {
			throw new TransportError( "{$what}: answer is not an object" );
		}
		return new Response( $r['status'], $data );
	}
}
