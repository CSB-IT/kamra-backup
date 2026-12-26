<?php
/**
 * A job and its persisted state, in three separate blocks:
 *  - run:    facts of the run that later phases need (collected_at,
 *            scan_started, full database dump, ...);
 *  - cursor: the current phase's private cursor, reset when the phase
 *            advances, so phases never share a namespace;
 *  - runner: the runner's bookkeeping (consecutive errors, last error).
 * Plus counters and a bounded warning list for the admin pages.
 *
 * The job id is the driver's job id and the run id of run/start.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Job;

use KamraBackup\Wire;
use KamraBackup\Wire\Paths;
use KamraBackup\Wire\Text;
use KamraBackup\Wire\Tick;

/**
 * Job state.
 */
final class Job {

	const RUNNING  = 'running';
	const DONE     = 'done';
	const FAILED   = 'failed';
	const CANCELED = 'canceled';

	const KIND_BACKUP  = 'backup';
	const KIND_RESTORE = 'restore';
	const MAX_WARNINGS = 100;

	/** @var array<string,mixed> */
	private $d;

	/**
	 * @param array<string,mixed> $d
	 */
	private function __construct( array $d ) {
		$this->d = $d;
	}

	/**
	 * @param string[] $phases
	 */
	public static function create( string $id, string $kind, array $phases, int $now ): self {
		return new self(
			array(
				'id'       => $id,
				'kind'     => $kind,
				'state'    => self::RUNNING,
				'phases'   => array_values( $phases ),
				'phase'    => $phases[0],
				'created'  => $now,
				'updated'  => $now,
				'finished' => 0,
				'error'    => array(
					'code'    => '',
					'message' => '',
				),
				'run'      => array(),
				'cursor'   => array(),
				'runner'   => array(),
				'counts'   => array(),
				'warnings' => array(),
			)
		);
	}

	public static function from_json( string $json ): ?self {
		$d = json_decode( $json, true );
		return is_array( $d ) && isset( $d['id'], $d['phases'], $d['state'] ) ? new self( $d ) : null;
	}

	public function to_json(): string {
		$s = json_encode( $this->d, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE );
		return false === $s ? '{}' : $s;
	}

	public function id(): string {
		return (string) $this->d['id'];
	}

	public function kind(): string {
		return (string) $this->d['kind'];
	}

	public function state(): string {
		return (string) $this->d['state'];
	}

	public function phase(): string {
		return (string) $this->d['phase'];
	}

	/** @return string[] */
	public function phases(): array {
		return $this->d['phases'];
	}

	public function created(): int {
		return (int) $this->d['created'];
	}

	public function updated(): int {
		return (int) $this->d['updated'];
	}

	public function finished_at(): int {
		return (int) $this->d['finished'];
	}

	public function is_finished(): bool {
		return self::RUNNING !== $this->d['state'];
	}

	public function error_code(): string {
		return (string) $this->d['error']['code'];
	}

	public function error_message(): string {
		return (string) $this->d['error']['message'];
	}

	public function touch( int $now ): void {
		$this->d['updated'] = $now;
	}

	/**
	 * Advance to the next phase with a fresh cursor; after the last phase
	 * the job is done.
	 */
	public function advance( int $now ): void {
		$this->d['cursor'] = array();
		$i                 = array_search( $this->d['phase'], $this->d['phases'], true );
		if ( false === $i || ! isset( $this->d['phases'][ $i + 1 ] ) ) {
			$this->finish( self::DONE, $now );
			return;
		}
		$this->d['phase'] = $this->d['phases'][ $i + 1 ];
	}

	public function fail( string $code, string $message, int $now ): void {
		if ( 1 !== preg_match( '/^[a-z0-9_]{1,64}$/D', $code ) ) {
			$code = Failure::INTERNAL;
		}
		$this->d['error'] = array(
			'code'    => $code,
			'message' => $message,
		);
		$this->finish( self::FAILED, $now );
	}

	public function cancel( int $now ): void {
		$this->finish( self::CANCELED, $now );
	}

	private function finish( string $state, int $now ): void {
		$this->d['state']    = $state;
		$this->d['finished'] = $now;
		$this->d['updated']  = $now;
		$this->d['cursor']   = array();
	}

	// -- blocks ----------------------------------------------------------

	/**
	 * @return mixed
	 */
	public function cursor( string $k, $fallback = null ) {
		return array_key_exists( $k, $this->d['cursor'] ) ? $this->d['cursor'][ $k ] : $fallback;
	}

	/**
	 * @param mixed $v null removes the key
	 */
	public function set_cursor( string $k, $v ): void {
		if ( null === $v ) {
			unset( $this->d['cursor'][ $k ] );
		} else {
			$this->d['cursor'][ $k ] = $v;
		}
	}

