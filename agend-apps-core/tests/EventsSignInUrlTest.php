<?php
/**
 * @package Agend\Tests
 */

declare( strict_types=1 );

namespace Agend\Tests\Core;

use Agend_Test_WP;
use Agend\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/render/loop-my-communities.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/render/events-catalogue.php';

/**
 * Where the Events widget's "Sign in for member pricing" link sends a
 * signed-out visitor (SPEC-EVENTS-20261202-run-a-simple-event US-2.3).
 */
final class EventsSignInUrlTest extends TestCase {

	protected function tearDown(): void {
		unset( $_SERVER['REQUEST_URI'], $GLOBALS['agend_test_home_url'] );
		parent::tearDown();
	}

	private function returnAddress( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$value = (string) ( $query['redirect_to'] ?? '' );
		while ( rawurldecode( $value ) !== $value ) {
			$value = rawurldecode( $value );
		}
		return $value;
	}

	#[Test]
	public function the_link_uses_the_site_login_returning_to_the_current_page_when_no_sign_in_page_is_set(): void {
		$_SERVER['REQUEST_URI'] = '/events/event/annual-summit/?ref=home';

		$url = agend_apps_records_events_sign_in_url();

		$this->assertSame( 'https://example.test/wp-login.php', strtok( $url, '?' ) );
		$this->assertSame( 'https://example.test/events/event/annual-summit/?ref=home', $this->returnAddress( $url ) );
	}

	#[Test]
	public function the_return_address_stays_on_the_site_origin_whatever_the_request_host(): void {
		$_SERVER['HTTP_HOST']   = 'attacker.example';
		$_SERVER['REQUEST_URI'] = '/events/event/annual-summit/';

		try {
			$url = agend_apps_records_events_sign_in_url();
		} finally {
			unset( $_SERVER['HTTP_HOST'] );
		}

		$this->assertSame( 'example.test', wp_parse_url( $this->returnAddress( $url ), PHP_URL_HOST ) );
	}

	#[Test]
	public function the_link_uses_the_configured_event_checkout_sign_in_page_when_one_is_set(): void {
		Agend_Test_WP::$options['agend_apps_member_auth_mode']    = 'credentials';
		Agend_Test_WP::$options['agend_apps_checkout_signin_url'] = 'https://example.test/member-login/';

		$this->assertSame( 'https://example.test/member-login/', agend_apps_records_events_sign_in_url() );
	}

	#[Test]
	public function the_configured_page_is_ignored_outside_credential_sign_in(): void {
		Agend_Test_WP::$options['agend_apps_member_auth_mode']    = 'sso';
		Agend_Test_WP::$options['agend_apps_checkout_signin_url'] = 'https://example.test/member-login/';
		$_SERVER['REQUEST_URI']                                   = '/events/';

		$this->assertStringStartsWith( 'https://example.test/wp-login.php?redirect_to=', agend_apps_records_events_sign_in_url() );
	}
}
