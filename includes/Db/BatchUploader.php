<?php
/**
 * Finished database files waiting for upload, and their upload: one delta
 * request for the batch, packs for the files the server lacks (a resumable
 * session for a file larger than a chunk, or one that does not fit before
 * the deadline even in a pack of its own). Idempotent: after a killed tick
 * the same batch is offered again and the server answers what it already
 * holds. The batch is cleared and checkpointed before its temp files are
 * deleted (REVIEW-PHASE0 §2 L2), so a kill in between leaves only garbage
 * that the job's temp cleanup removes.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Db;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Job\Failure;
use KamraBackup\Job\Job;
use KamraBackup\Job\Transient;
use KamraBackup\Protocol\BatchSender;
use KamraBackup\Protocol\UploadSession;
use KamraBackup\Wire;
use KamraBackup\Wire\Entries;

/**
 * Pending database files.
 */
final class BatchUploader {

	const MODE = 0644;

	/** @var array<int,array{local:string,rel:string,size:int}> size: when it was queued */
	private $pending = array();
	/** @var array<string,mixed>|null */
	private $session;

	/**
	 * @param array<int,array{local:string,rel:string,size?:int}> $pending without sizes when an older plugin queued it
	 * @param array<string,mixed>|null                            $session
	 */
	public function __construct( array $pending, ?array $session ) {
		foreach ( $pending as $p ) {
			$this->pending[] = $p + array( 'size' => (int) self::size( $p['local'] ) );
		}
		$this->session = $session;
	}

	/**
	 * Queue a finished file; one already queued under $rel is replaced.
	 */
	public function add( string $local, string $rel ): void {
		$this->drop( $rel );
		$this->pending[] = array(
			'local' => $local,
			'rel'   => $rel,
			'size'  => (int) self::size( $local ),
		);
	}

