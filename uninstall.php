<?php
/**
 * GEE2 Bridge uninstall handler.
 *
 * Fired when the plugin is deleted via the WordPress admin.
 * Removes all plugin options from the database.
 *
 * @package GEE2_Bridge
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'gee2_bridge_settings' );
delete_option( 'gee2_bridge_sync_state' );
delete_option( 'gee2_bridge_queue' );
delete_option( 'gee2_bridge_bg_status' );
