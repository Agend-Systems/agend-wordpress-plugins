<?php
/** @package Agend\Tests */
declare( strict_types=1 );

namespace Agend\Tests\Core;

use Agend_Apps_Records_Record_Context;
use Agend_Test_WP;
use Agend\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use WP_Post;

require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/assets.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/palette.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/format.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/ssr-detail.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/fragments.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/record-context.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/preview-records.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/fields.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/schema/record-block.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/render/record-block.php';

/**
 * A members-only event reaches a viewer who is not an entitled member as a
 * teaser, and the gateway refuses a teaser's tickets. The detail says who the
 * event is for instead of offering a registration that ends in "No tickets".
 */
final class EventMemberOnlyTeaserTest extends TestCase {

	private const SLUG = 'members-night';

	protected function tearDown(): void {
		unset( $GLOBALS['agend_test_current_user_id'] );
		parent::tearDown();
	}

	private function event( array $extra = array() ): array {
		return array_merge(
			array(
				'slug'        => self::SLUG,
				'name'        => 'Members Night',
				'member_only' => true,
				'timezone'    => 'Australia/Melbourne',
				'start_date'  => '2027-02-26T18:00:00+11:00',
				'end_date'    => '2027-02-26T21:00:00+11:00',
			),
			$extra
		);
	}

	private function teaser(): array {
		return $this->event(
			array(
				'description' => null,
				'capacity'    => null,
				'teaser'      => array( 'access' => 'member_only', 'event_url' => 'https://app.example.test/events/members-night' ),
			)
		);
	}

	private function tickets(): array {
		return array( array( 'ticket' => array( 'name' => 'General Admission', 'price' => 25 ) ) );
	}

	private function render( array $event ): string {
		return agend_apps_records_render_events_detail( $event, self::SLUG, new WP_Post( array( 'ID' => 1, 'post_content' => '' ) ), $this->tickets() );
	}

	private function ticketRequests(): array {
		return array_values(
			array_filter(
				Agend_Test_WP::$requests,
				static fn( array $request ): bool => str_contains( $request['url'], '/tickets' )
			)
		);
	}

	#[Test]
	public function should_offer_sign_in_instead_of_registration_when_a_signed_out_visitor_opens_a_members_only_event(): void {
		update_option( 'agend_apps_member_auth_mode', 'wordpress' );

		$html = $this->render( $this->teaser() );

		self::assertStringContainsString( 'This event is for members. Sign in to see the full details and register.', $html );
		self::assertSame( 1, preg_match( '/<a class="agend-ev-detail__cta agend-ev-members-only__cta" data-agend-event-member-signin href="([^"]+)">Sign in to register<\/a>/', $html, $link ) );
		self::assertStringStartsWith( 'https://example.test/wp-login.php', html_entity_decode( $link[1] ) );
		self::assertStringNotContainsString( 'data-agend-event-slug', $html );
		self::assertStringNotContainsString( 'Register Now', $html );
		self::assertStringNotContainsString( 'agend-ev-detail__panel--tickets', $html );
		self::assertStringContainsString( 'Add to Calendar', $html );
		self::assertStringContainsString( '<span class="agend-ev-pill agend-ev-pill--members">Members only</span>', $html );
	}

	#[Test]
	public function should_say_no_membership_was_found_when_a_signed_in_non_member_opens_a_members_only_event(): void {
		update_option( 'agend_apps_member_auth_mode', 'wordpress' );
		$GLOBALS['agend_test_current_user_id'] = 7;

		$html = $this->render( $this->teaser() );

		self::assertStringContainsString( 'We couldn’t find a current membership for your account, so registration isn’t available.', $html );
		self::assertStringNotContainsString( 'Sign in to register', $html );
		self::assertStringNotContainsString( 'data-agend-event-slug', $html );
		self::assertStringNotContainsString( 'agend-ev-detail__panel--tickets', $html );
	}

	#[Test]
	public function should_send_a_visitor_without_a_member_session_to_the_checkout_sign_in_page_in_credentials_mode(): void {
		update_option( 'agend_apps_member_auth_mode', 'credentials' );
		update_option( 'agend_apps_checkout_signin_url', 'https://example.test/member-sign-in/' );
		$GLOBALS['agend_test_current_user_id'] = 7;

		$html = $this->render( $this->teaser() );

		self::assertStringContainsString( 'href="https://example.test/member-sign-in/?agend_event_signin=1">Sign in to register</a>', $html );
		self::assertStringNotContainsString( 'We couldn’t find a current membership', $html );
	}

	#[Test]
	public function should_keep_registration_and_tickets_for_an_entitled_member_of_a_members_only_event(): void {
		update_option( 'agend_apps_member_auth_mode', 'wordpress' );
		$GLOBALS['agend_test_current_user_id'] = 7;

		$html = $this->render( $this->event( array( 'viewer_price_group' => 'member' ) ) );

		self::assertStringContainsString( 'data-agend-event-slug="' . self::SLUG . '"', $html );
		self::assertStringContainsString( 'Register Now', $html );
		self::assertStringContainsString( 'agend-ev-detail__panel--tickets', $html );
		self::assertStringNotContainsString( 'agend-ev-members-only', $html );
	}

	#[Test]
	public function should_not_request_tickets_for_a_members_only_teaser_in_a_record_block(): void {
		Agend_Apps_Records_Record_Context::push( 'event', $this->teaser(), array( 'slug' => self::SLUG ) );
		$settings = array( 'block' => 'event_tickets' );

		self::assertSame( 'empty_fragment', \agend_apps_records_record_block_render_reason( $settings ) );
		self::assertSame( array(), $this->ticketRequests() );
	}

	#[Test]
	public function should_show_the_members_only_panel_in_a_record_block_registration_panel(): void {
		update_option( 'agend_apps_member_auth_mode', 'wordpress' );
		Agend_Apps_Records_Record_Context::push( 'event', $this->teaser(), array( 'slug' => self::SLUG ) );

		$html = \agend_apps_records_render_record_block( array( 'block' => 'event_registration' ) );

		self::assertStringContainsString( 'Sign in to register', $html );
		self::assertStringNotContainsString( 'data-agend-event-slug', $html );
	}
}
