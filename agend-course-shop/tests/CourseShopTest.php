<?php
/**
 * Course sales fail closed, and a paid order is never lost.
 *
 * @package Agend\Tests
 */

declare( strict_types=1 );

namespace Agend\Tests\CourseShop;

use Agend\Tests\TestCase;
use Agend_Course_Shop_Client as Client;
use Agend_Course_Shop_Guard as Guard;
use Agend_Course_Shop_Offers as Offers;
use Agend_Course_Shop_Orders as Orders;
use Agend_Test_Course_Shop_Line as Line;
use Agend_Test_Course_Shop_Order as Order;
use Agend_Test_WP;
use Agend_WooCommerce_Bridge_Settings as Settings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\Test;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class CourseShopTest extends TestCase {
	protected function setUp(): void {
		require_once AGEND_TESTS_ROOT . '/agend-woocommerce-bridge/includes/class-settings.php';
		require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/identity.php';
		foreach ( array( 'client', 'offers', 'guard', 'orders' ) as $class ) {
			require_once AGEND_TESTS_ROOT . '/agend-course-shop/includes/class-' . $class . '.php';
		}
		parent::setUp();
		require_once __DIR__ . '/fixtures.php';
		$GLOBALS['wpdb']                                         = new \Agend_Test_Course_Shop_DB();
		$GLOBALS['agend_test_home_url']                          = 'https://shop.example.test';
		$GLOBALS['agend_course_shop_orders']                     = array();
		$GLOBALS['agend_course_shop_line_meta']                  = array();
		$GLOBALS['agend_test_user_meta'][10]['external_id_test'] = 'member-guid';
		update_option( 'agend_apps_external_id_meta_key', 'external_id_test' );
		update_option( 'agend_apps_root_url_for_tests', 'https://api.example.test' );
		Settings::store( 'connection-example', 'unit-test-signing-value' );
		$this->sell();
	}

	private function sell( array $change = array() ): void {
		update_option(
			Offers::OPTION,
			$change + array(
				'collected_at'     => time(),
				'error'            => '',
				'orders_supported' => true,
				'sales_enabled'    => true,
				'offers'           => array(
					array( 'product_id' => '101', 'variation_id' => null, 'mapping_revision' => 3, 'courses' => array( array( 'id' => 'c1', 'slug' => 'one' ) ) ),
					array( 'product_id' => '101', 'variation_id' => '202', 'mapping_revision' => 7, 'courses' => array( array( 'id' => 'c2', 'slug' => 'two' ) ) ),
				),
			)
		);
	}

	private function sign_in(): void {
		$GLOBALS['agend_test_current_user_id'] = 10;
		wp_set_current_user( 10 );
	}

	private function answer( int $status, array $body ): void {
		Agend_Test_WP::$canned_responses[] = array( 'status' => $status, 'body' => (string) wp_json_encode( $body ) );
	}

	private function sent(): array {
		return array_map( static fn( array $request ): array => json_decode( $request['body'], true ), Agend_Test_WP::$requests );
	}

	private function order( array $change = array(), string $mapping = '3' ): Order {
		$order = new Order( $change + array( 'id' => 500, 'lines' => array( new Line( array( 'id' => 1, 'product' => 101 ) ) ) ) );
		$GLOBALS['agend_course_shop_orders'][500] = $order;
		if ( '' !== $mapping ) {
			$GLOBALS['agend_course_shop_line_meta'][1][ Orders::LINE_META ] = $mapping;
		}
		return $order;
	}

	#[Test]
	public function should_sign_the_exact_bytes_it_sends(): void {
		$this->answer( 200, array() );
		Client::send( 'offer_request' );
		$request = Agend_Test_WP::$requests[0];
		self::assertSame( 1, preg_match( '/^t=(\d+),v1=([0-9a-f]{64})$/', $request['headers']['Agend-Signature'], $match ) );
		self::assertSame( hash_hmac( 'sha256', $match[1] . '.' . $request['body'], 'unit-test-signing-value' ), $match[2] );
		self::assertSame( 'https://api.example.test/webhooks/woocommerce', $request['url'] );
	}

	#[Test]
	public function should_give_a_copied_site_its_own_identity(): void {
		$original = Client::site_key();
		self::assertSame( $original, Client::site_key() );
		$GLOBALS['agend_test_home_url'] = 'https://copy.example.test';
		self::assertNotSame( $original, Client::site_key() );
	}

	#[Test]
	public function should_keep_the_last_good_list_when_collection_fails(): void {
		$this->answer( 503, array() );
		self::assertFalse( Offers::refresh() );
		self::assertCount( 2, Offers::stored()['offers'] );
		self::assertSame( 'http_503', Offers::stored()['error'] );
	}

	#[Test]
	public function should_prefer_the_exact_variation(): void {
		self::assertSame( 7, Offers::find( 101, 202 )['mapping_revision'] );
		self::assertSame( 3, Offers::find( 101, 999 )['mapping_revision'] );
		self::assertNull( Offers::find( 102 ) );
	}

	#[Test]
	public function should_leave_ordinary_products_alone(): void {
		$this->sell( array( 'sales_enabled' => false ) );
		self::assertSame( '', Guard::refusal( 102, 0, 5 ) );
		self::assertSame( array(), Agend_Test_WP::$requests );
	}

	/** @return array<string, array{0: array}> */
	public static function not_selling(): array {
		return array(
			'sales off'         => array( array( 'sales_enabled' => false ) ),
			'orders not taken'  => array( array( 'orders_supported' => false ) ),
			'list out of date'  => array( array( 'collected_at' => time() - 2 * DAY_IN_SECONDS ) ),
		);
	}

	#[Test]
	#[DataProvider( 'not_selling' )]
	public function should_sell_nothing_until_agend_can_take_the_order( array $change ): void {
		$this->sell( $change );
		$this->sign_in();
		self::assertNotSame( '', Guard::refusal( 101, 0, 1 ) );
		self::assertSame( array(), Agend_Test_WP::$requests );
	}

	/** @return array<string, array{0: int, 1: array, 2: bool}> */
	public static function answers(): array {
		$refused = array( 'sign_in', 'continue', 'members_only', 'enrol_free', 'preparing', 'contact_us', 'unconfirmed', 'something_new' );
		$cases   = array(
			'buy'         => array( 200, array( 'action' => 'buy' ), true ),
			'no answer'   => array( 500, array(), false ),
			'empty reply' => array( 200, array(), false ),
		);
		foreach ( $refused as $action ) {
			$cases[ $action ] = array( 200, array( 'action' => $action ), false );
		}
		return $cases;
	}

	#[Test]
	#[DataProvider( 'answers' )]
	public function should_take_payment_only_when_agend_says_buy( int $status, array $body, bool $allowed ): void {
		$this->sign_in();
		$this->answer( $status, $body );
		self::assertSame( $allowed, '' === Guard::refusal( 101, 0, 1 ) );
		$sent = $this->sent()[0];
		self::assertSame( 'member-guid', $sent['buyer']['external_id'] );
		self::assertSame( 3, $sent['mapping_revision'] );
	}

	#[Test]
	public function should_refuse_visitors_and_more_than_one_place_without_asking(): void {
		self::assertNotSame( '', Guard::refusal( 101, 0, 1 ) );
		$this->sign_in();
		self::assertNotSame( '', Guard::refusal( 101, 0, 2 ) );
		self::assertSame( array(), Agend_Test_WP::$requests );
	}

	#[Test]
	public function should_ask_again_at_checkout(): void {
		$this->sign_in();
		$this->answer( 200, array( 'action' => 'buy' ) );
		$this->answer( 200, array( 'action' => 'continue' ) );
		self::assertSame( '', Guard::refusal( 101, 0, 1 ) );
		self::assertSame( '', Guard::refusal( 101, 0, 1 ) );
		self::assertNotSame( '', Guard::refusal( 101, 0, 1, true ) );
	}

	#[Test]
	public function should_mark_only_new_course_lines(): void {
		$order = $this->order( array(), '' );
		Orders::changed( 500 );
		self::assertSame( array(), Orders::jobs() );
		Orders::mark_line( 1, $order->get_items()[0], 500 );
		self::assertSame( 3, $GLOBALS['agend_course_shop_line_meta'][1][ Orders::LINE_META ] );
		self::assertCount( 1, Orders::jobs() );
	}

	#[Test]
	public function should_keep_watching_a_sold_order_after_the_product_is_unmapped(): void {
		$this->order();
		$this->sell( array( 'offers' => array() ) );
		Orders::changed( 500 );
		self::assertCount( 1, Orders::jobs() );
		self::assertSame( 3, Orders::snapshot( wc_get_order( 500 ) )['lines'][0]['mapping_revision'] );
	}

	#[Test]
	public function should_refuse_a_course_product_agend_stopped_selling(): void {
		$this->sell(
			array(
				'offers'    => array(),
				'withdrawn' => array(
					array( 'product_id' => '101', 'variation_id' => null ),
					array( 'product_id' => '103', 'variation_id' => '303' ),
				),
			)
		);
		$this->sign_in();
		self::assertNotSame( '', Guard::refusal( 101, 0, 1 ) );
		self::assertNotSame( '', Guard::refusal( 101, 202, 1 ) );
		self::assertNotSame( '', Guard::refusal( 103, 303, 1 ) );
		self::assertSame( '', Guard::refusal( 103, 304, 1 ) );
		self::assertSame( array(), Agend_Test_WP::$requests );
	}

	#[Test]
	public function should_let_an_exact_variation_decide_before_its_parent(): void {
		$this->sell(
			array(
				'withdrawn' => array(
					array( 'product_id' => '101', 'variation_id' => '404' ),
					array( 'product_id' => '103', 'variation_id' => null ),
				),
				'released'  => array(
					array( 'product_id' => '101', 'variation_id' => '505' ),
					array( 'product_id' => '103', 'variation_id' => '606' ),
				),
			)
		);
		self::assertNotNull( Offers::find( 101, 202 ) );
		self::assertTrue( Offers::withdrawn( 101, 404 ) );
		self::assertNull( Offers::find( 101, 404 ) );
		self::assertNull( Offers::find( 101, 505 ) );
		self::assertFalse( Offers::withdrawn( 101, 505 ) );
		self::assertTrue( Offers::withdrawn( 103, 607 ) );
		self::assertFalse( Offers::withdrawn( 103, 606 ) );
	}

	#[Test]
	public function should_keep_watching_an_order_after_its_only_course_line_is_removed(): void {
		$order = $this->order( array(), '' );
		Orders::mark_line( 1, $order->get_items()[0], 500 );
		$GLOBALS['agend_course_shop_line_meta'] = array();
		$order->data['lines']                   = array();
		self::assertTrue( Orders::watched( $order ) );
		self::assertSame( array(), Orders::snapshot( $order )['lines'] );
	}

	/** @return array<string, array{0: string, 1: array}> */
	public static function changed_courses(): array {
		return array(
			'new terms'       => array( '2', array() ),
			'sold separately' => array( '3', array( 'offers' => array(), 'released' => array( array( 'product_id' => '101', 'variation_id' => '0' ) ) ) ),
		);
	}

	#[Test]
	#[DataProvider( 'changed_courses' )]
	public function should_not_take_payment_for_an_order_whose_course_changed( string $sold_as, array $change ): void {
		$this->order( array(), $sold_as );
		$this->sell( $change );
		$this->sign_in();
		$this->answer( 200, array( 'action' => 'buy' ) );
		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'has changed since you ordered it' );
		Guard::store_api_checkout( wc_get_order( 500 ) );
	}

	#[Test]
	public function should_take_payment_for_an_unchanged_order(): void {
		$this->order();
		$this->sign_in();
		$this->answer( 200, array( 'action' => 'buy' ) );
		Guard::store_api_checkout( wc_get_order( 500 ) );
		self::assertSame( '500', $this->sent()[0]['order_id'] );
	}

	#[Test]
	public function should_describe_partial_refunds_by_line(): void {
		$refund = new Order(
			array(
				'id'     => 900,
				'type'   => 'shop_order_refund',
				'amount' => '110.00',
				'lines'  => array( new Line( array( 'id' => 9, 'quantity' => -1, 'total' => '-100.00', 'tax' => '-10.00', 'meta' => array( '_refunded_item_id' => '1' ) ) ) ),
			)
		);
		$snapshot = Orders::snapshot( $this->order( array( 'refunds' => array( $refund ) ) ) );
		self::assertSame( 11000, $snapshot['refunds'][0]['amount_cents'] );
		self::assertSame( array( 'line_id' => '1', 'quantity' => 1, 'amount_cents' => 11000 ), $snapshot['refunds'][0]['lines'][0] );
		self::assertSame( '1970-01-01T00:16:40Z', $snapshot['paid_at'] );
	}

	#[Test]
	public function should_not_report_payment_while_cash_is_still_to_be_collected(): void {
		$waiting = Orders::snapshot( $this->order( array( 'method' => 'cod' ) ) );
		self::assertNull( $waiting['paid_at'] );
		$collected = Orders::snapshot( $this->order( array( 'method' => 'cod', 'status' => 'completed' ) ) );
		self::assertSame( '1970-01-01T00:16:40Z', $collected['paid_at'] );
	}

	#[Test]
	public function should_keep_an_order_until_agend_accepts_it(): void {
		$this->order();
		Orders::changed( 500 );
		foreach ( array( 500, 422, 401 ) as $status ) {
			$this->answer( $status, array() );
			Orders::drain();
			$job = array_values( Orders::jobs() )[0];
			self::assertSame( 'http_' . $status, $job['error'] );
			self::assertGreaterThan( time(), $job['next'] );
			$job['next'] = 0;
			Agend_Test_WP::$options[ Orders::JOB . '500' ] = $job;
		}
		$this->answer( 200, array( 'lines' => array( array( 'line_id' => '1', 'outcome' => 'granted' ) ) ) );
		Orders::drain();
		self::assertSame( array(), Orders::jobs() );
		$sequences = array_column( $this->sent(), 'sequence' );
		self::assertSame( $sequences, array_values( array_unique( $sequences ) ) );
		self::assertSame( max( $sequences ), end( $sequences ) );
	}

	#[Test]
	public function should_send_again_when_an_order_changes_during_delivery(): void {
		$this->order();
		Orders::changed( 500 );
		Agend_Test_WP::$request_observer = static function (): void {
			Agend_Test_WP::$request_observer = null;
			Orders::changed( 500 );
		};
		$this->answer( 200, array( 'lines' => array() ) );
		Orders::drain();
		self::assertCount( 1, Orders::jobs() );
	}

	#[Test]
	public function should_hold_orders_while_agend_cannot_take_them_or_another_worker_runs(): void {
		$this->order();
		Orders::changed( 500 );
		$this->sell( array( 'orders_supported' => false ) );
		Orders::drain();
		$this->sell();
		$GLOBALS['wpdb']->lock = '0';
		Orders::drain();
		self::assertSame( array(), Agend_Test_WP::$requests );
		self::assertCount( 1, Orders::jobs() );
	}

	#[Test]
	public function should_report_an_order_deleted_before_it_was_sent(): void {
		$this->order();
		Orders::removed( 500 );
		unset( $GLOBALS['agend_course_shop_orders'][500] );
		$this->answer( 200, array( 'lines' => array() ) );
		Orders::drain();
		self::assertSame( 'trash', $this->sent()[0]['order']['status'] );
		self::assertSame( array(), Orders::jobs() );
	}

	#[Test]
	public function should_send_a_visitor_to_sign_in_and_back_to_the_course(): void {
		require_once AGEND_TESTS_ROOT . '/agend-apps-core/tests/fixtures/woocommerce-urls-stub.php';
		$GLOBALS['agend_test_current_user_id'] = 0;
		wp_set_current_user( 0 );
		$url = Guard::sign_in_url( array( 'add-to-cart' => '101' ) );
		self::assertStringContainsString( 'agend_course=101', $url );
		self::assertSame( '', Guard::sign_in_url( array( 'add-to-cart' => '102' ) ) );
		self::assertSame( '', Guard::sign_in_url( array( 'add-to-cart' => array( '101' ) ) ) );

		$_GET['agend_course'] = '101';
		self::assertSame( 'https://shop.example.test/?add-to-cart=101', Guard::return_to_course( 'https://shop.example.test/my-account/' ) );
		$_GET['agend_course'] = '102';
		self::assertSame( 'https://shop.example.test/my-account/', Guard::return_to_course( 'https://shop.example.test/my-account/' ) );
		unset( $_GET['agend_course'] );
	}
}
