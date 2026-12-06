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
		$this->assertFalse( Sync::push( $item ) );
		$class = \WP_CLI::$commands['agend woocommerce-bridge'];
		( new $class() )->sweep( array(), array() );
		$this->assertSame( array( 'Delivered: 1; failed: 0; permanent: 0; orphaned: 0.' ), \WP_CLI::$messages );
		$this->assertCount( 2, Agend_Test_WP::$requests );
		$this->assertSame(
			array(
				'delivered' => 0,
				'failed'    => 0,
				'permanent' => 0,
				'orphaned'  => 0,
			),
			Sync::sweep()
		);
		Agend_Test_WP::$canned_responses[] = array(
			'status' => 500,
			'body'   => '{}',
		);
		$item['subscription_status']       = 'on-hold';
		Sync::push( $item );
		Agend_Test_WP::$canned_responses[] = array(
			'status' => 401,
			'body'   => '{}',
		);
		$this->expectExceptionMessage( 'Delivered: 0; failed: 1; permanent: 0; orphaned: 0.' );
		( new $class() )->sweep( array(), array() );
	}
}
