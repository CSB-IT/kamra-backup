<?php
/**
 * The JSON error body {code, message, details} (Go siteproto/errors.go).
 *
 * Plain PHP 7.4, no WordPress dependency; checked against Go's vectors by
 * tests/vectors-test.php.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Wire;

use KamraBackup\Wire;

/**
 * Error bodies.
 */
final class Errors {

	/**
	 * HTTP status for an error code (500 for unknown codes).
	 */
	public static function status( string $code ): int {
		return isset( Wire::ERROR_STATUS[ $code ] ) ? Wire::ERROR_STATUS[ $code ] : 500;
	}

	/**
	 * Error body {code, message, details}; details are omitted when empty.
	 *
	 * @param array<string,mixed> $details
	 * @return array<string,mixed>
	 */
	public static function body( string $code, string $message, array $details = array() ): array {
		$e = array(
			'code'    => $code,
			'message' => $message,
		);
		if ( $details ) {
			$e['details'] = $details;
		}
		return $e;
	}
}
