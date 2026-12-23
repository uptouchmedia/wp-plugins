<?php
/**
 * Plugin Name:       Uptouch Dispatch
 * Plugin URI:        https://github.com/uptouchmedia/wp-plugins/tree/main/plugins/uptouch-dispatch
 * Description:       Newsletters for your own sites: signup forms, double opt-in and a composer in the block editor, delivered by Resend.
 * Version:           0.1.0
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * Author:            Uptouch Media
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Update URI:        https://github.com/uptouchmedia/wp-plugins
 * Text Domain:       uptouch-dispatch
 */

defined( 'ABSPATH' ) || exit;

define( 'UPDP_VERSION', '0.1.0' );
define( 'UPDP_DIR', plugin_dir_path( __FILE__ ) );
define( 'UPDP_URL', plugin_dir_url( __FILE__ ) );

foreach ( array( 'api', 'settings', 'email', 'subscribers', 'form', 'composer', 'send' ) as $updp_file ) {
	require_once UPDP_DIR . 'includes/' . $updp_file . '.php';
}

require_once UPDP_DIR . 'includes/class-uptouch-plugin-updater.php';
( new Uptouch_Plugin_Updater(
	__FILE__,
	'uptouch-dispatch',
	UPDP_VERSION,
	'Uptouch Dispatch',
	'Newsletters for your own sites: signup forms, double opt-in and a composer in the block editor, delivered by Resend.'
) )->register();

register_activation_hook( __FILE__, function () {
	updp_install_table();
	if ( ! wp_next_scheduled( 'updp_hourly' ) ) {
		wp_schedule_event( time() + 300, 'hourly', 'updp_hourly' );
	}
} );

register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'updp_hourly' );
} );
