<?php
/**
 * The service refused to connect the site because it could not reach it
 * (Pairing::pair, GitLab #122).
 *
 * @package KamraBackup
 */

namespace KamraBackup\State;

/**
 * The site may be connected without the check of its address.
 */
final class UnreachableSite extends \RuntimeException {
}
