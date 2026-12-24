<?php
/**
 * A temporary condition (network error, server busy, unsigned answer from a
 * proxy): the tick ends and the next one retries from the last checkpoint.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Job;

use RuntimeException;

/**
 * Retryable error.
 */
final class Transient extends RuntimeException {
}
