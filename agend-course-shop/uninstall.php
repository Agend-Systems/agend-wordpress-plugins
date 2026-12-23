<?php
/**
 * Removes settings. Order line records stay, because they are part of the sale.
 *
 * @package Agend_Course_Shop
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

foreach ( array( 'agend_course_shop_refresh', 'agend_course_shop_drain', 'agend_course_shop_sweep' ) as $agend_course_shop_hook ) {
	wp_unschedule_hook( $agend_course_shop_hook );
}
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Lists only this plugin's own options.
foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'agend_course_shop_' ) . '%' ) ) as $agend_course_shop_option ) {
	delete_option( $agend_course_shop_option );
}
