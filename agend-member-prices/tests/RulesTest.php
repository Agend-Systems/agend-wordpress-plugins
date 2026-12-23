<?php
/**
 * What a member pays.
 *
 * @package Agend\Tests
 */

declare( strict_types=1 );

namespace Agend\Tests\MemberPrices;

use Agend\Tests\TestCase;
use Agend_Member_Prices_Rules as Rules;
use PHPUnit\Framework\Attributes\Test;

final class RulesTest extends TestCase {
	protected function setUp(): void {
		require_once AGEND_TESTS_ROOT . '/agend-member-prices/includes/class-rules.php';
		parent::setUp();
	}

	private static function rule( array $change = array() ): array {
		return $change + array( 'id' => 'r', 'tier' => 'gold', 'who' => 'any', 'products' => array( 5 ), 'categories' => array(), 'type' => 'amount', 'value' => 100.0 );
	}

	private static function holding( array $change = array() ): array {
		return $change + array( 'tier' => 'gold', 'status' => 'active', 'seat' => false );
	}

	#[Test]
	public function an_amount_and_a_percentage_come_off(): void {
		self::assertSame( 900.0, Rules::price( 1000, array( self::rule() ), false ) );
		self::assertSame( 850.0, Rules::price( 1000, array( self::rule( array( 'type' => 'percentage', 'value' => 15.0 ) ) ), false ) );
	}

	#[Test]
	public function two_plans_give_the_better_price_or_both(): void {
		$rules = array( self::rule(), self::rule( array( 'type' => 'percentage', 'value' => 20.0 ) ) );
		self::assertSame( 800.0, Rules::price( 1000, $rules, false ) );
		self::assertSame( 720.0, Rules::price( 1000, $rules, true ) );
	}

	#[Test]
	public function a_price_never_goes_below_zero(): void {
		self::assertSame( 0.0, Rules::price( 50, array( self::rule() ), true ) );
	}

	#[Test]
	public function only_a_current_membership_on_the_right_plan_counts(): void {
		$rules = array( self::rule() );
		self::assertCount( 1, Rules::earned( $rules, array( self::holding( array( 'status' => 'grace' ) ) ) ) );
		self::assertSame( array(), Rules::earned( $rules, array( self::holding( array( 'status' => 'lapsed' ) ) ) ) );
		self::assertSame( array(), Rules::earned( $rules, array( self::holding( array( 'tier' => 'bronze' ) ) ) ) );
		self::assertSame( array(), Rules::earned( $rules, array() ) );
	}

	#[Test]
	public function a_seat_and_the_holder_can_have_different_prices(): void {
		$seat = array( self::rule( array( 'who' => 'seat' ) ) );
		$own  = array( self::rule( array( 'who' => 'own' ) ) );
		self::assertCount( 1, Rules::earned( $seat, array( self::holding( array( 'seat' => true ) ) ) ) );
		self::assertSame( array(), Rules::earned( $seat, array( self::holding() ) ) );
		self::assertCount( 1, Rules::earned( $own, array( self::holding() ) ) );
		self::assertSame( array(), Rules::earned( $own, array( self::holding( array( 'seat' => true ) ) ) ) );
	}

	#[Test]
	public function a_rule_covers_its_products_its_categories_or_everything(): void {
		self::assertCount( 1, Rules::covering( array( self::rule() ), array( 7, 5 ), array() ) );
		self::assertSame( array(), Rules::covering( array( self::rule() ), array( 7 ), array( 5 ) ) );
		self::assertCount( 1, Rules::covering( array( self::rule( array( 'products' => array(), 'categories' => array( 9 ) ) ) ), array( 7 ), array( 9 ) ) );
		self::assertCount( 1, Rules::covering( array( self::rule( array( 'products' => array() ) ) ), array( 7 ), array() ) );
	}
}
