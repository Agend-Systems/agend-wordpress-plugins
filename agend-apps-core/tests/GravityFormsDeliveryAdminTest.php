<?php
/** @package Agend\Tests */
declare( strict_types=1 );

namespace Agend\Tests\Core;

use Agend\Tests\TestCase;
use Agend_Test_WP;
use Agend_Apps_Workflows as Workflows;
use Agend_Apps_Workflows_Delivery_Admin as Delivery;
use Agend_Apps_Workflows_Connection as Connection;
use GFAPI;
use GFCommon;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class GravityFormsDeliveryAdminTest extends TestCase {
	private const RECEIPT = '00000000-0000-4000-8000-000000000002';
	private $entry;

	protected function setUp(): void {
		parent::setUp();
		require_once __DIR__ . '/fixtures/workflows-stubs.php';
		require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/integrations/gravity-forms/class-agend-apps-workflows-connection.php';
		require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/integrations/gravity-forms/class-agend-apps-workflows.php';
		require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/integrations/gravity-forms/class-agend-apps-workflows-delivery-admin.php';
		Delivery::init();
		$this->entry = array( 'id' => 345, 'form_id' => 12, 'status' => 'active', 'date_created' => '2026-12-07 09:30:00', '1' => 'Original answer' );
		GFAPI::$entries = array( 345 => $this->entry );
		GFAPI::$forms = array( 12 => array( 'id' => 12, Workflows::SWITCH_KEY => true, 'fields' => array( (object) array( 'id' => 1, 'type' => 'text' ) ) ) );
		GFAPI::$meta = GFCommon::$messages = GFCommon::$errors = array();
		$GLOBALS['agend_test_current_user_can'] = array( 'gravityforms_edit_entries' => true );
		$_POST = $_GET = array();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		update_option( 'timezone_string', 'Australia/Adelaide' );
		update_option( 'date_format', 'd/m/Y' );
		update_option( 'time_format', 'H:i' );
		$key = array( 'u' => 'https://workflows.example.test', 'c' => '00000000-0000-4000-8000-000000000001', 's' => 'whsec_test' );
		update_option( Connection::OPTION, 'agwp1.' . rtrim( strtr( base64_encode( json_encode( $key ) ), '+/', '-_' ), '=' ) );
	}

	private function outcome( string $status, string $reason = 'network_error' ): void {
		gform_update_meta( 345, 'agend_delivery_status', $status );
		gform_update_meta( 345, 'agend_delivery_receipt', self::RECEIPT );
		gform_update_meta( 345, 'agend_delivery_next_at', strtotime( '2026-12-07T10:30:00Z' ) );
		gform_update_meta( 345, 'agend_delivery_attempts', json_encode( array(
			array( 'at' => '2026-12-07T09:30:00Z', 'status' => 500, 'reason' => 'http_500' ),
			array( 'at' => '2026-12-07T09:35:00Z', 'status' => null, 'reason' => $reason ),
		) ) );
	}

	private function column(): string {
		return apply_filters( 'gform_entries_column_filter', '', 12, Delivery::COLUMN, $this->entry, '' );
	}

	private function detail(): string {
		$boxes = apply_filters( 'gform_entry_detail_meta_boxes', array(), $this->entry, GFAPI::$forms[12] );
		ob_start();
		if ( isset( $boxes['agend_delivery'] ) ) {
			call_user_func( $boxes['agend_delivery']['callback'], null, array( 'args' => $boxes['agend_delivery']['callback_args'] ) );
		}
		return ob_get_clean();
	}

	private function post(): void {
		$_POST = array( 'entry_id' => '345', '_agend_nonce' => wp_create_nonce( Delivery::ACTION . '_345' ), 'detail' => '1' );
	}

	public function test_connected_form_column_shows_each_status_and_not_sent(): void {
		self::assertSame( 'Agend delivery', apply_filters( 'gform_entry_list_columns', array(), 12 )[ Delivery::COLUMN ] );
		self::assertSame( 'Not sent', $this->column() );
		self::assertStringContainsString( 'Not sent', $this->detail() );
		self::assertStringContainsString( 'Attempts: 0', $this->detail() );
		self::assertStringNotContainsString( 'Retry delivery', $this->detail() );
		$this->outcome( 'delivered', 'accepted' );
		self::assertSame( 'Delivered. Receipt: ' . self::RECEIPT, $this->column() );
		$this->outcome( 'retrying' );
		self::assertSame( 'Retrying. Next attempt: 07/12/2026 21:00', $this->column() );
		$this->outcome( 'failed', 'http_401' );
		self::assertSame( 'Failed. Agend could not verify the connection signature.', $this->column() );
		self::assertSame( 'untouched', apply_filters( 'gform_entries_column_filter', 'untouched', 12, '1', $this->entry, '' ) );
	}

	public function test_detail_shows_same_status_attempt_count_each_local_time_and_reason(): void {
		$this->outcome( 'failed', 'http_422' );
		$html = $this->detail();
		self::assertStringContainsString( $this->column(), $html );
		foreach ( array( 'Attempts: 2', '07/12/2026 20:00', '07/12/2026 20:05', 'Agend is temporarily unavailable.', 'Agend could not validate the entry.', 'Retry delivery' ) as $text ) {
			self::assertStringContainsString( $text, $html );
		}
		$this->outcome( 'retrying' );
		self::assertStringContainsString( $this->column(), $this->detail() );
		$this->outcome( 'delivered', 'accepted' );
		self::assertStringContainsString( $this->column(), $this->detail() );
	}

	public function test_only_entry_editors_see_any_delivery_ui_and_only_switched_on_forms(): void {
		$this->outcome( 'failed' );
		foreach ( array( 'no_permission', 'form_off' ) as $case ) {
			$GLOBALS['agend_test_current_user_can']['gravityforms_edit_entries'] = 'no_permission' !== $case;
			GFAPI::$forms[12][ Workflows::SWITCH_KEY ] = 'form_off' !== $case;
			self::assertSame( array(), apply_filters( 'gform_entry_list_columns', array(), 12 ) );
			self::assertSame( '', $this->column() );
			self::assertSame( '', $this->detail() );
			self::assertSame( array(), apply_filters( 'gform_entries_action_links', array(), '', $this->entry, 12 ) );
			ob_start();
			Delivery::render_detail( null, array( 'args' => $this->entry ) );
			self::assertSame( '', ob_get_clean() );
		}
	}

	public function test_failed_and_retrying_actions_submit_nonce_protected_post_without_nested_forms(): void {
		foreach ( array( 'failed', 'retrying' ) as $status ) {
			$this->outcome( $status );
			$actions = apply_filters( 'gform_entries_action_links', array(), '', $this->entry, 12 );
			$button = $actions['agend_retry_delivery']['link'];
			self::assertStringContainsString( 'type="submit"', $button );
			self::assertStringContainsString( 'form="agend-retry-345-list"', $button );
			self::assertStringNotContainsString( '<form', $this->detail() );
			ob_start();
			do_action( 'admin_footer' );
			$html = ob_get_clean();
			foreach ( array( 'method="post"', admin_url( 'admin-post.php' ), 'id="agend-retry-345-list"', 'id="agend-retry-345-detail"', 'name="entry_id" value="345"', 'name="action" value="' . Delivery::ACTION . '"', wp_create_nonce( Delivery::ACTION . '_345' ) ) as $text ) {
				self::assertStringContainsString( $text, $html );
			}
		}
		self::assertArrayHasKey( 'admin_post_' . Delivery::ACTION, Agend_Test_WP::$actions );
	}

	public function test_failed_and_retrying_retry_original_bytes_and_cancel_cron_before_transport(): void {
		foreach ( array( 'failed', 'retrying' ) as $status ) {
			$body = Workflows::webhook_request_args( array(), array( 'addon_slug' => Workflows::ADDON, 'meta' => array( 'agendManaged' => true ) ), $this->entry, GFAPI::$forms[12] )['body'];
			$this->outcome( $status );
			wp_schedule_single_event( time() + 60, Workflows::RETRY_HOOK, array( 345 ) );
			GFAPI::$entries[345]['1'] = 'Edited answer';
			Agend_Test_WP::$request_observer = static function () { self::assertSame( array(), Agend_Test_WP::$scheduled_events ); };
			Agend_Test_WP::queue_response( 200, array( 'receipt' => self::RECEIPT ) );
			$this->post();
			$url = Delivery::retry_request();
			self::assertStringContainsString( 'page=gf_entries', $url );
			self::assertStringContainsString( 'id=12', $url );
			self::assertStringContainsString( 'lid=345', $url );
			self::assertSame( $body, Agend_Test_WP::$requests[ array_key_last( Agend_Test_WP::$requests ) ]['body'] );
			self::assertSame( 345, json_decode( $body, true )['entry_id'] );
			self::assertSame( 'delivered', gform_get_meta( 345, Delivery::COLUMN ) );
			self::assertSame( array(), Agend_Test_WP::$scheduled_events );
		}
	}

	public function test_retry_of_remotely_accepted_entry_keeps_identity_and_original_duplicate_receipt(): void {
		$body = Workflows::webhook_request_args( array(), array( 'addon_slug' => Workflows::ADDON, 'meta' => array( 'agendManaged' => true ) ), $this->entry, GFAPI::$forms[12] )['body'];
		// Simulate a lost response after remote acceptance. The remote contract deduplicates by identity.
		Workflows::record_outcome( 345, Workflows::classify( new \WP_Error( 'timeout', 'Lost acknowledgement' ) ) );
		$runs = array( 345 => self::RECEIPT );
		Agend_Test_WP::$request_observer = static function ( $url, $args ) use ( &$runs, $body ) {
			self::assertSame( $body, $args['body'] );
			$id = json_decode( $args['body'], true )['entry_id'];
			self::assertArrayHasKey( $id, $runs );
			Agend_Test_WP::queue_response( 200, array( 'receipt' => $runs[ $id ], 'duplicate' => true ) );
		};
		$this->post();
		Delivery::retry_request();
		self::assertCount( 1, $runs );
		self::assertSame( self::RECEIPT, gform_get_meta( 345, 'agend_delivery_receipt' ) );
		self::assertSame( 'delivered', gform_get_meta( 345, Delivery::COLUMN ) );
		self::assertCount( 2, json_decode( gform_get_meta( 345, 'agend_delivery_attempts' ), true ) );
	}

	public function test_refuses_missing_permission_bad_nonce_wrong_entry_nonce_and_get_without_sending(): void {
		$this->outcome( 'retrying' );
		wp_schedule_single_event( time() + 60, Workflows::RETRY_HOOK, array( 345 ) );
		foreach ( array( 'capability', 'nonce', 'other_entry', 'get' ) as $case ) {
			$this->post();
			$_SERVER['REQUEST_METHOD'] = 'get' === $case ? 'GET' : 'POST';
			$GLOBALS['agend_test_current_user_can']['gravityforms_edit_entries'] = 'capability' !== $case;
			if ( 'nonce' === $case ) { $_POST['_agend_nonce'] = 'forged'; }
			if ( 'other_entry' === $case ) { $_POST['_agend_nonce'] = wp_create_nonce( Delivery::ACTION . '_999' ); }
			try { Delivery::retry_request(); self::fail( 'Expected refusal' ); }
			catch ( \Agend_Test_WP_Die_Exception $error ) { self::assertSame( 'You cannot retry this delivery.', $error->getMessage() ); }
			self::assertCount( 1, Agend_Test_WP::$scheduled_events );
		}
		self::assertSame( array(), Agend_Test_WP::$requests );
	}

	public function test_delivered_and_unsent_entries_have_no_retry_and_cannot_be_posted(): void {
		foreach ( array( 'delivered', '' ) as $status ) {
			$this->outcome( $status );
			self::assertSame( array(), apply_filters( 'gform_entries_action_links', array(), '', $this->entry, 12 ) );
			self::assertStringNotContainsString( 'Retry delivery', $this->detail() );
			$this->post();
			try { Delivery::retry_request(); self::fail( 'Expected refusal' ); }
			catch ( \Agend_Test_WP_Die_Exception $error ) { self::assertSame( 'This entry is not available for retry.', $error->getMessage() ); }
		}
		self::assertSame( array(), Agend_Test_WP::$requests );
	}

	public function test_retry_refuses_disabled_or_missing_form_and_missing_entry(): void {
		$this->outcome( 'failed' );
		foreach ( array( 'disabled', 'missing_form', 'missing_entry' ) as $case ) {
			GFAPI::$forms[12][ Workflows::SWITCH_KEY ] = false;
			if ( 'missing_form' === $case ) { GFAPI::$forms = array(); }
			if ( 'missing_entry' === $case ) { GFAPI::$entries = array(); }
			$this->post();
			try { Delivery::retry_request(); self::fail( 'Expected refusal' ); }
			catch ( \Agend_Test_WP_Die_Exception $error ) { self::assertSame( 'This entry is not available for retry.', $error->getMessage() ); }
		}
		self::assertSame( array(), Agend_Test_WP::$requests );
	}

	public function test_all_fixed_reasons_are_sentences_and_untrusted_text_is_never_shown(): void {
		foreach ( array( 'network_error', 'invalid_receipt', 'http_401', 'http_404', 'http_409', 'http_422', 'http_429', 'http_5xx', 'http_503', 'entry_not_active', 'form_not_connected', 'not_connected', 'invalid_envelope', 'entry_not_found', '<script>secret remote text</script>' ) as $code ) {
			$this->outcome( 'failed', $code );
			$html = $this->detail();
			self::assertStringNotContainsString( $code, $html );
			self::assertStringNotContainsString( 'secret remote text', $html );
			self::assertStringContainsString( $this->column(), $html );
		}
		$this->outcome( 'delivered' );
		gform_update_meta( 345, 'agend_delivery_receipt', '<img src=x onerror=alert(1)>' );
		self::assertStringNotContainsString( '<img', $this->detail() );
		self::assertStringContainsString( '&lt;img', $this->column() );
	}

	public function test_notice_queues_persisted_outcome_before_list_and_detail_render(): void {
		self::assertContains( array( Delivery::class, 'notice' ), Agend_Test_WP::$actions['admin_init'] );
		self::assertArrayNotHasKey( 'admin_notices', Agend_Test_WP::$actions );
		foreach ( array( '0', '1' ) as $detail ) {
			foreach ( array( 200, 429, 422 ) as $code ) {
				GFCommon::$messages = GFCommon::$errors = array();
				$this->outcome( 'failed' );
				Agend_Test_WP::queue_response( $code, 200 === $code ? array( 'receipt' => self::RECEIPT ) : array( 'message' => '<script>remote secret</script>' ) );
				$this->post();
				$_POST['detail'] = $detail;
				$url = Delivery::retry_request();
				parse_str( parse_url( $url, PHP_URL_QUERY ), $_GET );
				self::assertSame( '1' === $detail, isset( $_GET['lid'] ) );
				ob_start();
				do_action( 'admin_init' );
				self::assertSame( '', ob_get_clean(), 'Queue messages for Gravity Forms rather than echoing outside its screen.' );
				$expected = array( 'Agend Workflows delivery: ' . $this->column() );
				self::assertSame( 200 === $code ? $expected : array(), GFCommon::$messages );
				self::assertSame( 200 === $code ? array() : $expected, GFCommon::$errors );
				self::assertStringNotContainsString( 'remote secret', implode( '', array_merge( GFCommon::$messages, GFCommon::$errors ) ) );
			}
		}
	}

	public function test_notice_keeps_capability_page_entry_and_connected_form_guards(): void {
		$this->outcome( 'failed' );
		foreach ( array( 'capability', 'page', 'no_notice', 'array_notice', 'missing_entry', 'disabled_form', 'missing_form' ) as $case ) {
			GFAPI::$entries = array( 345 => $this->entry );
			GFAPI::$forms[12] = array( 'id' => 12, Workflows::SWITCH_KEY => true );
			$GLOBALS['agend_test_current_user_can']['gravityforms_edit_entries'] = 'capability' !== $case;
			$_GET = array( 'page' => 'gf_entries', 'agend_delivery_notice' => '345' );
			if ( 'page' === $case ) { $_GET['page'] = 'gf_edit_forms'; }
			if ( 'no_notice' === $case ) { unset( $_GET['agend_delivery_notice'] ); }
			if ( 'array_notice' === $case ) { $_GET['agend_delivery_notice'] = array( '345' ); }
			if ( 'missing_entry' === $case ) { GFAPI::$entries = array(); }
			if ( 'disabled_form' === $case ) { GFAPI::$forms[12][ Workflows::SWITCH_KEY ] = false; }
			if ( 'missing_form' === $case ) { GFAPI::$forms = array(); }
			do_action( 'admin_init' );
			self::assertSame( array(), GFCommon::$messages, $case );
			self::assertSame( array(), GFCommon::$errors, $case );
		}
	}

	public function test_notice_queues_escaped_plain_message_text(): void {
		$this->outcome( 'delivered' );
		gform_update_meta( 345, 'agend_delivery_receipt', '<img src=x onerror=alert(1)>' );
		$_GET = array( 'page' => 'gf_entries', 'agend_delivery_notice' => '345' );
		do_action( 'admin_init' );
		self::assertSame( array( 'Agend Workflows delivery: Delivered. Receipt: &lt;img src=x onerror=alert(1)&gt;' ), GFCommon::$messages );
		self::assertSame( array(), GFCommon::$errors );
	}
}
