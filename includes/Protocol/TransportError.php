<?php
/**
 * The server could not be reached, or answered without a valid signature
 * (a proxy error page, a truncated answer). Always retryable.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Protocol;

use RuntimeException;

/**
 * Network or authenticity failure of a server request.
 */
final class TransportError extends RuntimeException {

	/** @var int */
	private $unsigned;

	/**
	 * @param int $unsigned the HTTP status of an answer that nobody signed (a proxy's error page, a route the service does not know); 0: another failure
	 */
	public function __construct( string $message, int $unsigned = 0 ) {
		parent::__construct( $message );
		$this->unsigned = $unsigned;
	}

	/**
	 * The HTTP status of an unsigned answer, else 0.
	 */
	public function unsigned_status(): int {
		return $this->unsigned;
	}
}
