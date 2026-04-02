<?php
/**
 * Plugin Name: GEE2 Bridge
 * Plugin URI:  https://greatmindscompany.com/gee2-bridge
 * Description: Syncs your WordPress site to the GEE2 platform for migration.
 * Version:     1.0.0
 * Requires PHP: 8.0
 * Requires at least: 6.0
 * Author:      Great Minds Company
 * Author URI:  https://greatmindscompany.com
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: gee2-bridge
 *
 * @package GEE2_Bridge
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plugin version.
 *
 * @var string
 */
define( 'GEE2_BRIDGE_VERSION', '1.0.0' );

/**
 * Plugin directory path (with trailing slash).
 *
 * @var string
 */
define( 'GEE2_BRIDGE_PATH', plugin_dir_path( __FILE__ ) );

/**
 * Plugin directory URL (with trailing slash).
 *
 * @var string
 */
define( 'GEE2_BRIDGE_URL', plugin_dir_url( __FILE__ ) );

/**
 * Autoload all class files from the includes directory.
 *
 * File naming convention: class-{class-name-lowercased}.php
 */
spl_autoload_register(
	function ( string $class_name ): void {
		// Only autoload GEE2_ prefixed classes.
		if ( 0 !== strpos( $class_name, 'GEE2_' ) ) {
			return;
		}

		$file_name = 'class-' . strtolower( str_replace( '_', '-', $class_name ) ) . '.php';
		$file_path = GEE2_BRIDGE_PATH . 'includes/' . $file_name;

		if ( file_exists( $file_path ) ) {
			require_once $file_path;
		}
	}
);

/**
 * Plugin activation callback.
 *
 * Creates default options on first activation.
 *
 * @return void
 */
function gee2_bridge_activate(): void {
	if ( false === get_option( 'gee2_bridge_settings' ) ) {
		add_option(
			'gee2_bridge_settings',
			array(
				'api_key'      => '',
				'endpoint_url' => '',
			),
			'',
			false
		);
	}
}
register_activation_hook( __FILE__, 'gee2_bridge_activate' );

/**
 * Plugin deactivation callback.
 *
 * Intentionally empty — settings are preserved on deactivation.
 *
 * @return void
 */
function gee2_bridge_deactivate(): void {
	// Preserve settings on deactivation.
}
register_deactivation_hook( __FILE__, 'gee2_bridge_deactivate' );

/**
 * Bootstrap the plugin on `plugins_loaded`.
 */
add_action(
	'plugins_loaded',
	function (): void {
		$bridge = new GEE2_Bridge();
		$bridge->init();
	}
);

// Initialize background processor (registers WP-Cron hook).
new GEE2_Background_Processor();

// Register WP-CLI commands.
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once GEE2_BRIDGE_PATH . 'includes/class-gee2-cli-commands.php';
}
