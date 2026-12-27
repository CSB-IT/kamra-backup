<?php
/**
 * Decoders of the service's answers (Go siteproto/wire.go, request.go).
 *
 * Plain PHP 7.4, no WordPress dependency; checked against Go's vectors by
 * tests/vectors-test.php.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Wire;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use InvalidArgumentException;
use KamraBackup\Wire;

/**
 * Response decoders.
 */
final class Responses {

	/**
	 * Decode a restore listing response {items, next}.
	 *
	 * @return array{items:array<int,array<string,mixed>>,next:string}
	 * @throws InvalidArgumentException When the response violates the protocol.
	 */
	public static function decode_restore_list( string $json ): array {
		$seen = array();
		return self::decode_page(
			$json,
			false,
			static function ( $j ) use ( &$seen ): array {
				$item = Entries::decode_restore_item( $j );
				if ( isset( $seen[ $item['path'] ] ) ) {
					throw new InvalidArgumentException( 'duplicate path in restore listing' );
				}
				$seen[ $item['path'] ] = true;
				return $item;
			}
		);
	}

	/**
	 * Decode a page of what the snapshot's backup could not take up (Go
	 * siteproto.RestoreFailedResponse, GitLab #1264): files-area paths, raw.
	 *
	 * @return array{items:string[],next:string}
	 * @throws InvalidArgumentException When the response violates the protocol.
	 */
	public static function decode_restore_failed( string $json ): array {
		return self::decode_page(
			$json,
			true,
			static function ( $j ): string {
				$raw = Paths::decode_path( $j );
				if ( ! Paths::validate_rel( $raw ) ) {
					throw new InvalidArgumentException( 'invalid path in the failed list: ' . Paths::display_path( $raw ) );
				}
				return $raw;
			}
		);
	}

	/**
	 * Decode a page {items, next} of a listing: items a JSON list (absent
	 * means empty unless $items_required), each decoded by $item; next ''
	 * on the last page, else a cursor.
	 *
	 * @param callable(mixed):mixed $item
	 * @return array{items:array<int,mixed>,next:string}
	 * @throws InvalidArgumentException When the page violates the protocol.
	 */
	private static function decode_page( string $json, bool $items_required, callable $item ): array {
		$v     = Json::decode_object( $json, array( 'items', 'next' ) );
		$items = isset( $v['items'] ) ? $v['items'] : ( $items_required ? null : array() );
		$next  = isset( $v['next'] ) ? $v['next'] : '';
		if ( ! is_array( $items ) || ( array() !== $items && array_keys( $items ) !== range( 0, count( $items ) - 1 ) ) ) {
			throw new InvalidArgumentException( 'items must be a list' );
		}
		if ( ! is_string( $next ) || ( '' !== $next && ! Ids::is_cursor( $next ) ) ) {
			throw new InvalidArgumentException( 'invalid cursor' );
		}
		return array(
			'items' => array_map( $item, $items ),
			'next'  => $next,
		);
	}

	/**
	 * @param array<string,mixed> $v
	 * @param string[]            $keys
	 */
	private static function require_ints( array $v, array $keys ): void {
		foreach ( $keys as $k ) {
			if ( ! array_key_exists( $k, $v ) || ! is_int( $v[ $k ] ) || $v[ $k ] < 0 ) {
				throw new InvalidArgumentException( "{$k} must be a non-negative integer" );
			}
		}
	}

	/**
	 * A JSON object whose keys this plugin does not know are ignored, for
	 * the answers a later service may extend (run/start, disconnect,
	 * archive/request, and since 1.1.2 backup/request and restore/request);
	 * the fields read are checked by the caller.
	 *
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException When the document is not a JSON object.
	 */
	private static function object( string $json ): array {
		$v = Json::decode( $json );
		if ( ! is_array( $v ) || '{' !== substr( ltrim( $json ), 0, 1 ) ) {
			throw new InvalidArgumentException( 'JSON object expected' );
		}
		return $v;
	}

	/**
	 * @param array<string,mixed> $v
	 * @param string[]            $keys
	 */
	private static function require_ids( array $v, array $keys ): void {
		foreach ( $keys as $k ) {
			if ( ! isset( $v[ $k ] ) || ! is_string( $v[ $k ] ) || ! Ids::is_run_id( $v[ $k ] ) ) {
				throw new InvalidArgumentException( "invalid {$k}" );
			}
		}
	}

	/**
	 * Decode a snapshot listing (Go siteproto.SnapshotList).
	 *
	 * @return array{items:array<int,array<string,mixed>>,next:string}
	 * @throws InvalidArgumentException When the listing violates the protocol.
	 */
	public static function decode_snapshot_list( string $json ): array {
		return self::decode_page( $json, true, array( self::class, 'decode_snapshot_item' ) );
	}

