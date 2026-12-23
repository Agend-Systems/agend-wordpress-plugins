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
	const SEEN = 'agend_member_price_seen';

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
		}
		add_filter( 'woocommerce_variation_prices_price', array( __CLASS__, 'price' ), 999, 2 );
		add_filter( 'woocommerce_get_price_html', array( __CLASS__, 'html' ), 999, 2 );
		add_filter( 'woocommerce_get_variation_prices_hash', array( __CLASS__, 'hash' ), 999 );
		add_action( 'woocommerce_check_cart_items', array( __CLASS__, 'check_cart' ) );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'check_checkout' ), 10, 2 );
		add_action( 'woocommerce_store_api_cart_errors', array( __CLASS__, 'check_block_cart' ), 10, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'check_order' ), 1, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'check_block_order' ), 1 );
		add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'check_existing_order' ) );
		add_action( 'woocommerce_review_order_before_submit', array( __CLASS__, 'field' ) );
		add_action( 'woocommerce_after_cart_totals', array( __CLASS__, 'remember' ) );
		add_action( 'woocommerce_review_order_after_order_total', array( __CLASS__, 'remember' ) );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'remember_answer' ), 10, 3 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'note' ), 10, 3 );
	}

	/** Gives the member price, or the price unchanged. */
	public static function price( $price, $product ) {
		if ( self::$plain || ! is_numeric( $price ) || ! $product instanceof WC_Product || ! self::shopping() ) {
			return $price;
		}
		$rules = self::earned( $product, get_current_user_id() );
		return $rules ? self::reduce( (float) $price, $rules ) : $price;
	}

	/** Shows the standard price crossed out. The product is not put on sale, because that would turn away coupons. */
	public static function html( $html, $product ) {
		if ( ! $product instanceof WC_Product || $product->is_type( array( 'variable', 'grouped' ) ) || ! self::shopping() || ! self::earned( $product, get_current_user_id() ) ) {
			return $html;
		}
		$member   = wc_get_price_to_display( $product );
		$standard = wc_get_price_to_display( $product, array( 'price' => self::standard( $product ) ) );
		return $standard > $member ? wc_format_sale_price( $standard, $member ) . $product->get_price_suffix() : $html;
	}

	/** Gets the price before member rules. */
	private static function standard( WC_Product $product ): string {
		$was         = self::$plain;
		self::$plain = true;
		try {
			return (string) $product->get_price();
		} finally {
			self::$plain = $was;
		}
	}

	/** Checks the person signed in is the one buying. Staff who edit an order are not. */
	private static function shopping(): bool {
		if ( wp_doing_ajax() ) {
			// phpcs:ignore WordPress.Security.NonceVerification -- Read only, and it only withholds a discount.
			$action = sanitize_key( wp_unslash( $_REQUEST['action'] ?? '' ) );
			return 0 !== strpos( (string) wp_get_referer(), admin_url() ) && ! ( 0 === strpos( $action, 'woocommerce_' ) && current_user_can( 'edit_shop_orders' ) );
		}
		return ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || false !== strpos( (string) ( $GLOBALS['wp']->query_vars['rest_route'] ?? '' ), '/wc/store' );
	}

	/** Keeps a member's variation prices out of everyone else's cache. */
	public static function hash( $hash ) {
		$user_id  = self::shopping() ? get_current_user_id() : 0;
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
			self::$covering[ $id ] = array_intersect( $products, $settings['excluded'] ) || ( $settings['skip_on_sale'] && self::on_sale( $product ) ) ? array() : Agend_Member_Prices_Rules::covering( $settings['rules'], $products, $categories );
		}
		return self::$covering[ $id ];
	}

	/** Checks for a shop sale. A variable product is never charged itself, and asking it would fill its price cache. */
	private static function on_sale( WC_Product $product ): bool {
		return ! $product->is_type( 'variable' ) && $product->is_on_sale( 'edit' );
	}

	/** Checks the cart. It accepts an answer up to a minute old, because the order is checked again before payment. */
	public static function check_cart(): void {
		$problem = self::problem( self::lines( WC()->cart ), get_current_user_id(), MINUTE_IN_SECONDS );
		if ( $problem && ! wc_has_notice( $problem, 'error' ) ) {
			wc_add_notice( $problem, 'error' );
		}
	}

	/** The same for the block cart and checkout. */
	public static function check_block_cart( $errors, $cart ): void {
		$problem = self::problem( self::lines( $cart ), get_current_user_id(), MINUTE_IN_SECONDS );
		if ( $problem && $errors instanceof WP_Error ) {
			$errors->add( 'agend_member_price', $problem );
		}
	}

	/** Checks the classic checkout with a new answer, before an order is made. */
	public static function check_checkout( $data, $errors ): void {
		$problem = self::problem( self::lines( WC()->cart ), get_current_user_id(), 0, self::seen() );
		if ( $problem && $errors instanceof WP_Error ) {
			$errors->add( 'agend_member_price', $problem );
		}
	}

	/**
	 * Checks a new order just before payment, after any account was made. The checkout shows the message.
	 *
	 * @throws Exception When payment must not be taken.
	 */
	public static function check_order( $order_id, $data, $order ): void {
		$problem = self::order_problem( $order, self::seen() );
		if ( $problem ) {
			throw new Exception( esc_html( $problem ) );
		}
	}

	/**
	 * The same for the block checkout, for a new or an existing order.
	 *
	 * @throws Automattic\WooCommerce\StoreApi\Exceptions\RouteException When payment must not be taken.
	 */
	public static function check_block_order( $order ): void {
		$new     = WC()->cart && ! WC()->cart->is_empty() && $order->has_cart_hash( WC()->cart->get_cart_hash() );
		$problem = self::order_problem( $order, $new ? self::seen() : null );
		if ( $problem ) {
			// The answer to a 409 carries the cart, so the buyer sees the new total.
			self::remember();
			throw new Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'agend_member_price', esc_html( $problem ), 409 );
		}
	}

	/** Checks an order that is paid later, from its own page. An error notice stops the payment. */
	public static function check_existing_order( $order ): void {
		$problem = self::order_problem( $order, null );
		if ( $problem ) {
			wc_add_notice( $problem, 'error' );
		}
	}

	/** Checks what an order charges against what its customer holds now. Orders staff made keep the price staff gave. */
	private static function order_problem( $order, ?string $seen ): string {
		if ( ! $order instanceof WC_Order || ! in_array( $order->get_created_via(), array( 'checkout', 'store-api' ), true ) ) {
			return '';
		}
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			$note    = json_decode( (string) $item->get_meta( self::NOTE ), true );
			$charged = is_array( $note ) ? $note['rules'] : array();
			if ( $product && ( $charged || self::covering( $product ) ) ) {
				$lines[] = array( $product, $charged );
			}
		}
		return self::problem( $lines, $order->get_customer_id(), 15, $seen );
	}

	/** Lists the lines of a cart that a member rule covers, with the rules their price came from. */
	private static function lines( $cart ): array {
		$lines = array();
		foreach ( $cart instanceof WC_Cart ? $cart->get_cart() : array() as $item ) {
			if ( $item['data'] instanceof WC_Product && self::covering( $item['data'] ) ) {
				$lines[] = array( $item['data'], self::brief( self::earned( $item['data'], get_current_user_id() ) ) );
			}
		}
		return $lines;
	}

	/**
	 * Finds a reason not to take payment: the member price is unknown, or is not the one charged or shown.
	 *
	 * @param array       $lines   Products that a member rule covers, each with the rules its price came from.
	 * @param int         $user_id The buyer.
	 * @param int         $age     Oldest answer to accept, in seconds.
	 * @param string|null $seen    The prices last shown to the buyer, when known.
	 */
	private static function problem( array $lines, int $user_id, int $age, ?string $seen = null ): string {
		if ( ! $lines || ! $user_id ) {
			return '';
		}
		$holdings = Agend_Member_Prices_Standing::of( $user_id, $age );
		if ( is_wp_error( $holdings ) ) {
			return __( 'We could not confirm your member price just now. Nothing has been charged. Please try again in a minute.', 'agend-member-prices' );
		}
		$now     = array();
		$changed = false;
		foreach ( $lines as list( $product, $charged ) ) {
			$rules   = self::brief( Agend_Member_Prices_Rules::earned( self::covering( $product ), $holdings ) );
			$changed = $changed || self::sign( $rules ) !== self::sign( $charged );
			$now[]   = array( $product, $rules );
		}
		if ( ! $changed && ( null === $seen || self::quote( $now ) === $seen ) ) {
			return '';
		}
		if ( WC()->cart ) {
			WC()->cart->calculate_totals();
		}
		if ( WC()->session ) {
			// Tells the classic checkout to fetch its totals again.
			WC()->session->set( 'refresh_totals', true );
		}
		return __( 'Your member price has changed. Nothing has been charged. Please check the new total and order again.', 'agend-member-prices' );
	}

	/** Keeps the parts of rules that decide a price. */
	private static function brief( array $rules ): array {
		return array_map( static fn( array $rule ): array => array_intersect_key( $rule, array_flip( array( 'id', 'tier', 'who', 'type', 'value' ) ) ), $rules );
	}

	/** Makes rules comparable, however they were stored. */
	private static function sign( array $rules ): string {
		return (string) wp_json_encode( array_map( static fn( array $rule ): array => array( (string) $rule['id'], (string) $rule['type'], (float) $rule['value'] ), $rules ) );
	}

	/** Makes a short code for the member prices of some lines. */
	private static function quote( array $lines ): string {
		$parts = array_map( static fn( array $line ): string => $line[0]->get_id() . self::sign( $line[1] ), $lines );
		sort( $parts );
		return md5( implode( '|', $parts ) );
	}

	/** Puts the code for the prices on show in the classic checkout form. */
	public static function field(): void {
		echo '<input type="hidden" name="' . esc_attr( self::SEEN ) . '" value="' . esc_attr( self::quote( self::lines( WC()->cart ) ) ) . '" />';
	}

	/** Gets the code for the prices last shown: from the form, or the last page or cart answer sent. */
	private static function seen(): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce checks the checkout form. This only stops a payment.
		$seen = isset( $_POST[ self::SEEN ] ) ? sanitize_key( wp_unslash( $_POST[ self::SEEN ] ) ) : ( WC()->session ? WC()->session->get( self::SEEN ) : null );
		return is_string( $seen ) ? $seen : null;
	}

	/** Remembers the prices this request shows. */
	public static function remember(): void {
		if ( WC()->session && WC()->cart && did_action( 'woocommerce_after_calculate_totals' ) ) {
			WC()->session->set( self::SEEN, self::quote( self::lines( WC()->cart ) ) );
		}
	}

	/** Remembers them for an answer to the block cart or checkout, except while an order is placed. */
	public static function remember_answer( $response, $handler, $request ) {
		if ( 0 === strpos( $request->get_route(), '/wc/store' ) && ! ( 'POST' === $request->get_method() && false !== strpos( $request->get_route(), '/checkout' ) ) ) {
			self::remember();
		}
		return $response;
	}

	/** Records on the order line which rules set the price. */
	public static function note( $line, $key, $values ): void {
		$product = $values['data'] ?? null;
		$rules   = $product instanceof WC_Product ? self::earned( $product, get_current_user_id() ) : array();
		if ( $rules ) {
			$line->add_meta_data(
				self::NOTE,
				wp_json_encode(
					array(
						'standard' => self::standard( $product ),
						'revision' => Agend_Member_Prices_Settings::get()['revision'],
						'rules'    => self::brief( $rules ),
					)
				),
				true
			);
		}
	}
}
