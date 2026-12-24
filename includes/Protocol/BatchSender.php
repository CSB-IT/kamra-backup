<?php
/**
 * The upload pipeline the file and database phases share, on top of
 * Uploader: which entries the server needs (delta), small files packed
 * into one request and each frame's result handed to the caller's policy,
 * and a large file's resumable session with the caller's checkpoint hook.
 * The phases (Backup\UploadPhase, Db\BatchUploader) only choose the files
 * and decide what a refusal means: a file is warned about and marked
 * failed, a database file fails the job.
 *
 * Time fitting: a sender made with $fit sizes each pack to what the
 * observed rate moves before the deadline (Uploader::fit(), GitLab #540),
 * and the first pack of a step that has the tick to itself is forced
 * (Uploader::forced()): when its first file alone does not fit, that file
 * goes through a resumable session instead (SESSION), whose first chunk is
 * forced in turn and whose chunks are sized to the time left, so every
 * tick that begins with an upload makes progress without a pack of up to
 * a whole file running past the deadline on a slow link (GitLab #775). A
 * sender without $fit builds packs at the protocol's limits.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Protocol;

use KamraBackup\Job\Deadline;
use KamraBackup\PackWriter;
use KamraBackup\Wire;

/**
 * One step's uploads.
 */
final class BatchSender {

	/** add(): the file is in the pack. */
	const ADDED = 'added';
	/** add(): the pack is full; the file goes into the next one. */
	const FULL = 'full';
	/** add(): not even this file fits before the deadline; nothing more this step. */
	const NONE = 'none';
	/**
	 * add(): the first file of a forced pack does not fit before the
	 * deadline: send it through a session (send_large) in units that do;
	 * the pack stays empty.
	 */
	const SESSION = 'session';

	/** @var Uploader */
	private $up;
	/** @var Deadline */
	private $deadline;
	/** @var int */
	private $chunk;
	/** @var bool */
	private $fit;
	/** @var bool */
	private $force = false;
	/** @var PackWriter|null */
	private $pack;

	/**
	 * @param int  $chunk_size the content cap of a fitted pack (config chunk_size)
	 * @param bool $fit        size packs to the time left (see the file comment)
	 */
	public function __construct( Uploader $up, Deadline $deadline, int $chunk_size, bool $fit ) {
		$this->up       = $up;
		$this->deadline = $deadline;
		$this->chunk    = $chunk_size;
		$this->fit      = $fit;
	}

	/**
	 * The indexes of $entries (Wire\Entries::delta_*) the server needs
	 * uploaded, as keys; an empty list asks nothing.
	 *
	 * @param array<int,array<string,mixed>> $entries
	 * @return array<int,int>
	 * @throws \KamraBackup\Job\Failure|\KamraBackup\Job\Transient|TransportError
	 */
	public function need( array $entries ): array {
		return $entries ? array_flip( $this->up->delta( $entries ) ) : array();
	}

	/**
	 * Start a new pack. False when nothing more fits before the deadline
	 * in this step (only with time fitting).
	 */
	public function open(): bool {
		if ( ! $this->fit ) {
			$this->pack = new PackWriter();
			return true;
		}
		$this->force = $this->up->forced( $this->deadline );
		$fit         = $this->up->fit( $this->deadline, $this->chunk );
		if ( 0 === $fit ) {
			$this->pack = null;
			return false;
		}
		$this->pack = new PackWriter( Wire::MAX_PACK_FILES, $this->chunk, min( Wire::MAX_PACK_BODY_BYTES, $fit ) );
		return true;
	}

	/**
	 * Add a file to the open pack.
	 *
	 * @return string ADDED, FULL, NONE or SESSION
	 * @throws \InvalidArgumentException When a field violates the protocol.
	 */
	public function add( string $area, string $path, int $mtime, int $mode, string $data ): string {
		if ( $this->pack->add( $area, $path, $mtime, $mode, $data ) ) {
			return self::ADDED;
		}
		if ( $this->pack->count() > 0 ) {
			return self::FULL;
		}
		return $this->force ? self::SESSION : self::NONE;
	}

	/** Files in the open pack. */
	public function count(): int {
		return null === $this->pack ? 0 : $this->pack->count();
	}

	/**
	 * Whether the open pack may still go: a fitted pack was sized to the
	 * time left before its files were read, so it goes only before the
	 * deadline, unless it is forced; a pack without time fitting always.
	 */
	public function in_time(): bool {
		return ! $this->fit || $this->force || ! $this->deadline->expired();
	}

	/**
	 * Send the open pack (nothing when it is empty) and hand each frame's
	 * result, in frame order, to $result( int $i, array{ok:bool,sha256:string,code:string} $res ):
	 * the caller's refusal policy.
	 *
	 * @param callable(int,array{ok:bool,sha256:string,code:string}):void $result
	 * @throws \KamraBackup\Job\Failure|\KamraBackup\Job\Transient|TransportError
	 */
	public function send( callable $result ): void {
		if ( 0 === $this->count() ) {
			return;
		}
		foreach ( $this->up->pack( $this->pack ) as $i => $res ) {
			$result( $i, $res );
		}
	}

	/**
	 * Advance the resumable session of one large file as far as the
	 * deadline allows (UploadSession::advance); $persist( ?array $state )
	 * checkpoints the session's state with the job after every step. The
	 * caller reads the session's state(), sha256() and reason().
	 *
	 * @param array<string,mixed>|null                                            $state what the previous tick persisted
	 * @param array{area:string,path:string,size:int,mtime:int,mode:int,sha256:string} $meta
	 * @param callable(?array):void                                               $persist
	 * @return array{0:string,1:UploadSession} the outcome (UploadSession::DONE, PENDING, CHANGED or GONE) and the session
	 */
	public function send_large( ?array $state, string $abs, array $meta, callable $persist ): array {
		$s = $this->up->session( $state );
		return array( $s->advance( $abs, $meta, $this->deadline, $persist ), $s );
	}
}
