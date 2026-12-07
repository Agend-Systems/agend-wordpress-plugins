<?php
/**
 * CLI registration and failure-sweep acceptance with isolated WP-CLI doubles.
 *
 * @package Agend\Tests
 */

declare( strict_types=1 );

namespace Agend\Tests\WooCommerceBridge;

use Agend\Tests\TestCase;
use Agend_Test_WP;
use Agend_WooCommerce_Bridge_Settings as Settings;
use Agend_WooCommerce_Bridge_Sync as Sync;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;

final class CliTest extends TestCase {
	#[Test]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function registered_sweep_resends_all_failures_and_prints_only_counts(): void {
		require_once __DIR__ . '/fixtures.php';
		require_once __DIR__ . '/fixtures-cli.php';
		define( 'WP_CLI', true );
		require_once AGEND_TESTS_ROOT . '/agend-woocommerce-bridge/agend-woocommerce-bridge.php';
		\agend_woocommerce_bridge_bootstrap();
		$this->assertArrayHasKey( 'agend woocommerce-bridge', \WP_CLI::$commands );
		update_option( 'agend_apps_root_url_for_tests', 'https://api.example.test' );
		Settings::store( 'connection-example', 'unit-test-signing-value' );
		$item                              = array(
			'type'                => 'team',
			'external_id'         => 'team-42',
			'team_id'             => 42,
			'plan_id'             => '31',
			'subscription_status' => 'active',
			'start_date'          => null,
			'end_date'            => null,
		);
		Agend_Test_WP::$canned_responses[] = array(
			'status' => 500,
			'body'   => '{}',
		);
		Sync::push( $item );
		Sync::flush();
		foreach ( Agend_Test_WP::$options as $option => $job ) {
			if ( str_starts_with( $option, Sync::QUEUE_PREFIX ) ) {
				$job['next_attempt_at'] = 0;
				update_option( $option, $job, false );
			}
		}
		$class = \WP_CLI::$commands['agend woocommerce-bridge'];
		( new $class() )->sweep( array(), array() );
		$this->assertSame( array( 'Delivered: 1; failed: 0; permanent: 0; orphaned: 0; busy: 0.' ), \WP_CLI::$messages );
		$this->assertCount( 2, Agend_Test_WP::$requests );
		$this->assertSame(
			array(
				'delivered' => 0,
				'failed'    => 0,
				'permanent' => 0,
				'orphaned'  => 0,
				'busy'      => 0,
			),
			Sync::sweep()
		);
		Agend_Test_WP::$canned_responses[] = array(
			'status' => 401,
			'body'   => '{}',
		);
		$item['subscription_status']       = 'on-hold';
		Sync::push( $item );
		$this->expectExceptionMessage( 'Delivered: 0; failed: 1; permanent: 0; orphaned: 0; busy: 0.' );
		( new $class() )->sweep( array(), array() );
	}
	#[Test]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function busy_sweep_succeeds_and_retry_permanent_requeues_a_parked_job(): void {
		require_once __DIR__ . '/fixtures.php';
		require_once __DIR__ . '/fixtures-cli.php';
		define( 'WP_CLI', true );
		require_once AGEND_TESTS_ROOT . '/agend-woocommerce-bridge/agend-woocommerce-bridge.php';
		\agend_woocommerce_bridge_bootstrap();
		update_option( 'agend_apps_root_url_for_tests', 'https://api.example.test' );
		Settings::store( 'connection-example', 'unit-test-signing-value' );
		Sync::push(
			array(
				'type'                => 'team',
				'external_id'         => 'team-42',
				'team_id'             => 42,
				'plan_id'             => '31',
				'subscription_status' => 'active',
				'start_date'          => null,
				'end_date'            => null,
			)
		);
		update_option( 'agend_wc_bridge_worker_lock', time() . ':another-owner', false );
		$class   = \WP_CLI::$commands['agend woocommerce-bridge'];
		$command = new $class();
		$command->sweep( array(), array() );
		$this->assertSame( array( 'Delivered: 0; failed: 0; permanent: 0; orphaned: 0; busy: 1.' ), \WP_CLI::$messages );
		$this->assertCount( 0, Agend_Test_WP::$requests );
		delete_option( 'agend_wc_bridge_worker_lock' );
		Agend_Test_WP::$canned_responses[] = array(
			'status' => 422,
			'body'   => '{}',
		);
		try {
			$command->sweep( array(), array() );
			$this->fail( 'An active permanent failure must be reported.' );
		} catch ( \RuntimeException $error ) {
			$this->assertStringContainsString( 'permanent: 1', $error->getMessage() );
		}
		$command->sweep( array(), array( 'retry-permanent' => true ) );
		$this->assertSame( 'Delivered: 1; failed: 0; permanent: 0; orphaned: 0; busy: 0.', array_values( \WP_CLI::$messages )[1] );
		$this->assertCount( 2, Agend_Test_WP::$requests );
	}
	#[Test]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function sweep_reports_parked_jobs_after_the_100_due_row_cut_and_exits_unsuccessfully(): void {
		require_once __DIR__ . '/fixtures.php';
		require_once __DIR__ . '/fixtures-cli.php';
		define( 'WP_CLI', true );
		require_once AGEND_TESTS_ROOT . '/agend-woocommerce-bridge/agend-woocommerce-bridge.php';
		\agend_woocommerce_bridge_bootstrap();
		update_option( 'agend_apps_root_url_for_tests', 'https://api.example.test' );
		Settings::store( 'connection-example', 'unit-test-signing-value' );
		for ( $id = 100; $id < 203; ++$id ) {
			Sync::push(
				array(
					'type'                => 'team',
					'external_id'         => 'team-' . $id,
					'team_id'             => $id,
					'plan_id'             => '31',
					'subscription_status' => 'active',
					'start_date'          => null,
					'end_date'            => null,
				)
			);
		}
		$options = array_filter( array_keys( Agend_Test_WP::$options ), static fn( $name ) => str_starts_with( $name, Sync::QUEUE_PREFIX ) );
		sort( $options );
		$last             = $options[ count( $options ) - 1 ];
		$job              = get_option( $last );
		$job['permanent'] = true;
		update_option( $last, $job, false );
		$class = \WP_CLI::$commands['agend woocommerce-bridge'];
		try {
			( new $class() )->sweep( array(), array() );
			$this->fail( 'A parked job beyond the delivery cap must still fail the sweep.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 'Delivered: 100; failed: 1; permanent: 1; orphaned: 0; busy: 0.', $error->getMessage() );
		}
		$this->assertCount( 1, Agend_Test_WP::$requests );
		$this->assertTrue( get_option( $last )['permanent'] );
		$this->assertCount( 3, array_filter( array_keys( Agend_Test_WP::$options ), static fn( $name ) => str_starts_with( $name, Sync::QUEUE_PREFIX ) ) );
	}
	#[Test]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function reconcile_prints_all_report_counts_and_json_prints_the_whole_report(): void {
		require_once __DIR__ . '/fixtures.php';
		require_once __DIR__ . '/fixtures-cli.php';
		define( 'WP_CLI', true );
		require_once AGEND_TESTS_ROOT . '/agend-woocommerce-bridge/agend-woocommerce-bridge.php';
		\agend_woocommerce_bridge_bootstrap();
		update_option( 'agend_apps_root_url_for_tests', 'https://example.test' );
		Settings::store( 'connection-example', 'unit-test-signing-value' );
		Agend_Test_WP::$request_observer = 'agend_wc_bridge_test_respond';
		$class                           = \WP_CLI::$commands['agend woocommerce-bridge'];
		$command                         = new $class();
		$command->reconcile( array(), array() );
		$this->assertSame(
			'Before [active: 1, pending: 2, cancelled: 3, expired: 4, lapsed: 0]; after [active: 2, pending: 1, cancelled: 3, expired: 4, lapsed: 0]; status changes: 1; skips [23505: 1, unknown_plan: 2]; absent: 2; superseded: 1; seats added: 3; removed: 1; updated: 2; unresolved: 1.',
			\WP_CLI::$messages[0]
		);
		$command->reconcile( array(), array( 'format' => 'json' ) );
		$this->assertSame( get_option( \Agend_WooCommerce_Bridge_Reconcile::REPORT ), json_decode( \WP_CLI::$messages[1], true ) );
		update_option( \Agend_WooCommerce_Bridge_Reconcile::LOCK, time() . ':other', false );
		$command->reconcile( array(), array() );
		$this->assertSame( 'Reconcile busy: a run is already in progress.', \WP_CLI::$messages[2] );
		delete_option( \Agend_WooCommerce_Bridge_Reconcile::LOCK );
		Agend_Test_WP::$canned_responses[] = array(
			'status' => 401,
			'body'   => '{}',
		);
		ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Isolated PHPUnit processes treat stderr as a child-process error.
		$this->expectExceptionMessage( 'Reconcile failed: http_401' );
		$command->reconcile( array(), array() );
	}

	#[Test]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function deactivation_clears_daily_and_retry_events_while_preserving_reports_and_unrelated_events(): void {
		require_once __DIR__ . '/fixtures.php';
		require_once AGEND_TESTS_ROOT . '/agend-woocommerce-bridge/agend-woocommerce-bridge.php';
		\agend_woocommerce_bridge_bootstrap();
		\Agend_WooCommerce_Bridge_Reconcile::ensure_cron();
		wp_schedule_event( time(), 'hourly', Sync::RETRY_HOOK );
		wp_schedule_single_event( time(), Sync::RETRY_HOOK, array( 'legacy' ) );
		wp_schedule_event( time(), 'hourly', 'unrelated_hook' );
		update_option( \Agend_WooCommerce_Bridge_Reconcile::REPORT, array( 'preserve' ), false );
		do_action( 'deactivate_agend-woocommerce-bridge/agend-woocommerce-bridge.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- WordPress includes the plugin basename in this lifecycle hook.
		$this->assertCount( 1, Agend_Test_WP::$scheduled_events );
		$this->assertSame( 'unrelated_hook', Agend_Test_WP::$scheduled_events[0]['hook'] );
		$this->assertSame( array( 'preserve' ), get_option( \Agend_WooCommerce_Bridge_Reconcile::REPORT ) );
	}
	#[Test]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function reconcile_summary_reports_orphaned_individual_and_seat_post_ids_including_on_failure(): void {
		require_once __DIR__ . '/fixtures.php';
		require_once __DIR__ . '/fixtures-cli.php';
		define( 'WP_CLI', true );
		require_once AGEND_TESTS_ROOT . '/agend-woocommerce-bridge/agend-woocommerce-bridge.php';
		\agend_woocommerce_bridge_bootstrap();
		$GLOBALS['wpdb'] = new \Agend_Test_WC_Bridge_DB(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Extend the shared database double only for snapshot cursor queries.
		update_option( 'agend_apps_root_url_for_tests', 'https://example.test' );
		Settings::store( 'connection-example', 'unit-test-signing-value' );
		$GLOBALS['agend_wc_bridge_memberships'] = array(
			21  => new \Agend_Test_WC_Bridge_Membership( 21, null, null, 99 ),
			101 => new \Agend_Test_WC_Bridge_Membership( 101, null, null, 98 ),
		);
		$GLOBALS['agend_wc_bridge_teams']       = array( 42 => new \Agend_Test_WC_Bridge_Team() );
		foreach ( array(
			21  => 'wc_user_membership',
			42  => 'wc_memberships_team',
			101 => 'wc_user_membership',
		) as $id => $type ) {
			$GLOBALS['agend_test_posts'][ $id ] = new \WP_Post(
				array(
					'ID'          => $id,
					'post_type'   => $type,
					'post_status' => 'wcm-active',
				)
			);
		}
		$GLOBALS['agend_test_post_meta'][101]['_team_id'] = 42;
		Agend_Test_WP::$request_observer                  = 'agend_wc_bridge_test_respond';
		$class   = \WP_CLI::$commands['agend woocommerce-bridge'];
		$command = new $class();
		$command->reconcile( array(), array() );
		$this->assertStringEndsWith( 'Skipped posts [user_missing: 21, 101].', \WP_CLI::$messages[0] );
		$GLOBALS['agend_wc_bridge_teams'] = array();
		ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Isolated PHPUnit processes treat stderr as a child-process error.
		$this->expectExceptionMessage( 'Reconcile failed: team_unavailable: 42 Skipped posts [user_missing: 21].' );
		$command->reconcile( array(), array() );
	}
}
