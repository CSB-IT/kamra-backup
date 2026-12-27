<?php
/**
 * What a site that asks the service for its steps remembers between two
 * processes (PollLoop, Kicker; GitLab #122, docs/PLUGIN.md "Asking for
 * work"): small files in poll/ of the state directory, each replaced as a
 * whole. Not the store: a step holds its write lock for as long as it runs.
 *
 *  - state.json   what the service answered last (who drives the site, when
 *                 to ask again); written only by the process that holds
 *                 poll.lock
 *  - answer.json  the answer to the last step, until the service has it
 *  - probe.json   the challenge with which the service is about to look
 *                 whether it reaches the site (State\Pairing::proof)
 *  - now          asking is due at once ("Back up now")
 *  - last-tick    when the service last sent this site a tick itself
 *  - called       its ticks say that the site is to ask from now on
 *  - kick.json, arrived.json  the last request of the site to itself, and
 *                 the last one that arrived
 *
 * State and answer name the site: what a process of an earlier pairing
 * writes late counts for nothing. A file that is missing or unreadable
 * counts as empty; a write that fails is reported by put() only.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Job;

use KamraBackup\State\StateDir;
use KamraBackup\Wire;
use KamraBackup\Wire\Json;

/**
 * State of the asking for work.
 */
final class PollState {

	const DIR = 'poll';
	/**
	 * Seconds without a tick of the service after which a site that it
	 * drives itself asks once a day whether that is still so: a day, and
	 * two hours for a daily backup that starts late.
	 */
	const SILENCE = 93600;
	/** Seconds for which a probe's challenge is answered: the service fetches the proof a few seconds after it named it. */
	const PROBE_TTL = 180;
	/** Seconds between two writes of last-tick. */
	const SEEN_EVERY = 3600;

	/** @var string */
	private $dir;
	/** @var string */
	private $site_id;

	public function __construct( string $state_dir, string $site_id ) {
		$this->dir     = $state_dir . '/' . self::DIR;
		$this->site_id = $site_id;
	}

	// -- who drives the site, and when to ask ------------------------------------

	/**
	 * What the service answered last: drive ('' before the first answer),
	 * next (the seconds it named), next_at, asked_at (0: never), failures in
	 * a row, and ticked_at, when a step ran last; via, what the process that
	 * asked last was started by; copy (Wire::COPY_*), '' while only this
	 * installation asks; unverified, for a site that was connected without
	 * the check of its address and was not reached since. For a restore,
	 * which replaces the site's code: restored_at, when its last step ended,
	 * and restoring, whether one runs (or was killed).
	 *
	 * @return array{drive:string,next:int,next_at:int,asked_at:int,failures:int,ticked_at:int,via:string,copy:string,unverified:bool,restored_at:float,restoring:bool}
	 */
	public function read(): array {
		$s   = $this->get( 'state.json' );
		$out = array(
			'drive'       => '',
			'next'        => 0,
			'next_at'     => 0,
			'asked_at'    => 0,
			'failures'    => 0,
			'ticked_at'   => 0,
			'via'         => '',
			'copy'        => '',
			'unverified'  => ! empty( $s['unverified'] ),
			'restored_at' => isset( $s['restored_at'] ) && ( is_float( $s['restored_at'] ) || is_int( $s['restored_at'] ) ) ? (float) $s['restored_at'] : 0.0,
			'restoring'   => ! empty( $s['restoring'] ),
		);
		foreach ( array(
			'drive' => Wire::DRIVES,
			'via'   => Wire::WORK_VIAS,
			'copy'  => array( Wire::COPY_DRIVEN, Wire::COPY_OTHER ),
		) as $k => $values ) {
			if ( isset( $s[ $k ] ) && in_array( $s[ $k ], $values, true ) ) {
				$out[ $k ] = $s[ $k ];
			}
		}
		foreach ( array( 'next', 'next_at', 'asked_at', 'failures', 'ticked_at' ) as $k ) {
			$out[ $k ] = isset( $s[ $k ] ) && is_int( $s[ $k ] ) ? max( 0, $s[ $k ] ) : 0;
		}
		return $out;
	}

