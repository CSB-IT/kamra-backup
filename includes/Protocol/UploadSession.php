<?php
/**
 * Resumable upload of one large file (INGEST.md "Uploads"): upload/start
 * opens or resumes the session (its id is derived from area, path, size and
 * hash, so a restarted upload resumes), chunks travel with the offset in the
 * signed query, and the two-step finish places the file only after a final
 * fstat shows it is still the file whose bytes were sent.
 *
 * The file is fstat-ed when the session starts and after every chunk read;
 * any change aborts the session (CHANGED). The state to persist between
 * ticks is state(); the caller checkpoints it through $checkpoint after
 * every chunk, so a killed request resumes at the last verified offset.
 *
 * Outcomes are typed (DONE, PENDING, CHANGED, GONE); protocol errors that
 * retrying cannot fix throw Failure, transient ones Transient.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Protocol;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Backup\FileStat;
use KamraBackup\Job\Deadline;
use KamraBackup\Wire;
use KamraBackup\Wire\Entries;
use KamraBackup\Wire\Ids;
use KamraBackup\Wire\Queries;

/**
 * One file's upload session.
 */
final class UploadSession {

	const DONE    = 'done';
	const PENDING = 'pending';
	const CHANGED = 'changed';
	const GONE    = 'gone';

	/** @var Client */
	private $client;
	/** @var Uploader */
	private $up;
	/** @var array{id:string,offset:int,pre:?array<string,int>,restarts:int}|null */
	private $state;
	/** @var int */
	private $chunk;
	/** @var string */
	private $sha = '';
	/** @var string */
	private $reason = '';

	/**
	 * @param array<string,mixed>|null $state
	 */
	public function __construct( Client $client, Uploader $up, ?array $state, int $chunk ) {
		$this->client = $client;
		$this->up     = $up;
		$this->state  = is_array( $state ) && isset( $state['id'] ) && is_string( $state['id'] ) && Ids::is_session_id( $state['id'] ) ? array(
			'id'       => $state['id'],
			'offset'   => (int) $state['offset'],
			'pre'      => isset( $state['pre'] ) && is_array( $state['pre'] ) ? array_map( 'intval', $state['pre'] ) : null,
			'restarts' => isset( $state['restarts'] ) ? (int) $state['restarts'] : 0,
		) : null;
		$this->chunk  = max( 64 * 1024, $chunk );
	}

	/**
	 * State to persist (null: nothing open).
	 *
	 * @return array<string,mixed>|null
	 */
	public function state(): ?array {
		return $this->state;
	}

	/** sha256 the server computed, after DONE. */
	public function sha256(): string {
		return $this->sha;
	}

	/** Why the upload stopped, after CHANGED or GONE. */
	public function reason(): string {
		return $this->reason;
	}

