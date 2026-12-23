<?php
/**
 * Decides what happened to an old membership order. Reads and writes nothing.
 *
 * @package Agend_Old_Membership_Orders
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Pure rules. */
final class Agend_Old_Membership_Orders_Rules {
	const PAID = array( 'processing', 'completed' );
	const DEAD = array( 'cancelled', 'refunded', 'trash' );

	/**
	 * Says whether money can still move on an order when memberships switch.
	 *
	 * @param string $status Order status.
	 * @param float  $left   What has been paid and not refunded.
	 */
	public static function matters( string $status, float $left ): bool {
		return in_array( $status, self::PAID, true ) ? $left > 0 : ! in_array( $status, self::DEAD, true ) && 'checkout-draft' !== $status;
	}

	/**
	 * Compares an order with how it was when last seen.
	 *
	 * @param array|null $was     `paid` and `refunds` (amount by refund id), or null for an order made after the switch.
	 * @param array      $now     The same, now, with `total` and `status`.
	 * @return array[] What happened: `key`, `kind`, `amount`.
	 */
	public static function changes( ?array $was, array $now ): array {
		$found = array();
		if ( null === $was ) {
			$found[] = array( 'key' => 'new', 'kind' => 'new', 'amount' => $now['total'] );
			$was     = array( 'paid' => false, 'refunds' => array() );
		}
		if ( $now['paid'] && ! $was['paid'] ) {
			$found[] = array( 'key' => 'paid', 'kind' => 'paid', 'amount' => $now['total'] );
		}
		foreach ( array_diff_key( $now['refunds'], $was['refunds'] ) as $id => $amount ) {
			$found[] = array( 'key' => 'refund:' . $id, 'kind' => 'refunded', 'amount' => $amount );
		}
		if ( ( $now['paid'] || $was['paid'] ) && in_array( $now['status'], self::DEAD, true ) && ! $now['refunds'] ) {
			$found[] = array( 'key' => 'reversed', 'kind' => 'reversed', 'amount' => $now['total'] );
		}
		return $found;
	}
}
