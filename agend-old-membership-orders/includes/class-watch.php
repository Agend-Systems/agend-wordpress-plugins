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
	const PROGRESS = 'agend_old_membership_orders_progress';
	const SEEN     = '_agend_old_membership_order';
	const BATCH    = 100;
	const SECONDS  = 20;

	/** Registers the hooks once the list is made. */
	public static function register(): void {
		if ( ! self::settings()['started'] ) {
			return;
		}
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'moved' ), 50, 2 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'look' ), 50 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'look' ), 50 );
		add_action( 'woocommerce_store_api_checkout_order_processed', static fn( $order ) => self::look( $order->get_id() ), 50 );
		add_filter( 'wcs_renewal_order_created', array( __CLASS__, 'renewal' ), 50 );
		foreach ( array( 'woocommerce_before_trash_order', 'woocommerce_before_delete_order', 'wp_trash_post', 'before_delete_post' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'leaving' ), 5 );
		}
		add_action( 'agend_old_membership_orders_sweep', array( __CLASS__, 'work' ) );
		add_action( 'agend_old_membership_orders_next', array( __CLASS__, 'work' ) );
		if ( ! wp_next_scheduled( 'agend_old_membership_orders_sweep' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'agend_old_membership_orders_sweep' );
		}
	}

	/** Gets the settings. */
	public static function settings(): array {
		return array_merge(
			array(
				'started'  => 0,
				'products' => array(),
				'owner'    => 0,
				'last'     => 0,
			),
			(array) get_option( self::SETTINGS, array() )
		);
	}

	/** Gets how far the list and the daily check are. */
	public static function progress(): array {
		return array_merge(
			array(
				'listing' => true,
				'cursor'  => 0,
				'listed'  => 0,
				'since'   => 0,
				'begun'   => 0,
				'busy'    => false,
			),
			(array) get_option( self::PROGRESS, array() )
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
	 * Starts watching, then makes the list. A long list carries on in the background.
	 *
	 * @param int[] $products Products that sold memberships.
	 * @param int   $owner    Person who gets new items.
	 */
	public static function start( array $products, int $owner ): void {
		Agend_Old_Membership_Orders_Store::install();
		delete_option( self::PROGRESS );
		$last = self::ids( 0, PHP_INT_MAX, 0, 1, 'DESC' );
		update_option(
			self::SETTINGS,
			array(
				'started'  => time(),
				'products' => $products,
				'owner'    => $owner,
				'last'     => $last ? $last[0] : 0,
			)
		);
		self::register();
		self::work();
	}

	/** Makes the list, then once a day looks again at changed orders, in case a hook was missed. Stops after a few seconds and carries on later. */
	public static function work(): void {
		global $wpdb;
		$lock = $wpdb->prefix . self::PROGRESS;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One worker at a time. The database lets go if this one dies.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return;
		}
		try {
			wp_cache_delete( self::PROGRESS, 'options' );
			self::next();
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/** Does the work, for the one worker that may. */
	private static function next(): void {
		$settings = self::settings();
		$progress = self::progress();
		if ( ! $progress['listing'] && ! $progress['busy'] ) {
			if ( $progress['begun'] > time() - 20 * HOUR_IN_SECONDS ) {
				return;
			}
			$progress = array(
				'busy'   => true,
				'cursor' => 0,
				'since'  => ( $progress['begun'] ? $progress['begun'] : $settings['started'] ) - 3 * DAY_IN_SECONDS,
				'begun'  => time(),
			) + $progress;
		}
		$until = time() + self::SECONDS;
		do {
			$ids = self::ids( $progress['cursor'], $progress['listing'] ? $settings['last'] : PHP_INT_MAX, $progress['listing'] ? 0 : $progress['since'], self::BATCH );
			foreach ( $ids as $order_id ) {
				$order = wc_get_order( $order_id );
				if ( ! $order instanceof WC_Order || ! self::sells( $order, $settings['products'] ) ) {
					$progress['cursor'] = $order_id;
					continue;
				}
				$now = self::state( $order );
				if ( ! self::compare( $order, $now ) ) {
					// Not saved. Stay on this order, and the next hourly run tries it again.
					update_option( self::PROGRESS, $progress, false );
					return;
				}
				$progress['cursor'] = $order_id;
				if ( $progress['listing'] ) {
					$was                 = Agend_Old_Membership_Orders_Rules::before( $now, $settings['started'] );
					$progress['listed'] += Agend_Old_Membership_Orders_Rules::matters( $was['unsure'] ? 'on-hold' : $was['status'], $was['paid'] ? $was['total'] - array_sum( $was['refunds'] ) : 0 ) ? 1 : 0;
				}
			}
			$done = count( $ids ) < self::BATCH;
			if ( $done ) {
				$progress['listing'] = false;
				$progress['busy']    = false;
			}
			update_option( self::PROGRESS, $progress, false );
		} while ( ! $done && time() < $until );
		if ( ! $done ) {
			wp_schedule_single_event( time(), 'agend_old_membership_orders_next', array( $progress['cursor'] ) );
		}
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- WooCommerce has no query by order number that works in both kinds of order storage.
	/** Gets the next order numbers after one, up to another, changed since a time. */
	private static function ids( int $after, int $last, int $since, int $limit, string $sort = 'ASC' ): array {
		global $wpdb;
		$own = Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$sql = $own ? "SELECT id FROM {$wpdb->prefix}wc_orders WHERE type = 'shop_order' AND date_updated_gmt >= %s" : "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'shop_order' AND post_modified_gmt >= %s";
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql . ' AND id > %d AND id <= %d ORDER BY id ' . ( 'DESC' === $sort ? 'DESC' : 'ASC' ) . ' LIMIT %d', $since ? gmdate( 'Y-m-d H:i:s', $since ) : '0000-00-00 00:00:00', $after, $last, $limit ) ) );
	}
	// phpcs:enable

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

	/**
	 * Looks at an order whose status changed. The status it had says whether it was already cancelled.
	 *
	 * @param int    $order_id Order.
	 * @param string $from     Status before.
	 */
	public static function moved( $order_id, $from ): void {
		$order = wc_get_order( $order_id );
		if ( $order instanceof WC_Order && 'shop_order' === $order->get_type() ) {
			self::compare( $order, self::state( $order ), (string) $from );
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

	/** Saves what happened, and says whether it could. The last state moves on only when every item is saved. */
	private static function compare( WC_Order $order, array $now, string $from = '' ): bool {
		$settings = self::settings();
		$seen     = json_decode( (string) $order->get_meta( self::SEEN, true ), true );
		$was      = is_array( $seen ) && $settings['started'] === ( $seen['since'] ?? 0 ) ? $seen : null;
		if ( ! $was ) {
			if ( ! self::sells( $order, $settings['products'] ) || 'checkout-draft' === $now['status'] ) {
				return true;
			}
			if ( $order->get_id() <= $settings['last'] ) {
				$was = Agend_Old_Membership_Orders_Rules::before( array( 'status' => $order->get_status() ) + $now, $settings['started'] );
			}
		}
		if ( $was && '' !== $from ) {
			$was['status'] = $from;
			$was['unsure'] = false;
		}
		foreach ( Agend_Old_Membership_Orders_Rules::changes( $was, $now, wc_get_rounding_precision() ) as $change ) {
			if ( ! Agend_Old_Membership_Orders_Store::add( $order->get_id(), $change, $order->get_currency(), $settings['owner'] ) ) {
				return false;
			}
		}
		$now['since'] = $settings['started'];
		if ( wp_json_encode( array( 'changed_at' => 0 ) + $now ) !== wp_json_encode( is_array( $seen ) ? array( 'changed_at' => 0 ) + $seen : $seen ) ) {
			$order->update_meta_data( self::SEEN, wp_json_encode( $now ) );
			$order->save_meta_data();
		}
		return true;
	}

	/** Reads what matters about an order. */
	private static function state( WC_Order $order ): array {
		$refunds     = array();
		$refunded_at = array();
		foreach ( $order->get_refunds() as $refund ) {
			$refunds[ $refund->get_id() ]     = (float) $refund->get_amount();
			$refunded_at[ $refund->get_id() ] = $refund->get_date_created() ? $refund->get_date_created()->getTimestamp() : 0;
		}
		$paid = $order->get_date_paid();
		return array(
			'status'      => $order->get_status(),
			'changed_at'  => $order->get_date_modified() ? $order->get_date_modified()->getTimestamp() : 0,
			'paid'        => $paid || in_array( $order->get_status(), Agend_Old_Membership_Orders_Rules::PAID, true ),
			'paid_at'     => $paid ? $paid->getTimestamp() : 0,
			'total'       => (float) $order->get_total(),
			'refunds'     => $refunds,
			'refunded_at' => $refunded_at,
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
