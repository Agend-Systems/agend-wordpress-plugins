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
	 * Retries up to 100 due holdings, including snapshots of deleted source records.
	 *
	 * ## OPTIONS
	 *
	 * [--retry-permanent]
	 * : Requeue parked jobs, then attempt at most 100 due holdings.
	 *
	 * ## EXAMPLES
	 *
	 *     wp agend woocommerce-bridge sweep
	 *     wp agend woocommerce-bridge sweep --retry-permanent
	 *
	 * @param array $args Positional arguments (unused).
	 * @param array $assoc_args Named arguments.
	 */
	public function sweep( $args, $assoc_args ): void {
		unset( $args );
		if ( ! Agend_WooCommerce_Bridge_Collector::available() ) {
			WP_CLI::error( 'WooCommerce Memberships and Subscriptions must be active.' );
			return;
		}
		$counts  = Agend_WooCommerce_Bridge_Sync::sweep( isset( $assoc_args['retry-permanent'] ) );
		$message = sprintf( 'Delivered: %d; failed: %d; permanent: %d; orphaned: %d; busy: %d.', $counts['delivered'], $counts['failed'], $counts['permanent'], $counts['orphaned'], $counts['busy'] );
		if ( $counts['failed'] ) {
			WP_CLI::error( $message );
			return;
		}
		WP_CLI::success( $message );
	}
	/**
	 * Sends a complete membership and seat snapshot and prints Agend's report.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format: summary (default) or json.
	 *
	 * @param array $args Positional arguments (unused).
	 * @param array $assoc_args Named arguments.
	 */
	public function reconcile( $args, $assoc_args ): void {
		unset( $args );
		$format = $assoc_args['format'] ?? 'summary';
		if ( ! in_array( $format, array( 'summary', 'json' ), true ) ) {
			WP_CLI::error( 'Format must be summary or json.' );
			return;
		}
		$result = Agend_WooCommerce_Bridge_Reconcile::run();
		if ( 'busy' === $result['outcome'] ) {
			WP_CLI::success( 'Reconcile busy: a run is already in progress.' );
			return;
		}
		$skipped = ! empty( $result['skipped_posts'] ) ? ' Skipped posts [user_missing: ' . implode( ', ', array_column( $result['skipped_posts'], 'post_id' ) ) . '].' : '';
		if ( 'failed' === $result['outcome'] ) {
			WP_CLI::error( 'Reconcile failed: ' . $result['reason'] . $skipped );
			return;
		}
		if ( 'json' === $format ) {
			WP_CLI::line( wp_json_encode( $result['report'] ) );
			return;
		}
		WP_CLI::success( Agend_WooCommerce_Bridge_Reconcile::summary( $result['report'] ) . $skipped );
	}
}
