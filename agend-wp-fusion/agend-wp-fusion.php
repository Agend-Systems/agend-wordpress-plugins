<?php
/**
 * Plugin Name:     Agend WP Fusion
 * Update URI:      https://agend-systems.github.io/agend-wordpress-plugins/agend-wp-fusion
 * Description:     Keeps membership fields and tags in the CRM that WP Fusion is connected to up to date from Agend.
 * Author:          Iugo Pty Ltd
 * Text Domain:     agend-wp-fusion
 * Version:         0.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 *
 * @package Agend_WP_Fusion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'AGEND_WP_FUSION_VERSION', '0.1.0' );

/** Starts when Core is present. WP Fusion may be missing: changes are then saved and wait for it. */
function agend_wp_fusion_bootstrap(): void {
	if ( ! function_exists( 'agend_apps_crm_get_contact_with_site_key' ) ) {
		add_action( 'admin_notices', 'agend_wp_fusion_missing_notice' );
		return;
	}
	foreach ( array( 'settings', 'store', 'facts', 'plan', 'fusion', 'worker', 'admin' ) as $agend_wp_fusion_file ) {
		require_once __DIR__ . '/includes/class-' . $agend_wp_fusion_file . '.php';
	}
	Agend_WP_Fusion_Store::install();
	Agend_WP_Fusion_Worker::register();
	Agend_WP_Fusion_Gateway::register();
	Agend_WP_Fusion_Admin::register();
}
add_action( 'plugins_loaded', 'agend_wp_fusion_bootstrap', 20 );

/** Tells an administrator what is missing. */
function agend_wp_fusion_missing_notice(): void {
	if ( current_user_can( 'manage_options' ) ) {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Agend WP Fusion needs Agend Apps Core. Membership changes are not reaching your CRM.', 'agend-wp-fusion' ) . '</p></div>';
	}
}

register_deactivation_hook( __FILE__, 'agend_wp_fusion_deactivate' );

/** Stops the schedules. Saved changes stay for when the plugin returns. */
function agend_wp_fusion_deactivate(): void {
	wp_unschedule_hook( 'agend_wp_fusion_run' );
	wp_unschedule_hook( 'agend_wp_fusion_compare' );
}
