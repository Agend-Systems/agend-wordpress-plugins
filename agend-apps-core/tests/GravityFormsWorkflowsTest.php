<?php
/** @package Agend\Tests */
declare( strict_types=1 );

namespace Agend\Tests\Core;

use Agend\Tests\TestCase;
use Agend_Test_WP;
use Agend_Apps_Workflows as Workflows;
use Agend_Apps_Workflows_Connection as Connection;
use GFAPI;
use GFCommon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class GravityFormsWorkflowsTest extends TestCase {
	private const CONNECTION = '00000000-0000-4000-8000-000000000001';
	private const RECEIPT = '00000000-0000-4000-8000-000000000002';
	private array $form;
	private array $entry;
	private array $feed;

	protected function setUp(): void {
		parent::setUp();
		require_once __DIR__ . '/fixtures/workflows-stubs.php';
		require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/integrations/gravity-forms/class-agend-apps-workflows-connection.php';
		require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/integrations/gravity-forms/class-agend-apps-workflows.php';
		Workflows::init();
		$this->form = array( 'id' => 12, 'title' => 'Application', Workflows::SWITCH_KEY => true, 'fields' => array(
			(object) array( 'id' => 1, 'type' => 'name', 'label' => 'Name', 'inputs' => array( array( 'id' => '1.3', 'label' => 'First' ), array( 'id' => '1.6', 'label' => 'Last' ) ) ),
			(object) array( 'id' => 3, 'type' => 'email', 'label' => 'Email' ),
			(object) array( 'id' => 5, 'type' => 'hidden', 'label' => 'Reference' ),
		) );
		$this->entry = array( 'id' => 345, 'form_id' => 12, 'status' => 'active', 'date_created' => '2026-12-07 09:30:00', '1.3' => 'First', '1.6' => 'Last', '3' => 'person@example.test', '5' => 'reference', 'ip' => '127.0.0.1' );
		$this->feed = array( 'id' => 100, 'addon_slug' => Workflows::ADDON, 'form_id' => 12, 'is_active' => 1, 'meta' => array( 'agendManaged' => true ) );
		GFAPI::$forms = array( 12 => $this->form );
		GFAPI::$entries = array( 345 => $this->entry );
		GFAPI::$feeds = GFAPI::$meta = GFCommon::$errors = array();
		GFAPI::$feed_error = null;
		$_POST = array();
		$GLOBALS['workflows_settings_errors'] = array();
		$GLOBALS['workflows_nonce_valid'] = true;
		update_option( Connection::OPTION, $this->key(), false );
	}

	private function key( array $changes = array() ): string {
		return 'agwp1.' . rtrim( strtr( base64_encode( json_encode( array_replace( array( 'u' => 'https://workflows.example.test', 'c' => self::CONNECTION, 's' => 'whsec_test' ), $changes ) ) ), '+/', '-_' ), '=' );
	}

	private function response( int $status = 200, array $data = array() ): array {
		return array( 'status_code' => $status, 'body' => json_encode( $data ) );
	}

	#[Test]
	public function parses_versioned_keys_and_rejects_invalid_formats_and_destinations(): void {
		self::assertSame( 'whsec_test', Connection::parse_key( $this->key() )['s'] );
		self::assertSame( 'http://localhost:3000', Connection::parse_key( $this->key( array( 'u' => 'http://localhost:3000' ) ) )['u'] );
		$invalid = array( '', 'agwp2.abc', 'agwp1.@@@', $this->key() . '=', 'agwp1.' . rtrim( base64_encode( 'null' ), '=' ), array(),
			$this->key( array( 'c' => 'not-a-uuid' ) ), $this->key( array( 's' => 'secret' ) ), $this->key( array( 's' => array() ) ),
			$this->key( array( 'u' => 'http://example.test' ) ), $this->key( array( 'u' => 'https://example.test/' ) ),
			$this->key( array( 'u' => 'https://user@example.test' ) ), $this->key( array( 'u' => 'https://example.test?x=1' ) ), $this->key( array( 'u' => 'file:///etc/passwd' ) ),
		);
		foreach ( $invalid as $key ) { self::assertNull( Connection::parse_key( $key ) ); }
	}

	public static function connection_environments(): array {
		return array( 'production' => array( 'production', false ), 'staging' => array( 'staging', false ), 'local' => array( 'local', false ), 'custom' => array( 'custom', true ) );
	}

	#[Test]
	#[DataProvider( 'connection_environments' )]
	public function only_custom_environment_allows_non_local_http_connections( string $environment, bool $http_allowed ): void {
		update_option( 'agend_apps_environment', $environment );
		$http_url = 'http://agend-relay';
		$connection = Connection::parse_key( $this->key( array( 'u' => $http_url ) ) );
		if ( $http_allowed ) {
			self::assertSame( $http_url, $connection['u'] );
		} else {
			self::assertNull( $connection );
		}
		self::assertSame( 'https://workflows.example.test', Connection::parse_key( $this->key() )['u'] );
		self::assertNull( Connection::parse_key( $this->key( array( 'u' => 'ftp://agend-relay' ) ) ) );
	}

	#[Test]
	public function pins_the_node_crypto_hmac_vector(): void {
		self::assertSame( 't=1700000000,v1=83171cbb758ad8691565f1c3f7f4593a985a0451a5e67181aba825c6a58bb106', Connection::signature( 'whsec_test', 1700000000, '{"version":1}' ) );
	}

	#[Test]
	public function saves_and_verifies_without_autoloading_or_rendering_the_key(): void {
		Agend_Test_WP::queue_response( 200, array( 'ok' => true, 'organisation' => 'Test organisation' ) );
		self::assertSame( '', Connection::save_setting( $this->key() ) );
		self::assertFalse( Agend_Test_WP::$option_autoloads[ Connection::OPTION ] );
		self::assertSame( 'Test organisation', get_option( Connection::ORGANISATION ) );
		$request = Agend_Test_WP::$requests[0];
		self::assertSame( 'POST', $request['method'] );
		self::assertSame( 'https://workflows.example.test/api/wordpress/connections/' . self::CONNECTION . '/verify', $request['url'] );
		self::assertSame( '{"version":1}', $request['body'] );
		self::assertSame( Connection::signature( 'whsec_test', (int) explode( ',', substr( $request['headers']['X-Agend-Signature'], 2 ) )[0], $request['body'] ), $request['headers']['X-Agend-Signature'] );
		ob_start(); Connection::render_field(); $html = ob_get_clean();
		self::assertStringContainsString( 'Connected to Test organisation', $html );
		self::assertStringContainsString( 'value=""', $html );
		self::assertStringNotContainsString( $this->key(), $html );
		self::assertStringNotContainsString( 'whsec_test', $html );
		self::assertSame( '', Connection::save_setting( '' ) );
		Connection::save_setting( 'invalid' );
		self::assertSame( $this->key(), get_option( Connection::OPTION ) );
		self::assertSame( array( 'invalid_key' ), $GLOBALS['workflows_settings_errors'] );
		self::assertCount( 1, Agend_Test_WP::$requests );
		$_POST['agend_apps_workflows_key_clear'] = '1';
		Connection::save_setting( '' );
		self::assertNull( Connection::get() );
		self::assertFalse( get_option( Connection::ORGANISATION ) );
	}

	#[Test]
	public function failed_verification_clears_stale_connected_state_and_does_not_echo_remote_errors(): void {
		update_option( Connection::ORGANISATION, 'Test organisation' );
		Agend_Test_WP::queue_response( 401, array( 'message' => $this->key() ) );
		self::assertFalse( Connection::verify() );
		self::assertFalse( get_option( Connection::ORGANISATION ) );
		Agend_Test_WP::queue_response( 200, array( 'ok' => true, 'organisation' => 'whsec_test' ) );
		self::assertFalse( Connection::verify() );
		self::assertFalse( get_option( Connection::ORGANISATION ) );
	}

	#[Test]
	public function ajax_test_requires_a_valid_nonce_and_administrator_capability(): void {
		$GLOBALS['agend_test_current_user_can'] = array( 'manage_options' => false );
		try { Connection::test_connection(); self::fail( 'Expected JSON response.' ); }
		catch ( \Workflows_Test_Json $response ) { self::assertSame( 403, $response->status ); }
		self::assertSame( array( 'agend_apps_workflows_test', '_ajax_nonce' ), $GLOBALS['workflows_checked_nonce'] );
		self::assertSame( array(), Agend_Test_WP::$requests );
		$GLOBALS['agend_test_current_user_can'] = array( 'manage_options' => true );
		Agend_Test_WP::queue_response( 200, array( 'ok' => true, 'organisation' => 'Test organisation' ) );
		try { Connection::test_connection(); self::fail( 'Expected JSON response.' ); }
		catch ( \Workflows_Test_Json $response ) { self::assertTrue( $response->payload['success'] ); self::assertStringNotContainsString( 'whsec_test', json_encode( $response->payload ) ); }
		$GLOBALS['workflows_nonce_valid'] = false;
		try { Connection::test_connection(); self::fail( 'Expected nonce failure.' ); }
		catch ( \RuntimeException $error ) { self::assertSame( 'Invalid nonce', $error->getMessage() ); }
		self::assertCount( 1, Agend_Test_WP::$requests );
	}

	#[Test]
	public function builds_descriptors_and_string_answers_for_sub_inputs_and_excludes_unsafe_fields(): void {
		foreach ( array( 'page', 'section', 'html', 'captcha', 'fileupload', 'post_image', 'creditcard', 'stripe_creditcard', 'square_creditcard', 'mollie_creditcard', 'product', 'hiddenproduct', 'singleproduct', 'option', 'quantity', 'shipping', 'total', 'coupon', 'donation' ) as $index => $type ) {
			$this->form['fields'][] = (object) array( 'id' => 20 + $index, 'type' => $type, 'label' => $type );
			$this->entry[ (string) ( 20 + $index ) ] = 'excluded';
		}
		self::assertCount( 3, Workflows::fields( $this->form ) );
		self::assertSame( array( 'id' => '1.3', 'label' => 'First' ), Workflows::fields( $this->form )[0]['inputs'][0] );
		$envelope = Workflows::envelope( $this->entry, $this->form );
		self::assertSame( 12, $envelope['form_id'] ); self::assertSame( 345, $envelope['entry_id'] );
		self::assertSame( '2026-12-07T09:30:00Z', $envelope['submitted_at'] );
		self::assertSame( array( '1.3' => 'First', '1.6' => 'Last', '3' => 'person@example.test', '5' => 'reference' ), (array) $envelope['fields'] );
		$this->form['fields'] = array( (object) array( 'id' => 0, 'type' => 'number', 'label' => 'Number' ) );
		$this->entry['0'] = 42;
		self::assertSame( '{"0":"42"}', json_encode( Workflows::envelope( $this->entry, $this->form )['fields'] ) );
		$this->form['fields'] = array();
		self::assertSame( '{}', json_encode( Workflows::envelope( $this->entry, $this->form )['fields'] ) );
	}

	#[Test]
	public function feed_filter_returns_non_array_values_unchanged_when_no_feed_matches(): void {
		// Single-submission add-ons pass false (not an empty array) when no feed matches the entry.
		$registered = Agend_Test_WP::$filter_registry['gform_addon_pre_process_feeds'][0] ?? array();
		self::assertSame( 10, $registered['priority'] ?? null );
		self::assertSame( 3, $registered['args'] ?? null );
		$warnings = array();
		set_error_handler(
			static function ( int $no, string $message ) use ( &$warnings ): bool {
				$warnings[] = $message;
				return true;
			}
		);
		try {
			self::assertFalse( apply_filters( 'gform_addon_pre_process_feeds', false, $this->entry, $this->form ) );
			self::assertNull( Workflows::filter_feeds( null, $this->entry, $this->form ) );
		} finally {
			restore_error_handler();
		}
		self::assertSame( array(), $warnings );
		self::assertSame( array(), Workflows::filter_feeds( array(), $this->entry, $this->form ) );
		// The normal array path still passes a managed feed through for an active, connected entry.
		self::assertSame( array( $this->feed ), Workflows::filter_feeds( array( $this->feed ), $this->entry, $this->form ) );
	}

	#[Test]
	public function refuses_non_active_entries_before_transport_even_when_directly_processing_a_feed(): void {
		foreach ( array( 'spam', 'trash', 'draft', 'invalid', '' ) as $status ) {
			$this->entry['status'] = $status;
			self::assertNull( Workflows::envelope( $this->entry, $this->form ) );
			$other = array( 'addon_slug' => 'agend-contact-tag', 'meta' => array( 'agendManaged' => true ) );
			self::assertSame( array( 1 => $other ), Workflows::filter_feeds( array( $this->feed, $other ), $this->entry, $this->form ) );
			$args = Workflows::webhook_request_args( array(), $this->feed, $this->entry, $this->form );
			self::assertInstanceOf( \WP_Error::class, Workflows::block_request( false, $args, 'https://example.test' ) );
			self::assertArrayNotHasKey( 'headers', $args );
			self::assertSame( 'failed', gform_get_meta( 345, 'agend_delivery_status' ) );
		}
		self::assertSame( array(), Agend_Test_WP::$requests );
		self::assertSame( array(), Agend_Test_WP::$scheduled_events );
		self::assertFalse( Workflows::block_request( false, array(), 'https://example.test' ) );
	}

	#[Test]
	public function publishes_and_provisions_one_feed_republishes_on_save_and_removes_only_ours_on_disable(): void {
		$other_id = GFAPI::add_feed( 12, array( 'feedName' => 'Other webhook' ), Workflows::ADDON );
		Agend_Test_WP::queue_response( 200, array( 'ok' => true ) );
		Workflows::save_form( $this->form );
		self::assertCount( 2, GFAPI::$feeds );
		$ours = array_values( array_filter( GFAPI::$feeds, array( Workflows::class, 'is_managed' ) ) )[0];
		self::assertSame( 'json', $ours['meta']['requestFormat'] );
		self::assertSame( 'POST', $ours['meta']['requestMethod'] );
		self::assertStringEndsWith( '/' . self::CONNECTION . '/entries', $ours['meta']['requestURL'] );
		self::assertStringNotContainsString( 'whsec_', json_encode( $ours ) );
		$publish = Agend_Test_WP::$requests[0];
		self::assertSame( 'PUT', $publish['method'] );
		self::assertStringEndsWith( '/forms/12', $publish['url'] );
		self::assertSame( array( 'version' => 1, 'form' => array( 'id' => 12, 'title' => 'Application', 'active' => true, 'fields' => Workflows::fields( $this->form ) ) ), json_decode( $publish['body'], true ) );
		GFAPI::$feeds[ $ours['id'] ]['is_active'] = 0;
		GFAPI::add_feed( 12, $ours['meta'], Workflows::ADDON );
		$this->form['title'] = 'Updated application';
		Agend_Test_WP::queue_response( 200, array( 'ok' => true ) );
		Workflows::save_form( $this->form );
		self::assertCount( 2, GFAPI::$feeds );
		self::assertSame( 1, GFAPI::$feeds[ $ours['id'] ]['is_active'] );
		self::assertSame( 'Updated application', json_decode( Agend_Test_WP::$requests[1]['body'], true )['form']['title'] );
		$this->form[ Workflows::SWITCH_KEY ] = false;
		Agend_Test_WP::queue_response( 200, array( 'ok' => true ) );
		Workflows::save_form( $this->form );
		self::assertFalse( json_decode( Agend_Test_WP::$requests[2]['body'], true )['form']['active'] );
		self::assertSame( array( $other_id ), array_keys( GFAPI::$feeds ) );
		self::assertFalse( get_option( 'agend_apps_workflows_form_12' ) );
		self::assertSame( array(), GFCommon::$errors );
		self::assertArrayHasKey( 'gform_after_save_form', Agend_Test_WP::$actions );
	}

	#[Test]
	public function settings_save_publishes_and_provisions_on_enable_and_removes_on_disable(): void {
		// GFFormSettings normalises settings before the shared CRUD save fires this action.
		$this->form[ Workflows::SWITCH_KEY ] = '1';
		$this->form = apply_filters( 'gform_pre_form_settings_save', $this->form );
		self::assertTrue( $this->form[ Workflows::SWITCH_KEY ] );
		GFAPI::$forms[12] = $this->form;
		Agend_Test_WP::queue_response( 200, array( 'ok' => true ) );
		do_action( 'gform_after_save_form', $this->form, false, array() );
		self::assertCount( 1, Agend_Test_WP::$requests );
		self::assertTrue( json_decode( Agend_Test_WP::$requests[0]['body'], true )['form']['active'] );
		self::assertCount( 1, GFAPI::$feeds );
		self::assertTrue( Workflows::is_managed( array_values( GFAPI::$feeds )[0] ) );

		$this->form[ Workflows::SWITCH_KEY ] = '';
		$this->form = apply_filters( 'gform_pre_form_settings_save', $this->form );
		self::assertFalse( $this->form[ Workflows::SWITCH_KEY ] );
		GFAPI::$forms[12] = $this->form;
		Agend_Test_WP::queue_response( 200, array( 'ok' => true ) );
		do_action( 'gform_after_save_form', $this->form, false, array() );
		self::assertCount( 2, Agend_Test_WP::$requests );
		self::assertFalse( json_decode( Agend_Test_WP::$requests[1]['body'], true )['form']['active'] );
		self::assertSame( array(), GFAPI::$feeds );
		self::assertSame( array(), GFCommon::$errors );
	}

	#[Test]
	public function editor_save_republishes_changed_fields_through_the_registered_action(): void {
		Agend_Test_WP::queue_response( 200, array( 'ok' => true ) );
		do_action( 'gform_after_save_form', $this->form, false, array() );
		$feed_id = array_key_first( GFAPI::$feeds );
		$this->form['fields'][1]->label = 'Updated email label';
		$this->form['fields'][] = (object) array( 'id' => 7, 'type' => 'text', 'label' => 'Additional answer' );
		GFAPI::$forms[12] = $this->form;
		Agend_Test_WP::queue_response( 200, array( 'ok' => true ) );
		do_action( 'gform_after_save_form', $this->form, false, array() );
		self::assertCount( 2, Agend_Test_WP::$requests );
		$published = json_decode( Agend_Test_WP::$requests[1]['body'], true )['form'];
		self::assertTrue( $published['active'] );
		self::assertSame( Workflows::fields( $this->form ), $published['fields'] );
		self::assertSame( 'Updated email label', $published['fields'][1]['label'] );
		self::assertSame( '7', $published['fields'][3]['id'] );
		self::assertSame( array( $feed_id ), array_keys( GFAPI::$feeds ) );
		self::assertSame( array(), GFCommon::$errors );
	}

	#[Test]
	public function missing_feed_result_publishes_the_form_and_creates_its_first_managed_feed(): void {
		GFAPI::$feed_error = new \WP_Error( 'not_found', 'No feeds found.' );
		Agend_Test_WP::queue_response( 200, array( 'ok' => true ) );
		do_action( 'gform_after_save_form', $this->form, false, array() );
		self::assertCount( 1, Agend_Test_WP::$requests );
		self::assertSame( 'PUT', Agend_Test_WP::$requests[0]['method'] );
		self::assertStringEndsWith( '/forms/12', Agend_Test_WP::$requests[0]['url'] );
		self::assertTrue( json_decode( Agend_Test_WP::$requests[0]['body'], true )['form']['active'] );
		self::assertCount( 1, GFAPI::$feeds );
		self::assertTrue( Workflows::is_managed( array_values( GFAPI::$feeds )[0] ) );
		self::assertSame( array(), GFCommon::$errors );
	}

	#[Test]
	public function other_feed_lookup_errors_show_an_error_without_publishing_or_provisioning(): void {
		GFAPI::$feed_error = new \WP_Error( 'missing_table', 'Feed storage is unavailable.' );
		do_action( 'gform_after_save_form', $this->form, false, array() );
		self::assertSame( array(), Agend_Test_WP::$requests );
		self::assertSame( array(), GFAPI::$feeds );
		self::assertCount( 1, GFCommon::$errors );
		self::assertStringContainsString( 'could not synchronise this form', GFCommon::$errors[0] );
	}

	#[Test]
	public function failed_publish_is_visible_and_does_not_create_a_feed_and_failed_disable_can_be_republished(): void {
		Agend_Test_WP::queue_response( 500, array( 'message' => 'whsec_test' ) );
		Workflows::save_form( $this->form );
		self::assertSame( array(), GFAPI::$feeds );
		self::assertCount( 1, GFCommon::$errors );
		self::assertStringNotContainsString( 'whsec_test', GFCommon::$errors[0] );
		GFAPI::$feeds[100] = $this->feed;
		$this->form[ Workflows::SWITCH_KEY ] = false;
		Agend_Test_WP::queue_response( 500, array() );
		Workflows::save_form( $this->form );
		self::assertSame( array(), GFAPI::$feeds );
		self::assertTrue( get_option( 'agend_apps_workflows_form_12' ) );
		Agend_Test_WP::queue_response( 200, array( 'ok' => true ) );
		Workflows::save_form( $this->form );
		self::assertFalse( get_option( 'agend_apps_workflows_form_12' ) );
	}

	public static function outcomes(): array {
		return array( 'accepted' => array( 200, 'delivered', false ), 'signature' => array( 401, 'failed', false ), 'unknown' => array( 404, 'failed', false ), 'conflict' => array( 409, 'failed', false ), 'invalid' => array( 422, 'failed', false ), 'rate_limited' => array( 429, 'retrying', true ), 'server' => array( 500, 'retrying', true ), 'timeout' => array( null, 'retrying', true ) );
	}

	#[Test]
	#[DataProvider( 'outcomes' )]
	public function classifies_outcomes_and_schedules_only_transient_failures( ?int $code, string $expected, bool $retry ): void {
		$response = null === $code ? new \WP_Error( 'http_request_failed', 'Timeout with whsec_test' ) : $this->response( $code, 200 === $code ? array( 'receipt' => self::RECEIPT ) : array( 'message' => 'whsec_test' ) );
		Workflows::post_request( $response, $this->feed, $this->entry, $this->form );
		self::assertSame( $expected, gform_get_meta( 345, 'agend_delivery_status' ) );
		$attempts = json_decode( gform_get_meta( 345, 'agend_delivery_attempts' ), true );
		self::assertSame( $code, $attempts[0]['status'] );
		self::assertStringNotContainsString( 'whsec_test', json_encode( GFAPI::$meta ) );
		self::assertCount( $retry ? 1 : 0, Agend_Test_WP::$scheduled_events );
		if ( $retry ) {
			self::assertEqualsWithDelta( time() + 60, gform_get_meta( 345, 'agend_delivery_next_at' ), 1 );
			self::assertSame( array( 345 ), Agend_Test_WP::$scheduled_events[0]['args'] );
		}
		self::assertSame( 'delivered' === $expected ? self::RECEIPT : '', gform_get_meta( 345, 'agend_delivery_receipt' ) );
	}

	#[Test]
	public function retries_the_same_body_with_fresh_signatures_and_stops_at_the_limit(): void {
		$args = Workflows::webhook_request_args( array( 'body' => array( 'wrong' => 'body' ), 'headers' => array( 'Authorization' => 'bad' ) ), $this->feed, $this->entry, $this->form );
		self::assertIsString( $args['body'] );
		self::assertArrayNotHasKey( 'Authorization', $args['headers'] );
		self::assertSame( 0, $args['redirection'] );
		self::assertSame( 'body', $args['data_format'] );
		Workflows::post_request( $this->response( 500 ), $this->feed, $this->entry, $this->form );
		GFAPI::$entries[345]['3'] = 'edited@example.test';
		GFAPI::$forms[12]['fields'] = array();
		update_option( Connection::OPTION, $this->key( array( 's' => 'whsec_rotated' ) ), false );
		foreach ( array( 300, 1800, 7200, 43200 ) as $delay ) {
			Agend_Test_WP::queue_response( 503, array() );
			Workflows::retry_entry( 345 );
			$request = Agend_Test_WP::$requests[ array_key_last( Agend_Test_WP::$requests ) ];
			self::assertSame( $args['body'], $request['body'] );
			preg_match( '/^t=(\d+),v1=/', $request['headers']['X-Agend-Signature'], $match );
			self::assertEqualsWithDelta( time(), (int) $match[1], 1 );
			self::assertSame( Connection::signature( 'whsec_rotated', (int) $match[1], $args['body'] ), $request['headers']['X-Agend-Signature'] );
			self::assertEqualsWithDelta( time() + $delay, gform_get_meta( 345, 'agend_delivery_next_at' ), 1 );
			self::assertCount( 1, Agend_Test_WP::$scheduled_events );
		}
		Agend_Test_WP::queue_response( 500, array() );
		Workflows::retry_entry( 345 );
		self::assertSame( 'failed', gform_get_meta( 345, 'agend_delivery_status' ) );
		self::assertCount( 6, json_decode( gform_get_meta( 345, 'agend_delivery_attempts' ), true ) );
		self::assertSame( array(), Agend_Test_WP::$scheduled_events );
		self::assertSame( '', gform_get_meta( 345, 'agend_delivery_next_at' ) );
		Workflows::retry_entry( 345 );
		self::assertCount( 5, Agend_Test_WP::$requests );
	}

	#[Test]
	public function receipt_clears_retries_and_unmanaged_feeds_are_untouched(): void {
		Workflows::post_request( new \WP_Error( 'network', 'Network error' ), $this->feed, $this->entry, $this->form );
		Agend_Test_WP::queue_response( 200, array( 'receipt' => self::RECEIPT, 'duplicate' => true ) );
		Workflows::retry_entry( 345 );
		self::assertSame( 'delivered', gform_get_meta( 345, 'agend_delivery_status' ) );
		self::assertSame( array(), Agend_Test_WP::$scheduled_events );
		$other = array( 'addon_slug' => Workflows::ADDON, 'meta' => array() );
		$args = array( 'body' => 'other body' );
		self::assertSame( $args, Workflows::webhook_request_args( $args, $other, $this->entry, $this->form ) );
		self::assertSame( 'other', Workflows::request_url( 'other', $other, $this->entry, $this->form ) );
		Workflows::post_request( $this->response( 500 ), $other, $this->entry, $this->form );
		self::assertSame( 'delivered', gform_get_meta( 345, 'agend_delivery_status' ) );
	}

	#[Test]
	public function a_success_without_a_receipt_retries_and_changed_status_or_connection_blocks_replay(): void {
		Workflows::webhook_request_args( array(), $this->feed, $this->entry, $this->form );
		Workflows::post_request( $this->response( 200 ), $this->feed, $this->entry, $this->form );
		self::assertSame( 'retrying', gform_get_meta( 345, 'agend_delivery_status' ) );
		GFAPI::$entries[345]['status'] = 'spam';
		Workflows::retry_entry( 345 );
		self::assertSame( 'failed', gform_get_meta( 345, 'agend_delivery_status' ) );
		self::assertSame( array(), Agend_Test_WP::$requests );
		GFAPI::$entries[345]['status'] = 'active';
		update_option( Connection::OPTION, $this->key( array( 'c' => '00000000-0000-4000-8000-000000000009' ) ), false );
		self::assertInstanceOf( \WP_Error::class, Workflows::send_entry( 345 ) );
		self::assertSame( array(), Agend_Test_WP::$requests );
		self::assertSame( array(), Agend_Test_WP::$scheduled_events );
	}
}
