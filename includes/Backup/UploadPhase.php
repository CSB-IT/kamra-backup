<?php
/**
 * Uploads what the server asked for: small files in packs, large files
 * through resumable sessions.
 *
 * Exactly once across killed requests: the ids of a pack are recorded in
 * the cursor before it is sent. If the request dies after the server placed
 * the pack but before the checkpoint, the next tick asks the server again
 * (delta) for exactly those rows, and it reports the ones it already holds.
 *
 * Every read is guarded by fstat before and after (FileStat::read_stable,
 * UploadSession). A file that changed is re-stat-ed and sent again without
 * a declared hash (the server hashes what it receives), at most MAX_RETRIES
 * times; then it is reported failed and the server keeps its previous
 * version.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Backup;

use KamraBackup\Job\Context;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\Job;
use KamraBackup\Job\Phase;
use KamraBackup\Protocol\BatchSender;
use KamraBackup\Protocol\UploadSession;
use KamraBackup\Protocol\Uploader;
use KamraBackup\Store\ScanTable;
use KamraBackup\Wire;

defined( 'ABSPATH' ) || exit;

/**
 * The upload phase.
 */
final class UploadPhase implements Phase {

	const MAX_RETRIES = 2;

	/** @var Context */
	private $ctx;
	/** @var Roots */
	private $roots;
	/** @var ScanTable */
	private $scan;

	public function __construct( Context $ctx ) {
		$this->ctx   = $ctx;
		$this->roots = Roots::from_env( $ctx->env, $ctx->config->excludes() );
		$this->scan  = $ctx->scan();
	}

