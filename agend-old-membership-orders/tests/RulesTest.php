<?php
/**
 * What counts as a change to an old membership order.
 *
 * @package Agend\Tests
 */

declare( strict_types=1 );

namespace Agend\Tests\OldMembershipOrders;

use Agend\Tests\TestCase;
use Agend_Old_Membership_Orders_Rules as Rules;
use PHPUnit\Framework\Attributes\Test;

final class RulesTest extends TestCase {
	protected function setUp(): void {
		require_once AGEND_TESTS_ROOT . '/agend-old-membership-orders/includes/class-rules.php';
		parent::setUp();
	}

	private static function order( array $change = array() ): array {
		return $change + array( 'status' => 'pending', 'paid' => false, 'total' => 300.0, 'refunds' => array() );
	}

	private static function kinds( ?array $was, array $now ): array {
		return array_column( Rules::changes( $was, $now ), 'kind' );
	}

	#[Test]
	public function a_late_payment_is_found_once(): void {
		$paid = self::order( array( 'status' => 'completed', 'paid' => true ) );
		self::assertSame( array( 'paid' ), self::kinds( self::order(), $paid ) );
		self::assertSame( array(), self::kinds( $paid, $paid ) );
	}

	#[Test]
	public function each_refund_is_its_own_item(): void {
		$paid = self::order( array( 'status' => 'completed', 'paid' => true ) );
		$one  = self::order( array( 'status' => 'completed', 'paid' => true, 'refunds' => array( 7 => 50.0 ) ) );
		$two  = self::order( array( 'status' => 'refunded', 'paid' => true, 'refunds' => array( 7 => 50.0, 8 => 250.0 ) ) );
		self::assertSame( array( array( 'key' => 'refund:7', 'kind' => 'refunded', 'amount' => 50.0 ) ), Rules::changes( $paid, $one ) );
		self::assertSame( array( 'refund:8' ), array_column( Rules::changes( $one, $two ), 'key' ) );
	}

	#[Test]
	public function a_new_membership_order_is_found_even_before_it_is_paid(): void {
		self::assertSame( array( 'new' ), self::kinds( null, self::order() ) );
		self::assertSame( array( 'new', 'paid' ), self::kinds( null, self::order( array( 'status' => 'processing', 'paid' => true ) ) ) );
	}

	#[Test]
	public function a_paid_order_cancelled_without_a_refund_is_found_and_an_unpaid_one_is_not(): void {
		$paid = self::order( array( 'status' => 'processing', 'paid' => true ) );
		self::assertSame( array( 'reversed' ), self::kinds( $paid, self::order( array( 'status' => 'cancelled', 'paid' => true ) ) ) );
		self::assertSame( array(), self::kinds( self::order(), self::order( array( 'status' => 'cancelled' ) ) ) );
	}

	#[Test]
	public function only_orders_where_money_can_still_move_are_counted(): void {
		self::assertTrue( Rules::matters( 'on-hold', 0 ) );
		self::assertTrue( Rules::matters( 'completed', 10 ) );
		self::assertFalse( Rules::matters( 'completed', 0 ) );
		self::assertFalse( Rules::matters( 'cancelled', 0 ) );
	}

	#[Test]
	public function a_cancellation_after_a_part_refund_is_found_for_what_is_left(): void {
		$part = self::order( array( 'status' => 'completed', 'paid' => true, 'refunds' => array( 7 => 50.0 ) ) );
		$gone = array( 'status' => 'cancelled' ) + $part;
		self::assertSame( array( array( 'key' => 'reversed', 'kind' => 'reversed', 'amount' => 250.0 ) ), Rules::changes( $part, $gone ) );
	}

	#[Test]
	public function an_order_already_cancelled_at_the_switch_is_not_found(): void {
		$gone = self::order( array( 'status' => 'cancelled', 'paid' => true ) );
		self::assertSame( array(), self::kinds( $gone, $gone ) );
		self::assertSame( array(), self::kinds( $gone, array( 'status' => 'trash' ) + $gone ) );
	}

	#[Test]
	public function what_happened_after_the_switch_is_found_even_when_the_list_gets_there_later(): void {
		$now = self::order( array( 'status' => 'completed', 'paid' => true, 'changed_at' => 101, 'paid_at' => 100, 'refunds' => array( 7 => 50.0, 8 => 20.0 ), 'refunded_at' => array( 7 => 99, 8 => 101 ) ) );
		self::assertSame( array( 'paid', 'refund:8' ), array_column( Rules::changes( Rules::before( $now, 100 ), $now ), 'key' ) );
		self::assertSame( array( 'refund:8' ), array_column( Rules::changes( Rules::before( array( 'paid_at' => 99 ) + $now, 100 ), $now ), 'key' ) );
	}

	#[Test]
	public function a_cancellation_that_may_be_older_than_the_switch_is_flagged_as_unsure(): void {
		$gone = self::order( array( 'status' => 'cancelled', 'paid' => true, 'paid_at' => 50, 'changed_at' => 101, 'refunded_at' => array() ) );
		self::assertSame( array( 'unsure' ), self::kinds( Rules::before( $gone, 100 ), $gone ) );
		self::assertSame( array( 'reversed' ), self::kinds( array( 'status' => 'completed', 'unsure' => false ) + Rules::before( $gone, 100 ), $gone ) );
		$old = array( 'changed_at' => 99 ) + $gone;
		self::assertSame( array(), self::kinds( Rules::before( $old, 100 ), $old ) );
	}

	#[Test]
	public function a_small_amount_left_in_a_three_decimal_currency_still_counts(): void {
		$part = self::order( array( 'status' => 'completed', 'paid' => true, 'total' => 1.004, 'refunds' => array( 7 => 1.0 ) ) );
		self::assertSame( array( 'reversed' ), self::kinds( $part, array( 'status' => 'cancelled' ) + $part ) );
		$tiny = array( 'total' => 1.00000004 ) + $part;
		self::assertCount( 1, Rules::changes( $tiny, array( 'status' => 'cancelled' ) + $tiny, 10 ) );
	}
}
