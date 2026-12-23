<?php
/**
 * Removes this plugin's own records. CRM fields and tags stay as they are.
 *
 * @package Agend_WP_Fusion
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;
wp_unschedule_hook( 'agend_wp_fusion_run' );
wp_unschedule_hook( 'agend_wp_fusion_compare' );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Removes the plugin's own table.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}agend_wp_fusion_work" );
delete_metadata( 'user', 0, '_agend_wp_fusion_tags', '', true );
delete_metadata( 'user', 0, '_agend_wp_fusion_events', '', true );
foreach ( array( 'settings', 'history', 'table' ) as $agend_wp_fusion_name ) {
	delete_option( 'agend_wp_fusion_' . $agend_wp_fusion_name );
}
