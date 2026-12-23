<?php
/**
 * Lists the old membership orders at the switch, then watches them.
 *
 * @package Agend_Old_Membership_Orders
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** It only records. It never changes an order, a membership or anything in Agend. */
final class Agend_Old_Membership_Orders_Watch {
	const SETTINGS = 'agend_old_membership_orders';
	const SEEN     = '_agend_old_membership_order';

	/** Registers the hooks once the list is made. */
	public static function register(): void {
		if ( ! self::settings()['started'] ) {
			return;
		}
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'look' ), 50 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'look' ), 50 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'look' ), 50 );
		add_action( 'woocommerce_store_api_checkout_order_processed', static fn( $order ) => self::look( $order->get_id() ), 50 );
		add_filter( 'wcs_renewal_order_created', array( __CLASS__, 'renewal' ), 50 );
		foreach ( array( 'woocommerce_before_trash_order', 'woocommerce_before_delete_order', 'wp_trash_post', 'before_delete_post' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'leaving' ), 5 );
		}
		add_action( 'agend_old_membership_orders_sweep', array( __CLASS__, 'sweep' ) );
		if ( ! wp_next_scheduled( 'agend_old_membership_orders_sweep' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'agend_old_membership_orders_sweep' );
		}
	}

	/** Gets the settings. */
	public static function settings(): array {
		return array_merge(
			array(
				'started'  => 0,
				'products' => array(),
				'owner'    => 0,
				'listed'   => 0,
			),
			(array) get_option( self::SETTINGS, array() )
		);
	}

	/** Finds every product that sells a membership now. Used while the old membership plugins still run. */
	public static function products(): array {
		$ids = array();
		if ( function_exists( 'wc_memberships_get_membership_plans' ) ) {
			foreach ( wc_memberships_get_membership_plans( array( 'post_status' => 'any' ) ) as $plan ) {
				$ids = array_merge( $ids, (array) $plan->get_product_ids() );
			}
		}
		$teams = get_posts(
			array(
				'post_type'   => array( 'product', 'product_variation' ),
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
				'meta_key'    => '_wc_memberships_for_teams_has_team_membership', // phpcs:ignore WordPress.DB.SlowDBQuery -- Run by staff, once.
				'meta_value'  => 'yes', // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		return array_values( array_unique( array_map( 'intval', array_merge( $ids, $teams ) ) ) );
	}

	/**
	 * Makes the list and starts watching.
	 *
	 * @param int[] $products Products that sold memberships.
	 * @param int   $owner    Person who gets new items.
	 * @return int How many orders are listed.
	 */
	public static function start( array $products, int $owner ): int {
		Agend_Old_Membership_Orders_Store::install();
		$settings = array(
			'started'  => time(),
			'products' => $products,
			'owner'    => $owner,
			'listed'   => 0,
		);
		$page     = 1;
		do {
			$orders = wc_get_orders( array( 'type' => 'shop_order', 'limit' => 200, 'paged' => $page++, 'orderby' => 'ID', 'order' => 'ASC', 'status' => array_keys( wc_get_order_statuses() ) ) );
			foreach ( $orders as $order ) {
				if ( ! self::sells( $order, $products ) ) {
					continue;
				}
				$state = self::state( $order );
				$order->update_meta_data( self::SEEN, wp_json_encode( $state ) );
				$order->save_meta_data();
				$settings['listed'] += Agend_Old_Membership_Orders_Rules::matters( $order->get_status(), $state['paid'] ? $state['total'] - array_sum( $state['refunds'] ) : 0 ) ? 1 : 0;
			}
		} while ( count( $orders ) === 200 );
		update_option( self::SETTINGS, $settings, false );
		return $settings['listed'];
	}

	/**
	 * Compares an order with how it was, and records what happened.
	 *
	 * @param int $order_id Order.
	 */
	public static function look( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( $order instanceof WC_Order && 'shop_order' === $order->get_type() ) {
			self::compare( $order, self::state( $order ) );
		}
	}

	/** Looks at a renewal order that WooCommerce Subscriptions made. One after the switch means a subscription still runs. */
	public static function renewal( $order ) {
		if ( $order instanceof WC_Order ) {
			self::look( $order->get_id() );
		}
		return $order;
	}

	/** Looks at an order that is about to be deleted. */
	public static function leaving( $order_id ): void {
		$order = 'shop_order' === get_post_type( $order_id ) || doing_action( 'woocommerce_before_trash_order' ) || doing_action( 'woocommerce_before_delete_order' ) ? wc_get_order( $order_id ) : null;
		if ( $order instanceof WC_Order && 'shop_order' === $order->get_type() ) {
			self::compare( $order, array( 'status' => 'trash' ) + self::state( $order ) );
		}
	}

	/** Looks again at orders changed in the last three days, in case a hook was missed. */
	public static function sweep(): void {
		foreach ( wc_get_orders( array( 'type' => 'shop_order', 'limit' => -1, 'return' => 'ids', 'date_modified' => '>' . ( time() - 3 * DAY_IN_SECONDS ) ) ) as $order_id ) {
			self::look( $order_id );
		}
	}

	/** Saves what happened. The last state moves on only when every item is saved. */
	private static function compare( WC_Order $order, array $now ): void {
		$settings = self::settings();
		$was      = json_decode( (string) $order->get_meta( self::SEEN, true ), true );
		if ( ! is_array( $was ) && ( ! self::sells( $order, $settings['products'] ) || 'checkout-draft' === $now['status'] ) ) {
			return;
		}
		$changes = Agend_Old_Membership_Orders_Rules::changes( is_array( $was ) ? $was : null, $now );
		foreach ( $changes as $change ) {
			if ( ! Agend_Old_Membership_Orders_Store::add( $order->get_id(), $change, $order->get_currency(), $settings['owner'] ) ) {
				return;
			}
		}
		if ( $changes || ! is_array( $was ) ) {
			$order->update_meta_data( self::SEEN, wp_json_encode( $now ) );
			$order->save_meta_data();
		}
	}

	/** Reads what matters about an order. */
	private static function state( WC_Order $order ): array {
		$refunds = array();
		foreach ( $order->get_refunds() as $refund ) {
			$refunds[ $refund->get_id() ] = (float) $refund->get_amount();
		}
		return array(
			'status'  => $order->get_status(),
			'paid'    => null !== $order->get_date_paid() || in_array( $order->get_status(), Agend_Old_Membership_Orders_Rules::PAID, true ),
			'total'   => (float) $order->get_total(),
			'refunds' => $refunds,
		);
	}

	/** Checks for a line that sold a membership. */
	private static function sells( WC_Order $order, array $products ): bool {
		foreach ( $order->get_items() as $item ) {
			if ( array_intersect( array( (int) $item->get_product_id(), (int) $item->get_variation_id() ), $products ) ) {
				return true;
			}
		}
		return false;
	}
}
