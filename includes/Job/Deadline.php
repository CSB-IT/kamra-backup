<?php
/**
 * Wall-clock budget of one tick (proxies cut on wall time, not CPU time).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Job;

/**
 * Tick deadline.
 */
final class Deadline {

	/** @var float */
	private $end;
	/** @var float */
	private $seconds;

	public function __construct( float $seconds ) {
		$this->end     = microtime( true ) + $seconds;
		$this->seconds = $seconds;
	}

	public function remaining(): float {
		return $this->end - microtime( true );
	}

	public function expired(): bool {
		return microtime( true ) >= $this->end;
	}

	/**
	 * Whether an operation expected to take $seconds still fits.
	 */
	public function fits( float $seconds ): bool {
		return $this->remaining() > $seconds;
	}

	/**
	 * Whether more than half of the budget is still left: a step that
	 * begins this early has (most of) the tick to itself, as when it is the
	 * first of the tick.
	 */
	public function fresh(): bool {
		return $this->remaining() > 0.5 * $this->seconds;
	}
}
