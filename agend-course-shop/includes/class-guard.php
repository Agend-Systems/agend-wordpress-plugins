<?php
/**
 * Stops a course being sold to someone Agend would not give it to.
 *
 * @package Agend_Course_Shop
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Applies Agend's answer in the classic and block carts, checkouts and order-pay page. */
final class Agend_Course_Shop_Guard {
	const CACHE_SECONDS = 60;

	/** Registers every way a course can enter or leave a cart. */
	public static function register(): void {
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'validate_add' ), 20, 4 );
		add_action( 'woocommerce_store_api_validate_add_to_cart', array( __CLASS__, 'store_api_add' ), 20, 2 );
		add_action( 'woocommerce_check_cart_items', array( __CLASS__, 'check_cart' ) );
		add_action( 'woocommerce_store_api_cart_errors', array( __CLASS__, 'store_api_cart' ), 20, 2 );
		add_action( 'woocommerce_checkout_process', array( __CLASS__, 'check_checkout' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'store_api_checkout' ) );
		add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'check_order_payment' ) );
		add_filter( 'woocommerce_add_to_cart_redirect', array( __CLASS__, 'redirect_to_checkout' ), 20, 2 );
		add_filter( 'woocommerce_is_sold_individually', array( __CLASS__, 'sold_individually' ), 20, 2 );
	}

	/**
	 * Explains why this line cannot be bought, or returns '' when it can.
	 *
	 * @param int  $product_id   Product id.
	 * @param int  $variation_id Variation id, or 0.
	 * @param int  $quantity     Quantity in total.
	 * @param bool $fresh        Ask Agend again rather than reuse a recent answer.
	 * @param int  $order_id     The order being paid, or 0.
	 */
	public static function refusal( int $product_id, int $variation_id, int $quantity, bool $fresh = false, int $order_id = 0 ): string {
		$offer = Agend_Course_Shop_Offers::find( $product_id, $variation_id );
		if ( null === $offer ) {
			return '';
		}
		if ( ! Agend_Course_Shop_Offers::selling() ) {
			return __( 'This course cannot be bought right now. Please contact us.', 'agend-course-shop' );
		}
		if ( ! is_user_logged_in() ) {
			return __( 'Please sign in or create an account before buying this course.', 'agend-course-shop' );
		}
		if ( $quantity > 1 ) {
			return __( 'You can buy one place in this course, for yourself.', 'agend-course-shop' );
		}
		return self::message( self::action( $offer, $fresh, $order_id ) );
	}

	/**
	 * Asks Agend what this person may do with a course product.
	 *
	 * @param array $offer    Course product.
	 * @param bool  $fresh    Skip the recent answer.
	 * @param int   $order_id The order being paid, or 0.
	 */
	private static function action( array $offer, bool $fresh, int $order_id ): string {
		$user_id = get_current_user_id();
		$key     = 'agend_course_shop_' . md5( $user_id . '|' . $offer['product_id'] . '|' . ( $offer['variation_id'] ?? '' ) . '|' . $offer['mapping_revision'] );
		$cached  = $fresh ? false : get_transient( $key );
		if ( is_string( $cached ) ) {
			return $cached;
		}
		$answer = Agend_Course_Shop_Client::send(
			'purchase_check',
			array(
				'buyer'            => Agend_Course_Shop_Client::buyer( $user_id ),
				'product_id'       => (string) $offer['product_id'],
				'variation_id'     => $offer['variation_id'] ?? null,
				'mapping_revision' => (int) $offer['mapping_revision'],
				'order_id'         => $order_id > 0 ? (string) $order_id : null,
			),
			8
		);
		$action = 200 === $answer['status'] && is_string( $answer['body']['action'] ?? null ) ? $answer['body']['action'] : 'unconfirmed';
		if ( 200 === $answer['status'] ) {
			set_transient( $key, $action, self::CACHE_SECONDS );
		}
		return $action;
	}

	/**
	 * Turns an action into the reason a sale is refused.
	 *
	 * @param string $action Agend's answer.
	 */
	private static function message( string $action ): string {
		switch ( $action ) {
			case 'buy':
				return '';
			case 'sign_in':
				return __( 'Open the course once from its course page to connect your learning account, then come back to buy it.', 'agend-course-shop' );
			case 'continue':
				return __( 'You already have this course. Open it from the course page.', 'agend-course-shop' );
			case 'enrol_free':
				return __( 'This course is included for you at no cost. Enrol from the course page.', 'agend-course-shop' );
			case 'members_only':
				return __( 'This course is for members only.', 'agend-course-shop' );
			case 'preparing':
				return __( 'You have already ordered this course. We are preparing your access.', 'agend-course-shop' );
			case 'contact_us':
				return __( 'This course cannot be bought right now. Please contact us.', 'agend-course-shop' );
			default:
				return __( 'We could not confirm your price for this course, so you have not been charged. Please try again soon.', 'agend-course-shop' );
		}
	}

	/**
	 * Checks an addition to the classic cart.
	 *
	 * @param bool $valid        Result so far.
	 * @param int  $product_id   Product id.
	 * @param int  $quantity     Quantity being added.
	 * @param int  $variation_id Variation id.
	 */
	public static function validate_add( $valid, $product_id, $quantity, $variation_id = 0 ) {
		if ( ! $valid ) {
			return $valid;
		}
		$refusal = self::refusal( (int) $product_id, (int) $variation_id, (int) $quantity );
		if ( '' === $refusal ) {
			return $valid;
		}
		wc_add_notice( $refusal, 'error' );
		return false;
	}

	/**
	 * Checks an addition to the block cart.
	 *
	 * @param WC_Product $product Product.
	 * @param array      $request Request.
	 * @throws Exception When the course cannot be bought.
	 */
	public static function store_api_add( $product, $request ): void {
		$parent  = (int) $product->get_parent_id();
		$refusal = self::refusal( $parent > 0 ? $parent : (int) $product->get_id(), $parent > 0 ? (int) $product->get_id() : 0, (int) ( $request['quantity'] ?? 1 ) );
		if ( '' !== $refusal ) {
			throw new Exception( esc_html( $refusal ) );
		}
	}

	/**
	 * Collects the refusals for the current cart.
	 *
	 * @param WC_Cart $cart  Cart.
	 * @param bool    $fresh Ask Agend again.
	 * @return string[]
	 */
	private static function cart_refusals( $cart, bool $fresh ): array {
		$refusals = array();
		foreach ( $cart->get_cart() as $item ) {
			$refusal = self::refusal( (int) $item['product_id'], (int) ( $item['variation_id'] ?? 0 ), (int) $item['quantity'], $fresh );
			if ( '' !== $refusal ) {
				$refusals[] = $item['data']->get_name() . ': ' . $refusal;
			}
		}
		return array_values( array_unique( $refusals ) );
	}

	/** Shows refusals in the classic cart. */
	public static function check_cart(): void {
		foreach ( self::cart_refusals( WC()->cart, false ) as $refusal ) {
			if ( ! wc_has_notice( $refusal, 'error' ) ) {
				wc_add_notice( $refusal, 'error' );
			}
		}
	}

	/** Asks again as a classic checkout is submitted. */
	public static function check_checkout(): void {
		foreach ( self::cart_refusals( WC()->cart, true ) as $refusal ) {
			if ( ! wc_has_notice( $refusal, 'error' ) ) {
				wc_add_notice( $refusal, 'error' );
			}
		}
	}

	/**
	 * Reports refusals to the block cart and checkout.
	 *
	 * @param WP_Error $errors Errors.
	 * @param WC_Cart  $cart   Cart.
	 */
	public static function store_api_cart( $errors, $cart ): void {
		foreach ( self::cart_refusals( $cart, false ) as $refusal ) {
			$errors->add( 'agend_course_shop', $refusal );
		}
	}

	/**
	 * Asks again before a block checkout takes payment.
	 *
	 * @param WC_Order $order Order.
	 * @throws Exception When a course cannot be bought.
	 */
	public static function store_api_checkout( $order ): void {
		$refusal = self::order_refusal( $order );
		if ( '' !== $refusal ) {
			throw new Exception( esc_html( $refusal ) );
		}
	}

	/**
	 * Asks again before an existing order is paid.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function check_order_payment( $order ): void {
		$refusal = self::order_refusal( $order );
		if ( '' !== $refusal ) {
			wc_add_notice( $refusal, 'error' );
		}
	}

	/**
	 * Gets the first refusal for an order. A course order can only be paid by its own customer.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function order_refusal( $order ): string {
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$product_id   = (int) $item->get_product_id();
			$variation_id = (int) $item->get_variation_id();
			if ( null === Agend_Course_Shop_Offers::find( $product_id, $variation_id ) ) {
				continue;
			}
			if ( (int) $order->get_customer_id() !== get_current_user_id() ) {
				return __( 'Please sign in as the person who placed this order.', 'agend-course-shop' );
			}
			$refusal = self::refusal( $product_id, $variation_id, (int) $item->get_quantity(), true, (int) $order->get_id() );
			if ( '' !== $refusal ) {
				return $refusal;
			}
		}
		return '';
	}

	/**
	 * Takes a course buyer straight to checkout.
	 *
	 * @param string|false    $url     Redirect so far.
	 * @param WC_Product|null $product Added product.
	 */
	public static function redirect_to_checkout( $url, $product = null ) {
		if ( ! is_object( $product ) ) {
			return $url;
		}
		return self::is_course( $product ) ? wc_get_checkout_url() : $url;
	}

	/**
	 * Limits a course to one per cart.
	 *
	 * @param bool       $individually Result so far.
	 * @param WC_Product $product      Product.
	 */
	public static function sold_individually( $individually, $product ) {
		return $individually || self::is_course( $product );
	}

	/**
	 * Says whether a product opens a course.
	 *
	 * @param WC_Product $product Product.
	 */
	private static function is_course( $product ): bool {
		$parent = (int) $product->get_parent_id();
		return null !== Agend_Course_Shop_Offers::find( $parent > 0 ? $parent : (int) $product->get_id(), $parent > 0 ? (int) $product->get_id() : 0 );
	}
}
