<?php

declare( strict_types=1 );

namespace Agend\Tests\Core;

use Agend_Apps_Forms_REST_Controller;
use Agend_Test_WP;
use Agend\Tests\TestCase;
use Agend\Tests\AppsCore\MemoryLogStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use WP_REST_Request;

require_once __DIR__ . '/fixtures/form-fixtures.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/public-throttle.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/identity.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/logging/class-agend-apps-log-redactor.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/logging/class-agend-apps-log-store.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/logging/class-agend-apps-logger.php';
require_once __DIR__ . '/fixtures/memory-log-store.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/rest/class-agend-apps-rest-controller.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/rest/forms-routes.php';

final class FormProxyRouteTest extends TestCase {

	protected function tearDown(): void {
		unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'] );
		parent::tearDown();
	}

	private function request( ?object $payload = null, string $id = AGEND_TEST_FORM_ID ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/agend-apps/v1/forms/' . $id . '/submissions' );
		$request->set_url_params( array( 'form_id' => $id ) );
		$request->set_header( 'X-Agend-Visitor-IP', '198.51.100.52' );
		$request->set_body(
			wp_json_encode(
				$payload ?? (object) array(
					'values'          => (object) array( 'field-1' => 'Applicant', 'field-2' => false, 'field-3' => array( 'A', 'B' ) ),
					'turnstile_token' => 'captcha-token',
					'user_id'         => 'someone-else',
					'form_id'         => 'body-cannot-choose-a-form',
				)
			)
		);
		return $request;
	}

	#[Test]
	#[DataProvider( 'visitors' )]
	public function should_use_the_server_key_and_forward_the_visitor_address_and_member_bearer( bool $member ): void {
		agend_test_queue_form();
		Agend_Test_WP::queue_response( 201, array( 'success' => true, 'data' => array( 'submission_id' => 'accepted', 'confirmation' => array( 'mode' => 'message', 'message' => 'Thank you!' ) ) ) );
		Agend_Test_WP::set_filter( 'agend_apps_bearer_token', 'member-bearer-from-token-worker' );
		$GLOBALS['agend_test_current_user_id'] = $member ? 21 : 0;
		$_SERVER['REMOTE_ADDR'] = '203.0.113.14';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '192.0.2.9';

		$response = ( new Agend_Apps_Forms_REST_Controller() )->submit( $this->request() );

		self::assertSame( 201, $response->get_status() );
		self::assertSame( 'Thank you!', $response->get_data()['data']['confirmation']['message'] );
		self::assertArrayNotHasKey( 'Authorization', Agend_Test_WP::$requests[1]['headers'] );

		$sent = Agend_Test_WP::$requests[2];
		self::assertSame( 'POST', $sent['method'] );
		self::assertStringEndsWith( '/crm/forms/renamed-eligibility/submissions', $sent['url'] );
		self::assertArrayHasKey( 'x-api-key', $sent['headers'] );
		self::assertSame( '203.0.113.14', $sent['headers']['x-agend-visitor-ip'] );

		if ( $member ) {
			self::assertSame( 'Bearer member-bearer-from-token-worker', $sent['headers']['Authorization'] );
		} else {
			self::assertArrayNotHasKey( 'Authorization', $sent['headers'] );
		}

		$body = json_decode( $sent['body'], true );
		self::assertSame( array( 'field-1' => 'Applicant', 'field-2' => false, 'field-3' => array( 'A', 'B' ) ), $body['values'] );
		self::assertSame( 'captcha-token', $body['turnstile_token'] );
		self::assertSame( AGEND_TEST_FORM_ID, $body['expected_form_id'] );
		self::assertArrayNotHasKey( 'user_id', $body );
		self::assertStringNotContainsString( 'member-bearer-from-token-worker', wp_json_encode( $response->get_data() ) );
	}

	public static function visitors(): array {
		return array( 'anonymous' => array( false ), 'signed in member' => array( true ) );
	}

	#[Test]
	#[DataProvider( 'refusals' )]
	public function should_map_gateway_refusals_to_visitor_safe_errors( int $status, string $code, string $expected, array $details ): void {
		agend_test_queue_form();
		Agend_Test_WP::queue_response( $status, array( 'error' => array( 'code' => $code, 'message' => 'private upstream diagnostic', 'details' => $details ) ) );

		$response = ( new Agend_Apps_Forms_REST_Controller() )->submit( $this->request() );

		self::assertSame( $status, $response->get_status() );
		self::assertSame( $expected, $response->get_data()['code'] );
		self::assertStringNotContainsString( 'private upstream diagnostic', wp_json_encode( $response->get_data() ) );

		if ( 'validation_failed' === $expected ) {
			self::assertSame( 'Required', $response->get_data()['fields']->{'field-1'} );
		}
	}