	/**
	 * One item of a snapshot listing.
	 *
	 * @param mixed $it
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException When the item violates the protocol.
	 */
	private static function decode_snapshot_item( $it ): array {
		if ( ! is_array( $it ) ) {
			throw new InvalidArgumentException( 'snapshot item must be an object' );
		}
		Json::check_keys( $it, array( 'id', 'time', 'kind', 'trigger', 'wp_version', 'php_version', 'size', 'files' ) );
		self::require_ids( $it, array( 'id' ) );
		self::require_ints( $it, array( 'time', 'size', 'files' ) );
		foreach ( array( 'kind', 'trigger', 'wp_version', 'php_version' ) as $k ) {
			if ( isset( $it[ $k ] ) && ( ! is_string( $it[ $k ] ) || strlen( $it[ $k ] ) > 64 ) ) {
				throw new InvalidArgumentException( "invalid {$k}" );
			}
		}
		if ( empty( $it['kind'] ) || empty( $it['trigger'] ) ) {
			throw new InvalidArgumentException( 'snapshot item needs kind and trigger' );
		}
		return array(
			'id'          => $it['id'],
			'time'        => $it['time'],
			'kind'        => $it['kind'],
			'trigger'     => $it['trigger'],
			'wp_version'  => isset( $it['wp_version'] ) ? $it['wp_version'] : '',
			'php_version' => isset( $it['php_version'] ) ? $it['php_version'] : '',
			'size'        => $it['size'],
			'files'       => $it['files'],
		);
	}

	/**
	 * Decode a run/start answer (Go siteproto.RunStartResponse). Keys it
	 * does not know are ignored: the service may add fields (reset came
	 * with GitLab #483, recheck and recheck_tables with #770), and an older
	 * one omits them. recheck holds files-area paths and recheck_tables
	 * table names (raw, decoded), at most Wire::MAX_RECHECK together, never
	 * with reset.
	 *
	 * @return array{run_id:string,resumed:bool,reset:bool,recheck:string[],recheck_tables:string[]}
	 * @throws InvalidArgumentException When the answer violates the protocol.
	 */
	public static function decode_run_start( string $json ): array {
		$v = self::object( $json );
		self::require_ids( $v, array( 'run_id' ) );
		if ( ! array_key_exists( 'resumed', $v ) || ! is_bool( $v['resumed'] ) ) {
			throw new InvalidArgumentException( 'resumed must be a boolean' );
		}
		if ( array_key_exists( 'reset', $v ) && ! is_bool( $v['reset'] ) ) {
			throw new InvalidArgumentException( 'reset must be a boolean' );
		}
		$reset  = isset( $v['reset'] ) && true === $v['reset'];
		$lists  = array();
		$listed = 0;
		foreach ( array( 'recheck', 'recheck_tables' ) as $k ) {
			$lists[ $k ] = array();
			if ( ! array_key_exists( $k, $v ) ) {
				continue;
			}
			$l = $v[ $k ];
			if ( ! is_array( $l ) || ( array() !== $l && array_keys( $l ) !== range( 0, count( $l ) - 1 ) ) ) {
				throw new InvalidArgumentException( "{$k} must be a list" );
			}
			if ( $reset && array() !== $l ) {
				throw new InvalidArgumentException( "{$k} with reset" );
			}
			$listed += count( $l );
			if ( $listed > Wire::MAX_RECHECK ) {
				throw new InvalidArgumentException( 'more than ' . Wire::MAX_RECHECK . ' entries to recheck' );
			}
			foreach ( $l as $item ) {
				$raw = Paths::decode_path( $item );
				if ( 'recheck' === $k ? ! Paths::validate_rel( $raw ) : ( '' === $raw || strlen( Paths::encode_table_name( $raw ) ) > Wire::MAX_COMPONENT_BYTES ) ) {
					throw new InvalidArgumentException( "invalid {$k} entry: " . Paths::display_path( $raw ) );
				}
				$lists[ $k ][] = $raw;
			}
		}
		return array(
			'run_id'         => $v['run_id'],
			'resumed'        => $v['resumed'],
			'reset'          => $reset,
			'recheck'        => $lists['recheck'],
			'recheck_tables' => $lists['recheck_tables'],
		);
	}

	/**
	 * Decode the answer to the site's own disconnect (Go
	 * siteproto.SiteDisconnected, GitLab #750). Keys it does not know are
	 * ignored.
	 *
	 * @return array{site_id:string,status:string}
	 * @throws InvalidArgumentException When the answer violates the protocol.
	 */
	public static function decode_disconnected( string $json ): array {
		$v = self::object( $json );
		if ( ! isset( $v['site_id'] ) || ! is_string( $v['site_id'] ) || ! Ids::is_key_id( $v['site_id'] ) ) {
			throw new InvalidArgumentException( 'invalid site_id' );
		}
		if ( ! isset( $v['status'] ) || Wire::SITE_DISCONNECTED !== $v['status'] ) {
			throw new InvalidArgumentException( 'status must be ' . Wire::SITE_DISCONNECTED );
		}
		return array(
			'site_id' => $v['site_id'],
			'status'  => $v['status'],
		);
	}

