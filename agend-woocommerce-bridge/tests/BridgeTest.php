<?php
/**
 * Signed wire contract and recovery behaviour against the shared WP-free harness.
 *
 * @package Agend\Tests
 */

declare( strict_types=1 );

namespace Agend\Tests\WooCommerceBridge;

use Agend\Tests\TestCase;
use Agend_Test_WP;
use Agend_WooCommerce_Bridge_Collector as Collector;
use Agend_WooCommerce_Bridge_Settings as Settings;
use Agend_WooCommerce_Bridge_Sync as Sync;
use PHPUnit\Framework\Attributes\Test;

require_once AGEND_TESTS_ROOT . '/agend-woocommerce-bridge/includes/class-settings.php';
require_once AGEND_TESTS_ROOT . '/agend-woocommerce-bridge/includes/class-collector.php';
require_once AGEND_TESTS_ROOT . '/agend-woocommerce-bridge/includes/class-sync.php';

final class BridgeTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		require_once __DIR__ . '/fixtures.php';
		Settings::store( 'connection-example', 'unit-test-signing-value' );
		$user                                     = new \WP_User( 10 );
		$user->user_email                         = 'member@example.test';
		$user->first_name                         = 'Sam';
		$user->last_name                          = 'Example';
		$GLOBALS['agend_test_users']              = array( $user );
		$GLOBALS['agend_wc_bridge_memberships']   = array();
		$GLOBALS['agend_wc_bridge_teams']         = array( 42 => new \Agend_Test_WC_Bridge_Team() );
		$GLOBALS['agend_wc_bridge_subscriptions'] = array( 70 => new \Agend_Test_WC_Bridge_Subscription() );
		$GLOBALS['agend_test_home_url']           = 'https://example.test';
		$this->membership( 20 );
		Sync::register();
	}

	protected function tearDown(): void {
		// Clear request-local captures even when an assertion fails.
		Sync::flush();
		unset( $GLOBALS['agend_test_home_url'] );
		parent::tearDown();
	}

	private function membership( int $id, int $subscription = 0, int $team = 0 ): void {
		$GLOBALS['agend_wc_bridge_memberships'][ $id ] = new \Agend_Test_WC_Bridge_Membership( $id );
		$GLOBALS['agend_test_posts'][ $id ]            = new \WP_Post(
			array(
				'ID'          => $id,
				'post_type'   => 'wc_user_membership',
				'post_status' => 'wcm-active',
			)
		);
		$GLOBALS['agend_test_post_meta'][ $id ]        = array(
			'_subscription_id' => $subscription,
			'_team_id'         => $team,
		);
	}

	private function team(): void {
		$GLOBALS['agend_test_posts'][42]     = new \WP_Post(
			array(
				'ID'        => 42,
				'post_type' => 'wc_memberships_team',
			)
		);
		$GLOBALS['agend_test_post_meta'][42] = array(
			'_subscription_id'       => 70,
			'_membership_start_date' => '2026-01-01 00:00:00',
			'_membership_end_date'   => '2027-01-01 00:00:00',
		);
	}

	private function item(): array {
		return Collector::membership( 20 );
	}

	private function failNext( int $status = 500 ): void {
		Agend_Test_WP::$canned_responses[] = array(
			'status' => $status,
			'body'   => '{}',
		);
	}

	private function jobs(): array {
		return array_filter( Agend_Test_WP::$options, static fn( $key ) => str_starts_with( $key, Sync::QUEUE_PREFIX ), ARRAY_FILTER_USE_KEY );
	}

	private function items(): array {
		return array_map( static fn( $request ) => json_decode( $request['body'], true )['items'][0], Agend_Test_WP::$requests );
	}

	#[Test]
	public function signature_covers_the_exact_raw_body_and_contract_headers(): void {
		$this->assertTrue( Sync::push( $this->item() ) );
		$request = Agend_Test_WP::$requests[0];
		$this->assertSame( 'https://api.example.test/v1/webhooks/woocommerce', $request['url'] );
		$this->assertSame( 'POST', $request['method'] );
		$this->assertSame( 'application/json', $request['headers']['Content-Type'] );
		$this->assertSame( 'connection-example', $request['headers']['Agend-Connection'] );
		$this->assertMatchesRegularExpression( '/^t=\d+,v1=[a-f0-9]{64}$/', $request['headers']['Agend-Signature'] );
		preg_match( '/^t=(\d+),v1=(.*)$/', $request['headers']['Agend-Signature'], $parts );
		$this->assertSame( hash_hmac( 'sha256', $parts[1] . '.' . $request['body'], 'unit-test-signing-value' ), $parts[2] );
		$this->assertLessThanOrEqual( 1, abs( time() - (int) $parts[1] ) );
		$body = json_decode( $request['body'], true );
		$this->assertSame( array( 'version', 'kind', 'site_url', 'sent_at', 'items' ), array_keys( $body ) );
		$this->assertSame( 1, $body['version'] );
		$this->assertSame( 'membership_change', $body['kind'] );
		$this->assertSame( 'https://example.test', $body['site_url'] );
		$this->assertSame( gmdate( 'Y-m-d\TH:i:s\Z', (int) $parts[1] ), $body['sent_at'] );
		$item        = $body['items'][0];
		$fingerprint = $item['fingerprint'];
		unset( $item['fingerprint'] );
		$this->assertSame( hash( 'sha256', wp_json_encode( $item ) ), $fingerprint );
		$this->assertSame( array( 'type', 'external_id', 'wp_user_id', 'email', 'first_name', 'last_name', 'plan_id', 'membership_status', 'subscription_status', 'start_date', 'end_date' ), array_keys( $item ) );
		$this->assertSame( 'wcm-active', $item['membership_status'] );
		$this->assertNull( $item['subscription_status'] );
		$this->assertSame( '2026-01-01T00:00:00Z', $item['start_date'] );
		$this->assertNull( $item['end_date'] );
	}

	#[Test]
	public function last_successful_fingerprint_skips_unchanged_payload_but_not_changes(): void {
		Sync::push( $this->item() );
		Sync::push( $this->item() );
		$this->assertCount( 1, Agend_Test_WP::$requests );
		$GLOBALS['agend_test_posts'][20]->post_status = 'wcm-expired';
		Sync::push( $this->item() );
		$this->assertCount( 2, Agend_Test_WP::$requests );
		$this->assertSame( 'wcm-expired', $this->items()[1]['membership_status'] );
	}

	#[Test]
	public function skipped_and_refused_200_results_are_delivered(): void {
		foreach ( array( 'skipped', 'refused' ) as $outcome ) {
			Agend_Test_WP::$canned_responses[] = array(
				'status' => 200,
				'body'   => wp_json_encode(
					array(
						'results' => array(
							array(
								'external_id' => '20',
								'outcome'     => $outcome,
							),
						),
					)
				),
			);
			$item                              = $this->item();
			$item['last_name']                 = $outcome;
			$this->assertTrue( Sync::push( $item ) );
			$this->assertTrue( Sync::push( $item ) );
		}
		$this->assertCount( 2, Agend_Test_WP::$requests );
		$this->assertSame( array(), $this->jobs() );
	}

	#[Test]
	public function every_non_200_and_network_error_remains_retryable_without_success_fingerprint(): void {
		foreach ( array( 401, 422, 500, 201 ) as $status ) {
			$this->failNext( $status );
			$this->assertFalse( Sync::push( $this->item() ) );
			$this->assertSame( $status, array_values( $this->jobs() )[0]['http_status'] );
		}
		Agend_Test_WP::$canned_responses[] = array( 'error' => new \WP_Error( 'transport_error', 'Untrusted remote message' ) );
		$this->assertFalse( Sync::push( $this->item() ) );
		$this->assertStringNotContainsString( 'Untrusted remote message', wp_json_encode( $this->jobs() ) );
		$this->assertTrue( Sync::push( $this->item() ) );
		$this->assertCount( 6, Agend_Test_WP::$requests );
	}

	#[Test]
	public function cron_retries_back_off_to_one_hour_and_do_not_duplicate_events(): void {
		$this->failNext();
		Sync::push( $this->item() );
		$event = Agend_Test_WP::$scheduled_events[0];
		$this->assertEqualsWithDelta( time() + 60, $event['timestamp'], 1 );
		$this->failNext();
		Sync::push( $this->item() );
		$this->assertCount( 1, Agend_Test_WP::$scheduled_events );
		foreach ( array( 240, 480, 960, 1920, 3600, 3600 ) as $delay ) {
			Agend_Test_WP::$scheduled_events = array(); // WP-Cron removes a single event before dispatch.
			$this->failNext();
			do_action( Sync::RETRY_HOOK, $event['args'][0] );
			$this->assertEqualsWithDelta( time() + $delay, Agend_Test_WP::$scheduled_events[0]['timestamp'], 1 );
		}
		Agend_Test_WP::$scheduled_events = array();
		do_action( Sync::RETRY_HOOK, $event['args'][0] );
		$this->assertSame( array(), $this->jobs() );
		$this->assertCount( 0, Agend_Test_WP::$scheduled_events );
	}

	#[Test]
	public function sweep_resends_all_failed_holdings_including_deleted_records(): void {
		$this->membership( 21 );
		foreach ( array( 20, 21 ) as $id ) {
			$this->failNext();
			Sync::push( Collector::membership( $id ) );
		}
		unset( $GLOBALS['agend_wc_bridge_memberships'][20], $GLOBALS['agend_test_posts'][20], $GLOBALS['agend_test_post_meta'][20] );
		$this->assertSame(
			array(
				'delivered' => 2,
				'failed'    => 0,
			),
			Sync::sweep()
		);
		$this->assertCount( 4, Agend_Test_WP::$requests );
		$this->assertSame( array(), $this->jobs() );
		$this->assertCount( 0, Agend_Test_WP::$scheduled_events );
		$this->assertSame(
			array(
				'delivered' => 0,
				'failed'    => 0,
			),
			Sync::sweep()
		);
	}

	#[Test]
	public function subscription_fans_out_to_individuals_and_teams_even_without_team_seats(): void {
		$this->membership( 20, 70 );
		$this->membership( 21, 70, 42 );
		$this->membership( 22, 70, 42 );
		$this->membership( 23, 71 );
		$this->team();
		do_action( 'woocommerce_subscription_status_updated', new \Agend_Test_WC_Bridge_Subscription(), 'on-hold', 'active' );
		do_action( 'shutdown' );
		$items = $this->items();
		$this->assertCount( 2, $items );
		$this->assertSame( array( '20', 'team-42' ), array_column( $items, 'external_id' ) );
		$this->assertSame( array( 'on-hold', 'on-hold' ), array_column( $items, 'subscription_status' ) );
		$this->assertSame( array( 'type', 'external_id', 'team_id', 'plan_id', 'subscription_status', 'start_date', 'end_date', 'fingerprint' ), array_keys( $items[1] ) );
		$this->assertSame( '2027-01-01T00:00:00Z', $items[1]['end_date'] );
		// The corporate holding must still be found with zero allocated seats.
		unset( $GLOBALS['agend_test_posts'][21], $GLOBALS['agend_test_posts'][22] );
		do_action( 'woocommerce_subscription_status_updated', new \Agend_Test_WC_Bridge_Subscription(), 'cancelled', 'on-hold' );
		do_action( 'shutdown' );
		$this->assertSame( array( '20', 'team-42' ), array_column( array_slice( $this->items(), 2 ), 'external_id' ) );
	}

	#[Test]
	public function status_hook_waits_for_final_team_meta_and_never_sends_a_seat(): void {
		do_action( 'wc_memberships_user_membership_status_changed', $GLOBALS['agend_wc_bridge_memberships'][20], 'pending', 'active' );
		$this->assertCount( 0, Agend_Test_WP::$requests );
		$this->team();
		$GLOBALS['agend_test_post_meta'][20]['_team_id'] = 42;
		do_action( 'shutdown' );
		$this->assertSame( array( 'team-42' ), array_column( $this->items(), 'external_id' ) );
	}

	#[Test]
	public function native_team_meta_is_also_excluded_from_individual_payloads(): void {
		$this->team();
		$GLOBALS['agend_test_post_meta'][20]['_wc_memberships_for_teams_team_id'] = 42;
		$this->assertSame( 'team', Collector::membership( 20 )['type'] );
		unset( $GLOBALS['agend_wc_bridge_teams'][42] );
		$this->assertNull( Collector::membership( 20 ), 'Missing team must never fall back to an individual.' );
	}

	#[Test]
	public function retry_does_not_write_a_former_individual_that_is_now_a_team_seat(): void {
		$this->failNext();
		Sync::push( $this->item() );
		$this->team();
		$GLOBALS['agend_test_post_meta'][20]['_team_id'] = 42;
		$this->assertSame(
			array(
				'delivered' => 1,
				'failed'    => 0,
			),
			Sync::sweep()
		);
		$this->assertSame( array( '20', 'team-42' ), array_column( $this->items(), 'external_id' ) );
	}

	#[Test]
	public function saved_transfer_and_scheduled_expiry_hooks_send_current_state(): void {
		do_action( 'wc_memberships_user_membership_saved', false, array( 'user_membership_id' => 20 ) );
		do_action( 'shutdown' );
		$GLOBALS['agend_test_users'][0]->user_email = 'replacement@example.test';
		do_action( 'wc_memberships_user_membership_transferred', $GLOBALS['agend_wc_bridge_memberships'][20], 10, 11 );
		do_action( 'shutdown' );
		$GLOBALS['agend_test_posts'][20]->post_status = 'wcm-expired';
		do_action( 'wc_memberships_user_membership_status_changed', $GLOBALS['agend_wc_bridge_memberships'][20], 'active', 'expired' );
		do_action( 'shutdown' );
		$this->assertCount( 3, Agend_Test_WP::$requests );
		$this->assertSame( 'replacement@example.test', $this->items()[1]['email'] );
		$this->assertSame( 'wcm-expired', $this->items()[2]['membership_status'] );
	}

	#[Test]
	public function deleted_hook_retains_the_before_delete_snapshot(): void {
		do_action( 'before_delete_post', 20, $GLOBALS['agend_test_posts'][20] );
		unset( $GLOBALS['agend_wc_bridge_memberships'][20], $GLOBALS['agend_test_posts'][20], $GLOBALS['agend_test_post_meta'][20] );
		do_action( 'wc_memberships_user_membership_deleted', 20 );
		do_action( 'shutdown' );
		$this->assertSame( '20', $this->items()[0]['external_id'] );
		$this->assertSame( 'wcm-active', $this->items()[0]['membership_status'] );
	}

	#[Test]
	public function subscription_deleted_and_trashed_hooks_send_linked_holding_state(): void {
		$this->membership( 20, 70 );
		foreach ( array( 'woocommerce_subscription_deleted', 'woocommerce_subscription_trashed' ) as $hook ) {
			do_action( $hook, 70 );
			do_action( 'shutdown' );
		}
		$this->assertCount( 1, Agend_Test_WP::$requests, 'Identical raw state is skipped even on a different hook.' );
		$this->assertSame( 'on-hold', $this->items()[0]['subscription_status'] );
	}

	#[Test]
	public function seat_hooks_only_mark_membership_state_dirty_for_later_reconcile(): void {
		do_action( 'wc_memberships_for_teams_add_team_member', new \Agend_Test_WC_Bridge_Team_Member(), new \Agend_Test_WC_Bridge_Team() );
		do_action( 'wc_memberships_for_teams_after_remove_team_member', 10, new \Agend_Test_WC_Bridge_Team_Member(), new \Agend_Test_WC_Bridge_Team() );
		do_action( 'shutdown' );
		$this->assertArrayHasKey( 'agend_wc_bridge_seats_dirty_42', Agend_Test_WP::$options );
		$this->assertCount( 0, Agend_Test_WP::$requests );
	}

	#[Test]
	public function settings_never_render_secret_and_store_without_autoload(): void {
		$this->assertFalse( Agend_Test_WP::$option_autoloads[ Settings::SECRET ] );
		Settings::store( 'connection-example', '' );
		$this->assertSame( 'unit-test-signing-value', Settings::secret() );
		$GLOBALS['agend_test_current_user_can']['manage_options'] = true;
		ob_start();
		Settings::render();
		$html = ob_get_clean();
		$this->assertStringNotContainsString( Settings::secret(), $html );
		$this->assertStringContainsString( 'type="password"', $html );
	}

	#[Test]
	public function connection_change_does_not_inherit_last_success_fingerprint_or_misroute_old_jobs(): void {
		Sync::push( $this->item() );
		$this->failNext();
		$item              = $this->item();
		$item['last_name'] = 'Changed';
		Sync::push( $item );
		Settings::store( 'connection-other', '' );
		$this->assertSame(
			array(
				'delivered' => 0,
				'failed'    => 1,
			),
			Sync::sweep()
		);
		$this->assertCount( 2, Agend_Test_WP::$requests );
		Sync::push( $this->item() );
		$this->assertCount( 3, Agend_Test_WP::$requests );
	}

	#[Test]
	public function missing_credentials_leave_a_recoverable_job_without_http(): void {
		update_option( Settings::SECRET, '', false );
		$this->assertFalse( Sync::push( $this->item() ) );
		$this->assertCount( 0, Agend_Test_WP::$requests );
		Settings::store( 'connection-example', 'unit-test-signing-value' );
		$this->assertSame(
			array(
				'delivered' => 1,
				'failed'    => 0,
			),
			Sync::sweep()
		);
	}
	#[Test]
	public function unavailable_team_after_save_never_leaks_the_earlier_individual_snapshot(): void {
		do_action( 'wc_memberships_user_membership_status_changed', $GLOBALS['agend_wc_bridge_memberships'][20], 'pending', 'active' );
		$GLOBALS['agend_test_post_meta'][20]['_team_id'] = 999;
		do_action( 'shutdown' );
		$this->assertCount( 0, Agend_Test_WP::$requests );
	}

	#[Test]
	public function successful_delivery_cannot_delete_a_newer_concurrently_queued_state(): void {
		$this->failNext();
		Sync::push( $this->item() );
		$option                               = array_keys( $this->jobs() )[0];
		$new_job                              = $this->jobs()[ $option ];
		$new_job['item']['membership_status'] = 'wcm-expired';
		unset( $new_job['item']['fingerprint'] );
		$new_job['item']['fingerprint'] = hash( 'sha256', wp_json_encode( $new_job['item'] ) );
		$new_job['attempts']            = 0;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated database double for the concurrent update test.
		$GLOBALS['wpdb'] = new class( $option, $new_job ) extends \wpdb {
			/**
			 * Queue option being replaced by another request.
			 *
			 * @var string
			 */
			private $option;
			/**
			 * Newer job injected during compare-and-delete.
			 *
			 * @var array|null
			 */
			private $job;
			public function __construct( string $option, array $job ) {
				$this->option = $option;
				$this->job    = $job;
			}
			public function query( string $query ) {
				if ( str_starts_with( $query, 'DELETE FROM' ) && $this->job ) {
					// Simulate another request's update while this request still caches the old job.
					Agend_Test_WP::$options[ $this->option ] = $this->job;
					$this->job                               = null;
				}
				return parent::query( $query );
			}
		};
		Sync::sweep();
		$this->assertCount( 1, $this->jobs() );
		Sync::sweep();
		$this->assertCount( 0, $this->jobs() );
		$this->assertSame( 'wcm-expired', $this->items()[2]['membership_status'] );
	}
	#[Test]
	public function hpos_subscription_deletion_retains_the_last_raw_status_after_the_order_is_gone(): void {
		$this->membership( 20, 70 );
		do_action( 'woocommerce_before_delete_order', 70, new \Agend_Test_WC_Bridge_Subscription() );
		unset( $GLOBALS['agend_wc_bridge_subscriptions'][70] );
		do_action( 'woocommerce_subscription_deleted', 70 );
		do_action( 'shutdown' );
		$this->assertCount( 1, Agend_Test_WP::$requests );
		$this->assertSame( 'on-hold', $this->items()[0]['subscription_status'] );
	}

	#[Test]
	public function subscription_push_refreshes_membership_fields_after_all_status_listeners_finish(): void {
		$this->membership( 20, 70 );
		do_action( 'woocommerce_subscription_status_updated', new \Agend_Test_WC_Bridge_Subscription(), 'on-hold', 'active' );
		$GLOBALS['agend_test_posts'][20]->post_status = 'wcm-delayed';
		do_action( 'shutdown' );
		$this->assertSame( 'wcm-delayed', $this->items()[0]['membership_status'] );
		$this->assertSame( 'on-hold', $this->items()[0]['subscription_status'] );
	}
	#[Test]
	public function a_job_captured_before_connection_setup_binds_to_the_first_configured_connection(): void {
		Settings::store( '', 'unit-test-signing-value' );
		$this->assertFalse( Sync::push( $this->item() ) );
		$this->assertCount( 0, Agend_Test_WP::$requests );
		Settings::store( 'connection-example', '' );
		$this->assertSame(
			array(
				'delivered' => 1,
				'failed'    => 0,
			),
			Sync::sweep()
		);
		$this->assertCount( 1, Agend_Test_WP::$requests );
		$this->assertCount( 0, $this->jobs() );
	}
}
