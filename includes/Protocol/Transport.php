<?php
/**
 * HTTP transport of the server client. Implementations never follow
 * redirects and bound the response size.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Protocol;

/**
 * HTTP transport.
 */
interface Transport {
	/**
	 * @param array<string,string> $headers
	 * @return array{status:int,headers:array<string,string>,body:string} header names lowercase
	 * @throws TransportError On a network failure.
	 */
	public function send( string $method, string $url, array $headers, string $body, int $timeout ): array;
}
