<?php
/**
 * Upload primitives of one run, shared by the file and database phases:
 * delta() asks which entries the server needs, pack() sends many small
 * files in one request, session() returns the resumable upload of one large
 * file. Transfer rates are tracked in the job's run block to decide how
 * much still fits into a tick (fit()).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Protocol;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Backup\RunFacts;
use KamraBackup\Job\Deadline;
use KamraBackup\Job\Job;
use KamraBackup\Job\Transient;
use KamraBackup\PackWriter;
use KamraBackup\Wire;
use KamraBackup\Wire\Queries;

/**
 * Run-scoped uploader.
 */
final class Uploader {

	/** The smallest transfer fit() asks for (and the least a step sends). */
	const MIN_UNIT = 65536;

	/**
	 * The slowest link the time fitting assumes, in bytes per second: a
	 * lower measured rate is taken as this. A minimum unit takes 6.5 s at
	 * it, well within a tick of the service's default 15 s budget (GitLab
	 * #775; 100 kB/s before 1.1.0).
	 */
	const MIN_RATE = 1e4;

	/**
	 * A transfer this large tells the link's rate: the round trip is small
	 * beside it. A smaller one only when it took, or was expected to take,
	 * at least MEASURE_SECONDS (see observe()).
	 */
	const MEASURE_BYTES = 262144;

	/** See MEASURE_BYTES. */
	const MEASURE_SECONDS = 1.0;

	/** @var Client */
	private $client;
	/** @var Job */
	private $job;
	/** @var RunFacts */
	private $facts;
	/** @var int */
	private $chunk;
	/** @var int requests that carried data through this uploader (one phase step) */
	private $transfers = 0;

	public function __construct( Client $client, Job $job, int $chunk_size ) {
		$this->client = $client;
		$this->job    = $job;
		$this->facts  = new RunFacts( $job );
		$this->chunk  = min( $chunk_size, Wire::MAX_CHUNK_BYTES );
	}

	public function run_id(): string {
		return $this->job->id();
	}

	/**
	 * Send delta entries; returns the indexes the server needs uploaded.
	 *
	 * @param array<int,array<string,mixed>> $entries built with Wire\Entries::delta_*
	 * @return int[]
	 * @throws \KamraBackup\Job\Failure|Transient|TransportError
	 */
	public function delta( array $entries ): array {
		$r    = $this->client->post(
			'delta',
			array(
				'run_id'  => $this->run_id(),
				'entries' => array_values( $entries ),
			)
		)->expect_ok( 'delta' );
		$need = $r->get( 'need', array() );
		$n    = count( $entries );
		if ( null === $need ) {
			$need = array();
		}
		if ( ! is_array( $need ) ) {
			throw new Transient( 'delta: malformed answer' );
		}
		foreach ( $need as $i ) {
			if ( ! is_int( $i ) || $i < 0 || $i >= $n ) {
				throw new Transient( 'delta: index out of range' );
			}
		}
		$this->job->count( 'delta_requests' );
		return $need;
	}

	/**
	 * Send a pack; returns per-frame results in frame order:
	 * array{ok:bool,sha256:string,code:string}.
	 *
	 * @return array<int,array{ok:bool,sha256:string,code:string}>
	 * @throws \KamraBackup\Job\Failure|Transient|TransportError
	 */
	public function pack( PackWriter $pack ): array {
		$t0 = microtime( true );
		$r  = $this->client->call( 'POST', 'pack', Queries::pack_query( $this->run_id() ), $pack->body(), 'application/octet-stream', 120 )->expect_ok( 'pack' );
		$this->observe( strlen( $pack->body() ), microtime( true ) - $t0 );
		$results = $r->get( 'results' );
		if ( ! is_array( $results ) || count( $results ) !== $pack->count() ) {
			throw new Transient( 'pack: malformed answer' );
		}
		$out = array();
		foreach ( $results as $res ) {
			$out[] = array(
				'ok'     => is_array( $res ) && true === ( isset( $res['ok'] ) ? $res['ok'] : false ),
				'sha256' => is_array( $res ) && isset( $res['sha256'] ) && is_string( $res['sha256'] ) ? $res['sha256'] : '',
				'code'   => is_array( $res ) && isset( $res['error']['code'] ) && is_string( $res['error']['code'] ) ? $res['error']['code'] : '',
			);
		}
		$this->job->count( 'pack_requests' );
		return $out;
	}

