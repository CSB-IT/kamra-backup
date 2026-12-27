<?php
/**
 * Signed query strings (Go siteproto/query.go): keys in ascending order,
 * no escaping needed.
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
 * Query builders.
 */
final class Queries {

	/**
	 * Query of a chunk upload; the offset is signed with it.
	 *
	 * @throws InvalidArgumentException When an argument is malformed.
	 */
	public static function upload_chunk_query( string $session_id, string $run_id, int $offset ): string {
		if ( ! Ids::is_session_id( $session_id ) || ! Ids::is_run_id( $run_id ) || $offset < 0 ) {
			throw new InvalidArgumentException( 'invalid chunk query' );
		}
		return 'id=' . $session_id . '&offset=' . $offset . '&run_id=' . $run_id;
	}

	/**
	 * Query of a pack upload.
	 *
	 * @throws InvalidArgumentException When the run id is malformed.
	 */
	public static function pack_query( string $run_id ): string {
		if ( ! Ids::is_run_id( $run_id ) ) {
			throw new InvalidArgumentException( 'invalid run id' );
		}
		return 'run_id=' . $run_id;
	}

	/**
	 * Query of a restore listing of job $job; $cursor is '' for the first page.
	 *
	 * @throws InvalidArgumentException When an argument is malformed.
	 */
	public static function restore_list_query( string $area, string $cursor, string $job ): string {
		if ( Wire::LIST_FAILED !== $area && ! in_array( $area, Wire::AREAS, true ) ) {
			throw new InvalidArgumentException( 'unknown area' );
		}
		if ( ! Ids::is_run_id( $job ) ) {
			throw new InvalidArgumentException( 'invalid job id' );
		}
		if ( '' === $cursor ) {
			return 'area=' . $area . '&job=' . $job;
		}
		if ( ! Ids::is_cursor( $cursor ) ) {
			throw new InvalidArgumentException( 'invalid cursor' );
		}
		return 'area=' . $area . '&cursor=' . $cursor . '&job=' . $job;
	}

	/**
	 * Query of a file read: $len bytes (1..MAX_RESTORE_CHUNK) at $off of one
	 * file of job $job (path as unpadded base64url).
	 *
	 * @throws InvalidArgumentException When an argument is malformed.
	 */
	public static function restore_file_query( string $area, string $path, string $job, int $off, int $len ): string {
		Paths::check_area_path( $area, $path );
		if ( ! Ids::is_run_id( $job ) || $off < 0 || $len < 1 || $len > Wire::MAX_RESTORE_CHUNK ) {
			throw new InvalidArgumentException( 'invalid file query' );
		}
		return 'area=' . $area . '&job=' . $job . '&len=' . $len . '&off=' . $off . '&p64=' . rtrim( strtr( base64_encode( $path ), '+/', '-_' ), '=' );
	}

	/**
	 * Query naming one job (restore/info, job).
	 *
	 * @throws InvalidArgumentException When the job id is malformed.
	 */
	public static function restore_info_query( string $job ): string {
		// ext=1: this plugin decodes the snapshot facts WP 2.2 added (Go siteproto.RestoreInfoQuery)
		return self::job_query( $job ) . '&ext=1';
	}

	public static function job_query( string $job ): string {
		if ( ! Ids::is_run_id( $job ) ) {
			throw new InvalidArgumentException( 'invalid job id' );
		}
		return 'job=' . $job;
	}

	/**
	 * Query of a snapshot listing; $cursor is '' for the first page.
	 *
	 * @throws InvalidArgumentException When an argument is malformed.
	 */
	public static function snapshot_list_query( string $cursor, int $limit ): string {
		if ( $limit < 1 || $limit > Wire::MAX_SNAPSHOT_PAGE ) {
			throw new InvalidArgumentException( 'invalid limit' );
		}
		if ( '' === $cursor ) {
			return 'limit=' . $limit;
		}
		if ( ! Ids::is_cursor( $cursor ) ) {
			throw new InvalidArgumentException( 'invalid cursor' );
		}
		return 'cursor=' . $cursor . '&limit=' . $limit;
	}
}