	/**
	 * Send as much of the file as fits before the deadline, in chunks sized
	 * to the time left (Uploader::fit()); every acknowledged chunk counts as
	 * progress (Uploader::progress()).
	 *
	 * @param array{area:string,path:string,size:int,mtime:int,mode:int,sha256:string} $meta
	 * @param callable(?array):void $checkpoint persists state() with the job
	 * @return string DONE, PENDING, CHANGED or GONE
	 */
	public function advance( string $abs, array $meta, Deadline $deadline, callable $checkpoint ): string {
		if ( null === $this->state ) {
			$r      = $this->client->post(
				'upload/start',
				array_merge( array( 'run_id' => $this->up->run_id() ), Entries::file_meta( $meta['area'], $meta['path'], $meta['size'], $meta['mtime'], $meta['mode'], $meta['sha256'] ) )
			)->expect_ok( 'upload/start' );
			$id     = $r->get( 'id' );
			$offset = $r->get( 'offset' );
			if ( ! is_string( $id ) || ! Ids::is_session_id( $id ) || ! is_int( $offset ) || $offset < 0 || $offset > $meta['size'] ) {
				throw new \KamraBackup\Job\Transient( 'upload/start: malformed answer' );
			}
			$this->state = array(
				'id'       => $id,
				'offset'   => $offset,
				'pre'      => null,
				'restarts' => 0,
			);
			$checkpoint( $this->state );
		}
		$fh = @fopen( $abs, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		if ( false === $fh ) {
			$this->abort();
			$this->reason = file_exists( $abs ) ? 'unreadable' : 'vanished';
			return self::GONE;
		}
		try {
			$now = FileStat::of( $fh );
			if ( null === $this->state['pre'] ) {
				if ( $now['size'] !== $meta['size'] ) {
					return $this->changed( 'size changed before the upload' );
				}
				$this->state['pre'] = $now;
				$checkpoint( $this->state );
			} elseif ( ! FileStat::same( $this->state['pre'], $now ) ) {
				return $this->changed( 'changed between ticks' );
			}
			while ( $this->state['offset'] < $meta['size'] ) {
				// as much as fits before the deadline (the server takes any
				// length at the signed offset), at least a small first one
				$len = $this->up->fit( $deadline, (int) min( $this->chunk, $meta['size'] - $this->state['offset'] ) );
				if ( 0 === $len ) {
					return self::PENDING;
				}
				fseek( $fh, $this->state['offset'] );
				$data = FileStat::read_exact( $fh, $len );
				if ( strlen( $data ) !== $len || ! FileStat::same( $this->state['pre'], FileStat::of( $fh ) ) ) {
					return $this->changed( 'changed during the upload' );
				}
				$t0 = microtime( true );
				$r  = $this->client->call( 'PATCH', 'upload/chunk', Queries::upload_chunk_query( $this->state['id'], $this->up->run_id(), $this->state['offset'] ), $data, 'application/octet-stream', 120 );
				$this->up->observe( $len, microtime( true ) - $t0 );
				unset( $data );
				if ( $r->ok() ) {
					$off = $r->get( 'offset' );
					if ( ! is_int( $off ) || $off <= $this->state['offset'] || $off > $meta['size'] ) {
						throw new \KamraBackup\Job\Transient( 'upload/chunk: malformed answer' );
					}
					$this->up->progress( $off - $this->state['offset'] );
					$this->state['offset'] = $off;
					$checkpoint( $this->state );
					continue;
				}
				if ( Wire::E_OFFSET_MISMATCH === $r->code() && is_int( $r->detail( 'offset' ) ) && $r->detail( 'offset' ) >= 0 && $r->detail( 'offset' ) <= $meta['size'] ) {
					$this->state['offset'] = $r->detail( 'offset' );
					$checkpoint( $this->state );
					continue;
				}
				if ( Wire::E_NO_SESSION === $r->code() ) {
					return $this->restart( $abs, $meta, $deadline, $checkpoint, $fh );
				}
				$r->expect_ok( 'upload/chunk' );
			}
			// Every byte is on the server: place it only if the file is still
			// the one we read.
			if ( ! FileStat::same( $this->state['pre'], FileStat::of( $fh ) ) ) {
				return $this->changed( 'changed at the end of the upload' );
			}
		} finally {
			if ( is_resource( $fh ) ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}
		$r = $this->client->post( 'upload/finish', array( 'id' => $this->state['id'] ) );
		if ( $r->ok() && true === $r->get( 'complete' ) && is_string( $r->get( 'sha256' ) ) && Ids::is_sha256( $r->get( 'sha256' ) ) ) {
			$this->sha   = $r->get( 'sha256' );
			$this->state = null;
			return self::DONE;
		}
		if ( Wire::E_CONTENT_CHANGED === $r->code() ) {
			$this->state  = null;
			$this->reason = 'content differs from the declared hash';
			return self::CHANGED;
		}
		if ( Wire::E_NO_SESSION === $r->code() ) {
			return $this->restart( $abs, $meta, $deadline, $checkpoint, null );
		}
		$r->expect_ok( 'upload/finish' );
		throw new \KamraBackup\Job\Transient( 'upload/finish: incomplete' );
	}

	/**
	 * The server dropped the session (expired): start once more.
	 *
	 * @param array<string,mixed> $meta
	 * @param resource|null       $fh
	 */
	private function restart( string $abs, array $meta, Deadline $deadline, callable $checkpoint, $fh ): string {
		$restarts = $this->state['restarts'] + 1;
		if ( is_resource( $fh ) ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		$this->state = null;
		$checkpoint( null );
		if ( $restarts > 1 ) {
			throw new \KamraBackup\Job\Transient( 'upload session lost twice' );
		}
		$out = $this->advance( $abs, $meta, $deadline, $checkpoint );
		if ( null !== $this->state ) {
			$this->state['restarts'] = $restarts;
		}
		return $out;
	}

	private function changed( string $why ): string {
		$this->abort();
		$this->reason = $why;
		return self::CHANGED;
	}

	/**
	 * Drop the session on the server (best effort) and locally.
	 */
	private function abort(): void {
		if ( null !== $this->state ) {
			try {
				$this->client->post( 'upload/abort', array( 'id' => $this->state['id'] ) );
			} catch ( TransportError $e ) {
				unset( $e ); // the server expires idle sessions anyway
			}
		}
		$this->state = null;
	}
}