	/**
	 * @return mixed
	 */
	public function run( string $k, $fallback = null ) {
		return array_key_exists( $k, $this->d['run'] ) ? $this->d['run'][ $k ] : $fallback;
	}

	/**
	 * @param mixed $v
	 */
	public function set_run( string $k, $v ): void {
		$this->d['run'][ $k ] = $v;
	}

	/**
	 * @return mixed
	 */
	public function runner( string $k, $fallback = null ) {
		return array_key_exists( $k, $this->d['runner'] ) ? $this->d['runner'][ $k ] : $fallback;
	}

	/**
	 * @param mixed $v null removes the key
	 */
	public function set_runner( string $k, $v ): void {
		if ( null === $v ) {
			unset( $this->d['runner'][ $k ] );
		} else {
			$this->d['runner'][ $k ] = $v;
		}
	}

	// -- counters and warnings -------------------------------------------

	public function count( string $k, int $n = 1 ): void {
		$this->d['counts'][ $k ] = $this->counter( $k ) + $n;
	}

	public function counter( string $k ): int {
		return isset( $this->d['counts'][ $k ] ) ? (int) $this->d['counts'][ $k ] : 0;
	}

	/** @return array<string,int> */
	public function counts(): array {
		return $this->d['counts'];
	}

	/**
	 * Units of work done so far (the tick progress; it only grows).
	 */
	public function work( int $n = 1 ): void {
		$this->count( 'work', $n );
	}

	/**
	 * A non-fatal problem (unreadable file, a table without a key, ...).
	 */
	public function warn( string $code, string $path = '', string $detail = '' ): void {
		$this->count( 'warnings' );
		if ( count( $this->d['warnings'] ) < self::MAX_WARNINGS ) {
			$this->d['warnings'][] = array(
				'code'   => $code,
				'path'   => Paths::display_path( $path ),
				'detail' => $detail,
			);
		}
	}

	/** @return array<int,array{code:string,path:string,detail:string}> */
	public function warnings(): array {
		return $this->d['warnings'];
	}

	/**
	 * The tick answer for this job. A restore that failed after it changed
	 * the site says so first (Restore\Partial).
	 *
	 * @return array<string,mixed>
	 */
	public function tick_response(): array {
		$state  = array(
			self::RUNNING  => Wire::TICK_RUNNING,
			self::DONE     => Wire::TICK_DONE,
			self::FAILED   => Wire::TICK_FAILED,
			self::CANCELED => Wire::TICK_IDLE,
		)[ $this->state() ];
		$failed = Wire::TICK_FAILED === $state;
		$error  = $this->error_message();
		$note   = $failed ? \KamraBackup\Restore\Partial::note( $this ) : '';
		if ( '' !== $note ) {
			$error = $note . '; ' . $error; // first: the message is cut at 512 bytes
		}
		return Tick::response(
			$this->id(),
			$state,
			Wire::TICK_RUNNING === $state ? $this->phase() : '',
			array(
				'done'  => $this->counter( 'work' ),
				'total' => 0,
			),
			$failed ? $this->error_code() : '',
			$failed ? self::clean_message( $error ) : ( Wire::TICK_DONE === $state ? self::clean_message( (string) $this->run( 'notice', '' ) ) : '' ),
			Wire::TICK_RUNNING === $state ? $this->retry_after() : 0
		);
	}

	/**
	 * How long the service should wait before the next tick of a running
	 * job (0: as usual): a restore onto a fresh WordPress waiting for the
	 * administrator's choice (Restore\Fresh), a phase that waits for
	 * something outside the job (run retry_after: the files phase's guard
	 * waiting for PHP's cached .user.ini, GitLab #1137), or a service that
	 * answered busy (the runner's wait, GitLab #1175).
	 */
	private function retry_after(): int {
		if ( 1 === (int) $this->run( 'waiting', 0 ) ) {
			return \KamraBackup\Restore\Fresh::DECISION_POLL;
		}
		$busy = $this->runner( 'busy' );
		return max( 0, min( Wire::MAX_TICK_RETRY_AFTER, max( (int) $this->run( 'retry_after', 0 ), is_array( $busy ) ? (int) $busy['wait'] : 0 ) ) );
	}

	/**
	 * A message the tick wire accepts: printable UTF-8, at most 512 bytes.
	 */
	public static function clean_message( string $m ): string {
		if ( ! Text::is_utf8( $m ) ) {
			$m = (string) preg_replace( '/[^\x20-\x7e]/', '?', $m );
		}
		$m = (string) preg_replace( '/[\x00-\x1f\x7f]|\xc2[\x80-\x9f]/', ' ', $m );
		if ( strlen( $m ) > Wire::MAX_TICK_MESSAGE_BYTES ) {
			$m = Text::cut_utf8( $m, Wire::MAX_TICK_MESSAGE_BYTES - 3 ) . '...';
		}
		return $m;
	}
}
