<?php
/**
 * Shared front-end assets for the Agend catalogue widgets.
 *
 * The CSS/JS behind the Agend catalogue widgets is page-builder-agnostic (it
 * only talks to the rendered DOM and the REST fragments API), so it is hosted
 * here rather than in the Elementor plugin.
 *
 * @package Agend_Apps_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * URL of a shared front-end asset.
 *
 * @param string $relative Asset path relative to the assets directory.
 * @return string Full asset URL.
 */
function agend_apps_records_asset_url( string $relative ): string {
	return AGEND_APPS_CORE_URL . 'assets/' . $relative;
}

/**
 * Cache-busting version to enqueue shared front-end assets with.
 *
 * @return string Asset version string.
 */
function agend_apps_records_asset_version(): string {
	return AGEND_APPS_CORE_VERSION;
}

/**
 * Determines whether the events widgets should add tickets to the shop cart
 * instead of registering and paying immediately.
 *
 * Returns true when the Agend Apps Shop plugin is active (its version constant
 * is defined). The `agend_apps_records_cart_mode` filter allows a site to
 * override the detected value, so the direct register/pay flow can be forced
 * back on even when the shop is present, or vice versa.
 *
 * @return bool True when cart mode is enabled, false otherwise.
 */
function agend_apps_records_shop_cart_enabled(): bool {
	$enabled = defined( 'AGEND_APPS_SHOP_VERSION' );

	/**
	 * Filters whether the Agend events widgets use the shop cart flow.
	 *
	 * @param bool $enabled Whether cart mode is enabled (the shop plugin is active).
	 */
	$enabled = (bool) apply_filters( 'agend_apps_records_cart_mode', $enabled );

	// A site's existing add_filter() on the pre-rename hook name still applies
	// for one release.
	return (bool) apply_filters_deprecated( 'agend_elementor_cart_mode', array( $enabled ), '1.8.0', 'agend_apps_records_cart_mode' );
}

/**
 * Returns the configured shop cart page URL, or an empty string.
 *
 * Only meaningful when the Agend Apps Shop plugin is active; the option is
 * seeded and managed by that plugin. Surfaced to the events widgets so the
 * post-add confirmation can link the visitor to their cart.
 *
 * @return string Escaped cart page URL, or empty string when unavailable.
 */
function agend_apps_records_shop_cart_page_url(): string {
	if ( ! agend_apps_records_shop_cart_enabled() ) {
		return '';
	}

	return esc_url_raw( (string) get_option( 'agend_apps_shop_cart_page_url', '' ) );
}

/**
 * Registers the vendored DOMPurify script (Cure53), once.
 *
 * The client-side HTML sanitiser used by the catalogue scripts as the final
 * defence-in-depth layer before any gateway-supplied rich text (course/event
 * descriptions) is written to the DOM. Shared by every enqueue path so they all
 * depend on the same handle, version, and vendor path.
 */
function agend_apps_records_register_dompurify(): void {
	if ( wp_script_is( 'agend-apps-records-dompurify', 'registered' ) ) {
		return;
	}
	wp_register_script(
		'agend-apps-records-dompurify',
		agend_apps_records_asset_url( 'js/vendor/purify.min.js' ),
		array(),
		'3.3.1',
		true
	);
}

/**
 * Registers the vendored Leaflet (1.9.4) and leaflet.markercluster (1.5.3)
 * scripts and styles, once.
 *
 * The same versions the Agend Directory app draws its map with, so the two
 * behave alike. Vendored rather than loaded from a CDN, like DOMPurify, so a
 * site's map never depends on a third-party script host.
 */
function agend_apps_records_register_leaflet(): void {
	if ( wp_script_is( 'agend-apps-records-leaflet', 'registered' ) ) {
		return;
	}
	wp_register_style(
		'agend-apps-records-leaflet',
		agend_apps_records_asset_url( 'js/vendor/leaflet/leaflet.css' ),
		array(),
		'1.9.4'
	);
	wp_register_script(
		'agend-apps-records-leaflet',
		agend_apps_records_asset_url( 'js/vendor/leaflet/leaflet.js' ),
		array(),
		'1.9.4',
		true
	);
	wp_register_style(
		'agend-apps-records-leaflet-markercluster',
		agend_apps_records_asset_url( 'js/vendor/leaflet-markercluster/MarkerCluster.css' ),
		array( 'agend-apps-records-leaflet' ),
		'1.5.3'
	);
	wp_register_script(
		'agend-apps-records-leaflet-markercluster',
		agend_apps_records_asset_url( 'js/vendor/leaflet-markercluster/leaflet.markercluster.js' ),
		array( 'agend-apps-records-leaflet' ),
		'1.5.3',
		true
	);
}

