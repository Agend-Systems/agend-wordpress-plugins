<?php
/**
 * Plugin Name:     Agend Course Shop
 * Update URI:      https://agend-systems.github.io/agend-wordpress-plugins/agend-course-shop
 * Description:     Sells Agend Learn courses through WooCommerce.
 * Author:          Iugo Pty Ltd
 * Text Domain:     agend-course-shop
 * Version:         0.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 *
 * @package Agend_Course_Shop
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'AGEND_COURSE_SHOP_VERSION', '0.1.0' );

/** Starts only when Core, the bridge connection and WooCommerce are all present. */
function agend_course_shop_bootstrap(): void {
	if ( ! class_exists( 'Agend_WooCommerce_Bridge_Settings' ) || ! class_exists( 'Agend_Apps_Settings' ) || ! function_exists( 'wc_get_order' ) ) {
		add_action( 'admin_notices', 'agend_course_shop_missing_notice' );
		return;
	}
	require_once __DIR__ . '/includes/class-client.php';
	require_once __DIR__ . '/includes/class-offers.php';
	require_once __DIR__ . '/includes/class-guard.php';
	require_once __DIR__ . '/includes/class-orders.php';
	require_once __DIR__ . '/includes/class-admin.php';
	Agend_Course_Shop_Offers::register();
	Agend_Course_Shop_Guard::register();
	Agend_Course_Shop_Orders::register();
	Agend_Course_Shop_Admin::register();
}
add_action( 'plugins_loaded', 'agend_course_shop_bootstrap', 20 );

/** Tells an administrator what is missing. */
function agend_course_shop_missing_notice(): void {
	if ( current_user_can( 'manage_options' ) ) {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Agend Course Shop needs Agend Apps Core, Agend WooCommerce Bridge and WooCommerce. Course sales are off until they are active.', 'agend-course-shop' ) . '</p></div>';
	}
}

register_deactivation_hook( __FILE__, 'agend_course_shop_deactivate' );

/** Stops the schedules. Waiting orders are kept for when the plugin returns. */
function agend_course_shop_deactivate(): void {
	foreach ( array( 'agend_course_shop_refresh', 'agend_course_shop_drain', 'agend_course_shop_sweep' ) as $hook ) {
		wp_unschedule_hook( $hook );
	}
}
