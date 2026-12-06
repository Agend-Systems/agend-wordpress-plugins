<?php
/**
 * WP-CLI recovery command, matching the entitlement mirror's command layout.
 *
 * @package Agend_WooCommerce_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** `wp agend woocommerce-bridge sweep` recovery commands. */
final class Agend_WooCommerce_Bridge_CLI_Command {
	/**
	 * Resends every pending or failed holding, including deleted source records.
	 *
	 * ## EXAMPLES
	 *
	 *     wp agend woocommerce-bridge sweep
	 *
	 * @param array $args Positional arguments (unused).
	 * @param array $assoc_args Named arguments (unused).
	 */
	public function sweep( $args, $assoc_args ): void {
		unset( $args, $assoc_args );
		if ( ! Agend_WooCommerce_Bridge_Collector::available() ) {
			WP_CLI::error( 'WooCommerce Memberships and Subscriptions must be active.' );
			return;
		}
		$counts  = Agend_WooCommerce_Bridge_Sync::sweep();
		$message = sprintf( 'Delivered: %d; failed: %d; permanent: %d; orphaned: %d.', $counts['delivered'], $counts['failed'], $counts['permanent'], $counts['orphaned'] );
		if ( $counts['failed'] ) {
			WP_CLI::error( $message );
			return;
		}
		WP_CLI::success( $message );
	}
}
