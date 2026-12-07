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
