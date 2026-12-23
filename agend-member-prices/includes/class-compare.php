<?php
/**
 * Copies the rules out of WooCommerce Memberships, and checks both give every member the same price.
 *
 * @package Agend_Member_Prices
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Copy and comparison. It changes no order, price or membership. */
final class Agend_Member_Prices_Compare {
	const RESULT = 'agend_member_prices_comparison';

	/** Checks WooCommerce Memberships is running. */
	public static function available(): bool {
		return function_exists( 'wc_memberships' ) && function_exists( 'wc_memberships_get_user_active_memberships' );
	}

	/** Gets the discount rules WooCommerce Memberships uses. */
	public static function source_rules(): array {
		return array_values( array_filter( (array) get_option( 'wc_memberships_rules', array() ), static fn( $rule ): bool => is_array( $rule ) && 'purchasing_discount' === ( $rule['rule_type'] ?? '' ) && 'yes' === ( $rule['active'] ?? '' ) ) );
	}

	/**
	 * Turns those rules into Agend rules, using the plan each one matches.
	 *
	 * @param array $plans Agend plan id by WooCommerce Memberships plan id.
	 * @return array{changes: array, left: string[]} Settings to save, and what could not be copied.
	 */
	public static function copy( array $plans ): array {
		$rules = array();
		$left  = array();
		foreach ( self::source_rules() as $rule ) {
			$plan     = (int) $rule['membership_plan_id'];
			$taxonomy = 'taxonomy' === $rule['content_type'];
			if ( empty( $plans[ $plan ] ) ) {
				/* translators: %s: plan name. */
				$left[] = sprintf( __( 'No Agend plan is chosen for %s.', 'agend-member-prices' ), get_the_title( $plan ) );
			} elseif ( $taxonomy ? 'product_cat' !== $rule['content_type_name'] : 'product' !== $rule['content_type_name'] ) {
				/* translators: 1: plan name, 2: kind of content. */
				$left[] = sprintf( __( 'A discount for %1$s covers %2$s, which is not a product or product category.', 'agend-member-prices' ), get_the_title( $plan ), $rule['content_type_name'] );
			} else {
				$ids     = (array) $rule['object_ids'];
				$rules[] = array(
					'id'         => (string) $rule['id'],
					'tier'       => $plans[ $plan ],
					'who'        => 'any',
					'products'   => $taxonomy ? array() : $ids,
					'categories' => $taxonomy ? $ids : array(),
					'type'       => $rule['discount_type'],
					'value'      => $rule['discount_amount'],
				);
			}
		}
		return array(
			'changes' => array(
				'plans'        => $plans,
				'rules'        => $rules,
				'stack'        => (bool) apply_filters( 'wc_memberships_allow_cumulative_member_discounts', true, 0, null ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Asks WooCommerce Memberships for its own setting.
				'skip_on_sale' => 'yes' === get_option( 'wc_memberships_exclude_on_sale_products_from_member_discounts', 'no' ),
				'excluded'     => get_posts(
					array(
						'post_type'   => array( 'product', 'product_variation' ),
						'post_status' => 'any',
						'numberposts' => -1,
						'fields'      => 'ids',
						'meta_key'    => '_wc_memberships_exclude_discounts', // phpcs:ignore WordPress.DB.SlowDBQuery -- Run by staff, once.
						'meta_value'  => 'yes', // phpcs:ignore WordPress.DB.SlowDBQuery
					)
				),
			),
			'left'    => array_values( array_unique( $left ) ),
		);
	}

	/**
	 * Compares every member's price on every product either side discounts. People with the same plans on both sides are priced once.
	 *
	 * @param callable|null $tick Called for each person read.
	 * @return array The saved result.
	 */
	public static function run( ?callable $tick = null ): array {
		$settings = Agend_Member_Prices_Settings::get();
		$groups   = array();
		$unknown  = array();
		foreach ( self::people() as $user_id ) {
			$plans = array_map( static fn( $membership ): int => (int) $membership->get_plan_id(), wc_memberships_get_user_active_memberships( $user_id ) );
			sort( $plans );
			$holdings = Agend_Member_Prices_Standing::of( $user_id, 0 );
			if ( $tick ) {
				$tick();
			}
			if ( is_wp_error( $holdings ) ) {
				$unknown[] = $user_id;
				continue;
			}
			$holdings = array_filter( $holdings, static fn( array $h ): bool => in_array( $h['status'], Agend_Member_Prices_Rules::CURRENT, true ) );
			$holdings = array_map( static fn( array $h ): string => $h['tier'] . ( $h['seat'] ? ':seat' : ':own' ), $holdings );
			sort( $holdings );
			$groups[ wp_json_encode( array( $plans, $holdings ) ) ][] = $user_id;
		}
		$different = array();
		$checked   = 0;
		foreach ( $groups as $users ) {
			foreach ( self::products() as $product ) {
				$prices = self::pair( $product, $users[0], $settings );
				++$checked;
				if ( abs( $prices[0] - $prices[1] ) >= 0.005 ) {
					$different[] = array(
						'product' => $product->get_id(),
						'before'  => $prices[0],
						'after'   => $prices[1],
						'users'   => $users,
					);
				}
			}
		}
		$result = array(
			'at'        => time(),
			'rules'     => self::fingerprint( $settings ),
			'people'    => array_sum( array_map( 'count', $groups ) ) + count( $unknown ),
			'prices'    => $checked,
			'different' => $different,
			'unknown'   => $unknown,
		);
		update_option( self::RESULT, $result, false );
		return $result;
	}

	/**
	 * Gets both prices for one person: WooCommerce Memberships, then Agend.
	 *
	 * @return float[]
	 */
	public static function pair( WC_Product $product, int $user_id, array $settings ): array {
		$base     = (float) $product->get_price( 'edit' );
		$discount = wc_memberships()->get_member_discounts_instance();
		$before   = $discount->is_product_excluded_from_member_discounts( $product ) ? null : $discount->get_discounted_price( $base, $product, $user_id );
		$holdings = Agend_Member_Prices_Standing::of( $user_id );
		$rules    = is_wp_error( $holdings ) ? array() : Agend_Member_Prices_Rules::earned( Agend_Member_Prices_Shop::covering( $product ), $holdings );
		return array( is_numeric( $before ) ? (float) $before : $base, $rules ? (float) Agend_Member_Prices_Shop::reduce( $base, $rules ) : $base );
	}

	/** Identifies the rules a comparison covered, so changing them makes it out of date. */
	public static function fingerprint( array $settings ): string {
		return md5( (string) wp_json_encode( array( $settings['rules'], $settings['excluded'], $settings['stack'], $settings['skip_on_sale'], self::source_rules() ) ) );
	}

	/** Finds a reason prices should not go live yet. */
	public static function blocker(): string {
		if ( ! self::available() || ! self::source_rules() ) {
			return '';
		}
		$result = get_option( self::RESULT, array() );
		if ( ! $result || self::fingerprint( Agend_Member_Prices_Settings::get() ) !== $result['rules'] ) {
			return __( 'Compare prices with WooCommerce Memberships first.', 'agend-member-prices' );
		}
		return $result['different'] || $result['unknown'] ? __( 'The last comparison found differences, or people Agend could not answer for.', 'agend-member-prices' ) : '';
	}

	/** Everyone with an active membership in either system. */
	private static function people(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One column, run by staff.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_author FROM {$wpdb->posts} WHERE post_type = 'wc_user_membership' AND post_author > 0 UNION SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value <> ''", Agend_Member_Prices_Standing::LINK ) );
		return array_map( 'intval', $ids );
	}

	/** Every product and variation that either side discounts. */
	private static function products(): array {
		static $products = null;
		if ( null === $products ) {
			$source   = wc_memberships()->get_rules_instance();
			$products = array();
			foreach ( wc_get_products( array( 'limit' => -1, 'status' => array( 'publish', 'private' ), 'type' => array_merge( array_keys( wc_get_product_types() ), array( 'variation' ) ) ) ) as $product ) {
				if ( '' !== $product->get_price( 'edit' ) && ( Agend_Member_Prices_Shop::covering( $product ) || $source->get_product_purchasing_discount_rules( $product->get_id() ) ) ) {
					$products[] = $product;
				}
			}
		}
		return $products;
	}
}
