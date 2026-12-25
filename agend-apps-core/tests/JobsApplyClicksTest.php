<?php
/**
 * @package Agend\Tests
 */

declare( strict_types=1 );

namespace Agend\Tests\AppsCore;

use Agend_Apps_Endpoint_Scopes;
use Agend_Apps_Jobs_Apply_Clicks;
use Agend_Apps_Jobs_REST_Controller;
use Agend_Apps_Jobs_Submissions;
use Agend_Test_WP;
use Agend\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use WP_REST_Request;

require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/class-agend-apps-api.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/class-agend-apps-key-scopes.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/class-agend-apps-endpoint-scopes.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/public-throttle.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/api/jobs.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/jobs-submissions.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/rest/class-agend-apps-rest-controller.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/rest/jobs-routes.php';

/**
 * An Apply click on the site's board adds one to the job's count in Agend,
 * once per visitor, without naming the visitor to anyone, and the member sees
 * a number only when it can be trusted.
 */
#[CoversClass( Agend_Apps_Jobs_Apply_Clicks::class )]
#[CoversClass( Agend_Apps_Jobs_REST_Controller::class )]
final class JobsApplyClicksTest extends TestCase {

	private const JOB = '11111111-2222-3333-4444-555555555555';

	private const OTHER_JOB = '99999999-2222-3333-4444-555555555555';

	private const BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Safari/605.1.15';

	private const ADDRESS = '198.51.100.20';

	private const NOW = 1_800_000_000;

	protected function setUp(): void {
		parent::setUp();
		Agend_Apps_Endpoint_Scopes::set_map( null );
		$_SERVER['REMOTE_ADDR'] = self::ADDRESS;
	}

	protected function tearDown(): void {
		unset( $_SERVER['REMOTE_ADDR'] );
		parent::tearDown();
	}

	private function request( array $headers = array(), string $job = self::JOB ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/agend-apps/v1/jobs/' . $job . '/apply-click' );
		$request->set_param( 'id', $job );

		foreach ( $headers + array( 'user-agent' => self::BROWSER ) as $name => $value ) {
			$request->set_header( $name, $value );
		}

		return $request;
	}

	private function click( array $headers = array(), string $job = self::JOB, int $now = self::NOW ): bool {
		return Agend_Apps_Jobs_Apply_Clicks::record( $job, $this->request( $headers, $job ), $now );
	}

	private function counted( int $times = 1 ): void {
		for ( $i = 0; $i < $times; $i++ ) {
			Agend_Test_WP::queue_response(
				200,
				array(
					'success' => true,
					'data'    => array( 'status' => 'recorded' ),
				)
			);
		}
	}

	private function refused( int $status, string $code ): void {
		Agend_Test_WP::queue_response(
			$status,
			array(
				'success' => false,
				'error'   => array(
					'code'    => $code,
					'message' => 'No.',
				),
			)
		);
	}

	private function unpause(): void {
		delete_transient( Agend_Apps_Jobs_Apply_Clicks::PAUSE );
	}

	private function calls(): int {
		return count( Agend_Test_WP::$requests );
	}

	private function since(): int {
		return Agend_Apps_Jobs_Apply_Clicks::state()['since'];
	}

	private function submission( array $extra = array() ): array {
		return $extra + array(
			'id'                => self::JOB,
			'title'             => 'SMSF Accountant',
			'status'            => 'approved',
			'expired'           => false,
			'submitted_at'      => gmdate( 'c', self::NOW + 60 ),
			'published_at'      => gmdate( 'c', self::NOW + 120 ),
			'apply_click_count' => 12,
		);
	}

	// ---------------------------------------------------------- the click --

	#[Test]
	public function should_send_one_click_to_agend_when_a_visitor_clicks_apply(): void {
		$this->counted();

		self::assertTrue( $this->click() );
		self::assertSame( 1, $this->calls() );
		self::assertSame( 'POST', Agend_Test_WP::$requests[0]['method'] );
		self::assertStringEndsWith( '/v1/jobs/' . self::JOB . '/apply-clicks', Agend_Test_WP::$requests[0]['url'] );
	}

	#[Test]
	public function should_send_and_keep_nothing_about_the_visitor_when_a_click_is_counted(): void {
		$this->counted();
		$this->click();

		$sent = (string) wp_json_encode( Agend_Test_WP::$requests );
		$kept = (string) wp_json_encode( array( Agend_Test_WP::$transients, get_option( Agend_Apps_Jobs_Apply_Clicks::OPTION ) ) );

		foreach ( array( self::ADDRESS, 'Macintosh', 'Safari' ) as $trace ) {
			self::assertStringNotContainsString( $trace, $sent );
			self::assertStringNotContainsString( $trace, $kept );
		}

		self::assertStringNotContainsString( self::JOB, $kept );
	}

