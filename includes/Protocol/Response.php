<?php
/**
 * A verified answer of the server: the HTTP status and the strictly decoded
 * JSON body. For errors, code() is the wire error code (Wire::E_*), so
 * callers switch on codes, never on message text.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Protocol;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

use KamraBackup\Job\Failure;
use KamraBackup\Job\Transient;
use KamraBackup\Wire;

/**
 * Typed server response.
 */
final class Response {

	/** @var int */
	private $status;
	/** @var array<string,mixed> */
	private $data;

	/**
	 * @param array<string,mixed> $data
	 */
	public function __construct( int $status, array $data ) {
		$this->status = $status;
		$this->data   = $data;
	}

	public function status(): int {
		return $this->status;
	}

	public function ok(): bool {
		return 200 === $this->status;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function data(): array {
		return $this->data;
	}

	/**
	 * @return mixed
	 */
	public function get( string $k, $fallback = null ) {
		return array_key_exists( $k, $this->data ) ? $this->data[ $k ] : $fallback;
	}

	/**
	 * The wire error code ('' for a success).
	 */
	public function code(): string {
		if ( $this->ok() ) {
			return '';
		}
		$c = isset( $this->data['code'] ) && is_string( $this->data['code'] ) ? $this->data['code'] : '';
		return '' === $c ? Wire::E_INTERNAL : $c;
	}

	public function message(): string {
		return isset( $this->data['message'] ) && is_string( $this->data['message'] ) ? $this->data['message'] : '';
	}

	/**
	 * @return mixed
	 */
	public function detail( string $k ) {
		return isset( $this->data['details'][ $k ] ) ? $this->data['details'][ $k ] : null;
	}

	/**
	 * Throw the job-level meaning of an error: busy and internal errors are
	 * transient (busy with the wait the service asks for), everything else
	 * fails the job with a matching code.
	 *
	 * @throws Failure|Transient Unless the response is a success.
	 */
	public function expect_ok( string $what ): self {
		if ( $this->ok() ) {
			return $this;
		}
		$code = $this->code();
		$msg  = $what . ': ' . $code . ( '' !== $this->message() ? ' (' . $this->message() . ')' : '' );
		switch ( $code ) {
			case Wire::E_BUSY:
				$wait = $this->detail( 'retry_after' );
				throw new Transient( $msg, is_int( $wait ) ? $wait : 0 );
			case Wire::E_INTERNAL:
				throw new Transient( $msg );
			case Wire::E_QUOTA_EXCEEDED:
				throw new Failure( Failure::QUOTA_EXCEEDED, $msg );
			case Wire::E_RUN_CONFLICT:
				throw new Failure( Failure::RUN_CONFLICT, $msg );
			case Wire::E_FORBIDDEN:
			case Wire::E_UNAUTHORIZED:
				throw new Failure( Failure::FORBIDDEN, $msg );
			default:
				throw new Failure( Failure::SERVER_REFUSED, $msg );
		}
	}
}
