<?php
/**
 * The products Agend says this shop sells courses with.
 *
 * @package Agend_Course_Shop
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Collects and reads the course products. */
final class Agend_Course_Shop_Offers {
	const OPTION  = 'agend_course_shop_offers';
	const MAX_AGE = DAY_IN_SECONDS;

	/** Registers the regular collection. */
	public static function register(): void {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- Five minutes keeps a change from holding up sales.
		add_action( 'agend_course_shop_refresh', array( __CLASS__, 'refresh' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	/**
	 * Adds a five minute schedule.
	 *
	 * @param array $schedules Schedules.
	 */
	public static function schedules( array $schedules ): array {
		$schedules['agend_course_shop_five_minutes'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every five minutes', 'agend-course-shop' ),
		);
		return $schedules;
	}

	/** Keeps the collection scheduled. */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( 'agend_course_shop_refresh' ) ) {
			wp_schedule_event( time(), 'agend_course_shop_five_minutes', 'agend_course_shop_refresh' );
		}
	}

	/** Collects the products. A failed attempt keeps the last good list. */
	public static function refresh(): bool {
		$answer = Agend_Course_Shop_Client::send( 'offer_request', array( 'site_url' => home_url() ) );
		$stored = self::stored();
		if ( 200 !== $answer['status'] || ! isset( $answer['body']['offers'] ) || ! is_array( $answer['body']['offers'] ) ) {
			$stored['error'] = (string) ( $answer['body']['error'] ?? 'http_' . $answer['status'] );
			update_option( self::OPTION, $stored, false );
			return false;
		}
		update_option(
			self::OPTION,
			array(
				'collected_at'     => time(),
				'error'            => '',
				'orders_supported' => ! empty( $answer['body']['orders_supported'] ),
				'sales_enabled'    => ! empty( $answer['body']['sales_enabled'] ),
				'offers'           => $answer['body']['offers'],
				'withdrawn'        => is_array( $answer['body']['withdrawn'] ?? null ) ? $answer['body']['withdrawn'] : array(),
				'released'         => is_array( $answer['body']['released'] ?? null ) ? $answer['body']['released'] : array(),
			),
			false
		);
		return true;
	}

	/** Gets the stored list with every key present. */
	public static function stored(): array {
		$stored = get_option( self::OPTION, array() );
		return array_merge(
			array(
				'collected_at'     => 0,
				'error'            => '',
				'orders_supported' => false,
				'sales_enabled'    => false,
				'offers'           => array(),
				'withdrawn'        => array(),
				'released'         => array(),
			),
			is_array( $stored ) ? $stored : array()
		);
	}

	/** Says whether Agend can take orders and this shop's list is recent. */
	public static function selling(): bool {
		$stored = self::stored();
		return $stored['orders_supported'] && $stored['sales_enabled'] && time() - (int) $stored['collected_at'] < self::MAX_AGE;
	}

	/**
	 * Says whether Agend has stopped selling a course with this product. An exact variation wins over its parent.
	 *
	 * @param int $product_id   Product id.
	 * @param int $variation_id Variation id, or 0.
	 */
	public static function withdrawn( int $product_id, int $variation_id = 0 ): bool {
		$stored = self::stored();
		if ( self::lists( $stored['withdrawn'], $product_id, $variation_id ) ) {
			return true;
		}
		return $variation_id > 0
			&& ! self::lists( $stored['released'], $product_id, $variation_id )
			&& null === self::find( $product_id, $variation_id )
			&& self::lists( $stored['withdrawn'], $product_id, 0 );
	}

	/**
	 * Finds the course product for a cart or order line. An exact variation wins over its parent.
	 *
	 * @param int $product_id   Product id.
	 * @param int $variation_id Variation id, or 0.
	 */
	public static function find( int $product_id, int $variation_id = 0 ): ?array {
		$stored = self::stored();
		$parent = null;
		foreach ( $stored['offers'] as $offer ) {
			if ( (string) $product_id !== (string) ( $offer['product_id'] ?? '' ) ) {
				continue;
			}
			$variation = $offer['variation_id'] ?? null;
			if ( null === $variation ) {
				$parent = $offer;
			} elseif ( $variation_id > 0 && (string) $variation_id === (string) $variation ) {
				return $offer;
			}
		}
		if ( $variation_id > 0 && ( self::lists( $stored['withdrawn'], $product_id, $variation_id ) || self::lists( $stored['released'], $product_id, $variation_id ) ) ) {
			return null;
		}
		return $parent;
	}

	/**
	 * Says whether a list names exactly this product or variation.
	 *
	 * @param array $items        Products from Agend.
	 * @param int   $product_id   Product id.
	 * @param int   $variation_id Variation id, or 0 for the product itself.
	 */
	private static function lists( array $items, int $product_id, int $variation_id ): bool {
		foreach ( $items as $item ) {
			if ( (string) $product_id === (string) ( $item['product_id'] ?? '' ) && (string) $variation_id === (string) ( $item['variation_id'] ?? '0' ) ) {
				return true;
			}
		}
		return false;
	}
}
