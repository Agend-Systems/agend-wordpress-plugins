<?php
/** Gravity Forms contact tag integration. @package Agend_Apps_Core */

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