/**
 * Registers every shared `agend-apps-records-*` handle so sibling plugins can
 * enqueue them by handle alone.
 *
 * Registered on init so the handles exist for the front-end enqueues (the
 * Elementor plugin's and the SSR detail's, both on wp_enqueue_scripts) and for
 * the block editor alike.
 */
function agend_apps_records_register_assets(): void {
	agend_apps_records_register_dompurify();
	agend_apps_records_register_leaflet();

	wp_register_style(
		'agend-apps-records-filters',
		agend_apps_records_asset_url( 'css/filters.css' ),
		array(),
		agend_apps_records_asset_version()
	);
	wp_register_script(
		'agend-apps-records-category-levels',
		agend_apps_records_asset_url( 'js/category-levels.js' ),
		array(),
		agend_apps_records_asset_version(),
		true
	);
	wp_register_script(
		'agend-apps-records-filters',
		agend_apps_records_asset_url( 'js/filters.js' ),
		array( 'agend-apps-records-category-levels' ),
		agend_apps_records_asset_version(),
		true
	);

	wp_register_style(
		'agend-apps-records-directory-map',
		agend_apps_records_asset_url( 'css/directory-map.css' ),
		array( 'agend-apps-records-leaflet-markercluster' ),
		agend_apps_records_asset_version()
	);
	wp_register_script(
		'agend-apps-records-directory-map',
		agend_apps_records_asset_url( 'js/directory-map.js' ),
		array( 'agend-apps-records-leaflet-markercluster' ),
		agend_apps_records_asset_version(),
		true
	);

	wp_register_style(
		'agend-apps-records-export-reports',
		agend_apps_records_asset_url( 'css/export-reports.css' ),
		array(),
		agend_apps_records_asset_version()
	);
	wp_register_script(
		'agend-apps-records-export-reports',
		agend_apps_records_asset_url( 'js/export-reports.js' ),
		array(),
		agend_apps_records_asset_version(),
		true
	);

	// The listing enquiry form. The captcha provider's own script is not
	// registered here: the form script loads it, and only on a page that has a
	// form, so a cached or element-cached page cannot skip it.
	wp_register_style(
		'agend-apps-records-listing-enquiry',
		agend_apps_records_asset_url( 'css/listing-enquiry.css' ),
		array(),
		agend_apps_records_asset_version()
	);
	wp_register_script(
		'agend-apps-records-listing-enquiry',
		agend_apps_records_asset_url( 'js/listing-enquiry.js' ),
		array(),
		agend_apps_records_asset_version(),
		true
	);

	// The Member Jobs surface: a member's credits, submissions and job form.
	wp_register_style(
		'agend-apps-records-member-jobs',
		agend_apps_records_asset_url( 'css/member-jobs.css' ),
		array(),
		agend_apps_records_asset_version()
	);
	wp_register_script(
		'agend-apps-records-member-jobs',
		agend_apps_records_asset_url( 'js/member-jobs.js' ),
		array(),
		agend_apps_records_asset_version(),
		true
	);

	// The member summary's cards come from the server by script, because they
	// are the member's own and must never sit in a cached page. The fragment is
	// passed through DOMPurify before it is placed.
	wp_register_style(
		'agend-apps-records-member-summary',
		agend_apps_records_asset_url( 'css/member-summary.css' ),
		array(),
		agend_apps_records_asset_version()
	);
	wp_register_script(
		'agend-apps-records-member-summary',
		agend_apps_records_asset_url( 'js/member-summary.js' ),
		array( 'agend-apps-records-dompurify' ),
		agend_apps_records_asset_version(),
		true
	);

	// My Communities works the same way: the member's own list comes from the
	// server by script and is never in a cached page.
	wp_register_style(
		'agend-apps-records-loop-my-communities',
		agend_apps_records_asset_url( 'css/loop-my-communities.css' ),
		array(),
		agend_apps_records_asset_version()
	);
	wp_register_script(
		'agend-apps-records-loop-my-communities',
		agend_apps_records_asset_url( 'js/loop-my-communities.js' ),
		array( 'agend-apps-records-dompurify' ),
		agend_apps_records_asset_version(),
		true
	);

	wp_register_style(
		'agend-apps-records-events-catalogue',
		agend_apps_records_asset_url( 'css/events-catalogue.css' ),
		array(),
		agend_apps_records_asset_version()
	);

	// When the shop is active, the events registration flow adds tickets to the
	// cart via the shop's AgendCartSession helper (guest cart cookie + REST
	// headers), so depend on its handle. The dependency is added only when the
	// shop is active, otherwise the handle is unregistered and WordPress would
	// silently drop the events script.
	$events_deps = array( 'agend-apps-records-dompurify' );
	if ( class_exists( 'GFForms' ) ) {
		$events_deps[] = 'jquery';
	}
	if ( agend_apps_records_shop_cart_enabled() ) {
		$events_deps[] = 'agend-apps-shop-cart-session';
	}

	wp_register_script(
		'agend-apps-records-events-catalogue',
		agend_apps_records_asset_url( 'js/events-catalogue.js' ),
		$events_deps,
		agend_apps_records_asset_version(),
		true
	);

	wp_register_style(
		'agend-apps-records-courses-catalogue',
		agend_apps_records_asset_url( 'css/courses-catalogue.css' ),
		array(),
		agend_apps_records_asset_version()
	);
	wp_register_script(
		'agend-apps-records-courses-catalogue',
		agend_apps_records_asset_url( 'js/courses-catalogue.js' ),
		array( 'agend-apps-records-dompurify' ),
		agend_apps_records_asset_version(),
		true
	);

	// The learning paths surface is server-rendered end to end: a stylesheet,
	// no script.
	wp_register_style(
		'agend-apps-records-learning-paths',
		agend_apps_records_asset_url( 'css/learning-paths.css' ),
		array(),
		agend_apps_records_asset_version()
	);

	// The credential check: a form that posts a code and draws the answer. The
	// captcha client is its own handle so any public form can share it.
	wp_register_script(
		'agend-apps-captcha-client',
		agend_apps_records_asset_url( 'js/captcha-client.js' ),
		array(),
		agend_apps_records_asset_version(),
		true
	);
	wp_register_style(
		'agend-apps-records-form',
		agend_apps_records_asset_url( 'css/agend-form.css' ),
		array(),
		AGEND_APPS_CORE_VERSION
	);
	wp_register_script(
		'agend-apps-records-form',
		agend_apps_records_asset_url( 'js/agend-form.js' ),
		array( 'agend-apps-captcha-client', 'wp-i18n' ),
		AGEND_APPS_CORE_VERSION,
		true
	);
	wp_set_script_translations( 'agend-apps-records-form', 'agend-apps-core' );

	wp_register_style(
		'agend-apps-records-credential-check',
		agend_apps_records_asset_url( 'css/credential-check.css' ),
		array(),
		agend_apps_records_asset_version()
	);
	wp_register_script(
		'agend-apps-records-credential-check',
		agend_apps_records_asset_url( 'js/credential-check.js' ),
		array( 'agend-apps-captcha-client' ),
		agend_apps_records_asset_version(),
		true
	);

	// The three Community surfaces share one stylesheet and, like learning
	// paths, are server-rendered with no script.
	wp_register_style(
		'agend-apps-records-community',
		agend_apps_records_asset_url( 'css/community.css' ),
		array(),
		agend_apps_records_asset_version()
	);

	// The Resources surfaces (collections, search, Ask) share one stylesheet.
	// Each has its own script, so a page loads only the one it places: a site
	// without Ask never loads the Ask script.
	wp_register_style(
		'agend-apps-records-resources',
		agend_apps_records_asset_url( 'css/resources.css' ),
		array(),
		agend_apps_records_asset_version()
	);
	foreach ( array( 'collections', 'search', 'ask' ) as $agend_resources_surface ) {
		wp_register_script(
			'agend-apps-records-resources-' . $agend_resources_surface,
			agend_apps_records_asset_url( 'js/resources-' . $agend_resources_surface . '.js' ),
			array(),
			agend_apps_records_asset_version(),
			true
		);
	}

	wp_register_style(
		'agend-apps-records-jobs-catalogue',
		agend_apps_records_asset_url( 'css/jobs-catalogue.css' ),
		array(),
		agend_apps_records_asset_version()
	);
	wp_register_script(
		'agend-apps-records-jobs-catalogue',
		agend_apps_records_asset_url( 'js/jobs-catalogue.js' ),
		array( 'agend-apps-records-dompurify' ),
		agend_apps_records_asset_version(),
		true
	);

	// The item list table and list, shared by the listing detail and the Agend
	// Field surface, which each depend on it.
	wp_register_style(
		'agend-apps-records-item-list',
		agend_apps_records_asset_url( 'css/item-list.css' ),
		array(),
		agend_apps_records_asset_version()
	);

	wp_register_style(
		'agend-apps-records-directory-catalogue',
		agend_apps_records_asset_url( 'css/directory-catalogue.css' ),
		array( 'agend-apps-records-item-list' ),
		agend_apps_records_asset_version()
	);
	wp_register_script(
		'agend-apps-records-search-link',
		agend_apps_records_asset_url( 'js/search-link.js' ),
		array(),
		agend_apps_records_asset_version(),
		true
	);
	wp_register_script(
		'agend-apps-records-directory-catalogue',
		agend_apps_records_asset_url( 'js/directory-catalogue.js' ),
		array( 'agend-apps-records-dompurify', 'agend-apps-records-search-link' ),
		agend_apps_records_asset_version(),
		true
	);
	wp_register_script(
		'agend-apps-records-directory-detail',
		agend_apps_records_asset_url( 'js/directory-detail.js' ),
		array(),
		agend_apps_records_asset_version(),
		true
	);

	// The directory widgets that sit outside a catalogue's filter template.
	// They share the bridge, which finds the page's catalogue and builds the
	// search links that carry a search to the directory page.
	wp_register_script(
		'agend-apps-records-directory-bridge',
		agend_apps_records_asset_url( 'js/directory-bridge.js' ),
		array( 'agend-apps-records-search-link' ),
		agend_apps_records_asset_version(),
		true
	);
	foreach ( array( 'directory-search', 'filter-shortcuts', 'directory-count' ) as $widget ) {
		wp_register_style(
			'agend-apps-records-' . $widget,
			agend_apps_records_asset_url( 'css/' . $widget . '.css' ),
			array(),
			agend_apps_records_asset_version()
		);
		wp_register_script(
			'agend-apps-records-' . $widget,
			agend_apps_records_asset_url( 'js/' . $widget . '.js' ),
			'directory-count' === $widget ? array() : array( 'agend-apps-records-directory-bridge' ),
			agend_apps_records_asset_version(),
			true
		);
	}

	wp_register_style(
		'agend-apps-records-account-link',
		agend_apps_records_asset_url( 'css/account-link.css' ),
		array(),
		agend_apps_records_asset_version()
	);
	wp_register_script(
		'agend-apps-records-account-link',
		agend_apps_records_asset_url( 'js/account-link.js' ),
		array(),
		agend_apps_records_asset_version(),
		true
	);

	wp_register_style(
		'agend-apps-records-member-login',
		agend_apps_records_asset_url( 'css/member-login.css' ),
		array(),
		agend_apps_records_asset_version()
	);
	wp_register_script(
		'agend-apps-records-member-login',
		agend_apps_records_asset_url( 'js/member-login.js' ),
		array(),
		agend_apps_records_asset_version(),
		true
	);

	wp_register_style(
		'agend-apps-records-memberships-catalogue',
		agend_apps_records_asset_url( 'css/memberships-catalogue.css' ),
		array(),
		agend_apps_records_asset_version()
	);
	wp_register_script(
		'agend-apps-records-memberships-catalogue',
		agend_apps_records_asset_url( 'js/memberships-catalogue.js' ),
		array( 'agend-apps-records-dompurify' ),
		agend_apps_records_asset_version(),
		true
	);

	// The templated surfaces (Agend Field, Pills, Image, Link, Panel). Hosted
	// here rather than in the Elementor plugin, where they used to live: those
	// surfaces render from core now, and a site running the block editor alone
	// has no Elementor plugin to register them, so a record block would have
	// rendered unstyled.
	wp_register_style(
		'agend-apps-records-record-fields',
		agend_apps_records_asset_url( 'css/record-fields.css' ),
		array( 'agend-apps-records-item-list' ),
		agend_apps_records_asset_version()
	);
	wp_register_script(
		'agend-apps-records-record-fields',
		agend_apps_records_asset_url( 'js/record-fields.js' ),
		array(),
		agend_apps_records_asset_version(),
		true
	);

	wp_register_style(
		'agend-apps-records-header-auth',
		agend_apps_records_asset_url( 'css/header-auth.css' ),
		array(),
		agend_apps_records_asset_version()
	);
	wp_register_script(
		'agend-apps-records-header-auth',
		agend_apps_records_asset_url( 'js/header-auth.js' ),
		array(),
		agend_apps_records_asset_version(),
		true
	);
}
// On init rather than wp_enqueue_scripts: a block's viewScript and style
// name these handles, and the block editor resolves them outside the
// front-end enqueue hook.
add_action( 'init', 'agend_apps_records_register_assets', 5 );