	/**
	 * The resumable session of one file; $state is what the previous tick
	 * persisted (null for a new upload).
	 *
	 * @param array<string,mixed>|null $state
	 */
	public function session( ?array $state ): UploadSession {
		return new UploadSession( $this->client, $this, $state, $this->chunk );
	}

	public function client(): Client {
		return $this->client;
	}

	/**
	 * Expected seconds to send $bytes at the observed rate.
	 */
	public function estimate( int $bytes ): float {
		return 0.5 + $bytes / $this->rate();
	}

	/**
	 * How many of $max bytes to send in the next request: what the observed
	 * rate moves before the deadline (the inverse of estimate()), at most
	 * $max. Units shrink to the time left instead of waiting for a tick that
	 * a whole chunk fits into, which on a slow link never comes (GitLab
	 * #540). Less than min(MIN_UNIT, $max) is 0 (nothing more this step),
	 * except for a forced transfer (forced()), which always gets that much:
	 * every tick that begins with an upload makes progress, and the rate is
	 * measured again. Before the run has measured any rate, a transfer is
	 * at most min(MIN_UNIT, $max): a probe that measures it, rather than a
	 * unit sized to an assumed fast link that a slow one cannot move within
	 * the tick (GitLab #775).
	 */
	public function fit( Deadline $deadline, int $max ): int {
		$min = min( self::MIN_UNIT, $max );
		if ( null === $this->facts->up_rate() ) {
			$max = $min;
		}
		$n = (int) min( (float) $max, max( 0.0, floor( ( $deadline->remaining() - 0.5 ) * $this->rate() ) ) );
		if ( $n < $min ) {
			return $this->forced( $deadline ) ? $min : 0;
		}
		return $n;
	}

	/**
	 * Whether nothing was sent through this uploader yet.
	 */
	public function first(): bool {
		return 0 === $this->transfers;
	}

	/**
	 * Whether the next transfer goes whatever the deadline says: the first
	 * of a step that has the tick to itself (Deadline::fresh()). A step that
	 * begins late in a tick, after another phase used most of it, waits
	 * instead of running past the deadline; the next tick begins with it.
	 */
	public function forced( Deadline $deadline ): bool {
		return $this->first() && $deadline->fresh();
	}

	/**
	 * $bytes of a file were acknowledged: progress for the service's
	 * no-progress limit, also in the middle of a large file's upload, which
	 * may take longer than that limit (GitLab #525).
	 */
	public function progress( int $bytes ): void {
		$this->job->work( max( 1, (int) ceil( $bytes / 1048576 ) ) );
	}

	private function rate(): float {
		return max( $this->facts->up_rate() ?? 5e6, self::MIN_RATE );
	}

	/**
	 * A transfer of $bytes took $seconds: the moving average of the rate
	 * takes it when the round trip does not dominate it, that is when it
	 * moved MEASURE_BYTES, or took or was expected to take MEASURE_SECONDS
	 * (a slow link's small units, and the units of a link faster than its
	 * estimate, so a low estimate rises again), or, at least a quarter of
	 * a unit, when the run has no rate yet (the probe, see fit()).
	 */
	public function observe( int $bytes, float $seconds ): void {
		++$this->transfers;
		$this->job->count( 'upload_wire_bytes', $bytes );
		$prev = $this->facts->up_rate();
		if ( $seconds <= 0 || $bytes < self::MIN_UNIT / 4 ) {
			return;
		}
		if ( null !== $prev && $bytes < self::MEASURE_BYTES && $seconds < self::MEASURE_SECONDS && $bytes / $this->rate() < self::MEASURE_SECONDS ) {
			return;
		}
		$rate = $bytes / $seconds;
		$prev = $prev ?? $rate;
		$this->facts->set_up_rate( round( 0.7 * $prev + 0.3 * $rate ) );
	}
}
