<?php
/**
 * Removes everything Kamra Backup stored, on every site of a multisite: the
 * state directory (the site key, the local index, temp files), only when its
 * marker shows it belongs to that install, the tables of failed restores
 * its store registered, and the options. Before, a connected site asks the
 * wpKamra service to disconnect it (best effort, GitLab #750); the backups
 * on the service are not touched.
 *
 * @package KamraBackup
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require __DIR__ . '/includes/autoload.php';

$kamra_backup_plugin = new KamraBackup\Plugin( __DIR__ . '/kamra-backup.php' );
if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $kamra_backup_site ) {
		switch_to_blog( (int) $kamra_backup_site );
		$kamra_backup_plugin->uninstall_site();
		restore_current_blog();
	}
} else {
	$kamra_backup_plugin->uninstall_site();
}
unset( $kamra_backup_plugin, $kamra_backup_site );
