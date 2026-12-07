<?php
/** @package Agend\Tests */
declare( strict_types=1 );
namespace Agend\Tests\ContentAccess;

use Agend\Tests\TestCase;
use Agend_Apps_Records_Event_Eligibility as Eligibility;
use Agend_Apps_Records_Record_Context as Context;
use Agend_Content_Access_Condition_Runtime as Runtime;
use Agend_Content_Access_Elementor as Elementor;
use Agend_Content_Access_Rules as Rules;
use Agend_Test_WP;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use WP_Error;

require_once AGEND_TESTS_ROOT . '/agend-apps-core/tests/fixtures/event-eligibility-runtime.php';

final class EventTicketConditionsTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Eligibility::reset();
		Context::reset();
		Context::push( 'event', array( 'slug' => 'intake' ), array( 'is_detail' => true, 'host_page_id' => 1 ) );
	}

	protected function tearDown(): void {
		Eligibility::reset();
		Context::reset();
		parent::tearDown();
	}

	public static function viewers(): array {
		return array(
			'eligible' => array( 'member-a', array( 'eligible' => true ), true ),
			'ineligible' => array( 'member-a', array( 'eligible' => false ), false ),
			'signed out' => array( '', array( 'eligible' => true ), false ),
			'no restricted ticket' => array( 'member-a', null, false ),
			'no linked contact' => array( 'member-a', array( 'eligible' => null ), false ),
			'outage' => array( 'member-a', 'error', false ),
		);
	}

	#[Test]
	#[DataProvider( 'viewers' )]
	public function both_rules_remove_inapplicable_sections_from_the_html( string $bearer, $audience, bool $eligible ): void {
		Agend_Test_WP::set_filter( 'agend_apps_bearer_token', $bearer );
		$entry = null === $audience ? array( 'ticket' => array() ) : array( 'audience' => $audience );
		Agend_Test_WP::set_filter( 'agend_apps_events_get_tickets_response', 'error' === $audience ? new WP_Error( 'offline' ) : array( 'data' => array( $entry ) ) );
		$driver = new Elementor();
		$html = '';
		foreach ( array( 'eligible', 'not_eligible' ) as $value ) {
			$element = new class( $value ) {
				private string $value;
				public function __construct( string $value ) { $this->value = $value; }
				public function get_settings_for_display(): array { return array( Rules::ELEMENTOR_RULES_KEY => array( 'agend_event_ticket:' . $this->value ) ); }
			};
			if ( $driver->maybe_suppress( true, $element ) ) { $html .= '<section id="' . $value . '">Steps for ' . $value . '</section>'; }
		}
		self::assertSame( $eligible ? '<section id="eligible">Steps for eligible</section>' : '<section id="not_eligible">Steps for not_eligible</section>', $html );
		self::assertSame( 2, Agend_Test_WP::$did_action['agend_content_access_uncacheable_render'] ?? 0 );
	}

	#[Test]
	public function any_eligible_restricted_ticket_qualifies_but_an_unrestricted_ticket_does_not(): void {
		Agend_Test_WP::set_filter( 'agend_apps_bearer_token', 'member-a' );
		Agend_Test_WP::set_filter( 'agend_apps_events_get_tickets_response', array( 'data' => array(
			array( 'audience' => array( 'eligible' => false ) ),
			array( 'audience' => array( 'eligible' => true ) ),
		) ) );
		$checker = Runtime::checker();
		self::assertTrue( $checker( 'agend_event_ticket', 'eligible' ) );
		Context::push( 'event', array( 'slug' => 'different' ), array( 'is_detail' => true ) );
		Agend_Test_WP::set_filter( 'agend_apps_events_get_tickets_response', array( 'data' => array( array( 'ticket' => array() ) ) ) );
		self::assertFalse( $checker( 'agend_event_ticket', 'eligible' ) );
		Context::pop();
		self::assertTrue( $checker( 'agend_event_ticket', 'eligible' ) );
	}

	#[Test]
	public function cards_non_events_and_anonymous_feeds_never_inherit_the_members_gate(): void {
		Agend_Test_WP::set_filter( 'agend_apps_bearer_token', 'member-a' );
		Agend_Test_WP::set_filter( 'agend_apps_events_get_tickets_response', array( 'data' => array( array( 'audience' => array( 'eligible' => true ) ) ) ) );
		self::assertFalse( ( Runtime::anonymous_checker() )( 'agend_event_ticket', 'eligible' ) );
		Context::reset();
		foreach ( array( array( 'course', true ), array( 'event', false ) ) as list( $type, $is_detail ) ) {
			Context::push( $type, array( 'slug' => 'intake' ), array( 'is_detail' => $is_detail ) );
			self::assertFalse( ( Runtime::checker() )( 'agend_event_ticket', 'eligible' ) );
			self::assertTrue( ( Runtime::checker() )( 'agend_event_ticket', 'not_eligible' ) );
			Context::pop();
		}
		self::assertNull( ( Runtime::checker() )( 'agend_event_ticket', 'typo' ) );
	}
}
