<?php
/**
 * What the stand-in for wp-settings.php runs while a restore switches
 * WordPress core (Restore\StandIn, GitLab #1180): the request is answered
 * without WordPress. wp-config.php was loaded, nothing else.
 *
 * @package KamraBackup
 */

defined( 'ABSPATH' ) || exit;
if ( ! isset( $kamra_backup_state ) || ! is_string( $kamra_backup_state ) || defined( 'WPINC' ) ) {
	return; // not run by the stand-in
}

require_once __DIR__ . '/autoload.php';

KamraBackup\Restore\SwitchRequest::serve( ABSPATH, $kamra_backup_state );
