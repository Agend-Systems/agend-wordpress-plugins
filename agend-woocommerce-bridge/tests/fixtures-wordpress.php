<?php
/**
 * WordPress lifecycle and status doubles specific to bridge acceptance tests.
 *
 * @package Agend\Tests
 */

declare( strict_types=1 );

function register_deactivation_hook( $file, $callback ): void {
	add_action( 'deactivate_' . basename( dirname( $file ) ) . '/' . basename( $file ), $callback );
}

function get_post_stati(): array {
	return array_merge(
		array( 'publish', 'private', 'draft', 'pending', 'future', 'trash', 'auto-draft', 'inherit' ),
		array( 'wcm-active', 'wcm-expired', 'wcm-delayed', 'wcm-pending', 'wcm-paused', 'wcm-cancelled', 'wcm-custom' )
	);
}

function wp_raise_memory_limit( $context = 'admin' ): string {
	$GLOBALS['agend_wc_bridge_memory_contexts'][] = $context;
	return '256M';
}

function wp_cache_flush_runtime(): bool {
	$GLOBALS['agend_wc_bridge_runtime_flushes'] = ( $GLOBALS['agend_wc_bridge_runtime_flushes'] ?? 0 ) + 1;
	Agend_Test_WP::$object_cache                = array();
	if ( is_callable( $GLOBALS['agend_wc_bridge_runtime_flush_observer'] ?? null ) ) {
		( $GLOBALS['agend_wc_bridge_runtime_flush_observer'] )();
	}
	return true;
}
