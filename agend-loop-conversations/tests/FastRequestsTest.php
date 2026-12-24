<?php
declare( strict_types=1 );

namespace Agend\Tests\Loop;

use Agend\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

require_once AGEND_TESTS_ROOT . '/agend-loop-conversations/agend-loop-conversations.php';

final class FastRequestsTest extends TestCase {
	private const ROUTE = 'agend-loop/v1/channels/e12dc1b4-129d-4bb1-8013-1a229b894682/session';

	public static function addresses(): array {
		$loop = '/wp-json/' . self::ROUTE;
		return array(
			'a Loop address'                        => array( true, $loop ),
			'a Loop address with a query'           => array( true, $loop . '?_locale=user', array( '_locale' => 'user' ) ),
			'a site in a folder'                    => array( true, '/members' . $loop, array(), array(), array(), 'https://example.test/members' ),
			'plain permalinks'                      => array( true, '/?rest_route=x', array( 'rest_route' => '/' . self::ROUTE ) ),
			'plain permalinks through index.php'    => array( true, '/index.php?rest_route=x', array( 'rest_route' => '/' . self::ROUTE ) ),
			'a page'                                => array( false, '/my-committees/' ),
			'another REST address'                  => array( false, '/wp-json/wp/v2/users' ),
			'a longer namespace'                    => array( false, '/wp-json/agend-loop/v10/channels' ),
			'a Loop address inside another path'    => array( false, '/shop' . $loop ),
			'a Loop path overridden by a query'     => array( false, $loop . '?rest_route=/wp/v2/users', array( 'rest_route' => '/wp/v2/users' ) ),
			'a Loop path overridden by a form'      => array( false, $loop, array(), array( 'rest_route' => '/wp/v2/users' ) ),
			'a Loop query on another page'          => array( false, '/checkout/?rest_route=x', array( 'rest_route' => '/' . self::ROUTE ) ),
			'a query that is not text'              => array( false, '/?rest_route[]=x', array( 'rest_route' => array( '/' . self::ROUTE ) ) ),
			'a path that climbs out'                => array( false, '/wp-json/agend-loop/v1/../../wp/v2/users' ),
			'an encoded path'                       => array( false, '/wp-json/agend-loop/v1/%2e%2e/users' ),
			'a trailing line break'                 => array( false, $loop . "\n" ),
			'the login screen'                      => array( false, $loop, array(), array(), array( 'SCRIPT_NAME' => '/wp-login.php' ) ),
			'extra path information'                => array( false, $loop, array(), array(), array( 'PATH_INFO' => '/wp/v2/users' ) ),
		);
	}

	#[Test]
	#[DataProvider( 'addresses' )]
	public function only_loop_addresses_load_fewer_plugins( bool $expected, string $uri, array $get = array(), array $post = array(), array $server = array(), string $home = 'https://example.test' ): void {
		$server += array( 'REQUEST_URI' => $uri, 'SCRIPT_NAME' => '/index.php' );
		self::assertSame( $expected, agend_loop_is_fast_address( $server, $get, $post, $home, 'wp-json' ) );
	}

	#[Test]
	public function a_plugin_the_site_never_chose_to_skip_still_loads(): void {
		self::assertSame(
			array( 'agend-apps-core/agend-apps-core.php', 'new-security/new-security.php' ),
			agend_loop_fast_plugins(
				array( 'agend-apps-core/agend-apps-core.php', 'shop/shop.php', 'new-security/new-security.php' ),
				array( 'shop/shop.php', 'agend-apps-core/agend-apps-core.php' )
			)
		);
	}

	#[Test]
	public function saving_the_form_stores_the_plugins_to_skip_and_saving_twice_changes_nothing(): void {
		update_option( 'active_plugins', array( 'agend-loop-conversations/agend-loop-conversations.php', 'shop/shop.php', 'guard/guard.php' ) );
		$saved = agend_loop_fast_sanitize( array( 'form' => '1', 'on' => '1', 'keep' => array( 'guard/guard.php' ) ) );
		self::assertSame( array( 'on' => true, 'skip' => array( 'shop/shop.php' ) ), $saved );
		self::assertSame( $saved, agend_loop_fast_sanitize( $saved ) );
	}

	#[Test]
	public function suggestions_apply_only_until_the_form_is_first_saved(): void {
		self::assertTrue( agend_loop_fast_kept( 'wordfence/wordfence.php', null ) );
		self::assertFalse( agend_loop_fast_kept( 'shop/shop.php', null ) );
		self::assertTrue( agend_loop_fast_kept( 'shop/shop.php', array( 'on' => true, 'skip' => array() ) ) );
		self::assertFalse( agend_loop_fast_kept( 'wordfence/wordfence.php', array( 'on' => true, 'skip' => array( 'wordfence/wordfence.php' ) ) ) );
	}

	#[Test]
	public function a_request_that_resolves_outside_loop_is_refused(): void {
		$request = static fn( string $route ) => new class( $route ) {
			private string $route;
			public function __construct( string $route ) { $this->route = $route; }
			public function get_route(): string { return $this->route; }
		};
		self::assertNull( agend_loop_fast_only_loop( null, null, $request( '/' . self::ROUTE ) ) );
		$refused = agend_loop_fast_only_loop( array( 'private' ), null, $request( '/wp/v2/users' ) );
		self::assertInstanceOf( \WP_Error::class, $refused );
		self::assertSame( 404, $refused->get_error_data()['status'] );
	}
}
