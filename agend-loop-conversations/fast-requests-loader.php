<?php
/**
 * Loads fewer plugins for Loop's own REST requests.
 *
 * The must-use file written by fast-requests.php includes this one before
 * WordPress loads the ordinary plugins.
 */
defined( 'ABSPATH' ) || exit;

/** True only for an address WordPress routes to Loop's own REST endpoints. */
function agend_loop_is_fast_address( array $server, array $get, array $post, string $home, string $prefix ): bool {
	if ( 'index.php' !== basename( (string) ( $server['SCRIPT_NAME'] ?? '' ) ) || ! empty( $server['PATH_INFO'] ) || isset( $post['rest_route'] ) ) {
		return false;
	}
	$path  = explode( '?', (string) ( $server['REQUEST_URI'] ?? '' ), 2 )[0];
	$base  = rtrim( (string) parse_url( $home, PHP_URL_PATH ), '/' ) . '/';
	$route = $path;
	if ( isset( $get['rest_route'] ) ) {
		// A query address overrides the path, so accept it only on the site root.
		if ( ! in_array( $path, array( $base, $base . 'index.php' ), true ) ) {
			return false;
		}
		$route = $get['rest_route'];
		$base  = '/';
	} else {
		$base .= trim( $prefix, '/' ) . '/';
	}
	return is_string( $route ) && 1 === preg_match( '#^' . preg_quote( $base, '#' ) . 'agend-loop/v1/[a-z0-9/-]+$#D', $route );
}

/** The active plugins left after the site's choices. Loop and Core always load. */
function agend_loop_fast_plugins( $active, array $skip ): array {
	return array_values( array_filter( (array) $active, static function ( $file ) use ( $skip ) {
		return agend_loop_fast_required( (string) $file ) || ! in_array( $file, $skip, true );
	} ) );
}

function agend_loop_fast_required( string $file ): bool {
	return in_array( basename( $file ), array( 'agend-apps-core.php', 'agend-loop-conversations.php' ), true );
}

function agend_loop_fast_start(): void {
	$settings = (array) get_option( 'agend_loop_fast', array() );
	$skip     = (array) ( $settings['skip'] ?? array() );
	$self     = basename( __DIR__ ) . '/agend-loop-conversations.php';
	if ( empty( $settings['on'] ) || ! $skip || is_multisite()
		|| ! in_array( $self, (array) get_option( 'active_plugins', array() ), true )
		// phpcs:ignore WordPress.Security.NonceVerification -- Only compared with a fixed address.
		|| ! agend_loop_is_fast_address( $_SERVER, $_GET, $_POST, (string) get_option( 'home' ), rest_get_url_prefix() ) ) {
		return;
	}

	add_filter( 'option_active_plugins', static function ( $active ) use ( $skip ) {
		return agend_loop_fast_plugins( $active, $skip );
	} );

	// Never save state worked out while some plugins are missing.
	$keep_saved = static function ( $value, $old ) { return $old; };
	add_filter( 'pre_update_option_active_plugins', $keep_saved, PHP_INT_MAX, 2 );
	add_filter( 'pre_update_option_rewrite_rules', $keep_saved, PHP_INT_MAX, 2 );
	add_action( 'init', static function () {
		foreach ( array( 'agend_apps_records', 'agend_apps_my_account_jobs', 'agend_apps_my_account_directory' ) as $owner ) {
			remove_action( 'init', $owner . '_maybe_flush_rewrite_rules', 11 );
		}
	}, 0 );
	// Scheduled jobs can belong to a plugin that is not loaded.
	defined( 'DISABLE_WP_CRON' ) || define( 'DISABLE_WP_CRON', true );

	// Refuse everything except Loop, whatever the address resolved to.
	add_filter( 'rest_pre_dispatch', 'agend_loop_fast_only_loop', PHP_INT_MAX, 3 );
	add_action( 'parse_request', static function () {
		wp_die( 'Not found.', '', array( 'response' => 404 ) );
	}, PHP_INT_MAX );
}

function agend_loop_fast_only_loop( $result, $server, $request ) {
	return 0 === strpos( $request->get_route(), '/agend-loop/v1/' )
		? $result
		: new WP_Error( 'rest_no_route', 'No route was found matching the URL and request method.', array( 'status' => 404 ) );
}