	/**
	 * Decode a job acceptance (Go siteproto.JobAccepted). after_pull (GitLab
	 * #949; false when absent): the backup waits for the service to fetch
	 * the large files from the site's server first, told only to a request
	 * that accepts it (Requests::backup_request). Unknown keys are ignored
	 * since 1.1.2, so a later service may add a field (plugins before 1.1.2
	 * refuse one: a service names it only to a request that asks for it).
	 *
	 * @return array{job_id:string,created:bool,after_pull:bool}
	 * @throws InvalidArgumentException When the answer violates the protocol.
	 */
	public static function decode_job_accepted( string $json ): array {
		$v = self::object( $json );
		self::require_ids( $v, array( 'job_id' ) );
		if ( ! isset( $v['created'] ) || ! is_bool( $v['created'] ) ) {
			throw new InvalidArgumentException( 'created must be a boolean' );
		}
		if ( array_key_exists( 'after_pull', $v ) && ! is_bool( $v['after_pull'] ) ) {
			throw new InvalidArgumentException( 'after_pull must be a boolean' );
		}
		return array(
			'job_id'     => $v['job_id'],
			'created'    => $v['created'],
			'after_pull' => ! empty( $v['after_pull'] ),
		);
	}

	/**
	 * Decode an archive request's answer (Go siteproto.ArchiveIssued, GitLab
	 * #124): the link is an absolute http(s) URL without spaces, quotes or
	 * angle brackets, the setup code only a package's.
	 *
	 * @return array{id:string,kind:string,url:string,setup_code:string,ttl:int,max_downloads:int}
	 * @throws InvalidArgumentException When the answer violates the protocol.
	 */
	public static function decode_archive_issued( string $json ): array {
		$v = self::object( $json ); // unknown keys ignored: a later service may add some (GitLab #866)
		self::require_ids( $v, array( 'id' ) );
		if ( ! isset( $v['kind'] ) || ! in_array( $v['kind'], Wire::ARCHIVE_KINDS, true ) ) {
			throw new InvalidArgumentException( 'invalid kind' );
		}
		$url = isset( $v['url'] ) && is_string( $v['url'] ) ? $v['url'] : '';
		if ( '' === $url || strlen( $url ) > Wire::MAX_ARCHIVE_URL || 1 !== preg_match( '#^https?://[^\x00-\x20\x7f"<>\\\\]+$#D', $url ) ) {
			throw new InvalidArgumentException( 'the link must be an absolute http(s) URL' );
		}
		$v += array( 'setup_code' => '' );
		if ( ! is_string( $v['setup_code'] ) || ( '' !== $v['setup_code'] && ( Wire::ARCHIVE_PACKAGE !== $v['kind'] || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $v['setup_code'] ) ) ) ) {
			throw new InvalidArgumentException( 'invalid setup code' );
		}
		self::require_ints( $v, array( 'ttl', 'max_downloads' ) );
		return array(
			'id'            => $v['id'],
			'kind'          => $v['kind'],
			'url'           => $url,
			'setup_code'    => $v['setup_code'],
			'ttl'           => $v['ttl'],
			'max_downloads' => $v['max_downloads'],
		);
	}

	/**
	 * Decode a job status (Go siteproto.JobStatus).
	 *
	 * @return array{job_id:string,kind:string,state:string,error_code:string,queued_at:int,finished_at:int}
	 * @throws InvalidArgumentException When the answer violates the protocol.
	 */
	public static function decode_job_status( string $json ): array {
		$v = Json::decode_object( $json, array( 'job_id', 'kind', 'state', 'error_code', 'queued_at', 'finished_at' ) );
		self::require_ids( $v, array( 'job_id' ) );
		if ( ! isset( $v['state'] ) || ! in_array( $v['state'], Wire::JOB_STATES, true ) || ! isset( $v['kind'] ) || ! is_string( $v['kind'] ) ) {
			throw new InvalidArgumentException( 'invalid job state or kind' );
		}
		$v += array(
			'error_code'  => '',
			'finished_at' => 0,
		);
		self::require_ints( $v, array( 'queued_at', 'finished_at' ) );
		if ( ! is_string( $v['error_code'] ) || ( '' !== $v['error_code'] && ! Ids::is_code( $v['error_code'] ) ) ) {
			throw new InvalidArgumentException( 'invalid error_code' );
		}
		return array(
			'job_id'      => $v['job_id'],
			'kind'        => $v['kind'],
			'state'       => $v['state'],
			'error_code'  => $v['error_code'],
			'queued_at'   => $v['queued_at'],
			'finished_at' => $v['finished_at'],
		);
	}

	/**
	 * Decode a restore description (Go siteproto.RestoreInfo).
	 *
	 * @return array{job_id:string,snapshot_id:string,snapshot_time:int,scope:array{kind:string,tables:string[],paths:string[]},files:int,db_files:int,bytes:int,expires_at:int}
	 * @throws InvalidArgumentException When the answer violates the protocol.
	 */
	public static function decode_restore_info( string $json ): array {
		$keys = array( 'job_id', 'snapshot_id', 'snapshot_time', 'scope', 'files', 'db_files', 'bytes', 'expires_at', 'allow_core_change', 'snapshot' );
		$v    = Json::decode_object( $json, $keys );
		self::require_ids( $v, array( 'job_id', 'snapshot_id' ) );
		self::require_ints( $v, array( 'snapshot_time', 'files', 'db_files', 'bytes', 'expires_at' ) );
		$v['scope'] = Scope::decode( isset( $v['scope'] ) ? $v['scope'] : null );
		if ( ! isset( $v['allow_core_change'] ) || ! is_bool( $v['allow_core_change'] ) ) {
			throw new InvalidArgumentException( 'allow_core_change must be a boolean' );
		}
		$v['snapshot'] = self::decode_snapshot_meta( isset( $v['snapshot'] ) ? $v['snapshot'] : null );
		$out           = array();
		foreach ( $keys as $k ) {
			$out[ $k ] = $v[ $k ];
		}
		return $out;
	}

	/**
	 * The snapshot's site facts of a restore description (Go
	 * siteproto.SnapshotMeta).
	 *
	 * @param mixed $j
	 * @return array{table_prefix:string,wp_version:string,php_version:string,db_version:string,site_url:string,home:string,excludes:string[],multisite:bool,theme:string,active_plugins:string[]}
	 * @throws InvalidArgumentException When the object violates the protocol.
	 */
	private static function decode_snapshot_meta( $j ): array {
		$keys = array( 'table_prefix', 'wp_version', 'php_version', 'db_version', 'site_url', 'home' );
		if ( ! is_array( $j ) ) {
			throw new InvalidArgumentException( 'snapshot must be an object' );
		}
		Json::check_keys( $j, array_merge( $keys, array( 'excludes', 'multisite', 'theme', 'active_plugins' ) ) );
		$out = array();
		foreach ( $keys as $k ) {
			if ( ! isset( $j[ $k ] ) || ! is_string( $j[ $k ] ) || strlen( $j[ $k ] ) > 2048 ) {
				throw new InvalidArgumentException( "snapshot.{$k} must be a string" );
			}
			$out[ $k ] = $j[ $k ];
		}
		if ( ! isset( $j['excludes'] ) || ! is_array( $j['excludes'] ) || count( $j['excludes'] ) > 1000 ) {
			throw new InvalidArgumentException( 'snapshot.excludes must be a list' );
		}
		$out['excludes'] = array();
		foreach ( $j['excludes'] as $e ) {
			$p = Paths::decode_path( $e );
			if ( ! Paths::validate_rel( $p ) ) {
				throw new InvalidArgumentException( 'invalid exclude path' );
			}
			$out['excludes'][] = $p;
		}
		// WP 2.2 (absent from an older service): what the backup recorded
		// about the site's extensions, for the compatibility listing
		if ( isset( $j['multisite'] ) && ! is_bool( $j['multisite'] ) ) {
			throw new InvalidArgumentException( 'snapshot.multisite must be a boolean' );
		}
		$out['multisite'] = ! empty( $j['multisite'] );
		$slug             = static function ( $v ): bool {
			return is_string( $v ) && '' !== $v && strlen( $v ) <= 200 && false === strpos( $v, '/' ) && Paths::validate_rel( $v );
		};
		if ( isset( $j['theme'] ) && '' !== $j['theme'] && ! $slug( $j['theme'] ) ) {
			throw new InvalidArgumentException( 'snapshot.theme must be a slug' );
		}
		$out['theme']          = isset( $j['theme'] ) ? (string) $j['theme'] : '';
		$out['active_plugins'] = array();
		if ( isset( $j['active_plugins'] ) ) {
			if ( ! is_array( $j['active_plugins'] ) || count( $j['active_plugins'] ) > 1000 ) {
				throw new InvalidArgumentException( 'snapshot.active_plugins must be a list' );
			}
			foreach ( $j['active_plugins'] as $p ) {
				if ( ! $slug( $p ) ) {
					throw new InvalidArgumentException( 'snapshot.active_plugins must hold slugs' );
				}
				$out['active_plugins'][] = $p;
			}
		}
		return $out;
	}
}