	#[Test]
	public function should_count_a_visitor_once_when_they_click_the_same_job_again_within_the_hour(): void {
		$this->counted( 3 );

		self::assertTrue( $this->click() );
		self::assertFalse( $this->click( array(), strtoupper( self::JOB ), self::NOW + 3599 ) );
		self::assertSame( 1, $this->calls() );

		self::assertTrue( $this->click( array(), self::OTHER_JOB, self::NOW + 10 ), 'another job counts' );
		self::assertTrue( $this->click( array(), self::JOB, self::NOW + 3600 ), 'the hour is over' );
	}

	#[Test]
	public function should_hold_one_address_to_ten_clicks_a_job_when_it_changes_browser_each_time(): void {
		$this->counted( 20 );

		for ( $i = 0; $i < 20; $i++ ) {
			$this->click( array( 'user-agent' => 'Browser ' . $i ) );
		}

		self::assertSame( 10, $this->calls() );
	}

	#[Test]
	public function should_cap_what_the_site_sends_when_clicks_come_from_many_addresses(): void {
		$this->counted( 40 );

		for ( $i = 1; $i <= 40; $i++ ) {
			$_SERVER['REMOTE_ADDR'] = '203.0.113.' . $i;
			$this->click();
		}

		self::assertSame( 30, $this->calls() );
	}

	#[Test]
	public function should_keep_a_limit_when_a_filter_returns_nonsense_for_it(): void {
		add_filter( 'agend_apps_jobs_apply_click_limits', static fn (): array => array( 'visitor_job' => array( 0 => 0 ) ) );
		$this->counted( 2 );

		$this->click();
		$this->click();

		self::assertSame( 1, $this->calls() );
	}

	/** @return array<string, array{array<string, string>}> */
	public static function ignored_callers(): array {
		return array(
			'no user agent'             => array( array( 'user-agent' => '' ) ),
			'a crawler'                 => array( array( 'user-agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)' ) ),
			'a script'                  => array( array( 'user-agent' => 'curl/8.7.1' ) ),
			'a page on another site'    => array( array( 'sec-fetch-site' => 'cross-site' ) ),
			'another origin, old style' => array( array( 'origin' => 'https://elsewhere.test' ) ),
		);
	}

	#[Test]
	#[DataProvider( 'ignored_callers' )]
	public function should_not_call_agend_when_the_caller_is_not_a_visitor_to_this_site( array $headers ): void {
		self::assertFalse( $this->click( $headers ) );
		self::assertSame( 0, $this->calls() );
		self::assertSame( array(), Agend_Test_WP::$transients );
	}

	#[Test]
	public function should_count_a_click_when_the_browser_is_a_cubot_phone_on_this_site(): void {
		$this->counted();

		self::assertTrue(
			$this->click(
				array(
					'user-agent' => 'Mozilla/5.0 (Linux; Android 13; CUBOT P80) Chrome/120',
					'origin'     => home_url(),
				)
			)
		);
	}

	// ------------------------------------------------------ Agend's answer --

	#[Test]
	public function should_carry_on_quietly_when_the_job_is_not_live(): void {
		$this->refused( 404, 'JOB_NOT_FOUND' );
		$this->counted();

		self::assertFalse( $this->click() );
		self::assertSame( 0, $this->since(), 'an uncounted click does not start the count' );
		self::assertTrue( $this->click( array(), self::OTHER_JOB ), 'other jobs are still counted' );
	}

	#[Test]
	public function should_stop_calling_when_the_gateway_has_no_such_route_yet(): void {
		$this->refused( 404, 'NOT_FOUND' );
		$this->refused( 404, 'NOT_FOUND' );

		$this->click();
		self::assertSame( 300, Agend_Test_WP::$transient_ttls[ Agend_Apps_Jobs_Apply_Clicks::PAUSE ] );
		$this->click( array(), self::OTHER_JOB );
		self::assertSame( 1, $this->calls(), 'nothing is sent during the pause' );

		$this->unpause();
		$this->click( array(), self::OTHER_JOB );
		self::assertSame( 2, $this->calls() );
		self::assertSame( 3600, Agend_Test_WP::$transient_ttls[ Agend_Apps_Jobs_Apply_Clicks::PAUSE ] );
		self::assertSame( 0, $this->since() );
	}

	#[Test]
	public function should_wait_a_minute_and_keep_the_counts_when_the_gateway_is_down(): void {
		$this->counted();
		$this->click();
		Agend_Test_WP::queue_transport_error( 'http_request_failed', 'Timed out.' );

		self::assertFalse( $this->click( array(), self::OTHER_JOB ) );
		self::assertSame( 60, Agend_Test_WP::$transient_ttls[ Agend_Apps_Jobs_Apply_Clicks::PAUSE ] );
		self::assertSame( 12, Agend_Apps_Jobs_Apply_Clicks::count_for_member( $this->submission(), 'published' ) );
	}

	#[Test]
	public function should_answer_an_empty_204_as_nobody_in_particular_whatever_happened(): void {
		wp_set_current_user( 7 );
		$this->refused( 404, 'JOB_NOT_FOUND' );
		$controller = new Agend_Apps_Jobs_REST_Controller();

		foreach ( array( 'not live', 'repeat' ) as $case ) {
			$response = $controller->record_apply_click( $this->request() );

			self::assertSame( 204, $response->get_status(), $case );
			self::assertNull( $response->get_data(), $case );
			self::assertSame( 0, get_current_user_id(), 'the API log must not name the visitor' );
		}
	}

