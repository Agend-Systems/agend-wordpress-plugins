<?php
/** Gravity Forms integrations. @package Agend_Apps_Core */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Loads the feed framework only when Gravity Forms is available. */
function agend_apps_gravity_forms_load(): void {
	if ( ! class_exists( 'GFForms' ) || ! method_exists( 'GFForms', 'include_feed_addon_framework' ) ) {
		return;
	}
	GFForms::include_feed_addon_framework();
	require_once __DIR__ . '/class-agend-apps-contact-tag-feed.php';
	GFAddOn::register( 'Agend_Apps_Contact_Tag_Feed' );
}
add_action( 'gform_loaded', 'agend_apps_gravity_forms_load', 5 );

// Connection settings are available even when Gravity Forms is not installed.
require_once __DIR__ . '/class-agend-apps-workflows-connection.php';
require_once __DIR__ . '/class-agend-apps-workflows.php';
add_action( 'admin_init', array( 'Agend_Apps_Workflows_Connection', 'register_settings' ) );
add_action( 'wp_ajax_agend_apps_workflows_test', array( 'Agend_Apps_Workflows_Connection', 'test_connection' ) );
Agend_Apps_Workflows::init();

require_once __DIR__ . '/class-agend-apps-workflows-delivery-admin.php';
Agend_Apps_Workflows_Delivery_Admin::init();
