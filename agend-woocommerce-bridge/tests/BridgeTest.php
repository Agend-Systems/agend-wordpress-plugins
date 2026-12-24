<?php
/**
 * Signed wire contract, durable capture and bounded recovery regressions.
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
require_once AGEND_TESTS_ROOT . '/agend-woocommerce-bridge/includes/class-reconcile.php';

final class BridgeTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		require_once __DIR__ . '/fixtures.php';
		update_option( 'agend_apps_root_url_for_tests', 'https://api.example.test' );
		Settings::store( 'connection-example', 'unit-test-signing-value' );
		$user                                        = new \WP_User( 10 );
		$user->user_email                            = 'member@example.test';
		$user->first_name                            = 'Sam';
		$user->last_name                             = 'Example';
		$GLOBALS['agend_test_users']                 = array( $user );
		$GLOBALS['agend_wc_bridge_memberships']      = array();
		$GLOBALS['agend_wc_bridge_teams']            = array( 42 => new \Agend_Test_WC_Bridge_Team() );
		$GLOBALS['agend_wc_bridge_subscriptions']    = array( 70 => new \Agend_Test_WC_Bridge_Subscription() );
		$GLOBALS['agend_wc_bridge_membership_reads'] = array();
		$GLOBALS['agend_test_home_url']              = 'https://example.test';
		$this->membership( 20 );
		Sync::register();
	}

	protected function tearDown(): void {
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
		return Collector::membership( 20 ); }
	private function failNext( int $status = 500 ): void {
		Agend_Test_WP::$canned_responses[] = array(
			'status' => $status,
			'body'   => '{}',
		);
	}
	private function jobs( string $prefix = Sync::QUEUE_PREFIX ): array {
		return array_filter( Agend_Test_WP::$options, static fn( $key ) => str_starts_with( $key, $prefix ), ARRAY_FILTER_USE_KEY );
	}
	private function items(): array {
		$items = array();
		foreach ( Agend_Test_WP::$requests as $request ) {
			$items = array_merge( $items, json_decode( $request['body'], true )['items'] );
		}
		return $items;
	}
	private function counts( int $delivered = 0, int $failed = 0, int $permanent = 0, int $orphaned = 0, int $busy = 0 ): array {
		return compact( 'delivered', 'failed', 'permanent', 'orphaned', 'busy' );
	}
	private function attempt( array $item ): bool {
		Sync::push( $item );
		$this->sweepDue();
		foreach ( $this->jobs() as $job ) {
			if ( $job['item']['external_id'] === $item['external_id'] ) {
				return false;
			}
		}
		return true;
	}
	private function sweepDue(): array {
		$this->makeDue();
		return Sync::sweep();
	}

	private function makeDue(): void {
		foreach ( $this->jobs() as $option => $job ) {
			$job['next_attempt_at'] = 0;
			update_option( $option, $job, false );
		}
	}

	#[Test]
	public function signature_covers_the_exact_body_and_unversioned_root_endpoint(): void {
		$this->assertTrue( $this->attempt( $this->item() ) );
		$request = Agend_Test_WP::$requests[0];
		$this->assertSame( 'https://api.example.test/webhooks/woocommerce', $request['url'] );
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
		$this->assertSame( array( 'type', 'external_id', 'wp_user_id', 'email', 'first_name', 'last_name', 'plan_id', 'membership_status', 'subscription_status', 'start_date', 'end_date', 'installment_plan', 'subscription_next_payment_date', 'subscription_end_date' ), array_keys( $item ) );
		$this->assertSame( 'wcm-active', $item['membership_status'] );
		$this->assertNull( $item['subscription_status'] );
		$this->assertSame( '2026-01-01T00:00:00+00:00', $item['start_date'] );
		$this->assertNull( $item['end_date'] );
	}

	#[Test]
	public function bypass_header_matches_core_and_is_absent_when_unconfigured(): void {
		$this->attempt( $this->item() );
		$this->assertArrayNotHasKey( 'x-vercel-protection-bypass', Agend_Test_WP::$requests[0]['headers'] );
		update_option( 'agend_apps_vercel_bypass_for_tests', 'unit-test-bypass-value' );
		$item                      = $this->item();
		$item['membership_status'] = 'wcm-expired';
		$this->attempt( $item );
		$this->assertSame( 'unit-test-bypass-value', Agend_Test_WP::$requests[1]['headers']['x-vercel-protection-bypass'] );
	}

	#[Test]
	public function fingerprints_skip_unchanged_success_but_send_changed_state(): void {
		$this->attempt( $this->item() );
		$this->attempt( $this->item() );
		$this->assertCount( 1, Agend_Test_WP::$requests );
		$GLOBALS['agend_test_posts'][20]->post_status = 'wcm-expired';
		$this->attempt( $this->item() );
		$this->assertSame( 'wcm-expired', $this->items()[1]['membership_status'] );
	}

	#[Test]
	public function skipped_and_refused_200_responses_are_delivered(): void {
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
			$this->assertTrue( $this->attempt( $item ) );
			$this->assertTrue( $this->attempt( $item ) );
		}
		$this->assertCount( 2, Agend_Test_WP::$requests );
		$this->assertCount( 0, $this->jobs() );
	}

	#[Test]
	public function retryable_responses_and_transport_errors_never_advance_the_success_fingerprint(): void {
		foreach ( array( 401, 403, 404, 408, 409, 429, 500, 201 ) as $status ) {
			$this->failNext( $status );
			$this->assertFalse( $this->attempt( $this->item() ) );
			$this->assertSame( $status, array_values( $this->jobs() )[0]['http_status'] );
			$this->assertFalse( array_values( $this->jobs() )[0]['permanent'] );
		}
		Agend_Test_WP::$canned_responses[] = array( 'error' => new \WP_Error( 'transport_error', 'Untrusted remote message' ) );
		$this->assertFalse( $this->attempt( $this->item() ) );
		$this->assertStringNotContainsString( 'Untrusted remote message', wp_json_encode( $this->jobs() ) );
		$this->assertTrue( $this->attempt( $this->item() ) );
		$this->assertCount( 10, Agend_Test_WP::$requests );
	}

	#[Test]
	public function permanent_4xx_failures_are_parked_and_reported_until_payload_changes(): void {
		foreach ( array( 400, 413, 422 ) as $status ) {
			$item              = $this->item();
			$item['last_name'] = 'Example ' . $status;
			$this->failNext( $status );
			$this->assertFalse( $this->attempt( $item ) );
			$this->assertTrue( array_values( $this->jobs() )[0]['permanent'] );
			$requests = count( Agend_Test_WP::$requests );
			$this->makeDue();
			do_action( Sync::RETRY_HOOK );
			$this->assertSame( $this->counts( 0, 1, 1 ), $this->sweepDue() );
			$this->assertCount( $requests, Agend_Test_WP::$requests );
		}
		$this->assertTrue( $this->attempt( $this->item() ) );
	}

	#[Test]
	public function one_recurring_event_honours_per_job_backoff_and_does_not_retry_early(): void {
		foreach ( array( 60, 120, 240, 480, 960, 1920, 3600, 3600 ) as $delay ) {
			$this->failNext();
			$this->assertFalse( $this->attempt( $this->item() ) );
			$job = array_values( $this->jobs() )[0];
			$this->assertEqualsWithDelta( time() + $delay, $job['next_attempt_at'], 1 );
			$count = count( Agend_Test_WP::$requests );
			do_action( Sync::RETRY_HOOK );
			$this->assertCount( $count, Agend_Test_WP::$requests );
		}
		$this->assertCount( 1, Agend_Test_WP::$scheduled_events );
		$this->assertSame( array(), Agend_Test_WP::$scheduled_events[0]['args'] );
		$this->assertSame( 'agend_wc_bridge_minute', Agend_Test_WP::$scheduled_events[0]['recurrence'] );
		$this->assertSame( 60, Sync::cron_schedules( array() )['agend_wc_bridge_minute']['interval'] );
		$this->makeDue();
		do_action( Sync::RETRY_HOOK );
		$this->assertCount( 0, $this->jobs() );
	}

	#[Test]
	public function every_capture_is_durable_before_the_first_cron_http_and_each_run_sends_only_100(): void {
		for ( $id = 100; $id < 205; ++$id ) {
			$this->membership( $id );
			do_action( 'wc_memberships_user_membership_saved', false, array( 'user_membership_id' => $id ) );
		}
		$this->assertCount( 105, $this->jobs() );
		$this->assertCount( 0, Agend_Test_WP::$requests );
		Agend_Test_WP::$request_observer = function ( $url, $args ): void {
			unset( $url );
			$this->assertCount( 105, $this->jobs() );
			$this->assertCount( 100, json_decode( $args['body'], true )['items'] );
		};
		do_action( Sync::RETRY_HOOK );
		Agend_Test_WP::$request_observer = null;
		$this->assertCount( 1, Agend_Test_WP::$requests );
		$this->assertCount( 5, $this->jobs() );
		$this->assertCount( 1, Agend_Test_WP::$scheduled_events );
		do_action( Sync::RETRY_HOOK );
		$this->assertCount( 2, Agend_Test_WP::$requests );
		$this->assertCount( 0, $this->jobs() );
	}

	#[Test]
	public function an_interrupted_http_attempt_leaves_every_capture_recoverable(): void {
		for ( $id = 100; $id < 205; ++$id ) {
			$this->membership( $id );
			Sync::membership_changed( $id );
		}
		Agend_Test_WP::$request_observer = static function (): void {
			throw new \RuntimeException( 'Simulated request interruption' );
		};
		try {
			Sync::flush();
			$this->fail( 'The simulated interruption must abort delivery.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 'Simulated request interruption', $error->getMessage() );
		}
		$this->assertCount( 105, $this->jobs() );
		$this->assertCount( 1, Agend_Test_WP::$scheduled_events );
		Agend_Test_WP::$request_observer = null;
		$this->assertSame( $this->counts( 100 ), $this->sweepDue() );
		$this->assertSame( $this->counts( 5 ), $this->sweepDue() );
		$this->assertCount( 0, $this->jobs() );
	}

	#[Test]
	public function sweep_batches_every_failure_even_when_the_source_record_was_deleted(): void {
		$this->membership( 21 );
		foreach ( array( 20, 21 ) as $id ) {
			$this->failNext();
			$this->attempt( Collector::membership( $id ) );
		}
		unset( $GLOBALS['agend_wc_bridge_memberships'][20], $GLOBALS['agend_test_posts'][20], $GLOBALS['agend_test_post_meta'][20] );
		$this->assertSame( $this->counts( 2 ), $this->sweepDue() );
		$this->assertCount( 3, Agend_Test_WP::$requests );
		$this->assertCount( 0, $this->jobs() );
		$this->assertSame( $this->counts(), $this->sweepDue() );
	}

	#[Test]
	public function subscription_fanout_uses_resumable_id_pages_and_never_loads_team_seats(): void {
		for ( $id = 100; $id < 305; ++$id ) {
			$this->membership( $id, 70 ); }
		for ( $id = 1000; $id < 3000; ++$id ) {
			$this->membership( $id, 70, 42 ); }
		$this->team();
		do_action( 'woocommerce_subscription_status_updated', new \Agend_Test_WC_Bridge_Subscription(), 'on-hold', 'active' );
		$this->assertCount( 1, $this->jobs( Sync::FANOUT_PREFIX ) );
		$this->assertSame( array(), $GLOBALS['agend_wc_bridge_membership_reads'] );
		do_action( Sync::RETRY_HOOK );
		$this->assertCount( 1, Agend_Test_WP::$requests );
		$this->assertCount( 1, $this->jobs( Sync::FANOUT_PREFIX ) );
		do_action( Sync::RETRY_HOOK );
		do_action( Sync::RETRY_HOOK );
		do_action( Sync::RETRY_HOOK );
		$this->assertCount( 206, $this->items() );
		$this->assertContains( 'team-42', array_column( $this->items(), 'external_id' ) );
		$this->assertSame( array(), array_filter( $GLOBALS['agend_wc_bridge_membership_reads'], static fn( $id ) => $id >= 1000 ) );
		foreach ( Agend_Test_WP::$post_queries as $query ) {
			$this->assertSame( 'ids', $query['fields'] );
			$this->assertTrue( $query['no_found_rows'] );
			$this->assertSame( 100, $query['posts_per_page'] );
		}
		$this->assertCount( 0, $this->jobs( Sync::FANOUT_PREFIX ) );
		$this->assertCount( 0, Agend_Test_WP::$scheduled_events );
	}

	#[Test]
	public function late_team_assignment_retires_the_individual_and_sends_the_team(): void {
		$this->attempt( $this->item() );
		Sync::membership_changed( 20 );
		$this->team();
		$GLOBALS['agend_test_post_meta'][20]['_team_id'] = 42;
		do_action( Sync::RETRY_HOOK );
		$items = array_column( $this->items(), null, 'external_id' );
		$this->assertSame( 'deleted', $items[20]['membership_status'] );
		$this->assertSame( 'team', $items['team-42']['type'] );
		$this->assertCount( 2, Agend_Test_WP::$requests );
	}

	#[Test]
	public function retry_of_a_former_individual_sends_its_tombstone_and_team(): void {
		$this->attempt( $this->item() );
		$GLOBALS['agend_test_posts'][20]->post_status = 'wcm-expired';
		$this->failNext();
		$this->attempt( $this->item() );
		$this->team();
		$GLOBALS['agend_test_post_meta'][20]['_team_id'] = 42;
		$this->assertSame( $this->counts( 2 ), $this->sweepDue() );
		$items = array_column( array_slice( $this->items(), 2 ), null, 'external_id' );
		$this->assertSame( 'deleted', $items[20]['membership_status'] );
		$this->assertArrayHasKey( 'team-42', $items );
	}

	#[Test]
	public function native_team_link_and_unavailable_team_never_fall_back_to_active_individual(): void {
		$GLOBALS['agend_test_post_meta'][20]['_wc_memberships_for_teams_team_id'] = 999;
		$this->assertNull( Collector::membership( 20 ) );
		Sync::membership_changed( 20 );
		Sync::flush();
		$this->assertSame( array(), $this->items() );
	}

	#[Test]
	public function saved_transfer_and_scheduled_expiry_send_final_fields(): void {
		do_action( 'wc_memberships_user_membership_saved', false, array( 'user_membership_id' => 20 ) );
		do_action( Sync::RETRY_HOOK );
		$GLOBALS['agend_test_users'][0]->user_email = 'replacement@example.test';
		do_action( 'wc_memberships_user_membership_transferred', $GLOBALS['agend_wc_bridge_memberships'][20], 10, 11 );
		do_action( Sync::RETRY_HOOK );
		$GLOBALS['agend_test_posts'][20]->post_status = 'wcm-expired';
		do_action( 'wc_memberships_user_membership_status_changed', $GLOBALS['agend_wc_bridge_memberships'][20], 'active', 'expired' );
		do_action( Sync::RETRY_HOOK );
		$this->assertSame( 'replacement@example.test', $this->items()[1]['email'] );
		$this->assertSame( 'wcm-expired', $this->items()[2]['membership_status'] );
	}

	#[Test]
	public function hard_deleted_membership_and_team_send_deleted_tombstones(): void {
		$this->team();
		do_action( 'before_delete_post', 20, $GLOBALS['agend_test_posts'][20] );
		do_action( 'before_delete_post', 42, $GLOBALS['agend_test_posts'][42] );
		unset( $GLOBALS['agend_wc_bridge_memberships'][20], $GLOBALS['agend_test_posts'][20], $GLOBALS['agend_wc_bridge_teams'][42], $GLOBALS['agend_test_posts'][42] );
		do_action( 'wc_memberships_user_membership_deleted', 20 );
		do_action( Sync::RETRY_HOOK );
		$items = array_column( $this->items(), null, 'external_id' );
		$this->assertSame( 'deleted', $items[20]['membership_status'] );
		$this->assertSame( 'deleted', $items['team-42']['subscription_status'] );
	}

	#[Test]
	public function trash_hooks_retire_memberships_and_teams_before_their_status_changes(): void {
		$this->team();
		do_action( 'wp_trash_post', 20 );
		do_action( 'wp_trash_post', 42 );
		$GLOBALS['agend_test_posts'][20]->post_status = 'trash';
		$GLOBALS['agend_test_posts'][42]->post_status = 'trash';
		Sync::flush();
		$items = array_column( $this->items(), null, 'external_id' );
		$this->assertSame( 'deleted', $items[20]['membership_status'] );
		$this->assertSame( 'deleted', $items['team-42']['subscription_status'] );
		$this->assertSame( 'deleted', Collector::membership( 20 )['membership_status'] );
		$this->assertSame( 'deleted', Collector::team( 42 )['subscription_status'] );
	}

	#[Test]
	public function hpos_subscription_deletion_snapshots_linked_holdings_before_linkage_disappears(): void {
		$this->membership( 20, 70 );
		$this->team();
		do_action( 'woocommerce_before_delete_order', 70, new \Agend_Test_WC_Bridge_Subscription() );
		$this->assertCount( 2, $this->jobs() );
		unset( $GLOBALS['agend_wc_bridge_subscriptions'][70], $GLOBALS['agend_test_post_meta'][20]['_subscription_id'], $GLOBALS['agend_test_post_meta'][42]['_subscription_id'] );
		do_action( 'woocommerce_subscription_deleted', 70 );
		Sync::flush();
		$items = array_column( $this->items(), null, 'external_id' );
		$this->assertSame( 'wcm-active', $items[20]['membership_status'] );
		$this->assertNull( $items[20]['subscription_status'] );
		$this->assertNull( $items['team-42']['subscription_status'] );
	}

	#[Test]
	public function seat_hook_uses_the_third_argument_as_membership_and_leaves_no_dirty_options(): void {
		$this->team();
		$this->attempt( $this->item() );
		$GLOBALS['agend_test_post_meta'][20]['_team_id'] = 42;
		do_action( 'wc_memberships_for_teams_add_team_member', new \Agend_Test_WC_Bridge_Team_Member(), new \Agend_Test_WC_Bridge_Team(), $GLOBALS['agend_wc_bridge_memberships'][20] );
		do_action( 'wc_memberships_for_teams_after_remove_team_member', 10, new \Agend_Test_WC_Bridge_Team_Member(), new \Agend_Test_WC_Bridge_Team() );
		Sync::flush();
		$items = array_column( array_slice( $this->items(), 1 ), null, 'external_id' );
		$this->assertSame( 'deleted', $items[20]['membership_status'] );
		$this->assertArrayHasKey( 'team-42', $items );
		$this->assertCount( 0, $this->jobs( 'agend_wc_bridge_seats_dirty_' ) );
	}

	#[Test]
	public function subscription_delivery_refreshes_membership_fields_after_all_listeners_finish(): void {
		$this->membership( 20, 70 );
		do_action( 'woocommerce_subscription_status_updated', new \Agend_Test_WC_Bridge_Subscription(), 'on-hold', 'active' );
		$GLOBALS['agend_test_posts'][20]->post_status = 'wcm-delayed';
		Sync::flush();
		$this->assertSame( 'wcm-delayed', $this->items()[0]['membership_status'] );
		$this->assertSame( 'on-hold', $this->items()[0]['subscription_status'] );
	}

	#[Test]
	public function atomic_insert_lock_cannot_be_acquired_from_a_stale_absent_option_cache(): void {
		$this->failNext();
		$this->attempt( $this->item() );
		$key  = substr( array_keys( $this->jobs() )[0], strlen( Sync::QUEUE_PREFIX ) );
		$lock = 'agend_wc_bridge_lock_' . $key;
		wp_cache_set( $lock, false, 'options' );
		$owner                           = time() . ':other-owner';
		Agend_Test_WP::$options[ $lock ] = $owner;
		$this->assertSame( $this->counts( 0, 1 ), $this->sweepDue() );
		$this->assertCount( 1, Agend_Test_WP::$requests );
		$this->assertSame( $owner, Agend_Test_WP::$options[ $lock ] );
		$this->assertStringContainsString( 'INSERT IGNORE', implode( "\n", $GLOBALS['wpdb']->queries ) );
		Agend_Test_WP::$options[ $lock ] = ( time() - 120 ) . ':expired-owner';
		$this->assertSame( $this->counts( 1 ), $this->sweepDue() );
	}

	#[Test]
	public function delivery_cannot_delete_a_newer_concurrently_queued_capture_or_another_owners_lock(): void {
		$this->failNext();
		$this->attempt( $this->item() );
		$option                               = array_keys( $this->jobs() )[0];
		$new_job                              = $this->jobs()[ $option ];
		$new_job['item']['membership_status'] = 'wcm-expired';
		unset( $new_job['item']['fingerprint'] );
		$new_job['item']['fingerprint']  = hash( 'sha256', wp_json_encode( $new_job['item'] ) );
		$new_job['next_attempt_at']      = 0;
		$lock                            = 'agend_wc_bridge_lock_' . substr( $option, strlen( Sync::QUEUE_PREFIX ) );
		Agend_Test_WP::$request_observer = static function () use ( $option, $new_job, $lock ): void {
			Agend_Test_WP::$options[ $option ] = $new_job;
			Agend_Test_WP::$options[ $lock ]   = time() . ':replacement-owner';
		};
		$this->sweepDue();
		Agend_Test_WP::$request_observer = null;
		$this->assertCount( 1, $this->jobs() );
		$this->assertStringContainsString( ':replacement-owner', Agend_Test_WP::$options[ $lock ] );
		delete_option( $lock );
		$this->sweepDue();
		$this->assertCount( 0, $this->jobs() );
		$this->assertSame( 'wcm-expired', $this->items()[2]['membership_status'] );
	}

	#[Test]
	public function old_scope_jobs_are_excluded_from_failures_and_expire_after_seven_days(): void {
		$this->failNext();
		$this->attempt( $this->item() );
		Settings::store( 'connection-other', '' );
		$this->assertSame( $this->counts( 0, 0, 0, 1 ), $this->sweepDue() );
		$this->assertCount( 1, Agend_Test_WP::$requests );
		foreach ( $this->jobs() as $option => $job ) {
			$job['created_at'] = time() - Sync::SCOPE_TTL - 1;
			update_option( $option, $job, false );
		}
		$this->assertSame( $this->counts( 0, 0, 0, 1 ), $this->sweepDue() );
		$this->assertCount( 0, $this->jobs() );
		$this->attempt( $this->item() );
		$this->assertCount( 2, Agend_Test_WP::$requests );
	}

	#[Test]
	public function unconfigured_connection_and_secret_can_recover_after_setup(): void {
		Settings::store( '', '' );
		$this->assertFalse( $this->attempt( $this->item() ) );
		$this->assertCount( 0, Agend_Test_WP::$requests );
		Settings::store( 'connection-example', '' );
		update_option( Settings::SECRET, '', false );
		$this->assertSame( $this->counts( 0, 1 ), $this->sweepDue() );
		Settings::store( 'connection-example', 'unit-test-signing-value' );
		$this->assertSame( $this->counts( 1 ), $this->sweepDue() );
		$this->assertCount( 0, $this->jobs() );
	}

	#[Test]
	public function secret_is_non_autoloaded_retained_when_blank_and_never_rendered(): void {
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
	public function trashed_subscription_resends_existing_holdings_without_tombstones(): void {
		$this->membership( 20, 70 );
		$this->team();
		$GLOBALS['agend_wc_bridge_subscriptions'][70] = new \Agend_Test_WC_Bridge_Subscription( 'trash' );
		do_action( 'woocommerce_subscription_trashed', 70 );
		Sync::flush();
		Sync::flush();
		$items = array_column( $this->items(), null, 'external_id' );
		$this->assertSame( 'wcm-active', $items[20]['membership_status'] );
		$this->assertNull( $items[20]['subscription_status'] );
		$this->assertNull( $items['team-42']['subscription_status'] );
		$this->assertStringNotContainsString( '"trash"', Agend_Test_WP::$requests[0]['body'] );
	}

	#[Test]
	public function fanout_descriptors_bound_to_an_old_scope_expire_without_delivery(): void {
		Sync::subscription_changed( 70, 'on-hold' );
		foreach ( $this->jobs( Sync::FANOUT_PREFIX ) as $option => $job ) {
			$job['created_at'] = time() - Sync::SCOPE_TTL - 1;
			update_option( $option, $job, false );
		}
		Settings::store( 'connection-other', '' );
		$this->assertSame( $this->counts(), $this->sweepDue() );
		$this->assertCount( 0, $this->jobs( Sync::FANOUT_PREFIX ) );
		$this->assertCount( 0, Agend_Test_WP::$requests );
	}
	#[Test]
	public function capture_migrates_legacy_holding_events_and_reschedules_missing_queue_cron(): void {
		Sync::membership_changed( 20 );
		wp_unschedule_hook( Sync::RETRY_HOOK );
		delete_option( 'agend_wc_bridge_cron_version' );
		wp_schedule_single_event( time() + 60, Sync::RETRY_HOOK, array( 'legacy-one' ) );
		wp_schedule_single_event( time() + 60, Sync::RETRY_HOOK, array( 'legacy-two' ) );
		Sync::membership_changed( 20 );
		$this->assertCount( 1, Agend_Test_WP::$scheduled_events );
		$this->assertSame( array(), Agend_Test_WP::$scheduled_events[0]['args'] );
		$this->assertSame( 'agend_wc_bridge_minute', Agend_Test_WP::$scheduled_events[0]['recurrence'] );
		wp_unschedule_hook( Sync::RETRY_HOOK );
		Sync::membership_changed( 20 );
		$this->assertCount( 1, Agend_Test_WP::$scheduled_events );
		$this->assertCount( 0, Agend_Test_WP::$requests );
	}
	#[Test]
	public function a_batch_422_is_isolated_without_parking_good_items_or_validating_fields_locally(): void {
		$good               = $this->item();
		$bad                = $good;
		$bad['external_id'] = '21';
		$bad['email']       = '';
		$bad['first_name']  = str_repeat( 'a', 161 );
		Sync::push( $good );
		Sync::push( $bad );
		$this->failNext( 422 );
		// Queue order is opaque; answer each singleton based on its external id.
		Agend_Test_WP::$request_observer = static function ( $url, $args ): void {
			unset( $url );
			$items = json_decode( $args['body'], true )['items'];
			if ( 1 === count( $items ) ) {
				Agend_Test_WP::$canned_responses[] = array(
					'status' => '21' === $items[0]['external_id'] ? 422 : 200,
					'body'   => '{}',
				);
			}
		};
		$this->assertSame( $this->counts( 1, 1, 1 ), Sync::sweep() );
		Agend_Test_WP::$request_observer = null;
		$this->assertCount( 3, Agend_Test_WP::$requests );
		$this->assertCount( 1, $this->jobs() );
		$job = array_values( $this->jobs() )[0];
		$this->assertSame( '21', $job['item']['external_id'] );
		$this->assertTrue( $job['permanent'] );
		$this->assertSame( '', $job['item']['email'] );
		$this->assertSame( $bad['first_name'], $job['item']['first_name'] );
		$this->assertSame( $this->counts( 0, 1, 1 ), Sync::sweep() );
		$this->assertCount( 3, Agend_Test_WP::$requests );
		$this->assertSame( $this->counts( 1 ), Sync::sweep( true ) );
		$this->assertCount( 0, $this->jobs() );
		foreach ( Agend_Test_WP::$requests as $request ) {
			preg_match( '/^t=(\d+),v1=(.*)$/', $request['headers']['Agend-Signature'], $parts );
			$this->assertSame( hash_hmac( 'sha256', $parts[1] . '.' . $request['body'], 'unit-test-signing-value' ), $parts[2] );
		}
	}

	#[Test]
	public function ordinary_registration_and_shutdown_neither_scan_nor_drain_a_backlog(): void {
		Sync::membership_changed( 20 );
		$before                                      = Agend_Test_WP::$options;
		$GLOBALS['agend_wc_bridge_membership_reads'] = array();
		$GLOBALS['wpdb']->queries                    = array();
		Sync::register();
		do_action( 'shutdown' );
		$this->assertSame( array(), $GLOBALS['wpdb']->queries );
		$this->assertSame( array(), $GLOBALS['agend_wc_bridge_membership_reads'] );
		$this->assertSame( $before, Agend_Test_WP::$options );
		$this->assertCount( 0, Agend_Test_WP::$requests );
		do_action( Sync::RETRY_HOOK );
		$this->assertCount( 1, Agend_Test_WP::$requests );
	}

	#[Test]
	public function backed_off_and_permanent_jobs_never_load_memberships_during_drain(): void {
		for ( $id = 100; $id < 300; ++$id ) {
			$this->membership( $id );
			Sync::membership_changed( $id );
		}
		foreach ( $this->jobs() as $option => $job ) {
			$job['next_attempt_at'] = time() + 3600;
			$job['permanent']       = (int) $job['item']['external_id'] < 110;
			update_option( $option, $job, false );
		}
		$GLOBALS['agend_wc_bridge_membership_reads'] = array();
		$this->assertSame( $this->counts( 0, 10, 10 ), Sync::sweep() );
		$this->assertSame( array(), $GLOBALS['agend_wc_bridge_membership_reads'] );
		$this->assertCount( 0, Agend_Test_WP::$requests );
		$this->assertCount( 200, $this->jobs() );
	}

	#[Test]
	public function the_100_row_cap_also_counts_unchanged_due_jobs(): void {
		for ( $id = 100; $id < 250; ++$id ) {
			$this->membership( $id );
			Sync::membership_changed( $id );
		}
		foreach ( $this->jobs() as $option => $job ) {
			$key = substr( $option, strlen( Sync::QUEUE_PREFIX ) );
			update_option( Sync::STATE_PREFIX . $key, $job['item']['fingerprint'], false );
		}
		$GLOBALS['agend_wc_bridge_membership_reads'] = array();
		$this->assertSame( $this->counts( 100 ), Sync::sweep() );
		$this->assertCount( 100, $GLOBALS['agend_wc_bridge_membership_reads'] );
		$this->assertCount( 50, $this->jobs() );
		$this->assertCount( 0, Agend_Test_WP::$requests );
		$this->assertSame( $this->counts( 50 ), Sync::sweep() );
		$this->assertCount( 0, Agend_Test_WP::$scheduled_events );
	}

	#[Test]
	public function an_unseen_seat_and_a_never_attempted_individual_do_not_emit_tombstones(): void {
		$this->team();
		Sync::membership_changed( 20 ); // Captured as an individual but never delivered.
		$GLOBALS['agend_test_post_meta'][20]['_team_id'] = 42;
		Sync::membership_changed( 20 );
		$this->membership( 21, 70, 42 );
		Sync::membership_changed( 21 );
		Sync::flush();
		$this->assertSame( array( 'team-42' ), array_column( $this->items(), 'external_id' ) );
		$this->assertCount( 0, $this->jobs() );
	}

	#[Test]
	public function restoring_memberships_and_teams_resends_their_current_state(): void {
		$this->team();
		do_action( 'wp_trash_post', 20 );
		do_action( 'wp_trash_post', 42 );
		$GLOBALS['agend_test_posts'][20]->post_status = 'trash';
		$GLOBALS['agend_test_posts'][42]->post_status = 'trash';
		Sync::flush();
		$GLOBALS['agend_test_posts'][20]->post_status = 'wcm-active';
		$GLOBALS['agend_test_posts'][42]->post_status = 'publish';
		do_action( 'untrashed_post', 20 );
		do_action( 'untrashed_post', 42 );
		Sync::flush();
		$items = array_column( array_slice( $this->items(), 2 ), null, 'external_id' );
		$this->assertSame( 'wcm-active', $items[20]['membership_status'] );
		$this->assertSame( 'on-hold', $items['team-42']['subscription_status'] );
	}

	#[Test]
	public function restoring_a_subscription_refreshes_existing_holdings_without_deletion_markers(): void {
		$this->membership( 20, 70 );
		$this->team();
		$GLOBALS['agend_test_posts'][70]              = new \WP_Post(
			array(
				'ID'        => 70,
				'post_type' => 'shop_subscription',
			)
		);
		$GLOBALS['agend_wc_bridge_subscriptions'][70] = new \Agend_Test_WC_Bridge_Subscription( 'trash' );
		do_action( 'woocommerce_subscription_trashed', 70 );
		Sync::flush();
		Sync::flush();
		$GLOBALS['agend_wc_bridge_subscriptions'][70] = new \Agend_Test_WC_Bridge_Subscription( 'active' );
		do_action( 'untrashed_post', 70 );
		Sync::flush();
		Sync::flush();
		$items = array_column( array_slice( $this->items(), 2 ), null, 'external_id' );
		$this->assertSame( 'wcm-active', $items[20]['membership_status'] );
		$this->assertSame( 'active', $items[20]['subscription_status'] );
		$this->assertSame( 'active', $items['team-42']['subscription_status'] );
		foreach ( $this->items() as $item ) {
			$this->assertNotSame( 'deleted', $item['subscription_status'] );
			$this->assertNotSame( 'deleted', $item['membership_status'] ?? '' );
		}
	}

	#[Test]
	public function the_cron_event_is_removed_when_empty_and_rescheduled_by_the_next_capture(): void {
		Sync::membership_changed( 20 );
		$this->assertCount( 1, Agend_Test_WP::$scheduled_events );
		do_action( Sync::RETRY_HOOK );
		$this->assertCount( 0, $this->jobs() );
		$this->assertCount( 0, Agend_Test_WP::$scheduled_events );
		$this->membership( 21 );
		Sync::membership_changed( 21 );
		$this->assertCount( 1, Agend_Test_WP::$scheduled_events );
		do_action( Sync::RETRY_HOOK );
		$this->assertCount( 0, Agend_Test_WP::$scheduled_events );
	}
	#[Test]
	public function capture_is_durable_before_scheduling_and_admin_guard_repairs_a_failed_schedule(): void {
		Agend_Test_WP::$cron_observer = function ( $operation, $hook ): void {
			if ( 'schedule' === $operation && Sync::RETRY_HOOK === $hook ) {
				$this->assertCount( 1, $this->jobs() );
				$this->assertNotEmpty( get_option( Sync::WORK_OPTION ) );
				throw new \RuntimeException( 'Simulated scheduling interruption' );
			}
		};
		try {
			Sync::membership_changed( 20 );
			$this->fail( 'Scheduling must have been interrupted.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 'Simulated scheduling interruption', $error->getMessage() );
		}
		Agend_Test_WP::$cron_observer = null;
		$this->assertCount( 1, $this->jobs() );
		$this->assertCount( 0, Agend_Test_WP::$scheduled_events );
		$GLOBALS['wpdb']->queries                    = array();
		$GLOBALS['agend_wc_bridge_membership_reads'] = array();
		do_action( 'admin_init' );
		$this->assertCount( 1, Agend_Test_WP::$scheduled_events );
		$this->assertSame( array(), $GLOBALS['wpdb']->queries );
		$this->assertSame( array(), $GLOBALS['agend_wc_bridge_membership_reads'] );
		$this->assertCount( 0, Agend_Test_WP::$requests );
	}

	#[Test]
	public function subscription_descriptor_is_also_written_before_its_cron_schedule(): void {
		$observed                     = false;
		Agend_Test_WP::$cron_observer = function ( $operation, $hook ) use ( &$observed ): void {
			if ( 'schedule' === $operation && Sync::RETRY_HOOK === $hook ) {
				$observed = true;
				$this->assertCount( 1, $this->jobs( Sync::FANOUT_PREFIX ) );
				$this->assertNotEmpty( get_option( Sync::WORK_OPTION ) );
			}
		};
		Sync::subscription_changed( 70 );
		$this->assertTrue( $observed );
		$this->assertCount( 0, Agend_Test_WP::$requests );
	}

	#[Test]
	public function capture_racing_with_idle_unscheduling_keeps_its_row_and_drainer(): void {
		Sync::membership_changed( 20 );
		$this->membership( 21 );
		$armed                        = true;
		Agend_Test_WP::$cron_observer = static function ( $operation, $hook ) use ( &$armed ): void {
			if ( $armed && 'unschedule' === $operation && Sync::RETRY_HOOK === $hook ) {
				$armed = false;
				// The old event still exists here, so this capture's schedule() sees it.
				Sync::membership_changed( 21 );
			}
		};
		Sync::flush();
		Agend_Test_WP::$cron_observer = null;
		$this->assertFalse( $armed );
		$this->assertCount( 1, $this->jobs() );
		$this->assertSame( '21', array_values( $this->jobs() )[0]['item']['external_id'] );
		$this->assertNotEmpty( get_option( Sync::WORK_OPTION ) );
		$this->assertCount( 1, Agend_Test_WP::$scheduled_events );
		Sync::flush();
		$this->assertCount( 0, $this->jobs() );
		$this->assertFalse( get_option( Sync::WORK_OPTION, false ) );
		$this->assertCount( 0, Agend_Test_WP::$scheduled_events );
	}

	#[Test]
	public function a_drain_restores_the_event_when_backed_off_work_remains(): void {
		$this->failNext();
		$this->attempt( $this->item() );
		wp_unschedule_hook( Sync::RETRY_HOOK );
		delete_option( Sync::WORK_OPTION ); // Simulate a legacy or restored queue without its flag.
		$GLOBALS['agend_wc_bridge_membership_reads'] = array();
		Sync::flush();
		$this->assertCount( 1, $this->jobs() );
		$this->assertCount( 1, Agend_Test_WP::$scheduled_events );
		$this->assertNotEmpty( get_option( Sync::WORK_OPTION ) );
		$this->assertSame( array(), $GLOBALS['agend_wc_bridge_membership_reads'] );
		$this->assertCount( 1, Agend_Test_WP::$requests );
	}

	#[Test]
	public function sweep_guard_repairs_missing_cron_even_while_the_worker_is_busy(): void {
		Sync::membership_changed( 20 );
		wp_unschedule_hook( Sync::RETRY_HOOK );
		update_option( 'agend_wc_bridge_worker_lock', time() . ':other-owner', false );
		$GLOBALS['wpdb']->queries = array();
		$this->assertSame( $this->counts( 0, 0, 0, 0, 1 ), Sync::sweep() );
		$this->assertCount( 1, Agend_Test_WP::$scheduled_events );
		$this->assertStringNotContainsString( ' LIKE ', implode( "\n", $GLOBALS['wpdb']->queries ) );
		$this->assertCount( 0, Agend_Test_WP::$requests );
	}

	#[Test]
	public function an_idle_admin_guard_does_not_scan_the_queue_or_create_an_event(): void {
		$GLOBALS['wpdb']->queries = array();
		do_action( 'admin_init' );
		$this->assertSame( array(), $GLOBALS['wpdb']->queries );
		$this->assertCount( 0, Agend_Test_WP::$scheduled_events );
	}

	#[Test]
	public function an_individual_attempt_is_recorded_before_http_and_a_lost_reply_still_allows_retirement(): void {
		Agend_Test_WP::$request_observer   = function ( $url, $args ): void {
			unset( $url, $args );
			$this->assertCount( 1, $this->jobs( Sync::ATTEMPT_PREFIX ) );
			$this->assertCount( 0, $this->jobs( Sync::STATE_PREFIX ) );
		};
		Agend_Test_WP::$canned_responses[] = array( 'error' => new \WP_Error( 'timeout', 'Simulated lost response' ) );
		$this->assertFalse( $this->attempt( $this->item() ) );
		Agend_Test_WP::$request_observer = null;
		$this->assertCount( 0, $this->jobs( Sync::STATE_PREFIX ) );
		$this->assertCount( 1, $this->jobs( Sync::ATTEMPT_PREFIX ) );
		$this->team();
		$GLOBALS['agend_test_post_meta'][20]['_team_id'] = 42;
		Sync::membership_changed( 20 );
		$this->assertSame( $this->counts( 2 ), Sync::sweep() );
		$items = array_column( array_slice( $this->items(), 1 ), null, 'external_id' );
		$this->assertSame( 'deleted', $items[20]['membership_status'] );
		$this->assertSame( 'team', $items['team-42']['type'] );
	}
	#[Test]
	public function a_renewal_sends_the_subscription_schedule_when_the_holding_has_no_end_date(): void {
		update_option( 'timezone_string', 'Australia/Sydney' );
		$timezone = new \DateTimeZone( 'Australia/Sydney' );
		$next     = ( new \DateTimeImmutable( '2028-01-12 00:00:00', $timezone ) )->getTimestamp();
		$end      = ( new \DateTimeImmutable( '2029-07-01 00:00:00', $timezone ) )->getTimestamp();

		$GLOBALS['agend_wc_bridge_subscriptions'][70] = new \Agend_Test_WC_Bridge_Subscription(
			'active',
			array(
				'next_payment' => $next,
				'end'          => $end,
			)
		);
		$GLOBALS['agend_test_post_meta'][20]          = array( '_subscription_id' => 70 );
		$this->team();
		$GLOBALS['agend_test_post_meta'][42]['_membership_end_date'] = '';
		foreach ( array( Collector::membership( 20 ), Collector::team( 42 ) ) as $item ) {
			$this->assertNull( $item['end_date'] );
			$this->assertSame( '2028-01-12T00:00:00+11:00', $item['subscription_next_payment_date'] );
			$this->assertSame( '2029-07-01T00:00:00+10:00', $item['subscription_end_date'] );
		}
		$tombstone = Collector::deleted( Collector::membership( 20 ) );
		$this->assertNull( $tombstone['subscription_next_payment_date'] );
		$this->assertNull( $tombstone['subscription_end_date'] );
	}

	#[Test]
	public function a_date_only_renewal_is_captured_and_sent_with_the_new_schedule(): void {
		$GLOBALS['agend_test_posts'][20]->post_type   = 'wc_user_membership';
		$GLOBALS['agend_test_post_meta'][20]          = array(
			'_subscription_id'      => 70,
			'_has_installment_plan' => 9,
		);
		$subscription                                 = new \Agend_Test_WC_Bridge_Subscription( 'active', array( 'next_payment' => strtotime( '2028-01-12 UTC' ) ) );
		$GLOBALS['agend_wc_bridge_subscriptions'][70] = $subscription;
		Sync::subscription_date_changed( $subscription, 'last_order_date_paid' );
		$this->assertCount( 0, $this->jobs( Sync::FANOUT_PREFIX ) );
		Sync::subscription_date_changed( $subscription, 'next_payment' );
		Sync::flush();
		$items = array_column( $this->items(), null, 'external_id' );
		$this->assertSame( '2028-01-12T00:00:00+00:00', $items['20']['subscription_next_payment_date'] );
		$this->assertTrue( $items['20']['installment_plan'] );
	}

	#[Test]
	public function a_missing_unscheduled_or_trashed_subscription_sends_null_dates(): void {
		$GLOBALS['agend_test_post_meta'][20] = array( '_subscription_id' => 70 );
		$schedule                            = array( 'next_payment' => 1830000000 );
		foreach ( array(
			false,
			new \Agend_Test_WC_Bridge_Subscription( 'active' ),
			new \Agend_Test_WC_Bridge_Subscription( 'trash', $schedule ),
		) as $subscription ) {
			$GLOBALS['agend_wc_bridge_subscriptions'][70] = $subscription;
			$item = Collector::membership( 20 );
			$this->assertNull( $item['subscription_next_payment_date'] );
			$this->assertNull( $item['subscription_end_date'] );
		}
	}

	#[Test]
	public function membership_and_team_dates_keep_the_site_calendar_day_and_offset_while_sent_at_is_utc(): void {
		update_option( 'timezone_string', 'Australia/Sydney' );
		$timezone                                   = new \DateTimeZone( 'Australia/Sydney' );
		$start                                      = ( new \DateTimeImmutable( '2026-07-01 00:00:00', $timezone ) )->getTimestamp();
		$end                                        = ( new \DateTimeImmutable( '2027-01-12 00:00:00', $timezone ) )->getTimestamp();
		$GLOBALS['agend_wc_bridge_memberships'][20] = new \Agend_Test_WC_Bridge_Membership( 20, $start, $end );
		$this->team();
		$GLOBALS['agend_test_post_meta'][42]['_membership_start_date'] = gmdate( 'Y-m-d H:i:s', $start );
		$GLOBALS['agend_test_post_meta'][42]['_membership_end_date']   = gmdate( 'Y-m-d H:i:s', $end );
		Sync::membership_changed( 20 );
		Sync::push( Collector::team( 42 ) );
		Sync::flush();
		$items = array_column( $this->items(), null, 'external_id' );
		foreach ( array( '20', 'team-42' ) as $external_id ) {
			$this->assertSame( '2026-07-01T00:00:00+10:00', $items[ $external_id ]['start_date'] );
			$this->assertSame( '2027-01-12T00:00:00+11:00', $items[ $external_id ]['end_date'] );
		}
		$request = Agend_Test_WP::$requests[0];
		preg_match( '/^t=(\d+),v1=/', $request['headers']['Agend-Signature'], $parts );
		$this->assertSame( gmdate( 'Y-m-d\TH:i:s\Z', (int) $parts[1] ), json_decode( $request['body'], true )['sent_at'] );
	}
}
