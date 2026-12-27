<?php
/**
 * The site's request to itself that starts the next process of its loop
 * (PollLoop, GitLab #122). It goes to admin-ajax.php, not to the REST API,
 * which some sites switch off; where that does not arrive (a password before
 * wp-admin, say), to wp-cron.php. It carries no session but a token: a time
 * stamp and a random id under an HMAC whose key is derived from the site
 * key. The token says only that this site sent the request within the last
 * minute; whoever repeats it starts a process that finds the lock held or
 * asking not due.
 *
 * Whether the request arrived is known from a mark that the started process
 * writes. When neither way brings one (a password before the site, a firewall, a
 * host whose server does not reach its own address), the site's events run
 * the loop in their own process for a day before a kick is tried again. A
 * mark that comes late counts all the same: a host that runs one PHP
 * process at a time (PHP-FPM with pm.max_children=1) starts the next one
 * only when this one has ended. For that day nothing is waited for there.
 *
 * WordPress-free: sending is passed in.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Job;

use Throwable;

/**
 * Loopback kicks.
 */
final class Kicker {

	/** Seconds a token is valid. */
	const TTL = 60;
	/** Seconds without another attempt after a kick that did not arrive. */
	const BLOCKED = 86400;
	/** Seconds without another attempt after a process that began and broke off: its fault may pass (a full disk). */
	const BROKEN = 3600;
	/** Seconds to wait for the mark after the request was sent. */
	const WAIT = 2.0;

	/** The ways a request can take. */
	const AJAX = 'ajax';
	const CRON = 'cron';

	/** @var PollState */
	private $state;
	/** @var string */
	private $key;
	/** @var callable(string,string):void */
	private $send;
	/** @var callable(float):void */
	private $sleep;

	/**
	 * @param string                       $secret_key the site's secret key
	 * @param callable(string,string):void $send       sends the request with this token by this way (AJAX, CRON), without waiting for its answer
	 * @param callable(float):void         $sleep
	 */
	public function __construct( PollState $state, string $secret_key, callable $send, callable $sleep ) {
		$this->state = $state;
		$this->key   = hash_hmac( 'sha256', 'kamra-backup work token', $secret_key, true );
		$this->send  = $send;
		$this->sleep = $sleep;
	}

	public function token( int $now, string $id ): string {
		$t = $now . '.' . $id;
		return $t . '.' . hash_hmac( 'sha256', $t, $this->key );
	}

	/**
	 * The id of a valid token, or ''.
	 */
	public function check( string $token, int $now ): string {
		if ( 1 !== preg_match( '/^(([0-9]{1,12})\.([0-9a-f]{32}))\.([0-9a-f]{64})$/D', $token, $m ) || ! hash_equals( hash_hmac( 'sha256', $m[1], $this->key ), $m[4] ) ) {
			return '';
		}
		return abs( $now - (int) $m[2] ) <= self::TTL ? $m[3] : '';
	}

	/**
	 * A request with a valid token arrived by $way.
	 */
	public function arrived( string $id, string $way ): void {
		$this->state->put_kick( 'arrived', $id, microtime( true ), 0, $way );
	}

	/**
	 * The process of the request $id ended with an exception: a way by which
	 * nothing gets done does not work (GitLab #1226). For an hour the site's
	 * events, which run the loop in their own process, do without it. In the
	 * mark, not in kick.json: the sender may be about to write that one.
	 */
	public function broke( string $id, string $way ): void {
		$this->state->put_kick( 'arrived', $id, 0, (int) microtime( true ) + self::BROKEN, $way );
	}

	/**
	 * Whether the mark is that of a process that broke off, within the hour.
	 *
	 * @param array{id:string,at:float,blocked_until:int,way:string} $arrived
	 */
	private static function broken( array $arrived, float $now ): bool {
		return $arrived['blocked_until'] > $now && $arrived['blocked_until'] <= $now + self::BROKEN; // later: the clock was set back
	}

	/**
	 * Whether a kick is worth sending: the last one arrived, or it did not
	 * and that was a day ago.
	 */
	public function works(): bool {
		$k   = $this->state->kick( 'kick' );
		$now = microtime( true );
		if ( self::broken( $this->state->kick( 'arrived' ), $now ) ) {
			return false;
		}
		return $k['blocked_until'] <= $now || $k['blocked_until'] > $now + self::BLOCKED // the clock was set back
			|| $this->state->kick( 'arrived' )['at'] >= $k['at'];
	}

	/**
	 * Whether the last request did not arrive, however long ago that was.
	 */
	public function lost(): bool {
		$k = $this->state->kick( 'kick' );
		return $k['at'] > 0 && $this->state->kick( 'arrived' )['at'] < $k['at'];
	}

	/**
	 * Start the next process, by the way the last request arrived by, else by
	 * the other one. Whether it arrived; if not, works() says no for a day.
	 * Where the last one arrived only after it was given up, the request is
	 * sent and taken for arrived; works() says no until its mark is there, so
	 * the next event goes on by itself should it get lost.
	 */
	public function kick(): bool {
		$last = $this->state->kick( 'arrived' );
		$ways = self::CRON === $last['way'] ? array( self::CRON, self::AJAX ) : array( self::AJAX, self::CRON );
		$at   = microtime( true );
		$k    = $this->state->kick( 'kick' );
		if ( $k['blocked_until'] > $at && $k['blocked_until'] <= $at + self::BLOCKED && $last['at'] >= $k['at'] ) {
			$id = bin2hex( random_bytes( 16 ) );
			$this->state->put_kick( 'kick', $id, $at, $k['blocked_until'] );
			$this->send( $id, $ways[0] );
			return true;
		}
		$sent = array();
		foreach ( $ways as $way ) {
			$id     = bin2hex( random_bytes( 16 ) );
			$sent[] = $id;
			$this->send( $id, $way );
			$until = microtime( true ) + self::WAIT;
			while ( true ) {
				$a = $this->state->kick( 'arrived' );
				if ( in_array( $a['id'], $sent, true ) || $a['at'] >= $at ) {
					$this->state->put_kick( 'kick', $a['id'], $at );
					return ! self::broken( $a, microtime( true ) );
				}
				if ( microtime( true ) >= $until ) {
					break;
				}
				call_user_func( $this->sleep, 0.1 );
			}
		}
		$this->state->put_kick( 'kick', $id, $at, (int) $at + self::BLOCKED );
		return false;
	}

	private function send( string $id, string $way ): void {
		try {
			call_user_func( $this->send, $this->token( (int) microtime( true ), $id ), $way );
		} catch ( Throwable $e ) {
			unset( $e ); // the mark decides
		}
	}
}