	/**
	 * Change some members of read().
	 *
	 * @param array<string,mixed> $changes
	 */
	public function write( array $changes ): bool {
		return $this->put( 'state.json', $changes + $this->read() );
	}

	/**
	 * Whether the service said that this site asks for its steps.
	 */
	public function polls(): bool {
		return Wire::DRIVE_POLL === $this->read()['drive'];
	}

	/**
	 * From when on asking is due for a site that asks for its steps. A
	 * little before the time the service named: WP-Cron comes at its own
	 * times, and an event that comes ten seconds early would otherwise
	 * double the interval. At least a second, which is the service's time
	 * when it gave a step: a process that was killed in it is followed by
	 * whoever comes next.
	 */
	public function due_at(): int {
		$s = $this->read();
		return $s['next_at'] - min( 60, max( 1, intdiv( $s['next'], 5 ) ) );
	}

	/**
	 * Whether to ask now. A site the service drives itself asks only when the
	 * service told it to, or when it has heard nothing of it for SILENCE
	 * seconds, once a day.
	 */
	public function due( int $now ): bool {
		$s = $this->read();
		if ( Wire::DRIVE_POLL !== $s['drive'] && ! $this->wanted( $now ) ) {
			return false;
		}
		return $this->hurried() || $now >= $this->due_at() || $s['asked_at'] > $now; // the last: the clock was set back
	}

	/**
	 * Make asking due at once. Also seen by a loop that is just ending
	 * (PollLoop asks again), so that a job asked for in that moment does
	 * not wait for the next event.
	 */
	public function hurry(): void {
		$this->put( 'now', array() );
	}

	public function hurried(): bool {
		return is_file( $this->dir . '/now' );
	}

	public function hurry_done(): void {
		$this->drop( 'now' );
	}

	// -- the service's probe -------------------------------------------------------

	/**
	 * The service said that it is about to fetch the proof of the site's key
	 * with $challenge. Only the last one counts.
	 */
	public function announce( string $challenge, int $now ): void {
		$this->put(
			'probe.json',
			array(
				'challenge' => $challenge,
				'until'     => $now + self::PROBE_TTL,
			)
		);
	}

	/**
	 * Whether the service named $challenge a moment ago.
	 */
	public function announced( string $challenge, int $now ): bool {
		$p = $this->get( 'probe.json' );
		return isset( $p['challenge'], $p['until'] ) && is_string( $p['challenge'] ) && is_int( $p['until'] )
			&& $now <= $p['until'] && $now >= $p['until'] - self::PROBE_TTL && hash_equals( $p['challenge'], $challenge );
	}

	// -- the answer to the last step ---------------------------------------------

	/**
	 * What Wire\Work::answer() or refusal() made for the last step, null when
	 * the service has it.
	 *
	 * @return array<string,mixed>|null
	 */
	public function answer(): ?array {
		$a = $this->get( 'answer.json' );
		return isset( $a['answer'] ) && is_array( $a['answer'] ) ? $a['answer'] : null;
	}

	/**
	 * @param array<string,mixed> $answer
	 */
	public function put_answer( array $answer ): bool {
		return $this->put( 'answer.json', array( 'answer' => $answer ) );
	}

	public function answer_done(): void {
		$this->drop( 'answer.json' );
	}

	// -- ticks that the service sends itself -------------------------------------

