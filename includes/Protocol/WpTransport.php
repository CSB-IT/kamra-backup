<?php
/**
 * Transport over the WordPress HTTP API (cURL or streams, whichever the
 * host has): no redirects, TLS verified, bounded responses.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Protocol;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are never output raw; admin screens escape them.

/**
 * WP HTTP API transport.
 */
final class WpTransport implements Transport {

	const MAX_RESPONSE = 16777216;

	public function send( string $method, string $url, array $headers, string $body, int $timeout ): array {
		$r = wp_remote_request(
			$url,
			array(
				'method'              => $method,
				'headers'             => $headers,
				'body'                => $body,
				'timeout'             => $timeout,
				'redirection'         => 0,
				'sslverify'           => true,
				'limit_response_size' => self::MAX_RESPONSE,
				'user-agent'          => 'KamraBackup/' . ( defined( 'KAMRA_BACKUP_VERSION' ) ? KAMRA_BACKUP_VERSION : 'dev' ),
			)
		);
		if ( is_wp_error( $r ) ) {
			throw new TransportError( $method . ' ' . $url . ': ' . $r->get_error_message() );
		}
		$headers = array();
		foreach ( wp_remote_retrieve_headers( $r ) as $k => $v ) {
			$headers[ strtolower( (string) $k ) ] = is_array( $v ) ? (string) reset( $v ) : (string) $v;
		}
		return array(
			'status'  => (int) wp_remote_retrieve_response_code( $r ),
			'headers' => $headers,
			'body'    => (string) wp_remote_retrieve_body( $r ),
		);
	}
}
