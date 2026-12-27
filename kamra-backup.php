<?php
/**
 * Plugin Name:       Kamra Backup
 * Description:       Incremental off-site backups for WordPress, driven by the wpKamra service: files and database, resumable, in small steps.
 * Version:           1.4.0
 * Requires at least: 5.3
 * Requires PHP:      7.4
 * Author:            CSB IT Bt.
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       kamra-backup
 * Domain Path:       /languages
 * Network:           true
 *
 * @package KamraBackup
 */

defined( 'ABSPATH' ) || exit;

define( 'KAMRA_BACKUP_VERSION', '1.4.0' );
define( 'KAMRA_BACKUP_FILE', __FILE__ );

// The protocol needs 64-bit integers (file sizes, offsets, timestamps). On
// 32-bit PHP nothing else is loaded; activation is refused with a message.
if ( PHP_INT_SIZE < 8 ) {
	register_activation_hook(
		__FILE__,
		static function () {
			deactivate_plugins( plugin_basename( __FILE__ ) );
			wp_die(
				esc_html__( 'Kamra Backup requires a 64-bit PHP build. Ask your host to switch to 64-bit PHP.', 'kamra-backup' ),
				esc_html__( 'Plugin could not be activated', 'kamra-backup' ),
				array( 'back_link' => true )
			);
		}
	);
	return;
}

require __DIR__ . '/includes/autoload.php';

$kamra_backup_plugin = new KamraBackup\Plugin( __FILE__ );
register_activation_hook( __FILE__, array( $kamra_backup_plugin, 'activate' ) );
register_deactivation_hook( __FILE__, array( $kamra_backup_plugin, 'deactivate' ) );
$kamra_backup_plugin->register();
unset( $kamra_backup_plugin );
