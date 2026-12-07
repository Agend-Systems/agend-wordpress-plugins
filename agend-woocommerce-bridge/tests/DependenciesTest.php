<?php
/**
 * Optional-dependency behaviour in a process without WooCommerce doubles.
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

final class DependenciesTest extends TestCase {
	#[Test]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function no_woocommerce_dependencies_means_no_work_or_fatal(): void {
		require_once __DIR__ . '/fixtures-wordpress.php';
		require_once AGEND_TESTS_ROOT . '/agend-woocommerce-bridge/agend-woocommerce-bridge.php';
		\agend_woocommerce_bridge_bootstrap();
		$this->assertFalse( \Agend_WooCommerce_Bridge_Collector::available() );
		do_action( 'wc_memberships_user_membership_status_changed', 20, 'active', 'expired' );
		do_action( 'woocommerce_subscription_status_updated', 70, 'on-hold', 'active' );
		do_action( 'wc_memberships_for_teams_add_team_member', 42, 10 );
		do_action( 'shutdown' );
		$this->assertFalse( \Agend_WooCommerce_Bridge_Sync::push( array() ) );
		$this->assertNull( \Agend_WooCommerce_Bridge_Collector::membership( 20 ) );
		$this->assertSame( array(), Agend_Test_WP::$requests );
		$this->assertSame( array(), Agend_Test_WP::$options );
	}
}
