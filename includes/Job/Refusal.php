<?php
/**
 * A tick refused at the request level (another job is running): answered
 * as a signed siteproto error, not as a job state. Its details are an
 * addition of tick version 2 (Wire::JOB_ID_TICK_VERSION, #771): the tick handler
 * sends them only to a service whose tick asks for that version, since an
 * older service refuses an error body with a member it does not know.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Job;

use RuntimeException;

/**
 * Request-level refusal with a wire error code.
 */
final class Refusal extends RuntimeException {

	/** @var string */
	private $wire_code;
	/** @var array<string,mixed> */
	private $details;

	/**
	 * @param array<string,mixed> $details the error body's details (tick version 2)
	 */
	public function __construct( string $wire_code, string $message, array $details = array() ) {
		parent::__construct( $message );
		$this->wire_code = $wire_code;
		$this->details   = $details;
	}

	public function wire_code(): string {
		return $this->wire_code;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function details(): array {
		return $this->details;
	}
}
