<?php
/**
 * Tells Agend about course orders. A waiting order is never dropped.
 *
 * @package Agend_Course_Shop
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Marks course lines, queues changed orders and delivers their current state. */
final class Agend_Course_Shop_Orders {
	const LINE_META  = '_agend_course_mapping';
	const ORDER_META = '_agend_course_order';
	const JOB        = 'agend_course_shop_job_';
	const SEQUENCE   = 'agend_course_shop_sequence';
	const RESULT     = '_agend_course_shop_result';
	const SWEPT      = 'agend_course_shop_swept_at';
	const LOCK       = 'agend_course_shop_drain';
	const BATCH      = 25;

	/** Registers order events, delivery and the daily catch-up. */
	public static function register(): void {
		add_action( 'woocommerce_new_order_item', array( __CLASS__, 'mark_line' ), 10, 3 );
		foreach ( array( 'woocommerce_new_order', 'woocommerce_update_order', 'woocommerce_order_status_changed', 'woocommerce_payment_complete', 'woocommerce_order_refunded', 'woocommerce_untrash_order' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'changed' ), 20, 1 );
		}
		add_action( 'woocommerce_refund_deleted', array( __CLASS__, 'refund_deleted' ), 20, 2 );
		add_action( 'woocommerce_before_trash_order', array( __CLASS__, 'removed' ), 20, 1 );
		add_action( 'woocommerce_before_delete_order', array( __CLASS__, 'removed' ), 20, 1 );
		add_action( 'agend_course_shop_drain', array( __CLASS__, 'drain' ) );
		add_action( 'agend_course_shop_sweep', array( __CLASS__, 'sweep' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'show_courses' ), 5 );
		add_action( 'woocommerce_view_order', array( __CLASS__, 'show_courses' ), 5 );
	}

	/** Keeps delivery and the catch-up scheduled. */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( 'agend_course_shop_drain' ) ) {
			wp_schedule_event( time(), 'agend_course_shop_five_minutes', 'agend_course_shop_drain' );
		}
		if ( ! wp_next_scheduled( 'agend_course_shop_sweep' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'agend_course_shop_sweep' );
		}
	}

	/**
	 * Records which mapping a new line was sold under, so a later change cannot alter it.
	 *
	 * @param int           $item_id  Line id.
	 * @param WC_Order_Item $item     Line.
	 * @param int           $order_id Order id.
	 */
	public static function mark_line( $item_id, $item, $order_id ): void {
		if ( ! is_object( $item ) || ! method_exists( $item, 'get_product_id' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || 'shop_order' !== $order->get_type() ) {
			return;
		}
		$offer = Agend_Course_Shop_Offers::find( (int) $item->get_product_id(), (int) $item->get_variation_id() );
		if ( null !== $offer && '' === (string) wc_get_order_item_meta( $item_id, self::LINE_META, true ) ) {
			wc_update_order_item_meta( $item_id, self::LINE_META, (int) $offer['mapping_revision'] );
			if ( '' === (string) $order->get_meta( self::ORDER_META, true ) ) {
				$order->update_meta_data( self::ORDER_META, '1' );
				$order->save_meta_data();
			}
			self::enqueue( (int) $order_id );
		}
	}

	/**
	 * Queues an order after any change.
	 *
	 * @param int $order_id Order id.
	 */
	public static function changed( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( $order && self::watched( $order ) ) {
			self::enqueue( (int) $order_id );
		}
	}

	/**
	 * Queues an order after one of its refunds is deleted.
	 *
	 * @param int $refund_id Refund id.
	 * @param int $order_id  Order id.
	 */
	public static function refund_deleted( $refund_id, $order_id ): void {
		self::changed( $order_id );
	}

	/**
	 * Keeps the last state of an order that is about to disappear.
	 *
	 * @param int $order_id Order id.
	 */
	public static function removed( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( $order && self::watched( $order ) ) {
			$snapshot           = self::snapshot( $order );
			$snapshot['status'] = 'trash';
			self::enqueue( (int) $order_id, $snapshot );
		}
	}

	/**
	 * Says whether an order has, or once had, a line that was sold as a course.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function watched( $order ): bool {
		if ( 'shop_order' !== $order->get_type() ) {
			return false;
		}
		if ( '' !== (string) $order->get_meta( self::ORDER_META, true ) ) {
			return true;
		}
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( '' !== (string) $item->get_meta( self::LINE_META, true ) || '' !== (string) wc_get_order_item_meta( $item->get_id(), self::LINE_META, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Stores the work before anything is sent.
	 *
	 * @param int        $order_id Order id.
	 * @param array|null $snapshot Final state, when the order will not exist later.
	 */
	private static function enqueue( int $order_id, ?array $snapshot = null ): void {
		update_option(
			self::JOB . $order_id,
			array(
				'change'   => wp_generate_uuid4(),
				'attempts' => 0,
				'next'     => 0,
				'error'    => '',
				'snapshot' => $snapshot,
			),
			false
		);
		if ( function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_has_scheduled_action' ) ) {
			if ( ! as_has_scheduled_action( 'agend_course_shop_drain', array(), 'agend-course-shop' ) ) {
				as_enqueue_async_action( 'agend_course_shop_drain', array(), 'agend-course-shop' );
			}
			return;
		}
		wp_schedule_single_event( time(), 'agend_course_shop_drain', array( 'now' ) );
	}

	/** Delivers what is due, one worker at a time. */
	public static function drain(): void {
		if ( ! Agend_Course_Shop_Offers::stored()['orders_supported'] ) {
			return;
		}
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- A database lock and an uncached read of this plugin's own queue.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $wpdb->prefix . self::LOCK ) ) ) {
			return;
		}
		try {
			$sent = 0;
			foreach ( self::jobs() as $option => $job ) {
				if ( $sent >= self::BATCH ) {
					break;
				}
				if ( (int) $job['next'] > time() ) {
					continue;
				}
				++$sent;
				self::deliver( $option, $job );
			}
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $wpdb->prefix . self::LOCK ) );
		}
		// phpcs:enable
	}

	/**
	 * Reads the queue straight from the database.
	 *
	 * @return array<string, array>
	 */
	public static function jobs(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Another process may have added work since the options cache was filled.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id", $wpdb->esc_like( self::JOB ) . '%' ) );
		$jobs = array();
		foreach ( (array) $rows as $row ) {
			$job = maybe_unserialize( $row->option_value );
			if ( is_array( $job ) ) {
				$jobs[ $row->option_name ] = $job;
			}
		}
		return $jobs;
	}

	/**
	 * Sends the order as it is now, and clears the work only if nothing changed meanwhile.
	 *
	 * @param string $option Queue row.
	 * @param array  $job    Work.
	 */
	private static function deliver( string $option, array $job ): void {
		$order_id = (int) substr( $option, strlen( self::JOB ) );
		$sequence = self::next_sequence();
		$order    = wc_get_order( $order_id );
		$snapshot = is_array( $job['snapshot'] ) ? $job['snapshot'] : ( $order ? self::snapshot( $order ) : null );
		if ( null === $snapshot ) {
			self::settle( $option, $job, array_merge( $job, self::retry( $job, 'order_missing' ) ) );
			return;
		}
		$answer = Agend_Course_Shop_Client::send(
			'order_snapshot',
			array(
				'sequence' => $sequence,
				'order'    => $snapshot,
			)
		);
		if ( 200 !== $answer['status'] ) {
			self::settle( $option, $job, array_merge( $job, self::retry( $job, (string) ( $answer['body']['error'] ?? 'http_' . $answer['status'] ) ) ) );
			return;
		}
		if ( $order && isset( $answer['body']['lines'] ) && is_array( $answer['body']['lines'] ) ) {
			set_transient( self::RESULT . $order_id, $answer['body']['lines'], WEEK_IN_SECONDS );
		}
		self::settle( $option, $job, null );
	}

	/**
	 * Works out when to try again, up to an hour apart and without end.
	 *
	 * @param array  $job   Work.
	 * @param string $error Reason.
	 */
	private static function retry( array $job, string $error ): array {
		$attempts = (int) $job['attempts'] + 1;
		return array(
			'attempts' => $attempts,
			'next'     => time() + min( HOUR_IN_SECONDS, MINUTE_IN_SECONDS * ( 2 ** min( 6, $attempts - 1 ) ) ),
			'error'    => sanitize_key( $error ),
		);
	}

	/**
	 * Replaces or removes work only when it is still the work that was sent.
	 *
	 * @param string     $option      Queue row.
	 * @param array      $job         Work that was sent.
	 * @param array|null $replacement New state, or null when finished.
	 */
	private static function settle( string $option, array $job, ?array $replacement ): void {
		global $wpdb;
		$where = array(
			'option_name'  => $option,
			'option_value' => maybe_serialize( $job ),
		);
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery -- An atomic compare and set on one row of this plugin's own queue.
		if ( null === $replacement ) {
			$wpdb->delete( $wpdb->options, $where );
		} else {
			$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $replacement ) ), $where );
		}
		// phpcs:enable
		wp_cache_delete( $option, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/** Gets a number that always rises, even if the clock moves back. Called under the lock. */
	private static function next_sequence(): int {
		$next = max( (int) get_option( self::SEQUENCE, 0 ) + 1, (int) floor( microtime( true ) * 1000 ) );
		update_option( self::SEQUENCE, $next, false );
		return $next;
	}

	/** Re-sends course orders changed since the last catch-up, in case an event was missed. */
	public static function sweep(): void {
		$started = time();
		$since   = max( 0, (int) get_option( self::SWEPT, $started - WEEK_IN_SECONDS ) - DAY_IN_SECONDS );
		$page    = 1;
		do {
			$ids = wc_get_orders(
				array(
					'type'          => 'shop_order',
					'status'        => array_keys( wc_get_order_statuses() ),
					'date_modified' => '>=' . $since,
					'orderby'       => 'ID',
					'order'         => 'ASC',
					'limit'         => 100,
					'paged'         => $page,
					'return'        => 'ids',
				)
			);
			foreach ( $ids as $id ) {
				self::changed( $id );
			}
			++$page;
		} while ( 100 === count( $ids ) );
		update_option( self::SWEPT, $started, false );
	}

	/**
	 * Describes an order as it is now.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function snapshot( $order ): array {
		$lines = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$revision = (string) wc_get_order_item_meta( $item->get_id(), self::LINE_META, true );
			$lines[]  = array(
				'line_id'          => (string) $item->get_id(),
				'product_id'       => (string) $item->get_product_id(),
				'variation_id'     => $item->get_variation_id() > 0 ? (string) $item->get_variation_id() : null,
				'name'             => mb_substr( (string) $item->get_name(), 0, 200 ),
				'quantity'         => (int) $item->get_quantity(),
				'total_cents'      => self::cents( $item->get_total() ),
				'tax_cents'        => self::cents( $item->get_total_tax() ),
				'mapping_revision' => '' === $revision ? null : (int) $revision,
			);
		}
		$refunds = array();
		foreach ( $order->get_refunds() as $refund ) {
			$refunded = array();
			foreach ( $refund->get_items( 'line_item' ) as $item ) {
				$line_id = (string) $item->get_meta( '_refunded_item_id', true );
				if ( '' !== $line_id ) {
					$refunded[] = array(
						'line_id'      => $line_id,
						'quantity'     => abs( (int) $item->get_quantity() ),
						'amount_cents' => abs( self::cents( $item->get_total() ) + self::cents( $item->get_total_tax() ) ),
					);
				}
			}
			$refunds[] = array(
				'refund_id'    => (string) $refund->get_id(),
				'created_at'   => self::date( $refund->get_date_created() ),
				'amount_cents' => abs( self::cents( $refund->get_amount() ) ),
				'lines'        => $refunded,
			);
		}
		$buyer = Agend_Course_Shop_Client::buyer( (int) $order->get_customer_id() );
		return array(
			'order_id'    => (string) $order->get_id(),
			'number'      => (string) $order->get_order_number(),
			'status'      => (string) $order->get_status(),
			'currency'    => (string) $order->get_currency(),
			'created_at'  => self::date( $order->get_date_created() ),
			'paid_at'     => self::is_awaiting_cash( $order ) ? null : self::date( $order->get_date_paid() ),
			'total_cents' => self::cents( $order->get_total() ),
			'buyer'       => null === $buyer ? null : array_merge(
				$buyer,
				array(
					'email'      => (string) $order->get_billing_email(),
					'first_name' => (string) $order->get_billing_first_name(),
					'last_name'  => (string) $order->get_billing_last_name(),
				)
			),
			'lines'       => $lines,
			'refunds'     => $refunds,
		);
	}

	/**
	 * Converts a decimal amount to cents.
	 *
	 * @param mixed $amount Amount.
	 */
	private static function cents( $amount ): int {
		return (int) round( (float) $amount * 100 );
	}

	/**
	 * Checks for an order that WooCommerce dates as paid before the money arrives.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function is_awaiting_cash( $order ): bool {
		$methods = (array) apply_filters( 'agend_course_shop_pay_later_methods', array( 'cod' ) );
		return in_array( $order->get_payment_method(), $methods, true ) && ! $order->has_status( array( 'completed', 'refunded' ) );
	}

	/**
	 * Formats a date in UTC.
	 *
	 * @param WC_DateTime|null $date Date.
	 */
	private static function date( $date ): ?string {
		return $date ? gmdate( 'Y-m-d\TH:i:s\Z', $date->getTimestamp() ) : null;
	}

	/**
	 * Links the buyer to the courses in their order.
	 *
	 * @param int $order_id Order id.
	 */
	public static function show_courses( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order || (int) $order->get_customer_id() !== get_current_user_id() || 0 === get_current_user_id() || ! self::watched( $order ) ) {
			return;
		}
		$answers = get_transient( self::RESULT . $order->get_id() );
		$state   = array();
		foreach ( is_array( $answers ) ? $answers : array() as $answer ) {
			$state[ (string) ( $answer['line_id'] ?? '' ) ] = (string) ( $answer['outcome'] ?? '' );
		}
		echo '<section class="agend-course-shop"><h2>' . esc_html__( 'Your courses', 'agend-course-shop' ) . '</h2><ul>';
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( '' === (string) wc_get_order_item_meta( $item->get_id(), self::LINE_META, true ) ) {
				continue;
			}
			$offer = Agend_Course_Shop_Offers::find( (int) $item->get_product_id(), (int) $item->get_variation_id() );
			$ready = 'granted' === ( $state[ (string) $item->get_id() ] ?? '' );
			echo '<li>' . esc_html( $item->get_name() ) . ' ';
			if ( ! $order->is_paid() || self::is_awaiting_cash( $order ) ) {
				esc_html_e( 'Your access starts once your payment is confirmed.', 'agend-course-shop' );
			} elseif ( ! $ready ) {
				esc_html_e( 'Payment received. We are preparing your access, and you do not need to pay again.', 'agend-course-shop' );
			} else {
				foreach ( (array) ( $offer['courses'] ?? array() ) as $course ) {
					$link = agend_apps_lms_member_course_link( (string) ( $course['slug'] ?? '' ) );
					if ( '' !== $link ) {
						echo '<a class="button" href="' . esc_url( $link ) . '">' . esc_html__( 'Open course', 'agend-course-shop' ) . '</a> ';
					}
				}
			}
			echo '</li>';
		}
		echo '</ul></section>';
	}
}
