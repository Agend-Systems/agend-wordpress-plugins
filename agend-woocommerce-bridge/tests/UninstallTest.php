<?php
/**
 * Credential and queue cleanup when WordPress uninstalls the bridge.
 *
 * @package Agend\Tests
 */

declare( strict_types=1 );

namespace Agend\Tests\WooCommerceBridge;

use Agend\Tests\TestCase;
use Agend_Test_WP;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;

final class UninstallTest extends TestCase {
	#[Test]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function uninstall_removes_only_owned_options_and_every_bridge_cron_event(): void {
		foreach ( array( 'agend_woocommerce_bridge_secret', 'agend_woocommerce_bridge_connection', 'agend_wc_bridge_queue_example', 'agend_wc_bridge_fanout_example', 'agend_wc_bridge_delivered_example', 'agend_wc_bridge_lock_example', 'agend_wc_bridge_worker_lock', 'agend_wc_bridge_cron_version', 'agend_wc_bridge_seats_dirty_42', 'agend_wc_bridge_has_work', 'agend_wc_bridge_attempted_example', 'agend_wc_bridge_reconcile_report', 'agend_wc_bridge_reconcile_report_time', 'agend_wc_bridge_reconcile_outcome', 'agend_wc_bridge_reconcile_lock' ) as $name ) {
			update_option( $name, 'synthetic-test-value', false );
		}
		update_option( 'agend_apps_unrelated', 'preserve' );
		wp_schedule_event( time(), 'hourly', 'agend_woocommerce_bridge_retry' );
		wp_schedule_single_event( time(), 'agend_woocommerce_bridge_retry', array( 'old-key' ) );
		wp_schedule_event( time(), 'daily', 'agend_woocommerce_bridge_reconcile' );
		wp_schedule_event( time(), 'hourly', 'unrelated_hook' );
		define( 'WP_UNINSTALL_PLUGIN', 'agend-woocommerce-bridge/agend-woocommerce-bridge.php' );
		require AGEND_TESTS_ROOT . '/agend-woocommerce-bridge/uninstall.php';
		$this->assertSame( array( 'agend_apps_unrelated' => 'preserve' ), Agend_Test_WP::$options );
		$this->assertCount( 1, Agend_Test_WP::$scheduled_events );
		$this->assertSame( 'unrelated_hook', Agend_Test_WP::$scheduled_events[0]['hook'] );
	}
}
