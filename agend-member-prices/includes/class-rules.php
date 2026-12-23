<?php
/**
 * Works out a member's price. Reads and writes nothing.
 *
 * @package Agend_Member_Prices
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Pure rules. */
final class Agend_Member_Prices_Rules {
	const CURRENT = array( 'active', 'grace' );

	/**
	 * Finds the rules that cover a product, whoever is buying.
	 *
	 * @param array $rules      Saved rules.
	 * @param int[] $products   The product and, for a variation, its parent.
	 * @param int[] $categories The product's categories and their parents.
	 * @return array
	 */
	public static function covering( array $rules, array $products, array $categories ): array {
		return array_values(
			array_filter(
				$rules,
				static function ( array $rule ) use ( $products, $categories ): bool {
					if ( ! $rule['products'] && ! $rule['categories'] ) {
						return true;
					}
					return array_intersect( $rule['products'], $products ) || array_intersect( $rule['categories'], $categories );
				}
			)
		);
	}

	/**
	 * Keeps the rules a person's current memberships give them.
	 *
	 * @param array $rules    Rules that cover the product.
	 * @param array $holdings Memberships: `tier`, `status`, `seat`.
	 * @return array
	 */
	public static function earned( array $rules, array $holdings ): array {
		return array_values(
			array_filter(
				$rules,
				static function ( array $rule ) use ( $holdings ): bool {
					foreach ( $holdings as $holding ) {
						if ( $holding['tier'] === $rule['tier'] && in_array( $holding['status'], self::CURRENT, true ) && ( 'any' === $rule['who'] || ( 'seat' === $rule['who'] ) === $holding['seat'] ) ) {
							return true;
						}
					}
					return false;
				}
			)
		);
	}

	/**
	 * Takes the rules off a price. Without stacking the lowest single result wins.
	 *
	 * @param float $price     Price before any member rule.
	 * @param array $rules     Rules the person has earned, in saved order.
	 * @param bool  $stack     Whether every rule comes off, one after another.
	 * @param int   $precision Decimal places kept while calculating.
	 */
	public static function price( float $price, array $rules, bool $stack, int $precision = 6 ): float {
		$best = $price;
		foreach ( $rules as $rule ) {
			$from  = $stack ? $best : $price;
			$after = max( 0.0, 'percentage' === $rule['type'] ? $from * ( 100 - $rule['value'] ) / 100 : $from - $rule['value'] );
			$best  = min( $best, $after );
		}
		return round( $best, $precision, PHP_ROUND_HALF_DOWN );
	}
}