	/**
	 * The service sent an authentic tick. $ask: it said with it that the site
	 * is to ask for its steps (Wire\Tick::asks): somebody chose that in the
	 * dashboard, and the service sends its ticks until the site has asked.
	 */
	public function tick_seen( int $now, bool $ask = false ): void {
		if ( ! $ask ) {
			$this->called_done();
		} elseif ( ! $this->called() && ! $this->polls() ) {
			$this->put( 'called', array() );
			$this->hurry();
		}
		$at = $this->last_tick();
		if ( $at > $now || $now - $at >= self::SEEN_EVERY ) {
			$this->put( 'last-tick', array( 'at' => $now ) );
		}
	}

	private function called(): bool {
		return is_file( $this->dir . '/called' );
	}

	/**
	 * The service has said who drives the site, or no longer calls it.
	 */
	public function called_done(): void {
		$this->drop( 'called' );
	}

	/**
	 * Whether a site that the service drives has a reason to ask it.
	 */
	public function wanted( int $now ): bool {
		return $this->called() || $this->silent( $now );
	}

	/**
	 * Whether the service has sent no tick for SILENCE seconds. Without a
	 * record (a new pairing, an update from 1.3) the time starts now.
	 */
	public function silent( int $now ): bool {
		$at = $this->last_tick();
		if ( 0 === $at || $at > $now ) {
			$this->put( 'last-tick', array( 'at' => $now ) );
			return false;
		}
		return $now - $at > self::SILENCE;
	}

	private function last_tick(): int {
		$t = $this->get( 'last-tick' );
		return isset( $t['at'] ) && is_int( $t['at'] ) ? $t['at'] : 0;
	}

	// -- the site's requests to itself (Kicker) ----------------------------------

	/**
	 * The last kick sent (kick.json) or arrived (arrived.json): its id, when,
	 * until when kicks are not tried again, and the way it arrived by.
	 *
	 * @return array{id:string,at:float,blocked_until:int,way:string}
	 */
	public function kick( string $which ): array {
		$k = $this->get( $which . '.json' );
		return array(
			'id'            => isset( $k['id'] ) && is_string( $k['id'] ) ? $k['id'] : '',
			'at'            => isset( $k['at'] ) && ( is_float( $k['at'] ) || is_int( $k['at'] ) ) ? (float) $k['at'] : 0.0,
			'blocked_until' => isset( $k['blocked_until'] ) && is_int( $k['blocked_until'] ) ? $k['blocked_until'] : 0,
			'way'           => isset( $k['way'] ) && is_string( $k['way'] ) ? $k['way'] : '',
		);
	}

	public function put_kick( string $which, string $id, float $at, int $blocked_until = 0, string $way = '' ): bool {
		return $this->put(
			$which . '.json',
			array(
				'id'            => $id,
				'at'            => $at,
				'blocked_until' => $blocked_until,
				'way'           => $way,
			)
		);
	}

	// -- files -------------------------------------------------------------------

	/**
	 * The pairing ended: nothing of it is left. The locks stay (a running
	 * process holds the file, not its name).
	 */
	public static function forget( string $state_dir ): void {
		StateDir::remove( $state_dir . '/' . self::DIR );
	}

	/**
	 * @return array<string,mixed>
	 */
	private function get( string $name ): array {
		$raw = is_file( $this->dir . '/' . $name ) ? @file_get_contents( $this->dir . '/' . $name ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$v   = false === $raw ? null : json_decode( $raw, true );
		return is_array( $v ) && isset( $v['site'] ) && $v['site'] === $this->site_id ? $v : array();
	}

	/**
	 * @param array<string,mixed> $v
	 */
	private function put( string $name, array $v ): bool {
		try {
			if ( ! is_dir( $this->dir ) ) {
				$old = umask( 0077 );
				@mkdir( $this->dir, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- another process may have made it; private, as the state directory
				umask( $old );
			}
			StateDir::write_private( $this->dir . '/' . $name, Json::encode( (object) ( array( 'site' => $this->site_id ) + $v ) ) );
			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	private function drop( string $name ): void {
		if ( ! is_file( $this->dir . '/' . $name ) ) {
			return;
		}
		@unlink( $this->dir . '/' . $name ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
	}
}
