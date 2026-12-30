<?php
/**
 * Removes everything Kamra Backup stored, on every site of a multisite (the
 * main site first: it holds the connection, and a time limit on a large
 * network may stop the rest, which only 1.0.0 left anything on): the
 * state directory (the site key, the local index, temp files), only when its
 * marker shows it belongs to that install, the tables of failed restores
 * its store registered, and the options. Before, a connected site asks the
 * wpKamra service to disconnect it (best effort, GitLab #750); the backups
 * on the service are not touched.
 *
 * @package KamraBackup
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! defined( 'KAMRA_BACKUP_VERSION' ) ) { // the disconnect names it; kamra-backup.php is not loaded here
	define( 'KAMRA_BACKUP_VERSION', get_file_data( __DIR__ . '/kamra-backup.php', array( 'v' => 'Version' ) )['v'] );
}
require __DIR__ . '/includes/autoload.php';

$kamra_backup_plugin = new KamraBackup\Plugin( __DIR__ . '/kamra-backup.php' );
if ( is_multisite() ) {
	$kamra_backup_main  = get_main_site_id( get_main_network_id() );
	$kamra_backup_sites = get_sites(
		array(
			'fields'       => 'ids',
			'number'       => 0,
			'site__not_in' => array( $kamra_backup_main ),
		)
	);
	array_unshift( $kamra_backup_sites, $kamra_backup_main );
	foreach ( $kamra_backup_sites as $kamra_backup_site ) {
		switch_to_blog( (int) $kamra_backup_site );
		$kamra_backup_plugin->uninstall_site();
		restore_current_blog();
	}
} else {
	$kamra_backup_plugin->uninstall_site();
}
unset( $kamra_backup_plugin, $kamra_backup_main, $kamra_backup_sites, $kamra_backup_site );
