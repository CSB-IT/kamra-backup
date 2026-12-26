<?php
/**
 * A temporary condition (network error, server busy, unsigned answer from a
 * proxy): the tick ends and the next one retries from the last checkpoint.
 * With retry_after the service itself asked the site to wait (a signed
 * busy): the runner does not count it as an error (Runner, GitLab #1175).
 *
 * @package KamraBackup
 */

namespace KamraBackup\Job;

use RuntimeException;

/**
 * Retryable error.
 */
final class Transient extends RuntimeException {

	/** @var int */
	private $retry_after;

	/**
	 * @param int $retry_after seconds the service asked to wait; 0: an error to retry
	 */
	public function __construct( string $message, int $retry_after = 0 ) {
		parent::__construct( $message );
		$this->retry_after = max( 0, $retry_after );
	}

	public function retry_after(): int {
		return $this->retry_after;
	}
}