	/** @return int|false */
	private static function size( string $local ) {
		clearstatcache( true, $local );
		return @filesize( $local ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	/**
	 * Take the files whose path starts with $prefix off the batch. The caller
	 * deletes them once that is checkpointed: a job that goes back to the
	 * checkpoint before still needs them (GitLab #1200).
	 *
	 * @return string[] their temp files
	 */
	public function drop( string $prefix ): array {
		$gone = array();
		foreach ( $this->pending as $i => $p ) {
			if ( 0 === strpos( $p['rel'], $prefix ) ) {
				$gone[] = $p['local'];
				unset( $this->pending[ $i ] );
			}
		}
		$this->pending = array_values( $this->pending );
		return $gone;
	}

	/** Whether a queued file whose path starts with $prefix is gone or has another size than when it was queued. */
	public function lost( string $prefix ): bool {
		foreach ( $this->pending as $p ) {
			if ( 0 === strpos( $p['rel'], $prefix ) && self::size( $p['local'] ) !== $p['size'] ) {
				return true;
			}
		}
		return false;
	}

	public function is_empty(): bool {
		return ! $this->pending;
	}

	/** Files in the batch. */
	public function count(): int {
		return count( $this->pending );
	}

	/**
	 * The size of the queued files.
	 */
	public function pending_bytes(): int {
		return array_sum( array_column( $this->pending, 'size' ) );
	}

	/**
	 * @return array<int,array{local:string,rel:string,size:int}>
	 */
	public function pending(): array {
		return $this->pending;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function session_state(): ?array {
		return $this->session;
	}

	/**
	 * Upload the batch through $send, a BatchSender with time fitting
	 * (GitLab #540, #829): each pack is sized to what the observed rate
	 * moves before the deadline, and the first pack of a step that has the
	 * tick to itself is forced (its first file goes through a session when
	 * it does not fit alone, #775). What did not fit stays queued for the next
	 * tick; the files the server holds by then (unchanged or sent) leave
	 * the batch. $checkpoint persists this object's state with the job.
	 * False when the deadline stopped the upload before the end of the
	 * batch.
	 *
	 * @param callable():void $checkpoint
	 * @throws Failure|Transient When the server refuses or is unavailable.
	 */
	public function flush( BatchSender $send, Job $job, int $mtime, int $chunk_size, callable $checkpoint ): bool {
		$entries = array();
		$meta    = array();
		foreach ( $this->pending as $i => $p ) {
			$size = self::size( $p['local'] );
			$sha  = @hash_file( 'sha256', $p['local'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false === $size || false === $sha ) {
				throw new Transient( 'database temp file missing: ' . $p['rel'] );
			}
			if ( $size !== $p['size'] ) {
				throw new Transient( "database temp file of {$size} instead of {$p['size']} bytes: {$p['rel']}" );
			}
			$meta[ $i ] = array(
				'area'   => Wire::AREA_DATABASE,
				'path'   => $p['rel'],
				'size'   => (int) $size,
				'mtime'  => $mtime,
				'mode'   => self::MODE,
				'sha256' => $sha,
			);
			$entries[]  = Entries::delta_put( Wire::AREA_DATABASE, $p['rel'], Wire::TYPE_FILE, (int) $size, $mtime, self::MODE, $sha );
		}
		$need = $send->need( $entries );
		$done = array(); // indexes of the files the server holds
		$pack = array(); // indexes of the files in the open pack
		$open = false;
		foreach ( $this->pending as $i => $p ) {
			if ( ! isset( $need[ $i ] ) ) {
				$job->count( 'db_files_unchanged' );
				$done[] = $i;
				continue;
			}
			$m = $meta[ $i ];
			if ( $m['size'] <= $chunk_size && ! $this->in_session( $p['rel'] ) ) {
				if ( ! $open && ! $send->open() ) {
					return $this->keep( $done, $checkpoint ); // nothing more fits before the deadline
				}
				$open  = true;
				$data  = (string) file_get_contents( $p['local'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				$added = $send->add( Wire::AREA_DATABASE, $p['rel'], $mtime, self::MODE, $data );
				if ( BatchSender::FULL === $added ) {
					if ( ! $this->send_pack( $send, $job, $meta, $pack, $done ) || ! $send->open() ) {
						return $this->keep( $done, $checkpoint );
					}
					$added = $send->add( Wire::AREA_DATABASE, $p['rel'], $mtime, self::MODE, $data );
				}
				if ( BatchSender::ADDED === $added ) {
					$pack[] = $i;
					continue;
				}
				if ( BatchSender::SESSION !== $added ) {
					return $this->keep( $done, $checkpoint ); // not even this file fits before the deadline: the next tick begins with it
				}
				// the first file of a forced pack does not fit before the
				// deadline: it goes through a session, in units that do
				// (GitLab #775), and stays in it until it is done
				unset( $data );
			}
			// the open pack goes first: it was sized to the time left before
			// this file's session takes its share
			if ( ! $this->send_pack( $send, $job, $meta, $pack, $done ) ) {
				return $this->keep( $done, $checkpoint );
			}
			$open            = false;
			$rel             = $p['rel'];
			list( $out, $s ) = $send->send_large(
				$this->session_for( $rel ),
				$p['local'],
				$m,
				function ( $state ) use ( $checkpoint, $rel ) {
					$this->session = self::tagged( $state, $rel );
					$checkpoint();
				}
			);
			$this->session   = self::tagged( $s->state(), $rel );
			if ( UploadSession::PENDING === $out ) {
				return $this->keep( $done, $checkpoint );
			}
			if ( UploadSession::DONE !== $out ) {
				throw new Transient( 'database file upload: ' . $s->reason() );
			}
			$this->session = null;
			$done[]        = $i;
			$job->count( 'db_files_uploaded' );
			$job->count( 'db_upload_bytes', $m['size'] );
		}
		if ( ! $this->send_pack( $send, $job, $meta, $pack, $done ) ) {
			return $this->keep( $done, $checkpoint );
		}
		$files         = $this->pending;
		$this->pending = array();
		$this->session = null;
		$checkpoint();
		foreach ( $files as $p ) {
			@unlink( $p['local'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		}
		return true;
	}

	/**
	 * Whether the open session is $rel's: a file a session began with
	 * finishes in it, even when a later tick could pack it.
	 */
	private function in_session( string $rel ): bool {
		return is_array( $this->session ) && isset( $this->session['file'] ) && $rel === $this->session['file'];
	}

	/**
	 * The session state to resume for $rel: the open session when it is
	 * $rel's, or when it does not say whose it is (persisted before 1.1.0,
	 * when only a file above a chunk had one); null starts a new one.
	 *
	 * @return array<string,mixed>|null
	 */
	private function session_for( string $rel ): ?array {
		if ( ! is_array( $this->session ) ) {
			return null;
		}
		return ! isset( $this->session['file'] ) || $rel === $this->session['file'] ? $this->session : null;
	}

	/**
	 * A session's state with the file it belongs to (UploadSession ignores
	 * the extra key).
	 *
	 * @param array<string,mixed>|null $state
	 * @return array<string,mixed>|null
	 */
	private static function tagged( ?array $state, string $rel ): ?array {
		return null === $state ? null : $state + array( 'file' => $rel );
	}

	/**
	 * Send the open pack when it may still go (BatchSender::in_time): its
	 * files join $done, $pack is emptied. False when it was not sent (its
	 * files stay queued).
	 *
	 * @param array<int,array{size:int}> $meta
	 * @param int[]                      $pack
	 * @param int[]                      $done
	 * @throws Failure|Transient When the server refuses or is unavailable.
	 */
	private function send_pack( BatchSender $send, Job $job, array $meta, array &$pack, array &$done ): bool {
		if ( ! $pack ) {
			return true;
		}
		if ( ! $send->in_time() ) {
			return false;
		}
		$send->send(
			static function ( int $i, array $res ) use ( $job, $meta, $pack ) {
				self::refused( $i, $res );
				$job->count( 'db_files_uploaded' );
				$job->count( 'db_upload_bytes', $meta[ $pack[ $i ] ]['size'] );
			}
		);
		$job->work( count( $pack ) ); // progress the service sees, also in a tick that only uploads
		$done = array_merge( $done, $pack );
		$pack = array();
		return true;
	}

	/**
	 * The upload stopped before the end of the batch: the files the server
	 * holds leave it (checkpointed before their temp files are deleted),
	 * the rest waits for the next tick. Returns false.
	 *
	 * @param int[]           $done
	 * @param callable():void $checkpoint
	 */
	private function keep( array $done, callable $checkpoint ): bool {
		if ( ! $done ) {
			return false;
		}
		$gone = array();
		foreach ( $done as $i ) {
			$gone[] = $this->pending[ $i ]['local'];
			unset( $this->pending[ $i ] );
		}
		$this->pending = array_values( $this->pending );
		$checkpoint();
		foreach ( $gone as $local ) {
			@unlink( $local ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		}
		return false;
	}

	/**
	 * The refusal policy of database files: a database without one of its
	 * files is no backup, so a refused file fails the job.
	 *
	 * @param array{ok:bool,sha256:string,code:string} $res
	 * @throws Failure When the server refused the file.
	 */
	public static function refused( int $i, array $res ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- BatchSender::send passes the frame index
		if ( $res['ok'] ) {
			return;
		}
		if ( Wire::E_QUOTA_EXCEEDED === $res['code'] ) {
			throw new Failure( Failure::QUOTA_EXCEEDED, 'database file refused: quota exceeded' );
		}
		throw new Failure( Failure::SERVER_REFUSED, 'database file refused: ' . $res['code'] );
	}
}
