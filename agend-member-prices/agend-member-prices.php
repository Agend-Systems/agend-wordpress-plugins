<?php
/**
 * Plugin Name:     Agend Member Prices
 * Update URI:      https://agend-systems.github.io/agend-wordpress-plugins/agend-member-prices
 * Description:     Gives members their price in WooCommerce from the plans they hold in Agend.
 * Author:          Iugo Pty Ltd
 * Text Domain:     agend-member-prices
 * Version:         0.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 *
 * @package Agend_Member_Prices
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'AGEND_MEMBER_PRICES_VERSION', '0.1.0' );

/** Starts when Core and WooCommerce are present. */
function agend_member_prices_bootstrap(): void {
	if ( ! function_exists( 'agend_apps_api' ) || ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'agend_member_prices_missing_notice' );
		return;
	}
	foreach ( array( 'rules', 'settings', 'standing', 'shop', 'compare', 'admin' ) as $agend_member_prices_file ) {
		require_once __DIR__ . '/includes/class-' . $agend_member_prices_file . '.php';
	}
	Agend_Member_Prices_Standing::register();
	Agend_Member_Prices_Shop::register();
	Agend_Member_Prices_Admin::register();
}
add_action( 'plugins_loaded', 'agend_member_prices_bootstrap', 20 );

/** Tells an administrator what is missing. */
function agend_member_prices_missing_notice(): void {
	if ( current_user_can( 'manage_options' ) ) {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Agend Member Prices needs Agend Apps Core and WooCommerce. Members are seeing standard prices.', 'agend-member-prices' ) . '</p></div>';
	}
}
