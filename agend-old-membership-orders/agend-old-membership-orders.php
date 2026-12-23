<?php
/**
 * Plugin Name:     Agend Old Membership Orders
 * Update URI:      https://agend-systems.github.io/agend-wordpress-plugins/agend-old-membership-orders
 * Description:     After memberships move to Agend, lists each payment or refund on an old WooCommerce membership order for finance to settle.
 * Author:          Iugo Pty Ltd
 * Text Domain:     agend-old-membership-orders
 * Version:         0.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 *
 * @package Agend_Old_Membership_Orders
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		require_once __DIR__ . '/includes/class-rules.php';
		require_once __DIR__ . '/includes/class-store.php';
		require_once __DIR__ . '/includes/class-watch.php';
		require_once __DIR__ . '/includes/class-admin.php';
		Agend_Old_Membership_Orders_Watch::register();
		Agend_Old_Membership_Orders_Admin::register();
	},
	20
);
