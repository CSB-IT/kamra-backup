<?php
/**
 * What the maintenance file runs while a restore switches the tables of a
 * very large network in batches (Restore\SwapGate, GitLab #1233): returns
 * since when the maintenance goes on, for this request; 0, long ago, lets it
 * through. WordPress has loaded wp-config.php and its hooks, but no option,
 * plugin or site yet.
 *
 * Everybody can send a request that goes through, for any site of the
 * network, also one where Kamra Backup is not active, and some sites have
 * their restored tables already. So it is not WordPress that serves it
 * (GitLab #1259): once WordPress has loaded, the plugin's own code for this
 * route, action or header is called, which checks its signature or token,
 * and the request ends there, whoever is logged in. Another site than the
 * main one, where the plugin takes no request, ends before its plugins run,
 * and so does a visit that finishes the switch. A request carries nothing in
 * but the parameters it needs, as other plugins' code runs while WordPress
 * loads, and it finds no due cron events.
 *
 * @package KamraBackup
 */

use KamraBackup\Restore\SwapGate;
use KamraBackup\Restore\SwitchRequest;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/autoload.php';

// phpcs:disable WordPress.Security.NonceVerification -- the request is only told from others here; its signature or token is checked by the one who takes it
// Only what tells the request, compared with fixed names there: WordPress's sanitizers are not loaded yet
$kamra_backup_params = array_flip( SwapGate::PARAMS );
$kamra_backup_asked  = SwapGate::asked( array_intersect_key( $_SERVER, array_flip( SwapGate::SERVER ) ), array_intersect_key( $_GET, $kamra_backup_params ), array_intersect_key( $_POST, $kamra_backup_params ), isset( $kamra_backup_rest ) && is_string( $kamra_backup_rest ) ? $kamra_backup_rest : '' );
$kamra_backup_judged = SwapGate::judge( ABSPATH . SwapGate::FILE, $kamra_backup_asked, KamraBackup\Job\Sapi::web() );

if ( SwapGate::KEEP_OUT === $kamra_backup_judged || ! function_exists( 'add_action' ) ) {
	return (float) time(); // no integer: see SwapGate
}
if ( SwapGate::GIVEN_UP === $kamra_backup_judged ) {
	return 0;
}
if ( SwapGate::FINISH === $kamra_backup_judged ) {
	add_action(
		'muplugins_loaded',
		static function () {
			( new KamraBackup\Plugin( dirname( __DIR__ ) . '/kamra-backup.php' ) )->finish_swap();
		},
		0
	);
	return 0;
}

$_GET     = array_intersect_key( $_GET, $kamra_backup_params );
$_POST    = array_intersect_key( $_POST, $kamra_backup_params );
$_REQUEST = array_merge( $_GET, $_POST );
$_FILES   = array();
// phpcs:enable
// The site's cron neither runs nor starts in this request (GitLab #1266): it
// would run every plugin's due events on the half switched database. WordPress
// asks this filter before each of them, whichever hook it does it on (init,
// wp_loaded, shutdown) and whatever wp-config.php says (ALTERNATE_WP_CRON).
add_filter( 'pre_get_ready_cron_jobs', '__return_empty_array', PHP_INT_MAX );
add_action(
	'muplugins_loaded',
	static function () {
		if ( ! KamraBackup\Plugin::site_supported() ) {
			SwitchRequest::turn_away( 10 );
		}
	},
	0
);
add_action(
	'wp_loaded',
	static function () use ( $kamra_backup_asked ) {
		// added only now, to come after Job\PollHook, which takes wp-cron.php's request with a valid token
		add_action(
			'wp_loaded',
			static function () use ( $kamra_backup_asked ) {
				if ( in_array( $kamra_backup_asked, SwapGate::ROUTES, true ) ) {
					$GLOBALS['wp']->query_vars['rest_route'] = $kamra_backup_asked;
					rest_api_loaded();
				} elseif ( in_array( $kamra_backup_asked, SwapGate::ACTIONS, true ) ) {
					nocache_headers();
					do_action( 'wp_ajax_nopriv_' . $kamra_backup_asked ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- one of the plugin's own two
				}
				SwitchRequest::turn_away( 10 ); // nobody took it
			},
			PHP_INT_MAX
		);
	},
	0
);
return 0;
