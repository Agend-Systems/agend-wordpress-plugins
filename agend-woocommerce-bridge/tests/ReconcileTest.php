<?php
/**
 * Ordered full snapshots, report retention and lifecycle acceptance.
 *
 * @package Agend\Tests
 */

declare( strict_types=1 );

namespace Agend\Tests\WooCommerceBridge;

use Agend\Tests\TestCase;
use Agend_Test_WP;
use Agend_WooCommerce_Bridge_Collector as Collector;
use Agend_WooCommerce_Bridge_Reconcile as Reconcile;
use Agend_WooCommerce_Bridge_Settings as Settings;
use Agend_WooCommerce_Bridge_Sync as Sync;
use PHPUnit\Framework\Attributes\Test;

require_once AGEND_TESTS_ROOT . '/agend-woocommerce-bridge/includes/class-settings.php';
require_once AGEND_TESTS_ROOT . '/agend-woocommerce-bridge/includes/class-collector.php';
require_once AGEND_TESTS_ROOT . '/agend-woocommerce-bridge/includes/class-sync.php';
require_once AGEND_TESTS_ROOT . '/agend-woocommerce-bridge/includes/class-reconcile.php';

final class ReconcileTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		require_once __DIR__ . '/fixtures.php';
		$GLOBALS['wpdb']                                   = new \Agend_Test_WC_Bridge_DB(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Extend the shared database double only for snapshot cursor queries.
		$GLOBALS['agend_wc_bridge_runtime_flushes']        = 0;
		$GLOBALS['agend_wc_bridge_runtime_flush_observer'] = null;
		$GLOBALS['agend_wc_bridge_memory_contexts']        = array();
		update_option( 'agend_apps_root_url_for_tests', 'https://example.test' );
		Settings::store( 'connection-example', 'unit-test-signing-value' );
		$user                                        = new \WP_User( 10 );
		$user->user_email                            = 'member@example.test';
		$user->first_name                            = 'Example';
		$user->last_name                             = 'Member';
		$GLOBALS['agend_test_users']                 = array( $user );
		$GLOBALS['agend_wc_bridge_memberships']      = array();
		$GLOBALS['agend_wc_bridge_teams']            = array( 42 => new \Agend_Test_WC_Bridge_Team() );
		$GLOBALS['agend_wc_bridge_subscriptions']    = array( 70 => new \Agend_Test_WC_Bridge_Subscription() );
		$GLOBALS['agend_wc_bridge_membership_reads'] = array();
		$GLOBALS['agend_test_home_url']              = 'https://example.test';
		Agend_Test_WP::$request_observer             = 'agend_wc_bridge_test_respond';
	}

	protected function tearDown(): void {
		unset( $GLOBALS['agend_test_home_url'], $GLOBALS['agend_wc_bridge_runtime_flush_observer'] );
		parent::tearDown();
	}

	private function membership( int $id, string $status = 'wcm-active', int $team = 0, int $user_id = 10 ): void {
		$GLOBALS['agend_wc_bridge_memberships'][ $id ] = new \Agend_Test_WC_Bridge_Membership( $id, null, null, $user_id );
		$GLOBALS['agend_test_posts'][ $id ]            = new \WP_Post(
			array(
				'ID'          => $id,
				'post_type'   => 'wc_user_membership',
				'post_status' => $status,
			)
		);
		if ( $team ) {
			$GLOBALS['agend_test_post_meta'][ $id ]['_team_id'] = $team;
		}
	}

	private function team( int $id = 42 ): void {
		$GLOBALS['agend_wc_bridge_teams'][ $id ] = new \Agend_Test_WC_Bridge_Team();
		$GLOBALS['agend_test_posts'][ $id ]      = new \WP_Post(
			array(
				'ID'          => $id,
				'post_type'   => 'wc_memberships_team',
				'post_status' => 'publish',
			)
		);
		$GLOBALS['agend_test_post_meta'][ $id ]  = array( '_subscription_id' => 70 );
	}

	#[Test]
	public function more_than_100_items_are_paged_and_sent_in_order_with_total_only_on_final_batch(): void {
		for ( $id = 100; $id < 305; ++$id ) {
			$this->membership( $id, 304 === $id ? 'wcm-custom' : 'wcm-active' );
		}
		$result = Reconcile::run();
		$this->assertSame( 'completed', $result['outcome'] );
		$this->assertCount( 3, Agend_Test_WP::$requests );
		$id = null;
		foreach ( Agend_Test_WP::$requests as $index => $request ) {
			$body = json_decode( $request['body'], true );
			$id   = $id ?? $body['run']['id'];
			$this->assertMatchesRegularExpression( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $id );
			$this->assertSame( $id, $body['run']['id'] );
			$this->assertSame( $index + 1, $body['run']['batch'] );
			$this->assertSame( 2 === $index, $body['run']['final'] );
			$this->assertSame( 2 === $index ? 205 : null, $body['run']['total_items'] );
			$this->assertCount( 2 === $index ? 5 : 100, $body['items'] );
			$this->assertSame( (string) ( 100 + 100 * $index ), $body['items'][0]['external_id'] );
		}
		$this->assertSame( 'wcm-custom', $body['items'][4]['membership_status'] );
		foreach ( $GLOBALS['wpdb']->snapshot_queries as $query ) {
			$this->assertSame( 100, $query['limit'] );
		}
		$this->assertSame( array( 0, 199, 299, 0 ), array_column( $GLOBALS['wpdb']->snapshot_queries, 'after_id' ) );
		$this->assertSame( 4, $GLOBALS['agend_wc_bridge_runtime_flushes'] );
		$this->assertSame( array( 'cron' ), $GLOBALS['agend_wc_bridge_memory_contexts'] );
		$this->assertSame( $result['report'], get_option( Reconcile::REPORT ) );
		$this->assertGreaterThan( 0, get_option( Reconcile::REPORT_TIME ) );
		foreach ( array( Reconcile::REPORT, Reconcile::REPORT_TIME, Reconcile::OUTCOME ) as $option ) {
			$this->assertFalse( Agend_Test_WP::$option_autoloads[ $option ] );
		}
		$this->assertFalse( get_option( Reconcile::LOCK ) );
	}

	#[Test]
	public function an_empty_site_sends_one_final_batch_and_every_new_run_has_a_fresh_uuid(): void {
		$first  = Reconcile::run();
		$second = Reconcile::run();
		$this->assertSame( 'completed', $first['outcome'] );
		$this->assertNotSame( $first['run_id'], $second['run_id'] );
		$body = json_decode( Agend_Test_WP::$requests[0]['body'], true );
		$this->assertSame( array(), $body['items'] );
		$this->assertSame(
			array(
				'id'          => $first['run_id'],
				'batch'       => 1,
				'final'       => true,
				'total_items' => 0,
			),
			$body['run']
		);
	}

	#[Test]
	public function exactly_100_items_use_one_final_batch_without_an_extra_empty_batch(): void {
		for ( $id = 100; $id < 200; ++$id ) {
			$this->membership( $id );
		}
		$this->assertSame( 'completed', Reconcile::run()['outcome'] );
		$this->assertCount( 1, Agend_Test_WP::$requests );
		$body = json_decode( Agend_Test_WP::$requests[0]['body'], true );
		$this->assertTrue( $body['run']['final'] );
		$this->assertSame( 100, $body['run']['total_items'] );
	}

	#[Test]
	public function team_seats_count_towards_the_batch_limit_and_an_oversized_team_is_sent_alone(): void {
		for ( $user_id = 1000; $user_id < 1120; ++$user_id ) {
			$user                          = new \WP_User( $user_id );
			$user->user_email              = "seat-$user_id@example.test";
			$GLOBALS['agend_test_users'][] = $user;
		}
		foreach ( array(
			42 => 49,
			43 => 50,
			44 => 120,
			45 => 1,
		) as $team => $seats ) {
			$this->team( $team );
			for ( $seat = 0; $seat < $seats; ++$seat ) {
				$this->membership( $team * 1000 + $seat, 'wcm-active', $team, 1000 + $seat );
			}
		}
		$this->membership( 20 );
		$this->assertSame( 'completed', Reconcile::run()['outcome'] );
		$bodies = array_map( static fn( $request ) => json_decode( $request['body'], true ), Agend_Test_WP::$requests );
		$this->assertSame(
			array( array( '20', 'team-42' ), array( 'team-43' ), array( 'team-44' ), array( 'team-45' ) ),
			array_map( static fn( $body ) => array_column( $body['items'], 'external_id' ), $bodies )
		);
		$this->assertCount( 120, $bodies[2]['items'][0]['members'] );
		$this->assertSame( array( 1, 2, 3, 4 ), array_map( static fn( $body ) => $body['run']['batch'], $bodies ) );
		$this->assertSame( array( false, false, false, true ), array_map( static fn( $body ) => $body['run']['final'], $bodies ) );
		$this->assertSame( array( null, null, null, 5 ), array_map( static fn( $body ) => $body['run']['total_items'], $bodies ) );
	}

	#[Test]
	public function team_seats_appear_only_as_deduplicated_team_members_with_raw_statuses_and_no_trashed_users(): void {
		$this->team();
		for ( $id = 100; $id < 202; ++$id ) {
			$this->membership( $id, 'wcm-active', 42 );
		}
		$second_user                   = new \WP_User( 11 );
		$second_user->user_email       = 'seat@example.test';
		$GLOBALS['agend_test_users'][] = $second_user;
		$this->membership( 202, 'wcm-paused', 42, 11 );
		unset( $GLOBALS['agend_test_post_meta'][202]['_team_id'] );
		$GLOBALS['agend_test_post_meta'][202]['_wc_memberships_for_teams_team_id'] = 42;
		$trashed_user                  = new \WP_User( 12 );
		$trashed_user->user_email      = 'trashed@example.test';
		$GLOBALS['agend_test_users'][] = $trashed_user;
		$this->membership( 203, 'trash', 42, 12 );
		$this->membership( 20 );
		$this->assertSame( 'completed', Reconcile::run()['outcome'] );
		$items = json_decode( Agend_Test_WP::$requests[0]['body'], true )['items'];
		$this->assertSame( array( '20', 'team-42' ), array_column( $items, 'external_id' ) );
		$this->assertSame( array( 10, 11 ), array_column( $items[1]['members'], 'wp_user_id' ) );
		$this->assertSame( array( 'wp_user_id', 'email', 'first_name', 'last_name', 'membership_status' ), array_keys( $items[1]['members'][0] ) );
		$this->assertSame( array( 'wcm-active', 'wcm-paused' ), array_column( $items[1]['members'], 'membership_status' ) );
		$this->assertNotContains( 12, array_column( $items[1]['members'], 'wp_user_id' ) );
		$queries = array_values( array_filter( $GLOBALS['wpdb']->snapshot_queries, static fn( $query ) => 42 === $query['team_id'] ) );
		$this->assertSame( array( 0, 199 ), array_column( $queries, 'after_id' ) );
		$this->assertSame( range( 100, 202 ), array_values( array_filter( $GLOBALS['agend_wc_bridge_membership_reads'], static fn( $id ) => $id >= 100 ) ) );
	}

	#[Test]
	public function teams_with_no_seats_are_sent_with_an_empty_roster(): void {
		$this->team();
		Reconcile::run();
		$item = json_decode( Agend_Test_WP::$requests[0]['body'], true )['items'][0];
		$this->assertSame( 'team-42', $item['external_id'] );
		$this->assertSame( array(), $item['members'] );
	}

	#[Test]
	public function snapshot_signing_dates_and_individual_fingerprints_match_push_and_do_not_touch_queue_state(): void {
		$this->membership( 20, 'wcm-delayed' );
		update_option( 'timezone_string', 'Australia/Sydney' );
		update_option( 'agend_apps_vercel_bypass_for_tests', 'unit-test-bypass-value' );
		$start                                      = ( new \DateTimeImmutable( '2027-01-12 00:00:00', new \DateTimeZone( 'Australia/Sydney' ) ) )->getTimestamp();
		$GLOBALS['agend_wc_bridge_memberships'][20] = new \Agend_Test_WC_Bridge_Membership( 20, $start, $start );
		Sync::push( Collector::individual( 20 ) );
		$before = array_filter( Agend_Test_WP::$options, static fn( $name ) => str_starts_with( $name, Sync::QUEUE_PREFIX ), ARRAY_FILTER_USE_KEY );
		Reconcile::run();
		$request = Agend_Test_WP::$requests[0];
		$body    = json_decode( $request['body'], true );
		$this->assertSame( 'https://example.test/webhooks/woocommerce', $request['url'] );
		$this->assertSame( 'POST', $request['method'] );
		$this->assertSame( 30, $request['timeout'] );
		$this->assertSame( 'application/json', $request['headers']['Content-Type'] );
		$this->assertSame( 'connection-example', $request['headers']['Agend-Connection'] );
		$this->assertSame( 'unit-test-bypass-value', $request['headers']['x-vercel-protection-bypass'] );
		preg_match( '/^t=(\d+),v1=([a-f0-9]{64})$/', $request['headers']['Agend-Signature'], $parts );
		$this->assertSame( hash_hmac( 'sha256', $parts[1] . '.' . $request['body'], Settings::secret() ), $parts[2] );
		$this->assertSame( gmdate( 'Y-m-d\TH:i:s\Z', (int) $parts[1] ), $body['sent_at'] );
		$this->assertSame( 'membership_snapshot', $body['kind'] );
		$this->assertSame( '2027-01-12T00:00:00+11:00', $body['items'][0]['start_date'] );
		$this->assertSame( array_values( $before )[0]['item'], $body['items'][0] );
		$this->assertSame( $before, array_intersect_key( Agend_Test_WP::$options, $before ) );
		$this->assertSame( array(), array_filter( array_keys( Agend_Test_WP::$options ), static fn( $name ) => str_starts_with( $name, Sync::STATE_PREFIX ) ) );
	}

	#[Test]
	public function a_409_abandons_without_retry_preserves_the_previous_report_and_logs_the_conflict_reason(): void {
		for ( $id = 100; $id < 301; ++$id ) {
			$this->membership( $id );
		}
		$previous = \agend_wc_bridge_test_report( 'previous-run' );
		update_option( Reconcile::REPORT, $previous, false );
		update_option( Reconcile::REPORT_TIME, 123, false );
		Agend_Test_WP::$canned_responses = array(
			array(
				'status' => 200,
				'body'   => '{"results":[]}',
			),
			array(
				'status' => 409,
				'body'   => '{"error":"run_conflict","reason":"batch out of sequence"}',
			),
		);
		$result                          = Reconcile::run();
		$this->assertSame( 'failed', $result['outcome'] );
		$this->assertSame( 'run_conflict: batch out of sequence', $result['reason'] );
		$this->assertSame( $result, get_option( Reconcile::OUTCOME ) );
		$this->assertSame( $previous, get_option( Reconcile::REPORT ) );
		$this->assertSame( 123, get_option( Reconcile::REPORT_TIME ) );
		$this->assertCount( 2, Agend_Test_WP::$requests );
		$this->assertFalse( get_option( Reconcile::LOCK ) );
		$next = Reconcile::run();
		$this->assertSame( 'completed', $next['outcome'] );
		$this->assertNotSame( $result['run_id'], $next['run_id'] );
	}

	#[Test]
	public function a_5xx_retries_the_same_batch_before_advancing_and_completes_after_backoff(): void {
		for ( $id = 100; $id < 201; ++$id ) {
			$this->membership( $id );
		}
		Agend_Test_WP::$canned_responses[] = array(
			'status' => 503,
			'body'   => '{}',
		);
		$leases                            = array();
		Agend_Test_WP::$request_observer   = static function ( $url, $args ) use ( &$leases ): void {
			$leases[] = get_option( Reconcile::LOCK );
			\agend_wc_bridge_test_respond( $url, $args );
		};
		$start                             = microtime( true );
		$result                            = Reconcile::run();
		$this->assertSame( 'completed', $result['outcome'] );
		$this->assertGreaterThanOrEqual( 1, microtime( true ) - $start );
		$this->assertCount( 3, Agend_Test_WP::$requests );
		$this->assertCount( 3, array_unique( $leases ) );
		$this->assertSame( array( 30, 30, 30 ), array_column( Agend_Test_WP::$requests, 'timeout' ) );
		$bodies = array_map( static fn( $request ) => json_decode( $request['body'], true ), Agend_Test_WP::$requests );
		$this->assertSame( $bodies[0]['run'], $bodies[1]['run'] );
		$this->assertSame( $bodies[0]['items'], $bodies[1]['items'] );
		$this->assertSame( 2, $bodies[2]['run']['batch'] );
		$this->assertTrue( $bodies[2]['run']['final'] );
	}

	#[Test]
	public function transport_errors_retry_but_401_and_422_abandon_immediately(): void {
		Agend_Test_WP::$canned_responses[] = array( 'error' => new \WP_Error( 'timeout', 'Request timed out.' ) );
		$this->assertSame( 'completed', Reconcile::run()['outcome'] );
		$this->assertCount( 2, Agend_Test_WP::$requests );
		$report = get_option( Reconcile::REPORT );
		foreach ( array( 401, 422 ) as $status ) {
			$before                            = count( Agend_Test_WP::$requests );
			Agend_Test_WP::$canned_responses[] = array(
				'status' => $status,
				'body'   => '{}',
			);
			$result                            = Reconcile::run();
			$this->assertSame( 'failed', $result['outcome'] );
			$this->assertSame( 'http_' . $status, $result['reason'] );
			$this->assertCount( $before + 1, Agend_Test_WP::$requests );
			$this->assertSame( $report, get_option( Reconcile::REPORT ) );
		}
	}

	#[Test]
	public function exhausted_server_retries_fail_after_three_attempts_and_keep_the_completed_report(): void {
		$report = \agend_wc_bridge_test_report( 'previous-run' );
		update_option( Reconcile::REPORT, $report, false );
		Agend_Test_WP::$canned_responses = array_fill(
			0,
			3,
			array(
				'status' => 500,
				'body'   => '{}',
			)
		);
		$result                          = Reconcile::run();
		$this->assertSame( 'http_500', $result['reason'] );
		$this->assertCount( 3, Agend_Test_WP::$requests );
		$this->assertSame( $report, get_option( Reconcile::REPORT ) );
	}

	#[Test]
	public function a_missing_or_mismatched_final_report_does_not_replace_the_previous_report(): void {
		$previous = \agend_wc_bridge_test_report( 'previous-run' );
		update_option( Reconcile::REPORT, $previous, false );
		foreach ( array(
			array( 'results' => array() ),
			array(
				'results' => array(),
				'report'  => $previous,
			),
		) as $response ) {
			Agend_Test_WP::$canned_responses[] = array(
				'status' => 200,
				'body'   => wp_json_encode( $response ),
			);
			$this->assertSame( 'invalid_final_report', Reconcile::run()['reason'] );
			$this->assertSame( $previous, get_option( Reconcile::REPORT ) );
		}
	}

	#[Test]
	public function a_second_start_is_busy_and_does_not_overwrite_outcomes_or_steal_the_lease(): void {
		Agend_Test_WP::$request_observer = static function ( $url, $args ): void {
			$lock        = get_option( Reconcile::LOCK );
			$this_result = Reconcile::run();
			\PHPUnit\Framework\Assert::assertSame( array( 'outcome' => 'busy' ), $this_result );
			\PHPUnit\Framework\Assert::assertSame( $lock, get_option( Reconcile::LOCK ) );
			\PHPUnit\Framework\Assert::assertFalse( get_option( Reconcile::OUTCOME ) );
			\agend_wc_bridge_test_respond( $url, $args );
		};
		$this->assertSame( 'completed', Reconcile::run()['outcome'] );
		$this->assertCount( 1, Agend_Test_WP::$requests );
	}

	#[Test]
	public function an_expired_lease_is_recovered_but_losing_a_live_lease_prevents_report_storage(): void {
		update_option( Reconcile::LOCK, ( time() - Reconcile::LEASE_TTL - 1 ) . ':stale', false );
		$this->assertSame( 'completed', Reconcile::run()['outcome'] );
		$previous                        = get_option( Reconcile::REPORT );
		Agend_Test_WP::$request_observer = static function ( $url, $args ): void {
			update_option( Reconcile::LOCK, time() . ':successor', false );
			\agend_wc_bridge_test_respond( $url, $args );
		};
		$this->assertSame( 'run_lock_lost', Reconcile::run()['reason'] );
		$this->assertSame( $previous, get_option( Reconcile::REPORT ) );
		$this->assertStringEndsWith( ':successor', get_option( Reconcile::LOCK ) );
	}

	#[Test]
	public function daily_cron_is_repaired_once_without_push_work_and_runs_the_same_snapshot(): void {
		Reconcile::register();
		do_action( 'admin_init' );
		do_action( 'admin_init' );
		$this->assertCount( 1, Agend_Test_WP::$scheduled_events );
		$event = Agend_Test_WP::$scheduled_events[0];
		$this->assertSame( Reconcile::HOOK, $event['hook'] );
		$this->assertSame( 'daily', $event['recurrence'] );
		$this->assertSame( array(), $event['args'] );
		$this->assertGreaterThanOrEqual( time() + DAY_IN_SECONDS - 2, $event['timestamp'] );
		$this->assertSame( array(), Agend_Test_WP::$requests );
		do_action( Reconcile::HOOK );
		$this->assertSame( 'completed', get_option( Reconcile::OUTCOME )['outcome'] );
	}

	#[Test]
	public function settings_show_the_last_outcome_and_the_previous_completed_report_after_failure(): void {
		Reconcile::run();
		Agend_Test_WP::$canned_responses[] = array(
			'status' => 409,
			'body'   => '{"error":"run_conflict","reason":"sequence"}',
		);
		Reconcile::run();
		$GLOBALS['agend_test_current_user_can']['manage_options'] = true;
		ob_start();
		Settings::render();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Last run: failed (run_conflict: sequence)', $html );
		$this->assertStringContainsString( 'Last completed report:', $html );
		$this->assertStringContainsString( 'status changes: 1', $html );
		$this->assertStringContainsString( 'seats added: 3; removed: 1; updated: 2; unresolved: 1.', $html );
		$this->assertStringContainsString( 'unknown_plan: 2', $html );
		$this->assertStringNotContainsString( Settings::secret(), $html );
	}
	#[Test]
	public function orphaned_individuals_and_seat_holders_are_skipped_with_post_ids_without_abandoning_the_run(): void {
		$this->membership( 20 );
		$this->membership( 21, 'wcm-active', 0, 99 );
		$this->team();
		$this->membership( 100, 'wcm-paused', 42 );
		$this->membership( 101, 'wcm-active', 42, 98 );
		$result = Reconcile::run();
		$this->assertSame( 'completed', $result['outcome'] );
		$skipped = array(
			array(
				'post_id' => 21,
				'reason'  => 'user_missing',
			),
			array(
				'post_id' => 101,
				'reason'  => 'user_missing',
			),
		);
		$this->assertSame( $skipped, $result['skipped_posts'] );
		$this->assertSame( $skipped, get_option( Reconcile::OUTCOME )['skipped_posts'] );
		$this->assertFalse( Agend_Test_WP::$option_autoloads[ Reconcile::OUTCOME ] );
		$body = json_decode( Agend_Test_WP::$requests[0]['body'], true );
		$this->assertSame( 2, $body['run']['total_items'] );
		$this->assertSame( array( '20', 'team-42' ), array_column( $body['items'], 'external_id' ) );
		$this->assertSame( array( 10 ), array_column( $body['items'][1]['members'], 'wp_user_id' ) );
	}

	#[Test]
	public function an_unreadable_team_still_fails_with_its_post_id_and_keeps_prior_orphan_skips(): void {
		$this->membership( 21, 'wcm-active', 0, 99 );
		$this->team();
		$GLOBALS['agend_wc_bridge_teams'] = array();
		$result                           = Reconcile::run();
		$this->assertSame( 'failed', $result['outcome'] );
		$this->assertSame( 'team_unavailable: 42', $result['reason'] );
		$this->assertSame(
			array(
				array(
					'post_id' => 21,
					'reason'  => 'user_missing',
				),
			),
			get_option( Reconcile::OUTCOME )['skipped_posts']
		);
		$this->assertSame( array(), Agend_Test_WP::$requests );
	}

	#[Test]
	public function deleting_a_record_between_pages_does_not_shift_a_live_membership_out_of_the_snapshot(): void {
		for ( $id = 100; $id < 305; ++$id ) {
			$this->membership( $id );
		}
		$GLOBALS['agend_wc_bridge_runtime_flush_observer'] = static function (): void {
			if ( 1 === $GLOBALS['agend_wc_bridge_runtime_flushes'] ) {
				unset( $GLOBALS['agend_test_posts'][100], $GLOBALS['agend_wc_bridge_memberships'][100] );
			}
		};
		$this->assertSame( 'completed', Reconcile::run()['outcome'] );
		$sent = array();
		foreach ( Agend_Test_WP::$requests as $request ) {
			$body = json_decode( $request['body'], true );
			$sent = array_merge( $sent, array_column( $body['items'], 'external_id' ) );
		}
		$this->assertSame( array_map( 'strval', range( 100, 304 ) ), $sent );
		$this->assertSame( 205, $body['run']['total_items'] );
		$this->assertSame( array( 0, 199, 299, 0 ), array_column( $GLOBALS['wpdb']->snapshot_queries, 'after_id' ) );
	}

	#[Test]
	public function malformed_skip_reasons_use_unspecified_in_both_summary_and_settings(): void {
		$report            = \agend_wc_bridge_test_report( 'previous-run' );
		$report['skipped'] = array();
		foreach ( array( array( 'invalid' ), new \stdClass(), 42, null, false, 'unknown_plan' ) as $reason ) {
			$report['skipped'][] = array(
				'external_id' => '21',
				'reason'      => $reason,
			);
		}
		$this->assertStringContainsString( 'skips [unknown_plan: 1, unspecified: 5]', Reconcile::summary( $report ) );
		update_option( Reconcile::REPORT, $report, false );
		$GLOBALS['agend_test_current_user_can']['manage_options'] = true;
		ob_start();
		Settings::render();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'skips [unknown_plan: 1, unspecified: 5]', $html );
	}

	#[Test]
	public function a_90_second_lease_remains_busy_under_the_120_second_reconcile_window(): void {
		update_option( Reconcile::LOCK, ( time() - 90 ) . ':other', false );
		$this->assertSame( 120, Reconcile::LEASE_TTL );
		$this->assertSame( array( 'outcome' => 'busy' ), Reconcile::run() );
		$this->assertSame( array(), Agend_Test_WP::$requests );
	}
	#[Test]
	public function a_report_without_updated_seats_still_completes_and_renders_zero_in_summary_and_settings(): void {
		Agend_Test_WP::$request_observer = static function ( $url, $args ): void {
			unset( $url );
			$body   = json_decode( $args['body'], true );
			$report = \agend_wc_bridge_test_report( $body['run']['id'] );
			unset( $report['seats']['updated'] );
			Agend_Test_WP::$canned_responses[] = array(
				'status' => 200,
				'body'   => wp_json_encode(
					array(
						'results' => array(),
						'report'  => $report,
					)
				),
			);
		};
		$result                          = Reconcile::run();
		$this->assertSame( 'completed', $result['outcome'] );
		$this->assertArrayNotHasKey( 'updated', $result['report']['seats'] );
		$this->assertStringContainsString( 'removed: 1; updated: 0; unresolved: 1.', Reconcile::summary( $result['report'] ) );
		$GLOBALS['agend_test_current_user_can']['manage_options'] = true;
		ob_start();
		Settings::render();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'removed: 1; updated: 0; unresolved: 1.', $html );
	}
}
