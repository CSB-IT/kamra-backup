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
}
