<?php
/**
 * @package Agend\Tests
 */

declare( strict_types=1 );

namespace Agend\Tests\Core;

use Agend_Test_WP;
use Agend\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/app-urls.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/assets.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/ssr-detail.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/fragments.php';

/**
 * A signed-in member is never sent round the WordPress sign-in again from a
 * course page: in WordPress sign-in mode without the shop cart the enrol
 * button opens the course in Learn through the platform's course link, which
 * signs them in through this site.
 */
final class CourseEnrolmentLinkTest extends TestCase {

	private const COURSE_LINK = 'https://api.agend.com.au/sso/example-org/lms-course/first-aid-basics';

	private function site( string $mode, string $root = 'https://api.agend.com.au', string $account = 'example-org' ): void {
		Agend_Test_WP::$options['agend_apps_member_auth_mode']   = $mode;
		Agend_Test_WP::$options['agend_apps_root_url_for_tests'] = $root;
		Agend_Test_WP::$options['agend_apps_account_slug']       = $account;
	}

	private function render(): string {
		return agend_apps_records_fragment_course_enrolment(
			array(
				'id'         => 'c0ffee00-0000-4000-8000-000000000001',
				'title'      => 'First Aid Basics',
				'is_free'    => true,
				'base_price' => 0,
			),
			'first-aid-basics'
		);
	}

	#[Test]
	public function should_build_the_platform_course_link_when_wordpress_is_the_identity_provider(): void {
		$this->site( 'wordpress', 'https://api.agend.com.au/' );

		self::assertSame( self::COURSE_LINK, agend_apps_lms_member_course_link( 'first-aid-basics' ) );
	}

	#[Test]
	public function should_encode_the_account_and_course_slugs_in_the_link(): void {
		$this->site( 'wordpress', 'https://api.agend.info', 'org one' );

		self::assertSame( 'https://api.agend.info/sso/org%20one/lms-course/a%2Fb', agend_apps_lms_member_course_link( 'a/b' ) );
	}

	/** @return array<string, array{0: string, 1: string, 2: string, 3: string}> */
	public static function no_link(): array {
		return array(
			'credentials mode'    => array( 'credentials', 'https://api.agend.com.au', 'example-org', 'first-aid-basics' ),
			'sso mode'            => array( 'sso', 'https://api.agend.com.au', 'example-org', 'first-aid-basics' ),
			'no account slug'     => array( 'wordpress', 'https://api.agend.com.au', '', 'first-aid-basics' ),
			'no api root'         => array( 'wordpress', '', 'example-org', 'first-aid-basics' ),
			'no course slug'      => array( 'wordpress', 'https://api.agend.com.au', 'example-org', ' ' ),
		);
	}

	#[Test]
	#[DataProvider( 'no_link' )]
	public function should_give_no_course_link_when_the_platform_cannot_sign_the_member_in_through_this_site( string $mode, string $root, string $account, string $slug ): void {
		$this->site( $mode, $root, $account );

		self::assertSame( '', agend_apps_lms_member_course_link( $slug ) );
	}

	#[Test]
	public function should_send_a_signed_in_member_to_the_course_link_when_wordpress_is_the_identity_provider(): void {
		$this->site( 'wordpress' );
		wp_set_current_user( 7 );

		$html = $this->render();

		self::assertStringContainsString( 'href="' . self::COURSE_LINK . '"', $html );
		self::assertStringNotContainsString( 'wp-login.php', $html );
		self::assertStringNotContainsString( 'Sign in to enrol', $html );
	}

	#[Test]
	public function should_send_a_signed_out_visitor_to_sign_in_when_wordpress_is_the_identity_provider(): void {
		$this->site( 'wordpress' );

		$html = $this->render();

		self::assertStringContainsString( 'wp-login.php', $html );
		self::assertStringContainsString( 'Sign in to enrol', $html );
		self::assertStringNotContainsString( '/lms-course/', $html );
	}

	#[Test]
	public function should_keep_the_sign_in_link_for_a_signed_in_member_when_credentials_mode_is_on(): void {
		$this->site( 'credentials' );
		wp_set_current_user( 7 );

		$html = $this->render();

		self::assertStringContainsString( 'wp-login.php', $html );
		self::assertStringNotContainsString( '/lms-course/', $html );
	}

	#[Test]
	public function should_offer_add_to_cart_to_a_signed_in_member_when_the_shop_cart_is_on(): void {
		$this->site( 'wordpress' );
		wp_set_current_user( 7 );
		add_filter( 'agend_apps_records_cart_mode', static fn(): bool => true );

		$html = $this->render();

		self::assertStringContainsString( 'data-agend-course-cart="c0ffee00-0000-4000-8000-000000000001"', $html );
		self::assertStringContainsString( '>Add to Cart</button>', $html );
		self::assertStringNotContainsString( 'wp-login.php', $html );
		self::assertStringNotContainsString( '/lms-course/', $html );
		self::assertStringNotContainsString( 'Sign in to enrol', $html );
	}

	#[Test]
	public function should_send_a_signed_out_visitor_to_sign_in_when_the_shop_cart_is_on(): void {
		$this->site( 'wordpress' );
		add_filter( 'agend_apps_records_cart_mode', static fn(): bool => true );

		$html = $this->render();

		self::assertStringContainsString( 'wp-login.php', $html );
		self::assertStringContainsString( 'Sign in to enrol', $html );
		self::assertStringNotContainsString( 'data-agend-course-cart', $html );
	}

	private function render_shop( string $action, array $item = array() ): string {
		return agend_apps_records_fragment_course_enrolment(
			array_merge(
				array(
					'id'         => 'c0ffee00-0000-4000-8000-000000000001',
					'title'      => 'First Aid Basics',
					'is_free'    => false,
					'base_price' => 275,
					'checkout'   => array(
						'provider'     => 'woocommerce',
						'product_id'   => '101',
						'variation_id' => null,
						'action'       => $action,
					),
				),
				$item
			),
			'first-aid-basics'
		);
	}

	#[Test]
	public function should_open_the_shop_cart_only_when_agend_says_buy(): void {
		$this->site( 'wordpress' );

		self::assertStringContainsString( '?add-to-cart=101', $this->render_shop( 'buy' ) );
		foreach ( array( 'sign_in', 'continue', 'members_only', 'enrol_free', 'preparing', 'contact_us', 'unconfirmed', 'something_new' ) as $action ) {
			self::assertStringNotContainsString( 'add-to-cart', $this->render_shop( $action ), $action );
		}
	}

	#[Test]
	public function should_let_a_learner_whose_access_has_ended_buy_again(): void {
		$this->site( 'wordpress' );
		$enrolment = array( 'my_enrollment' => array( 'progress' => array( 'completed' => false ) ) );

		self::assertStringContainsString( 'Buy course', $this->render_shop( 'buy', $enrolment ) );
		self::assertStringNotContainsString( 'Course Pricing', $this->render_shop( 'continue', $enrolment ) );
	}
}
