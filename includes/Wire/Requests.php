<?php
/**
 * Bodies of the site's requests to the service (Go siteproto/request.go
 * and wire.go).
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
 * Request builders.
 */
final class Requests {

	/**
	 * Body of a restore request (Go siteproto.RestoreRequest).
	 *
	 * @param array<string,mixed> $scope
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException When a field violates the protocol.
	 */
	public static function restore_request( string $request_id, string $snapshot_id, array $scope, bool $allow_core_change = false ): array {
		if ( ! Ids::is_run_id( $request_id ) || ! Ids::is_run_id( $snapshot_id ) ) {
			throw new InvalidArgumentException( 'invalid request or snapshot id' );
		}
		$r = array(
			'request_id'  => $request_id,
			'snapshot_id' => $snapshot_id,
			'scope'       => Scope::encode( Scope::check( $scope ) ),
		);
		if ( $allow_core_change ) {
			$r['allow_core_change'] = true;
		}
		return $r;
	}

	/**
	 * Body of run/start (Go siteproto.RunStartRequest): the run id, and the
	 * last commit the service acknowledged when there is one (base, GitLab
	 * #505).
	 *
	 * @param mixed $base
	 * @return array<string,string>
	 * @throws InvalidArgumentException When an id is malformed.
	 */
	public static function run_start_request( string $run_id, $base = '' ): array {
		if ( ! Ids::is_run_id( $run_id ) ) {
			throw new InvalidArgumentException( 'invalid run id' );
		}
		if ( ! is_string( $base ) || ( '' !== $base && ! Ids::is_run_id( $base ) ) ) {
			throw new InvalidArgumentException( 'invalid base' );
		}
		if ( '' === $base ) {
			return array( 'run_id' => $run_id );
		}
		return array(
			'run_id' => $run_id,
			'base'   => $base,
		);
	}

	/**
	 * Body of the site's own disconnect (Go siteproto.DisconnectRequest,
	 * GitLab #750): an empty object.
	 *
	 * @return array<string,string>
	 */
	public static function disconnect_request(): array {
		return array();
	}

	/**
	 * Body of a backup request (Go siteproto.BackupRequest): "Back up now"
	 * without a trigger, or BACKUP_PRE_UPDATE. $accept_after_pull (GitLab
	 * #949) asks the service to say in its answer whether the backup waits
	 * for a fetch of the large files (after_pull); left out when false, so
	 * the bytes are those of 1.0 and 1.1.
	 *
	 * @return array<string,string|bool>
	 * @throws InvalidArgumentException When the id or the trigger is malformed.
	 */
	public static function backup_request( string $request_id, string $trigger = '', bool $accept_after_pull = false ): array {
		if ( ! Ids::is_run_id( $request_id ) ) {
			throw new InvalidArgumentException( 'invalid request id' );
		}
		$body = array( 'request_id' => $request_id );
		if ( '' !== $trigger ) {
			if ( Wire::BACKUP_PRE_UPDATE !== $trigger ) {
				throw new InvalidArgumentException( 'invalid trigger' );
			}
			$body['trigger'] = $trigger;
		}
		if ( $accept_after_pull ) {
			$body['accept_after_pull'] = true;
		}
		return $body;
	}

	/**
	 * Body of an archive request (Go siteproto.ArchiveRequest, GitLab
	 * #124): a portable package of a snapshot, with the restorer or not, or
	 * a raw download of it or of one part ($path in the snapshot layout,
	 * '' for all of it; the service checks its form).
	 *
	 * @return array<string,string|bool>
	 * @throws InvalidArgumentException When a field violates the protocol.
	 */
	public static function archive_request( string $snapshot_id, string $kind, string $format, bool $include_restorer = false, string $path = '' ): array {
		if ( ! Ids::is_run_id( $snapshot_id ) ) {
			throw new InvalidArgumentException( 'invalid snapshot id' );
		}
		if ( ! in_array( $kind, Wire::ARCHIVE_KINDS, true ) || ! in_array( $format, Wire::ARCHIVE_FORMATS, true ) ) {
			throw new InvalidArgumentException( 'invalid kind or format' );
		}
		if ( ( $include_restorer && Wire::ARCHIVE_PACKAGE !== $kind ) || ( '' !== $path && Wire::ARCHIVE_DOWNLOAD !== $kind ) ) {
			throw new InvalidArgumentException( 'the restorer belongs to a package, a path to a download' );
		}
		if ( strlen( $path ) > Wire::MAX_PATH_BYTES ) {
			throw new InvalidArgumentException( 'path too long' );
		}
		$r = array(
			'snapshot_id' => $snapshot_id,
			'kind'        => $kind,
			'format'      => $format,
		);
		if ( $include_restorer ) {
			$r['include_restorer'] = true;
		}
		if ( '' !== $path ) {
			$r['path'] = $path;
		}
		return $r;
	}
}
