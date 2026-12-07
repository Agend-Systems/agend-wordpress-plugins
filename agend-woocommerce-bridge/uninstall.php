<?php
/**
 * Removes connection credentials and all durable bridge state on uninstall.
 *
 * @package Agend_WooCommerce_Bridge
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

wp_unschedule_hook( 'agend_woocommerce_bridge_retry' );
wp_unschedule_hook( 'agend_woocommerce_bridge_reconcile' );
global $wpdb;
foreach ( array( 'agend_woocommerce_bridge_', 'agend_wc_bridge_' ) as $agend_bridge_prefix ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Enumerate only this plugin's credentials, jobs, leases and legacy dirty markers.
	$agend_bridge_options = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name", $wpdb->esc_like( $agend_bridge_prefix ) . '%' ) );
	foreach ( $agend_bridge_options as $agend_bridge_option ) {
		delete_option( $agend_bridge_option );
	}
}