	#[Test]
	public function should_register_a_public_route_for_job_ids_only(): void {
		( new Agend_Apps_Jobs_REST_Controller() )->register_routes();
		$routes = array_values(
			array_filter(
				Agend_Test_WP::$rest_routes,
				static fn ( array $route ): bool => false !== strpos( $route['route'], 'apply-click' )
			)
		);

		self::assertCount( 1, $routes );
		self::assertSame( '__return_true', $routes[0]['args'][0]['permission_callback'] );
		self::assertSame( 1, preg_match( '#^' . $routes[0]['route'] . '$#', '/jobs/' . self::JOB . '/apply-click' ) );
		self::assertSame( 0, preg_match( '#^' . $routes[0]['route'] . '$#', '/jobs/smsf-accountant/apply-click' ) );
	}

	// ------------------------------------------------- the member's figure --

	#[Test]
	public function should_show_the_count_when_the_job_was_submitted_after_counting_began(): void {
		$this->counted();
		$this->click();

		$item = Agend_Apps_Jobs_Submissions::public_item( $this->submission() );

		self::assertSame( 12, $item['apply_clicks'] );
		self::assertArrayNotHasKey( 'apply_click_count', $item );
		self::assertSame( 0, Agend_Apps_Jobs_Submissions::public_item( $this->submission( array( 'apply_click_count' => 0 ) ) )['apply_clicks'], 'a true zero is shown' );
	}

	#[Test]
	public function should_show_nothing_when_no_click_has_been_counted_yet(): void {
		$item = Agend_Apps_Jobs_Submissions::public_item( $this->submission() );

		self::assertArrayNotHasKey( 'apply_clicks', $item );
		self::assertArrayNotHasKey( 'apply_click_count', $item );
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function untold_jobs(): array {
		return array(
			'submitted before counting began'  => array( array( 'submitted_at' => gmdate( 'c', self::NOW - 1 ) ) ),
			'submitted as counting began'      => array( array( 'submitted_at' => gmdate( 'c', self::NOW ) ) ),
			'no submission date'               => array( array( 'submitted_at' => null ) ),
			'still in review'                  => array( array( 'status' => 'pending' ) ),
			'withdrawn before it went live'    => array( array( 'status' => 'withdrawn' ) ),
			'closed without ever being live'   => array(
				array(
					'status'       => 'closed',
					'published_at' => null,
				),
			),
			'a gateway that sends no count'    => array( array( 'apply_click_count' => null ) ),
			'a count that is not a number'     => array( array( 'apply_click_count' => '12' ) ),
		);
	}

	#[Test]
	#[DataProvider( 'untold_jobs' )]
	public function should_show_nothing_when_the_count_would_mislead( array $extra ): void {
		$this->counted();
		$this->click();

		self::assertArrayNotHasKey( 'apply_clicks', Agend_Apps_Jobs_Submissions::public_item( $this->submission( $extra ) ) );
	}

	#[Test]
	public function should_hide_the_counts_while_agend_refuses_and_start_again_after_a_second_refusal(): void {
		$this->counted();
		$this->click();
		$this->refused( 403, 'INSUFFICIENT_SCOPES' );
		$this->click( array(), self::OTHER_JOB );
		self::assertNull( Agend_Apps_Jobs_Apply_Clicks::count_for_member( $this->submission(), 'published' ) );

		$this->unpause();
		$this->refused( 403, 'INSUFFICIENT_SCOPES' );
		$this->click( array(), self::JOB, self::NOW + 3600 );
		$this->unpause();
		$this->counted();
		$this->click( array(), self::OTHER_JOB, self::NOW + 7200 );

		self::assertSame( self::NOW + 7200, $this->since() );
		self::assertNull( Agend_Apps_Jobs_Apply_Clicks::count_for_member( $this->submission(), 'published' ), 'clicks were missed on this job' );
	}

	#[Test]
	public function should_show_the_counts_again_when_one_refusal_is_followed_by_a_counted_click(): void {
		$this->counted();
		$this->click();
		$this->refused( 401, 'UNAUTHORIZED' );
		$this->click( array(), self::OTHER_JOB );
		$this->unpause();
		$this->counted();
		$this->click( array(), self::JOB, self::NOW + 3600 );

		self::assertSame( self::NOW, $this->since() );
		self::assertSame( 12, Agend_Apps_Jobs_Apply_Clicks::count_for_member( $this->submission(), 'published' ) );
	}

	#[Test]
	public function should_start_again_when_the_site_moves_to_another_environment(): void {
		$this->counted();
		$this->click();
		$option        = get_option( Agend_Apps_Jobs_Apply_Clicks::OPTION );
		$option['api'] = 'https://another-gateway.test/v1';
		update_option( Agend_Apps_Jobs_Apply_Clicks::OPTION, $option );

		self::assertSame( 0, $this->since() );
	}
}
