<?php
/**
 * Applies member prices in the shop, cart and checkout.
 *
 * @package Agend_Member_Prices
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** WooCommerce hooks. */
final class Agend_Member_Prices_Shop {
	const NOTE = '_agend_member_price';

	/** Rules by product, for this request. */
	private static array $covering = array();

	/** Whether the original price is being read. */
	private static bool $plain = false;

	/** Registers the hooks when prices are live. */
	public static function register(): void {
		if ( ! Agend_Member_Prices_Settings::live() ) {
			return;
		}
		// Woo Memberships would take its own discount off as well.
		add_filter( 'wc_memberships_is_user_eligible_for_member_discounts', '__return_false', 1000 );
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		foreach ( array( 'product', 'product_variation' ) as $kind ) {
			add_filter( "woocommerce_{$kind}_get_price", array( __CLASS__, 'price' ), 999, 2 );
			add_filter( "woocommerce_{$kind}_get_sale_price", array( __CLASS__, 'sale_price' ), 999, 2 );
		}
		add_filter( 'woocommerce_variation_prices_price', array( __CLASS__, 'price' ), 999, 2 );
		add_filter( 'woocommerce_variation_prices_sale_price', array( __CLASS__, 'variation_sale_price' ), 999, 2 );
		add_filter( 'woocommerce_get_variation_prices_hash', array( __CLASS__, 'hash' ), 999 );
		add_action( 'woocommerce_check_cart_items', array( __CLASS__, 'check_cart' ) );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'check_checkout' ), 10, 2 );
		add_action( 'woocommerce_store_api_cart_errors', array( __CLASS__, 'check_block_cart' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'note' ), 10, 3 );
	}

	/** Gives the member price, or the price unchanged. */
	public static function price( $price, $product ) {
		if ( self::$plain || ! is_numeric( $price ) || ! $product instanceof WC_Product ) {
			return $price;
		}
		$rules = self::earned( $product, get_current_user_id() );
		return $rules ? self::reduce( (float) $price, $rules ) : $price;
	}

	/** Shows the member price as the sale price, so the standard price is crossed out. */
	public static function sale_price( $price, $product ) {
		return ! self::$plain && $product instanceof WC_Product && self::earned( $product, get_current_user_id() ) ? $product->get_price() : $price;
	}

	/** The same for the price range of a variable product. */
	public static function variation_sale_price( $price, $product ) {
		return $product instanceof WC_Product && self::earned( $product, get_current_user_id() ) ? self::price( $product->get_price( 'edit' ), $product ) : $price;
	}

	/** Keeps a member's variation prices out of everyone else's cache. */
	public static function hash( $hash ) {
		$user_id  = get_current_user_id();
		$holdings = $user_id ? Agend_Member_Prices_Standing::of( $user_id ) : array();
		if ( $holdings && ! is_wp_error( $holdings ) ) {
			$hash   = (array) $hash;
			$hash[] = md5( (string) wp_json_encode( array( $holdings, Agend_Member_Prices_Settings::get()['revision'] ) ) );
		}
		return $hash;
	}

	/**
	 * Gets the rules a person has earned on a product.
	 *
	 * @param WC_Product $product Product.
	 * @param int        $user_id WordPress user.
	 */
	public static function earned( WC_Product $product, int $user_id ): array {
		$rules = $user_id ? self::covering( $product ) : array();
		if ( ! $rules ) {
			return array();
		}
		$holdings = Agend_Member_Prices_Standing::of( $user_id );
		return is_wp_error( $holdings ) ? array() : Agend_Member_Prices_Rules::earned( $rules, $holdings );
	}

	/** Takes rules off a price. */
	public static function reduce( float $price, array $rules ): string {
		return wc_format_decimal( Agend_Member_Prices_Rules::price( $price, $rules, (bool) Agend_Member_Prices_Settings::get()['stack'], wc_get_rounding_precision() ), wc_get_price_decimals() );
	}

	/** Finds the rules for a product, whoever is buying. */
	public static function covering( WC_Product $product ): array {
		$id = $product->get_id();
		if ( ! isset( self::$covering[ $id ] ) ) {
			$settings   = Agend_Member_Prices_Settings::get();
			$products   = array_filter( array( $id, $product->get_parent_id() ) );
			$categories = array();
			foreach ( wc_get_product_term_ids( $product->get_parent_id() ? $product->get_parent_id() : $id, 'product_cat' ) as $category ) {
				$categories = array_merge( $categories, array( (int) $category ), get_ancestors( $category, 'product_cat', 'taxonomy' ) );
			}
			self::$covering[ $id ] = in_array( $id, $settings['excluded'], true ) || ( $settings['skip_on_sale'] && self::on_sale( $product ) ) ? array() : Agend_Member_Prices_Rules::covering( $settings['rules'], $products, $categories );
		}
		return self::$covering[ $id ];
	}

	/** Checks for a shop sale, before member prices. */
	private static function on_sale( WC_Product $product ): bool {
		self::$plain = true;
		try {
			return $product->is_on_sale( 'edit' );
		} finally {
			self::$plain = false;
		}
	}

	/** Checks the cart page. It accepts an answer up to a minute old. */
	public static function check_cart(): void {
		$problem = self::problem( WC()->cart, MINUTE_IN_SECONDS );
		if ( $problem && ! wc_has_notice( $problem, 'error' ) ) {
			wc_add_notice( $problem, 'error' );
		}
	}

	/** Checks once more as the order is placed, with a new answer. */
	public static function check_checkout( $data, $errors ): void {
		$problem = self::problem( WC()->cart, 0 );
		if ( $problem && $errors instanceof WP_Error ) {
			$errors->add( 'agend_member_price', $problem );
		}
	}

	/** The same for the block cart and checkout. */
	public static function check_block_cart( $errors, $cart ): void {
		$placing = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] && false !== strpos( (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), '/checkout' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared only.
		$problem = self::problem( $cart, $placing ? 0 : MINUTE_IN_SECONDS );
		if ( $problem && $errors instanceof WP_Error ) {
			$errors->add( 'agend_member_price', $problem );
		}
	}

	/**
	 * Finds a reason not to take payment: the member price is unknown, or has changed since the total was shown.
	 *
	 * @param WC_Cart $cart Cart.
	 * @param int     $age  Oldest answer to accept.
	 */
	private static function problem( $cart, int $age ): string {
		$user_id = get_current_user_id();
		$items   = $user_id && $cart instanceof WC_Cart ? array_filter( $cart->get_cart(), static fn( $item ): bool => $item['data'] instanceof WC_Product && self::covering( $item['data'] ) ) : array();
		if ( ! $items ) {
			return '';
		}
		$shown    = Agend_Member_Prices_Standing::of( $user_id );
		$holdings = Agend_Member_Prices_Standing::of( $user_id, $age );
		if ( is_wp_error( $holdings ) ) {
			return __( 'We could not confirm your member price just now. Nothing has been charged. Please try again in a minute.', 'agend-member-prices' );
		}
		foreach ( $items as $item ) {
			$rules = self::covering( $item['data'] );
			if ( is_wp_error( $shown ) || Agend_Member_Prices_Rules::earned( $rules, $shown ) !== Agend_Member_Prices_Rules::earned( $rules, $holdings ) ) {
				$cart->calculate_totals();
				return __( 'Your member price has changed. Please check the new total, then place the order again.', 'agend-member-prices' );
			}
		}
		return '';
	}

	/** Records on the order line which rules set the price. */
	public static function note( $line, $key, $values ): void {
		$product = $values['data'] ?? null;
		$rules   = $product instanceof WC_Product ? self::earned( $product, get_current_user_id() ) : array();
		if ( $rules ) {
			self::$plain = true;
			$standard    = $product->get_price();
			self::$plain = false;
			$line->add_meta_data(
				self::NOTE,
				wp_json_encode(
					array(
						'standard' => $standard,
						'revision' => Agend_Member_Prices_Settings::get()['revision'],
						'rules'    => array_map( static fn( array $rule ): array => array_intersect_key( $rule, array_flip( array( 'id', 'tier', 'who', 'type', 'value' ) ) ), $rules ),
					)
				),
				true
			);
		}
	}
}
