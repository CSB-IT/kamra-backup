<?php
/**
 * Sends the manifest delta in batches: new and changed entries (a file
 * whose content is unchanged goes as "meta"), then deletions. The server
 * answers the indexes it needs uploaded; directories, symlinks, empty files
 * and content it already holds it handles itself.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Backup;

use KamraBackup\Job\Context;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\Job;
use KamraBackup\Job\Phase;
use KamraBackup\Protocol\Uploader;
use KamraBackup\Store\ScanTable;
use KamraBackup\Wire;
use KamraBackup\Wire\Entries;
use KamraBackup\Wire\Json;

defined( 'ABSPATH' ) || exit;

/**
 * The delta phase.
 */
final class DeltaPhase implements Phase {

	/** Bytes of entries per request, well under the 8 MiB body limit. */
	const MAX_BATCH_BYTES = 4 * 1048576;

	/** @var Context */
	private $ctx;

	public function __construct( Context $ctx ) {
		$this->ctx = $ctx;
	}

	/**
	 * Wire entry of a scan row.
	 *
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	public static function entry( array $row ): array {
		$path = (string) $row['path'];
		$sha  = null === $row['sha256'] ? '' : (string) $row['sha256'];
		if ( Wire::TYPE_FILE === $row['type'] && '' !== $sha && $sha === $row['prev_sha'] ) {
			return Entries::delta_meta( Wire::AREA_FILES, $path, (int) $row['size'], (int) $row['mtime'], (int) $row['mode'], $sha );
		}
		if ( Wire::TYPE_FILE !== $row['type'] ) {
			return Entries::delta_put( Wire::AREA_FILES, $path, (string) $row['type'], 0, (int) $row['mtime'], (int) $row['mode'], '', (string) $row['target'] );
		}
		return Entries::delta_put( Wire::AREA_FILES, $path, Wire::TYPE_FILE, (int) $row['size'], (int) $row['mtime'], (int) $row['mode'], $sha );
	}

	public function step( Job $job, Deadline $deadline ): bool {
		$scan  = $this->ctx->scan();
		$batch = max( 1, min( Wire::MAX_DELTA_ENTRIES, $this->ctx->config->int( 'delta_batch' ) ) );
		$up    = new Uploader( $this->ctx->client(), $job, $this->ctx->config->int( 'chunk_size' ) );

		while ( ! $job->cursor( 'puts_done' ) ) {
			$rows = $scan->puts( (int) $job->cursor( 'last_id', 0 ), $batch );
			if ( ! $rows ) {
				$job->set_cursor( 'puts_done', true );
				break;
			}
			$entries = array();
			$bytes   = 0;
			foreach ( $rows as $i => $row ) {
				$e      = self::entry( $row );
				$bytes += strlen( Json::encode( $e ) ) + 1;
				if ( $entries && $bytes > self::MAX_BATCH_BYTES ) {
					$rows = array_slice( $rows, 0, $i );
					break;
				}
				$entries[] = $e;
			}
			$need = array_flip( $up->delta( $entries ) );
			foreach ( $rows as $i => $row ) {
				$scan->set_need( (int) $row['id'], isset( $need[ $i ] ) );
			}
			$job->count( 'delta_entries', count( $rows ) );
			$job->count( 'delta_need', count( $need ) );
			$job->work( count( $rows ) );
			$last = end( $rows );
			$job->set_cursor( 'last_id', (int) $last['id'] );
			$this->ctx->checkpoint( $job );
			if ( $deadline->expired() ) {
				return false;
			}
		}

		$manifest = $this->ctx->manifest();
		while ( true ) {
			$after = $job->cursor( 'last_del' );
			$paths = $manifest->deletions( null === $after ? '' : (string) base64_decode( $after ), $batch );
			if ( ! $paths ) {
				return true;
			}
			$entries = array();
			foreach ( $paths as $p ) {
				$entries[] = Entries::delta_del( Wire::AREA_FILES, $p );
			}
			$up->delta( $entries );
			$job->count( 'delta_deletes', count( $paths ) );
			$job->work( count( $paths ) );
			$job->set_cursor( 'last_del', base64_encode( (string) end( $paths ) ) );
			$this->ctx->checkpoint( $job );
			if ( $deadline->expired() ) {
				return false;
			}
		}
	}
}
