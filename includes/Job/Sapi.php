<?php
/**
 * What started this PHP process: a request to the web server, or somebody
 * at the command line (GitLab #1216).
 *
 * PHP_SAPI alone does not tell. A system cron job may run wp-cron.php with
 * PHP's CGI program (php-cgi, on some hosts also the program called php),
 * whose PHP_SAPI is the web server's. It has no request, though: the web
 * server always hands over REQUEST_METHOD. REQUEST_METHOD alone does not
 * tell either: a cron job's line or script may set it. Such a process is one of the
 * command line: often another user, another php.ini and another opcode
 * cache than the site's.
 *
 * WordPress-free: Restore\SwitchRequest asks while WordPress cannot start.
 *
 * @package KamraBackup
 */

namespace KamraBackup\Job;

/**
 * The kind of process.
 */
final class Sapi {

	/**
	 * Whether a request to the web server runs this process.
	 */
	public static function web(): bool {
		return ! in_array( PHP_SAPI, array( 'cli', 'phpdbg' ), true ) && isset( $_SERVER['REQUEST_METHOD'] );
	}
}
