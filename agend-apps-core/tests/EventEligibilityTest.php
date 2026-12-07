<?php
/** @package Agend\Tests */
declare( strict_types=1 );
namespace Agend\Tests\Core;

use Agend\Tests\TestCase;
use Agend_Apps_Records_Event_Eligibility as Eligibility;
use Agend_Apps_Records_Record_Context as Context;
use Agend_Test_WP;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use WP_Error;

require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/record-context.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/fields.php';

final class EventEligibilityTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Eligibility::reset();
		Context::reset();
	}

	protected function tearDown(): void {
		Eligibility::reset();
		Context::reset();
		parent::tearDown();
	}

	public static function deniedViewers(): array {
		return array(
			'signed out' => array( '', array( 'label' => 'Restricted', 'eligible' => true ), false ),
			'no linked member session' => array( '', array( 'label' => 'Restricted', 'eligible' => true ), true ),
			'ineligible member' => array( 'member-a', array( 'label' => 'Restricted', 'eligible' => false ), false ),
			'no linked contact at gateway' => array( 'member-a', array( 'label' => 'Restricted', 'eligible' => null ), false ),
			'no restricted ticket' => array( 'member-a', null, false ),
			'malformed eligibility' => array( 'member-a', array( 'eligible' => 'true' ), false ),
			'gateway unavailable' => array( 'member-a', 'error', false ),
		);
	}

	#[Test]
	#[DataProvider( 'deniedViewers' )]
	public function the_note_is_absent_from_html_for_every_non_eligible_viewer( string $bearer, $audience, bool $wp_login ): void {
		$GLOBALS['agend_test_current_user_id'] = $wp_login ? 7 : 0;
		Agend_Test_WP::set_filter( 'agend_apps_bearer_token', $bearer );
		$entry = array( 'ticket' => array( 'description' => "Apply first.\n[when eligible]\n<a href=\"https://example.test/secret-enrol\">Enrol</a>" ) );
		if ( null !== $audience ) { $entry['audience'] = $audience; }
		Agend_Test_WP::set_filter( 'agend_apps_events_get_tickets_response', 'error' === $audience ? new WP_Error( 'offline' ) : array( 'data' => array( $entry ) ) );
		$html = agend_apps_records_render_field( 'event:eligible_ticket_note', 'event', array( 'slug' => 'intake' ), array( 'is_detail' => true ) );
		self::assertSame( '', $html );
		self::assertStringNotContainsString( 'secret-enrol', $html );
		if ( '' === $bearer ) { self::assertSame( array(), Agend_Test_WP::$requests ); }
	}

	#[Test]
	public function only_eligible_restricted_notes_render_and_the_markup_is_sanitised(): void {
		Agend_Test_WP::set_filter( 'agend_apps_bearer_token', 'member-a' );
		Agend_Test_WP::set_filter( 'agend_apps_events_get_tickets_response', array( 'data' => array(
			array( 'audience' => array( 'eligible' => false ), 'ticket' => array( 'description' => "[when eligible]\nOther ticket secret" ) ),
			array( 'ticket' => array( 'description' => "[when eligible]\nUnrestricted secret" ) ),
			array( 'audience' => array( 'eligible' => true ), 'ticket' => array( 'description' => "Apply first.\r\n [WHEN ELIGIBLE] \r\n<a href=\"https://example.test/enrol\">Enrol now</a><script>alert(1)</script>\n[when eligible]\nBring proof." ) ),
		) ) );
		$html = agend_apps_records_render_field( 'event:eligible_ticket_note', 'event', array( 'slug' => 'intake' ), array( 'is_detail' => true ) );
		self::assertStringContainsString( 'https://example.test/enrol', $html );
		self::assertStringContainsString( 'Bring proof.', $html );
		foreach ( array( 'Apply first', 'when eligible', '<script', 'Other ticket secret', 'Unrestricted secret' ) as $secret ) {
			self::assertStringNotContainsString( $secret, $html );
		}
		self::assertSame( 'Bearer member-a', Agend_Test_WP::$requests[0]['headers']['Authorization'] );
		self::assertSame( '/events/intake/tickets', Agend_Test_WP::$requests[0]['url'] );
	}

	#[Test]
	public function note_does_not_render_on_cards_other_types_or_without_a_marker_line(): void {
		Agend_Test_WP::set_filter( 'agend_apps_bearer_token', 'member-a' );
		Agend_Test_WP::set_filter( 'agend_apps_events_get_tickets_response', array( 'data' => array(
			array( 'audience' => array( 'eligible' => true ), 'ticket' => array( 'description' => 'Inline [when eligible] is not a marker line.' ) ),
		) ) );
		self::assertSame( '', agend_apps_records_render_field( 'event:eligible_ticket_note', 'event', array( 'slug' => 'intake' ), array( 'is_detail' => true ) ) );
		self::assertSame( '', agend_apps_records_render_field( 'event:eligible_ticket_note', 'event', array( 'slug' => 'intake' ) ) );
		self::assertSame( '', agend_apps_records_render_field( 'event:eligible_ticket_note', 'course', array( 'slug' => 'intake' ), array( 'is_detail' => true ) ) );
	}

	#[Test]
	public function a_different_member_or_event_never_reuses_another_eligibility_answer(): void {
		$calls = 0;
		add_filter( 'agend_apps_events_get_tickets_response', static function ( $response, $slug ) use ( &$calls ) {
			++$calls;
			return array( 'data' => array( array( 'audience' => array( 'eligible' => 'intake' === $slug && 'member-a' === agend_apps_get_bearer_token() ) ) ) );
		}, 10, 2 );
		Agend_Test_WP::set_filter( 'agend_apps_bearer_token', 'member-a' );
		self::assertCount( 1, Eligibility::eligible_tickets( 'intake' ) );
		self::assertCount( 1, Eligibility::eligible_tickets( 'intake' ) );
		self::assertSame( 1, $calls );
		self::assertSame( array(), Eligibility::eligible_tickets( 'another-intake' ) );
		Agend_Test_WP::set_filter( 'agend_apps_bearer_token', 'member-b' );
		self::assertSame( array(), Eligibility::eligible_tickets( 'intake' ) );
		self::assertSame( 3, $calls );
		Eligibility::reset();
		Eligibility::eligible_tickets( 'intake' );
		self::assertSame( 4, $calls, 'a fresh page load rechecks after a contact tag write' );
	}
}
