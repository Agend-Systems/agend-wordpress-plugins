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
	const STAFF = '_agend_member_price_staff';

	/** Rules by product, for this request. */
	private static array $covering = array();

	/** Whether the original price is being read. */
	private static bool $plain = false;

	/** REST routes being answered, innermost last. One request can carry others. */
	private static array $routes = array();

	/** Memberships read by the checkout moments ago, for the order it makes. Used once. */
	private static array $just_read = array();

	/** Order lines staff are giving another price in this save. */
	private static array $repriced = array();

	/** Registers the hooks when prices are live. */
	public static function register(): void {
		if ( ! Agend_Member_Prices_Settings::live() ) {
			return;
		}
		// Woo Memberships would take its own discount off as well.
		add_filter( 'wc_memberships_is_user_eligible_for_member_discounts', '__return_false', 1000 );
		add_action( 'woocommerce_before_save_order_items', array( __CLASS__, 'staff_saving' ), 10, 2 );
		add_action( 'woocommerce_saved_order_items', array( __CLASS__, 'staff_saved' ) );
		add_action( 'woocommerce_rest_insert_shop_order_object', array( __CLASS__, 'staff_sent' ), 10, 2 );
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
		add_action( 'woocommerce_after_calculate_totals', array( __CLASS__, 'remember_ajax' ), 999 );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'enter' ), 1, 3 );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'leave' ), 999 );
		add_filter( 'rest_pre_echo_response', array( __CLASS__, 'remember_answer' ), 10, 3 );
		// The Stripe plugin's older wallet button pays an existing order without WooCommerce's own check.
		add_action( 'wc_ajax_wc_stripe_pay_for_order', array( __CLASS__, 'check_stripe_order' ), 1 );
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
		if ( self::$routes ) {
			return 0 === strpos( end( self::$routes ), '/wc/store' );
		}
		return ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || false !== strpos( (string) ( $GLOBALS['wp']->query_vars['rest_route'] ?? '' ), '/wc/store' );
	}

	/** Notes which REST request is being answered. */
	public static function enter( $response, $handler, $request ) {
		self::$routes[] = $request->get_route();
		return $response;
	}

	/** Goes back to the request around it. */
	public static function leave( $response ) {
		array_pop( self::$routes );
		return $response;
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
		$problem = self::cart_problem( WC()->cart, MINUTE_IN_SECONDS );
		if ( $problem && ! wc_has_notice( $problem, 'error' ) ) {
			wc_add_notice( $problem, 'error' );
		}
	}

	/** The same for the block cart and checkout. */
	public static function check_block_cart( $errors, $cart ): void {
		$problem = self::cart_problem( $cart, MINUTE_IN_SECONDS );
		if ( $problem && $errors instanceof WP_Error ) {
			$errors->add( 'agend_member_price', $problem );
		}
	}

	/** Checks the classic checkout with a new answer, before an order is made. */
	public static function check_checkout( $data, $errors ): void {
		$problem = self::cart_problem( WC()->cart, 0, self::seen() );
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
		$problem = self::order_problem( $order, true );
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
		$problem = self::order_problem( $order, WC()->cart && ! WC()->cart->is_empty() && $order->has_cart_hash( WC()->cart->get_cart_hash() ) );
		if ( $problem ) {
			// The answer to a 409 carries the cart, so the buyer sees the new total.
			self::remember();
			throw new Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'agend_member_price', esc_html( $problem ), 409 );
		}
	}

	/** Checks an order that is paid later, from its own page. An error notice stops the payment. */
	public static function check_existing_order( $order ): void {
		$problem = self::order_problem( $order, false );
		if ( $problem ) {
			wc_add_notice( $problem, 'error' );
		}
	}

	/** The same for the Stripe plugin's older wallet button. Without its nonce, that plugin refuses the request itself. */
	public static function check_stripe_order(): void {
		if ( ! check_ajax_referer( 'wc-stripe-pay-for-order', false, false ) ) {
			return;
		}
		$problem = self::order_problem( wc_get_order( absint( $_POST['order'] ?? $_POST['order_id'] ?? 0 ) ), false );
		if ( $problem ) {
			wp_send_json(
				array(
					'result'   => 'error',
					'messages' => $problem,
				)
			);
		}
	}

	/** Finds a reason to stop a cart. */
	private static function cart_problem( $cart, int $age, ?string $seen = null ): string {
		$lines = self::lines( $cart );
		$user  = get_current_user_id();
		if ( ! $lines || ! $user ) {
			return '';
		}
		$holdings = Agend_Member_Prices_Standing::of( $user, $age );
		if ( 0 === $age ) {
			self::$just_read = array( $user => $holdings );
		}
		if ( is_wp_error( $holdings ) ) {
			return self::unknown();
		}
		$due = self::due( $lines, $holdings );
		return self::match( $lines, $due ) && ( null === $seen || self::quote( $due ) === $seen ) ? '' : self::changed();
	}

	/**
	 * Checks what an order charges against what its customer should pay now.
	 *
	 * Orders staff made keep the price staff gave, and so does a line staff saved at another price. An order from before
	 * member prices were live has no note and keeps its price too. A new order has no exceptions.
	 *
	 * @param mixed $order Order.
	 * @param bool  $new   Whether the buyer is placing it now, so it must match the prices they were shown.
	 */
	private static function order_problem( $order, bool $new ): string {
		if ( ! $order instanceof WC_Order || ! in_array( $order->get_created_via(), array( 'checkout', 'store-api' ), true ) ) {
			return '';
		}
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			$note    = json_decode( (string) $item->get_meta( self::NOTE ), true );
			$noted   = is_array( $note ) && isset( $note['price'], $note['standard'], $note['subtotal'] );
			if ( ! $product || ( ! $noted && ( ! $new || ! self::covering( $product ) ) ) || ( ! $new && self::kept_by_staff( $item ) ) ) {
				continue;
			}
			$standard = $noted ? (float) $note['standard'] : (float) self::standard( $product );
			$lines[]  = array( $product, self::charged( $item, $noted ? $note : array(), $product ), $standard, (float) $item->get_quantity() );
		}
		$user = (int) $order->get_customer_id();
		if ( ! $lines || ! $user ) {
			return '';
		}
		$holdings        = self::$just_read[ $user ] ?? Agend_Member_Prices_Standing::of( $user, 0 );
		self::$just_read = array();
		if ( is_wp_error( $holdings ) ) {
			return self::unknown();
		}
		$due = self::due( $lines, $holdings );
		if ( self::match( $lines, $due ) && ( ! $new || self::seen() === self::quote( $due ) ) ) {
			return '';
		}
		return $new ? self::changed() : __( 'Your member price has changed since this order was made. Nothing has been charged. Please place a new order.', 'agend-member-prices' );
	}

	/** Works out the price of one that an order line really charges, in the same terms as the product price. */
	private static function charged( WC_Order_Item_Product $item, array $note, WC_Product $product ): float {
		$each = self::each( $item->get_subtotal(), $item->get_quantity() );
		$then = isset( $note['subtotal'] ) ? self::each( $note['subtotal'], $note['quantity'] ?? $item->get_quantity() ) : 0.0;
		if ( $then > 0 ) {
			// The note holds the same line as a product price and as a subtotal, so tax needs no working out here.
			return (float) $note['price'] * $each / $then;
		}
		$one = (float) wc_get_price_excluding_tax( $product, array( 'price' => 1 ) );
		return $one > 0 ? $each / $one : $each;
	}

	/** Gets the amount for one. */
	private static function each( $amount, $quantity ): float {
		return (float) $amount / max( 1, (float) $quantity );
	}

	/** Notes which lines staff are giving another price in the order screen, before it is saved. */
	public static function staff_saving( $order_id, $items ): void {
		self::$repriced = array();
		$order          = wc_get_order( $order_id );
		foreach ( $order instanceof WC_Order ? $order->get_items() : array() as $id => $item ) {
			$subtotal = $items['line_subtotal'][ $id ] ?? null;
			$quantity = $items['order_item_qty'][ $id ] ?? $item->get_quantity();
			// A price staff already gave stays theirs when they change only how many.
			if ( null !== $subtotal && ( self::kept_by_staff( $item ) || ! self::same( self::each( wc_format_decimal( $subtotal ), $quantity ), self::each( $item->get_subtotal(), $item->get_quantity() ) ) ) ) {
				self::$repriced[] = $id;
			}
		}
	}

	/** Remembers those prices once the order screen has saved them. */
	public static function staff_saved( $order_id ): void {
		self::approve( wc_get_order( $order_id ), self::$repriced );
		self::$repriced = array();
	}

	/** Remembers the prices staff send through the API. */
	public static function staff_sent( $order, $request ): void {
		$lines = array();
		foreach ( (array) $request->get_param( 'line_items' ) as $line ) {
			if ( isset( $line['id'] ) && ( isset( $line['subtotal'] ) || isset( $line['quantity'] ) ) ) {
				$lines[] = (int) $line['id'];
			}
		}
		self::approve( $order, $lines );
	}

	/** Marks lines as priced by staff. Putting back the price the buyer was given takes the mark off. */
	private static function approve( $order, array $lines ): void {
		if ( ! $lines || ! $order instanceof WC_Order || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		foreach ( $order->get_items() as $id => $item ) {
			$note = json_decode( (string) $item->get_meta( self::NOTE ), true );
			if ( ! in_array( $id, $lines, true ) || ! isset( $note['subtotal'] ) ) {
				continue;
			}
			if ( self::same( self::each( $item->get_subtotal(), $item->get_quantity() ), self::each( $note['subtotal'], $note['quantity'] ?? $item->get_quantity() ) ) ) {
				$item->delete_meta_data( self::STAFF );
			} else {
				$item->update_meta_data( self::STAFF, self::state( $item ) );
			}
			$item->save_meta_data();
		}
	}

	/** Describes what a line charges, to tell whether it has changed since. */
	private static function state( WC_Order_Item_Product $item ): string {
		return $item->get_quantity() . ':' . wc_format_decimal( $item->get_subtotal(), wc_get_rounding_precision() );
	}

	/** Checks a line still has the price staff gave it. */
	private static function kept_by_staff( WC_Order_Item_Product $item ): bool {
		return $item->get_meta( self::STAFF ) === self::state( $item );
	}

	/** Compares two amounts of money. */
	private static function same( $one, $other ): bool {
		return abs( (float) $one - (float) $other ) < pow( 10, -wc_get_rounding_precision() );
	}

	/** Lists the lines of a cart that a member rule covers: product, price charged, price before member rules and quantity. */
	private static function lines( $cart ): array {
		$lines = array();
		foreach ( $cart instanceof WC_Cart ? $cart->get_cart() : array() as $item ) {
			if ( $item['data'] instanceof WC_Product && self::covering( $item['data'] ) ) {
				$lines[] = array( $item['data'], (float) $item['data']->get_price(), (float) self::standard( $item['data'] ), (float) $item['quantity'] );
			}
		}
		return $lines;
	}

	/** Works out what the same lines should cost someone with these memberships. */
	private static function due( array $lines, array $holdings ): array {
		foreach ( $lines as &$line ) {
			$rules   = Agend_Member_Prices_Rules::earned( self::covering( $line[0] ), $holdings );
			$line[1] = $rules ? (float) self::reduce( $line[2], $rules ) : $line[2];
		}
		return $lines;
	}

	/** Checks each whole line comes to what is due, to the smallest amount the shop charges. */
	private static function match( array $lines, array $due ): bool {
		foreach ( $lines as $i => $line ) {
			if ( ! self::equal( $line[1] * $line[3], $due[ $i ][1] * $line[3] ) ) {
				return false;
			}
		}
		return true;
	}

	/** Checks two amounts are less than half the smallest amount the shop charges apart. */
	private static function equal( float $one, float $other ): bool {
		return abs( $one - $other ) < 0.5 * pow( 10, -wc_get_price_decimals() );
	}

	/** Says Agend did not answer. */
	private static function unknown(): string {
		return __( 'We could not confirm your member price just now. Nothing has been charged. Please try again in a minute.', 'agend-member-prices' );
	}

	/** Works out the cart again, and says its prices changed. */
	private static function changed(): string {
		if ( WC()->cart ) {
			WC()->cart->calculate_totals();
		}
		if ( WC()->session ) {
			// Tells the classic checkout to fetch its totals again.
			WC()->session->set( 'refresh_totals', true );
		}
		return __( 'Your member price has changed. Nothing has been charged. Please check the new total and order again.', 'agend-member-prices' );
	}

	/** Makes a short code for the prices of some lines. */
	private static function quote( array $lines ): string {
		$parts = array_map( static fn( array $line ): string => $line[0]->get_id() . ':' . wc_format_decimal( $line[1], wc_get_price_decimals() ), $lines );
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

	/** Remembers them for a shop AJAX answer, such as the totals a wallet button shows. Placing an order shows none. */
	public static function remember_ajax(): void {
		// phpcs:ignore WordPress.Security.NonceVerification -- Only names the request.
		$action = sanitize_key( wp_unslash( $_GET['wc-ajax'] ?? '' ) );
		if ( '' !== $action && ! preg_match( '/checkout$|create_order|pay_for_order/', $action ) ) {
			self::remember();
		}
	}

	/** Remembers them for the answer sent to the block cart or checkout. A request inside another one shows the buyer nothing. */
	public static function remember_answer( $result, $server, $request ) {
		$paths = array_merge( array( $request->get_route() ), array_column( (array) $request->get_param( 'requests' ), 'path' ) );
		if ( preg_grep( '#^/wc/store#', $paths ) && ! ( 'GET' !== $request->get_method() && preg_grep( '#/checkout#', $paths ) ) ) {
			// The request inside a batch is over, so say again that this is the shop.
			self::$routes[] = '/wc/store';
			self::remember();
			array_pop( self::$routes );
		}
		return $result;
	}

	/** Records on each covered order line what is charged, and the price before member rules. */
	public static function note( $line, $key, $values ): void {
		$product = $values['data'] ?? null;
		if ( ! $product instanceof WC_Product || ! self::covering( $product ) ) {
			return;
		}
		$price = (string) $product->get_price();
		// Something else may have changed the line after the price was set. The note must hold what is charged.
		$expected = (float) wc_get_price_excluding_tax(
			$product,
			array(
				'qty'   => $line->get_quantity(),
				'price' => $price,
			)
		);
		// Compared in the terms of the product price, which may include tax.
		$charged = $expected > 0 ? (float) $price * (float) $line->get_subtotal() / $expected : self::charged( $line, array(), $product );
		if ( ! self::equal( $charged * $line->get_quantity(), (float) $price * $line->get_quantity() ) ) {
			$price = wc_format_decimal( $charged );
		}
		$line->add_meta_data(
			self::NOTE,
			wp_json_encode(
				array(
					'price'    => $price,
					'standard' => self::standard( $product ),
					'subtotal' => (string) $line->get_subtotal(),
					'quantity' => $line->get_quantity(),
					'revision' => Agend_Member_Prices_Settings::get()['revision'],
					'rules'    => array_values( self::earned( $product, get_current_user_id() ) ),
				)
			),
			true
		);
	}
}