	public function step( Job $job, Deadline $deadline ): bool {
		$up   = new Uploader( $this->ctx->client(), $job, $this->ctx->config->int( 'chunk_size' ) );
		$send = new BatchSender( $up, $deadline, $this->ctx->config->int( 'chunk_size' ), true );
		if ( $job->cursor( 'inflight' ) ) {
			$this->reconcile( $job, $send );
		}
		$small = min( $this->ctx->config->int( 'pack_max_file' ), Wire::MAX_PACK_CONTENT_BYTES );
		while ( ! $deadline->expired() ) {
			if ( null !== $job->cursor( 'row' ) ) {
				if ( ! $this->large( $job, $send ) ) {
					return false;
				}
				continue;
			}
			$rows = $this->scan->small_uploads( $small, Wire::MAX_PACK_FILES );
			if ( $rows ) {
				if ( ! $this->pack( $job, $send, $rows ) ) {
					return false;
				}
				continue;
			}
			$id = $this->scan->next_upload();
			if ( null === $id ) {
				return true;
			}
			$job->set_cursor( 'row', $id );
		}
		return false;
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 */
	private function pack( Job $job, BatchSender $send, array $rows ): bool {
		// a pack body that fits before the deadline at the observed rate, so
		// a slow link sends smaller packs instead of none (GitLab #540)
		if ( ! $send->open() ) {
			$this->ctx->checkpoint( $job );
			return false;
		}
		$stop  = false;
		$ids   = array();
		$sizes = array();
		$paths = array();
		$small = min( $this->ctx->config->int( 'pack_max_file' ), Wire::MAX_PACK_CONTENT_BYTES );
		$max   = 4 * $small;
		foreach ( $rows as $row ) {
			$id   = (int) $row['id'];
			$rel  = (string) $row['path'];
			$read = FileStat::read_stable( $this->roots->abs( $rel ), $max );
			if ( is_int( $read ) ) {
				$this->scan->restat( $id, $read, (int) $row['mtime'], null ); // grew: goes through a session
				continue;
			}
			if ( is_string( $read ) ) {
				$job->warn( $read, $rel );
				$this->scan->failed( $id );
				continue;
			}
			list( $data, $pre ) = $read;
			$sha                = hash( 'sha256', $data );
			if ( null !== $row['sha256'] && $sha !== $row['sha256'] ) {
				$job->warn( 'changed_during_backup', $rel );
			}
			if ( strlen( $data ) > $small ) {
				$this->scan->restat( $id, $pre['size'], $pre['mtime'], null );
				continue;
			}
			$pre['mtime'] = max( ScanPhase::MTIME_MIN, min( ScanPhase::MTIME_MAX, $pre['mtime'] ) );
			$added        = $send->add( Wire::AREA_FILES, $rel, $pre['mtime'], (int) $row['mode'], $data );
			if ( BatchSender::FULL === $added ) {
				break; // full, or no more fits before the deadline: the rest goes into the next pack
			}
			if ( BatchSender::NONE === $added ) {
				$stop = true;
				break; // not even this file fits: the next tick begins with it
			}
			if ( $sha !== $row['sha256'] || $pre['mtime'] !== (int) $row['mtime'] || $pre['size'] !== (int) $row['size'] ) {
				$this->scan->restat( $id, $pre['size'], $pre['mtime'], $sha );
			}
			if ( BatchSender::SESSION === $added ) {
				// the first file of a forced pack does not fit before the
				// deadline: it goes through a session, in units that do
				// (GitLab #775); the pack is empty
				$job->set_cursor( 'row', $id );
				$this->ctx->checkpoint( $job );
				return true;
			}
			$ids[]   = $id;
			$sizes[] = strlen( $data );
			$paths[] = $rel;
		}
		if ( 0 === $send->count() ) {
			$this->ctx->checkpoint( $job );
			return ! $stop;
		}
		// so every tick that begins with the upload makes progress, and no
		// other pack runs past the deadline (BatchSender::in_time)
		if ( ! $send->in_time() ) {
			$this->ctx->checkpoint( $job );
			return false;
		}
		$job->set_cursor( 'inflight', $ids );
		$this->ctx->checkpoint( $job );
		// a refused file is warned about and failed: the server keeps its
		// previous version, the run goes on
		$send->send(
			function ( int $i, array $res ) use ( $job, $ids, $sizes, $paths ) {
				if ( $res['ok'] ) {
					$this->scan->uploaded( $ids[ $i ], $res['sha256'] );
					$job->count( 'upload_files' );
					$job->count( 'upload_bytes', $sizes[ $i ] );
				} else {
					$job->warn( 'upload_refused', $paths[ $i ], $res['code'] );
					$this->scan->failed( $ids[ $i ] );
				}
			}
		);
		$job->work( count( $ids ) );
		$job->set_cursor( 'inflight', null );
		$job->set_cursor( 'retries', null );
		$this->ctx->checkpoint( $job );
		return true;
	}

	/**
	 * After a killed pack request: ask the server which of those rows it
	 * still needs and mark the others uploaded.
	 */
	private function reconcile( Job $job, BatchSender $send ): void {
		$rows    = $this->scan->rows_by_id( (array) $job->cursor( 'inflight' ) );
		$entries = array();
		foreach ( $rows as $row ) {
			$entries[] = DeltaPhase::entry( $row );
		}
		$need = $send->need( $entries );
		foreach ( $rows as $i => $row ) {
			if ( ! isset( $need[ $i ] ) ) {
				$this->scan->mark_done( (int) $row['id'] );
				$job->count( 'upload_reconciled' );
			}
		}
		$job->set_cursor( 'inflight', null );
		$this->ctx->checkpoint( $job );
	}

	/**
	 * Advance the session of the current large file.
	 *
	 * @return bool false when the deadline interrupted it
	 */
	private function large( Job $job, BatchSender $send ): bool {
		$id  = (int) $job->cursor( 'row' );
		$row = $this->scan->row( $id );
		if ( null === $row ) {
			$job->set_cursor( 'row', null );
			return true;
		}
		$rel             = (string) $row['path'];
		$abs             = $this->roots->abs( $rel );
		list( $out, $s ) = $send->send_large(
			$job->cursor( 'session' ),
			$abs,
			array(
				'area'   => Wire::AREA_FILES,
				'path'   => $rel,
				'size'   => (int) $row['size'],
				'mtime'  => (int) $row['mtime'],
				'mode'   => (int) $row['mode'],
				'sha256' => null === $row['sha256'] ? '' : (string) $row['sha256'],
			),
			function ( $state ) use ( $job ) {
				$job->set_cursor( 'session', $state );
				$this->ctx->checkpoint( $job );
			}
		);
		$job->set_cursor( 'session', $s->state() );
		switch ( $out ) {
			case UploadSession::PENDING:
				$this->ctx->checkpoint( $job );
				return false;
			case UploadSession::DONE:
				$this->scan->uploaded( $id, $s->sha256() );
				$job->count( 'upload_files' );
				$job->count( 'upload_bytes', (int) $row['size'] );
				$job->work(); // its bytes counted as they were acknowledged (GitLab #525)
				break;
			case UploadSession::GONE:
				$job->warn( $s->reason(), $rel );
				$this->scan->failed( $id );
				break;
			default: // CHANGED
				$this->changed( $job, $id, $rel, $abs, $s->reason() );
				if ( null !== $job->cursor( 'row' ) ) {
					$this->ctx->checkpoint( $job );
					return true;
				}
		}
		$job->set_cursor( 'row', null );
		$job->set_cursor( 'retries', null );
		$this->ctx->checkpoint( $job );
		return true;
	}

	/**
	 * The file changed under the upload: record its current stat and send
	 * it again without a declared hash, or give up after MAX_RETRIES.
	 */
	private function changed( Job $job, int $id, string $rel, string $abs, string $why ): void {
		$tries = (int) $job->cursor( 'retries', 0 ) + 1;
		clearstatcache( true, $abs );
		$st = @lstat( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $st || $tries > self::MAX_RETRIES ) {
			$job->warn( false === $st ? 'vanished' : 'unstable', $rel, $why );
			$this->scan->failed( $id );
			$job->set_cursor( 'row', null );
			$job->set_cursor( 'retries', null );
			return;
		}
		$job->warn( 'changed_during_backup', $rel, $why );
		$this->scan->restat( $id, (int) $st['size'], max( ScanPhase::MTIME_MIN, min( ScanPhase::MTIME_MAX, (int) $st['mtime'] ) ), null );
		$job->set_cursor( 'retries', $tries );
		if ( (int) $st['size'] <= $this->ctx->config->int( 'pack_max_file' ) ) {
			// small now: goes into a pack; its tries are kept until a pack
			// goes, as on a slow link it may come back here (GitLab #775)
			$job->set_cursor( 'row', null );
		}
	}
}