	public static function refusals(): array {
		return array(
			'validation' => array( 422, 'VALIDATION_ERROR', 'validation_failed', array( 'fields' => array( 'field-1' => array( 'Required' ) ) ) ),
			'captcha'     => array( 422, 'captcha_failed', 'captcha_failed', array() ),
			'rate limit'  => array( 429, 'RATE_LIMITED', 'rate_limited', array() ),
			'unavailable' => array( 409, 'not_accepting', 'not_accepting', array() ),
			'unsupported' => array( 409, 'unsupported_on_website', 'unsupported_on_website', array() ),
			'withdrawn'   => array( 404, 'NOT_FOUND', 'NOT_FOUND', array() ),
		);
	}

	#[Test]
	public function should_not_forward_a_request_when_the_definition_belongs_to_another_form(): void {
		agend_test_queue_form( array( 'id' => '733898d2-4327-472a-aba7-0fc2f0aeabbd' ) );

		$response = ( new Agend_Apps_Forms_REST_Controller() )->submit( $this->request() );

		self::assertSame( 404, $response->get_status() );
		self::assertNotContains( 'POST', array_column( Agend_Test_WP::$requests, 'method' ) );
	}

	#[Test]
	public function should_not_forward_a_request_without_a_captcha_token(): void {
		$response = ( new Agend_Apps_Forms_REST_Controller() )->submit( $this->request( (object) array( 'values' => (object) array() ) ) );

		self::assertSame( 422, $response->get_status() );
		self::assertSame( array(), Agend_Test_WP::$requests );
	}
	#[Test]
	public function should_resolve_a_renamed_form_before_retrying_a_not_found_submission(): void {
		agend_test_queue_form( array(), 'old-eligibility' );
		Agend_Test_WP::queue_response( 404, array( 'error' => array( 'code' => 'NOT_FOUND' ) ) );
		agend_test_queue_form();
		Agend_Test_WP::queue_response(
			201,
			array( 'data' => array( 'submission_id' => 'accepted', 'confirmation' => array( 'mode' => 'redirect', 'redirect_url' => 'https://example.org/next' ) ) )
		);

		$response = ( new Agend_Apps_Forms_REST_Controller() )->submit( $this->request() );

		self::assertSame( 201, $response->get_status() );
		self::assertSame( 'https://example.org/next', $response->get_data()['data']['confirmation']['redirect_url'] );
		$posts = array_values( array_filter( Agend_Test_WP::$requests, static fn( $request ) => 'POST' === $request['method'] ) );
		self::assertCount( 2, $posts );
		self::assertStringEndsWith( '/crm/forms/old-eligibility/submissions', $posts[0]['url'] );
		self::assertStringEndsWith( '/crm/forms/renamed-eligibility/submissions', $posts[1]['url'] );
	}

	#[Test]
	public function should_keep_answers_and_captcha_out_of_the_transport_log(): void {
		\Agend_Apps_Logger::set_instance( new \Agend_Apps_Logger( new MemoryLogStore() ) );
		agend_test_queue_form();
		Agend_Test_WP::queue_response(
			422,
			array( 'error' => array( 'code' => 'captcha_failed', 'message' => 'private-answer and captcha-token' ) )
		);

		$response = ( new Agend_Apps_Forms_REST_Controller() )->submit(
			$this->request( (object) array( 'values' => (object) array( 'field-1' => 'private-answer' ), 'turnstile_token' => 'captcha-token' ) )
		);

		self::assertSame( 422, $response->get_status() );
		$rows = array_values( array_filter( agend_apps_logger()->pending(), static fn( $row ) => 'POST' === $row['method'] ) );
		self::assertCount( 1, $rows );
		self::assertSame( 422, $rows[0]['status'] );
		self::assertStringNotContainsString( 'private-answer', wp_json_encode( $rows[0] ) );
		self::assertStringNotContainsString( 'captcha-token', wp_json_encode( $rows[0] ) );
	}

}
