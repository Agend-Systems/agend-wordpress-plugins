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
	 * Works out how an order was at the switch, from its own dates. It may have changed before the list reached it.
	 *
	 * An order that is cancelled now and changed since the switch may have been cancelled before or since. Nothing on it says
	 * which, so it is marked unsure.
	 *
	 * @param array $now     The order now, with `changed_at`, `paid_at` and `refunded_at` (time by refund id).
	 * @param int   $started When the switch was.
	 */
	public static function before( array $now, int $started ): array {
		$later = array_filter( $now['refunded_at'], static fn( int $at ): bool => $at >= $started );
		return array(
			'unsure'  => $now['changed_at'] >= $started && in_array( $now['status'], self::DEAD, true ),
			'paid'    => $now['paid'] && ( ! $now['paid_at'] || $now['paid_at'] < $started ),
			'refunds' => array_diff_key( $now['refunds'], $later ),
		) + $now;
	}

	/**
	 * Compares an order with how it was when last seen.
	 *
	 * @param array|null $was     `status`, `paid` and `refunds` (amount by refund id), or null for an order made after the switch.
	 * @param array      $now     The same, now, with `total`.
	 * @param int        $places  Decimal places the shop works in.
	 * @return array[] What happened: `key`, `kind`, `amount`.
	 */
	public static function changes( ?array $was, array $now, int $places = 6 ): array {
		$found = array();
		if ( null === $was ) {
			$found[] = array( 'key' => 'new', 'kind' => 'new', 'amount' => $now['total'] );
			$was     = array( 'status' => '', 'paid' => false, 'refunds' => array() );
		}
		if ( $now['paid'] && ! $was['paid'] ) {
			$found[] = array( 'key' => 'paid', 'kind' => 'paid', 'amount' => $now['total'] );
		}
		foreach ( array_diff_key( $now['refunds'], $was['refunds'] ) as $id => $amount ) {
			$found[] = array( 'key' => 'refund:' . $id, 'kind' => 'refunded', 'amount' => $amount );
		}
		$left = round( $now['total'] - array_sum( $now['refunds'] ), $places );
		if ( ( $now['paid'] || $was['paid'] ) && $left > 0 && in_array( $now['status'], self::DEAD, true ) && ( ! empty( $was['unsure'] ) || ! in_array( $was['status'], self::DEAD, true ) ) ) {
			$found[] = array( 'key' => 'reversed', 'kind' => empty( $was['unsure'] ) ? 'reversed' : 'unsure', 'amount' => $left );
		}
		return $found;
	}
}
