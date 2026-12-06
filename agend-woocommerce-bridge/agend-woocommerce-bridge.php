<?php
/**
 * Plugin Name:     Agend WooCommerce Bridge
 * Update URI:      https://agend-systems.github.io/agend-wordpress-plugins/agend-woocommerce-bridge
 * Description:     Pushes WooCommerce membership and subscription state to Agend.
 * Author:          Iugo Pty Ltd
 * Text Domain:     agend-woocommerce-bridge
 * Version:         0.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 *
 * @package Agend_WooCommerce_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Loads the settings, collector, delivery queue and optional CLI. */
function agend_woocommerce_bridge_bootstrap(): void {
	require_once __DIR__ . '/includes/class-settings.php';
	require_once __DIR__ . '/includes/class-collector.php';
	require_once __DIR__ . '/includes/class-sync.php';
	Agend_WooCommerce_Bridge_Settings::register();
	Agend_WooCommerce_Bridge_Sync::register();
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		require_once __DIR__ . '/includes/class-cli-command.php';
		WP_CLI::add_command( 'agend woocommerce-bridge', 'Agend_WooCommerce_Bridge_CLI_Command' );
	}
}
add_action( 'plugins_loaded', 'agend_woocommerce_bridge_bootstrap' );
