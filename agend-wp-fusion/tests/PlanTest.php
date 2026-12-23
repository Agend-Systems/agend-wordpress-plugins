<?php
/**
 * What a person's CRM record should say.
 *
 * @package Agend\Tests
 */

declare( strict_types=1 );

namespace Agend\Tests\WPFusion;

use Agend\Tests\TestCase;
use Agend_WP_Fusion_Plan as Plan;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class PlanTest extends TestCase {
	protected function setUp(): void {
		require_once AGEND_TESTS_ROOT . '/agend-wp-fusion/includes/class-plan.php';
		parent::setUp();
	}

	private static function holding( array $change = array() ): array {
		return $change + array( 'id' => 'h1', 'tier' => 'gold', 'code' => 'gold', 'status' => 'active', 'renewal' => '2027-06-30', 'expiry' => '2027-06-30', 'seat' => false, 'company' => false );
	}

	private static function facts( array ...$holdings ): array {
		return array( 'account_id' => 'a', 'custom' => array( 'number' => 'M-7' ), 'holdings' => $holdings );
	}

	private static function settings( array $change = array() ): array {
		return $change + array(
			'tiers'        => array( 'gold' => array( '10' ), 'solo' => array( '11' ) ),
			'statuses'     => array( 'active' => array( '20' ), 'grace' => array( '21' ), 'lapsed' => array( '22' ), 'none' => array( '23' ) ),
			'reminders'    => array( 60 => array( '60' ), 30 => array( '30' ), 7 => array( '7' ), 1 => array( '1' ) ),
			'send_hour'    => 9,
			'number_field' => 'number',
		);
	}

	#[Test]
	public function should_keep_what_a_remaining_membership_justifies_when_a_seat_is_lost(): void {
		$solo = self::holding( array( 'id' => 'h2', 'tier' => 'solo', 'code' => 'solo', 'expiry' => '2027-01-31', 'renewal' => '2027-01-31' ) );
		$seat = self::holding( array( 'seat' => true, 'company' => true ) );
		$both = Plan::build( self::facts( $seat, $solo ), self::settings() );
		self::assertSame( array( '10', '11', '20' ), $both['tags'] );
		self::assertSame( 'gold,solo', $both['fields']['agend_plan_codes'] );
		self::assertSame( '2027-01-31', $both['fields']['agend_paid_through'] );
		$after = Plan::build( self::facts( $solo ), self::settings() );
		self::assertSame( array( '11', '20' ), $after['tags'] );
	}

	#[Test]
	public function should_not_call_someone_lapsed_while_another_membership_is_current(): void {
		$old = self::holding( array( 'id' => 'h0', 'status' => 'lapsed', 'expiry' => '2028-01-01' ) );
		$now = Plan::build( self::facts( $old, self::holding( array( 'tier' => 'solo', 'code' => 'solo' ) ) ), self::settings() );
		self::assertSame( array( '11', '20' ), $now['tags'] );
		self::assertSame( 'active', $now['fields']['agend_member_status'] );
	}

	#[Test]
	public function should_clear_the_renewal_date_once_a_membership_has_ended(): void {
		$plan = Plan::build( self::facts( self::holding( array( 'status' => 'lapsed' ) ) ), self::settings() );
		self::assertSame( '', $plan['fields']['agend_renewal_date'] );
		self::assertSame( '2027-06-30', $plan['fields']['agend_paid_through'] );
		self::assertSame( array( '22' ), $plan['tags'] );
		self::assertSame( array( '23' ), Plan::build( self::facts(), self::settings() )['tags'] );
	}

	#[Test]
	public function should_give_a_seat_holder_no_renewal_date(): void {
		$plan = Plan::build( self::facts( self::holding( array( 'seat' => true ) ) ), self::settings() );
		self::assertSame( array( '', 'seat', 'M-7' ), array( $plan['fields']['agend_renewal_date'], $plan['fields']['agend_seat_role'], $plan['fields']['agend_member_number'] ) );
	}

	#[Test]
	public function should_only_remove_tags_it_added(): void {
		self::assertSame(
			array( 'add' => array( '20' ), 'remove' => array( '10' ), 'kept' => array( '11' ), 'owned' => array( '20' ) ),
			Plan::tags( array( '11', '20' ), array( '10', '11', '99' ), array( '10' ), false )
		);
	}

	#[Test]
	public function should_take_over_an_existing_tag_only_when_told_to(): void {
		self::assertSame( array( '11' ), Plan::tags( array( '11' ), array( '11', '99' ), array(), true )['owned'] );
	}

	/** @return array<string, array{0: string, 1: string|null, 2: bool}> */
	public static function events(): array {
		return array(
			'lapsed and still lapsed'       => array( 'lapsed', 'lapsed', true ),
			'lapsed, then paid'             => array( 'lapsed', 'active', false ),
			'renewed and still current'     => array( 'renewed', 'active', true ),
			'renewed, then refunded'        => array( 'renewed', 'cancelled', false ),
			'seat removed'                  => array( 'seat_removed', null, true ),
			'seat removed, then given back' => array( 'seat_removed', 'active', false ),
		);
	}

	#[Test]
	#[DataProvider( 'events' )]
	public function should_announce_only_what_is_still_true( string $event, ?string $status, bool $expected ): void {
		$facts = null === $status ? self::facts() : self::facts( self::holding( array( 'status' => $status ) ) );
		self::assertSame( $expected, Plan::still_true( $event, 'h1', $facts ) );
	}

	/** @return array<string, array{0: string, 1: int[]}> */
	public static function moments(): array {
		return array(
			'before the hour'              => array( '2027-05-01 08:59', array() ),
			'at the hour'                  => array( '2027-05-01 09:00', array( 60 ) ),
			'a day late'                   => array( '2027-05-02 09:00', array() ),
			'the week before'              => array( '2027-06-23 14:00', array( 7 ) ),
			'after two were missed'        => array( '2027-06-05 09:00', array() ),
			'the day before'               => array( '2027-06-29 23:59', array( 1 ) ),
			'after the date'               => array( '2027-07-02 09:00', array() ),
		);
	}

	#[Test]
	#[DataProvider( 'moments' )]
	public function should_send_one_reminder_on_its_day( string $now, array $days ): void {
		$due = Plan::reminders( self::facts( self::holding() ), self::settings(), new DateTimeImmutable( $now, new DateTimeZone( 'Australia/Adelaide' ) ) );
		self::assertSame( $days, array_column( $due, 'days' ) );
	}

	#[Test]
	public function should_keep_the_local_hour_when_daylight_saving_changes(): void {
		$zone  = new DateTimeZone( 'Australia/Adelaide' );
		$facts = self::facts( self::holding( array( 'renewal' => '2027-10-10' ) ) );
		self::assertSame( array(), Plan::reminders( $facts, self::settings(), new DateTimeImmutable( '2027-10-03 08:59', $zone ) ) );
		self::assertCount( 1, Plan::reminders( $facts, self::settings(), new DateTimeImmutable( '2027-10-03 09:00', $zone ) ) );
	}

	#[Test]
	public function should_remind_each_membership_separately_and_never_a_seat(): void {
		$now = new DateTimeImmutable( '2027-06-23 10:00', new DateTimeZone( 'UTC' ) );
		$due = Plan::reminders( self::facts( self::holding(), self::holding( array( 'id' => 'h2' ) ), self::holding( array( 'id' => 'h3', 'seat' => true ) ), self::holding( array( 'id' => 'h4', 'status' => 'cancelled' ) ) ), self::settings(), $now );
		self::assertSame( array( 'h1', 'h2' ), array_column( $due, 'holding' ) );
	}
}
