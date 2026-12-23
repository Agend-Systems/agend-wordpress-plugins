<?php
declare( strict_types=1 );

namespace Agend\Tests\Loop;

use Agend\Tests\TestCase;
use Agend_Test_WP;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;

require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/class-agend-apps-api.php';
require_once AGEND_TESTS_ROOT . '/agend-loop-conversations/agend-loop-conversations.php';

final class ConversationTest extends TestCase {
	private const ACCOUNT = '08563a7a-0a0b-412a-ae48-85a240f48639';
	private const CHANNEL = 'e12dc1b4-129d-4bb1-8013-1a229b894682';
	private const AUTHOR = '9ad50218-8bbd-4b50-8d10-c0e0c12d1706';
	private const MESSAGE = 'e9565832-c282-4b84-a850-9a2b3f52801c';

	private function committee_session(): array {
		return array(
			'url' => 'https://data.example.test',
			'key' => 'sb_publishable_fixture',
			'channel' => self::CHANNEL,
			'token' => 'eyJ.' . rtrim( base64_encode( json_encode( array( 'mobile_account_id' => self::ACCOUNT ) ) ), '=' ) . '.fixture',
		);
	}

	private function queue_rows( ...$rows ): void {
		foreach ( $rows as $response ) {
			Agend_Test_WP::$canned_responses[] = array( 'status' => 200, 'body' => json_encode( $response ) );
		}
	}
	#[Test]
	public function a_sign_in_return_url_preserves_only_valid_conversation_identifiers(): void {
		$prior = $_GET;
		$thread = 'fd5b93ff-0d56-4111-b679-330dad380825';
		try {
			$_GET = array( 'loop_thread' => $thread, 'loop_channel' => 'invalid', 'next' => 'other' );
			self::assertSame( 'https://example.test/?p=42&loop_thread=' . $thread, agend_loop_reader_url( 'https://example.test/?p=42' ) );
		} finally {
			$_GET = $prior;
		}
	}

	#[Test]
	public function installed_sites_are_offered_later_releases(): void {
		self::assertStringContainsString(
			' * Update URI: https://agend-systems.github.io/agend-wordpress-plugins/agend-loop-conversations',
			file_get_contents( AGEND_TESTS_ROOT . '/agend-loop-conversations/agend-loop-conversations.php' )
		);
	}

	#[Test]
	public function the_directory_finds_a_placement_inside_a_layout_block(): void {
		$channel = 'fd5b93ff-0d56-4111-b679-330dad380825';
		$blocks = array( array( 'blockName' => 'core/group', 'innerBlocks' => array(
			array( 'blockName' => 'agend/loop-conversation', 'attrs' => array( 'channel' => $channel ) ),
		) ) );
		self::assertSame( array( $channel ), agend_loop_placement_channels( $blocks ) );
	}

	#[Test]
	public function a_gateway_identity_refusal_keeps_its_access_status_and_hides_private_details(): void {
		$result = agend_loop_conversation_gateway_error( new \WP_Error( 'upstream', 'Private upstream details', array( 'status_code' => 403, 'body' => 'Private conference notes' ) ) );
		self::assertSame( array( 'status' => 403 ), $result->get_error_data() );
		self::assertStringNotContainsString( 'Private', $result->get_error_message() );
	}

	#[Test]
	public function an_unlinked_member_gets_a_refusal_before_any_channel_lookup(): void {
		$result = agend_loop_conversation_access( 'fd5b93ff-0d56-4111-b679-330dad380825' );
		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( 403, $result->get_error_data()['status'] );
	}

	#[Test]
	public function the_block_omits_an_unconfigured_channel(): void {
		self::assertSame( '', agend_loop_conversation_render( array() ) );
	}

	#[Test]
	public function the_browser_connection_accepts_only_publishable_and_anon_keys(): void {
		$jwt = static function ( $role ) {
			return 'eyJ.' . rtrim( base64_encode( json_encode( array( 'role' => $role ) ) ), '=' ) . '.fixture';
		};
		self::assertTrue( agend_loop_conversation_public_key( 'sb_publishable_test' ) );
		self::assertTrue( agend_loop_conversation_public_key( $jwt( 'anon' ) ) );
		self::assertFalse( agend_loop_conversation_public_key( 'sb_secret_test' ) );
		self::assertFalse( agend_loop_conversation_public_key( $jwt( 'service_role' ) ) );
	}

	#[Test]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function the_browser_session_requires_a_scoped_token_from_the_gateway_or_cache(): void {
		if ( ! defined( 'AGEND_APPS_CORE_VERSION' ) ) {
			define( 'AGEND_APPS_CORE_VERSION', '1.106.0' );
		}
		update_option( 'agend_loop_connection', array( 'url' => 'https://data.example.test', 'key' => 'sb_publishable_fixture' ) );
		$GLOBALS['agend_test_session_token'] = 'wordpress-authenticated-session';

		$claims = array(
			'sub' => self::AUTHOR,
			'mobile_account_id' => self::ACCOUNT,
			'aud' => 'agend-mobile',
			'mobile_scope' => 'member',
			'mobile_contract_version' => 2,
			'exp' => time() + 300,
		);
		$jwt = static fn( $payload ) => 'eyJ.' . rtrim( strtr( base64_encode( json_encode( $payload ) ), '+/', '-_' ), '=' ) . '.fixture';
		$legacy = $jwt( $claims + array( 'role' => 'mobile_member' ) );
		$scoped = $jwt( $claims + array( 'role' => 'wordpress_loop', 'mobile_purpose' => 'wordpress_loop' ) );
		add_filter( 'agend_apps_bearer_token', static fn() => $jwt( array( 'sub' => self::AUTHOR ) ) );
		$cache_hash = hash( 'sha256', self::ACCOUNT . self::AUTHOR . wp_get_session_token() );
		set_transient( 'agend_loop_' . $cache_hash, array( 'token' => $legacy, 'expires' => $claims['exp'] ) );
		set_transient( 'agend_loop_wp_' . $cache_hash, $legacy );
		$health = array( 'success' => true, 'data' => array( 'account_id' => self::ACCOUNT ) );
		$this->queue_rows( $health, array( 'success' => true, 'data' => array( 'access_token' => $legacy ) ) );

		$rejected = agend_loop_wordpress_session();
		self::assertInstanceOf( \WP_Error::class, $rejected );
		self::assertSame( 403, $rejected->get_error_data()['status'] );
		self::assertCount( 2, Agend_Test_WP::$requests );

		$this->queue_rows( array( 'success' => true, 'data' => array( 'access_token' => $scoped ) ) );
		$session = agend_loop_wordpress_session();
		self::assertSame( $scoped, $session['token'] );
		self::assertSame( array( 'account_id' => self::ACCOUNT, 'purpose' => 'wordpress_loop' ), json_decode( Agend_Test_WP::$requests[2]['body'], true ) );
		self::assertSame( $scoped, get_transient( 'agend_loop_wp_' . $cache_hash ) );

		self::assertSame( $scoped, agend_loop_wordpress_session()['token'] );
		self::assertCount( 3, Agend_Test_WP::$requests, 'The organisation and the browser token are both cached.' );

		// A token minted for an ended Agend session must not serve its replacement.
		add_filter( 'agend_apps_bearer_token', static fn() => $jwt( array( 'sub' => self::AUTHOR, 'session_id' => 'replacement' ) ), 20 );
		$this->queue_rows( array( 'success' => true, 'data' => array( 'access_token' => $scoped ) ) );
		self::assertSame( $scoped, agend_loop_wordpress_session()['token'] );
		self::assertCount( 4, Agend_Test_WP::$requests );
	}

	#[Test]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function an_exhausted_loop_allowance_does_not_pause_the_sites_other_agend_calls(): void {
		define( 'AGEND_APPS_CORE_VERSION', '1.106.0' );
		Agend_Test_WP::$canned_responses[] = array( 'status' => 200, 'body' => '{"success":true,"data":[]}', 'headers' => array( 'x-ratelimit-remaining' => '0' ) );
		self::assertIsArray( agend_loop_conversation_request( 'GET', '/loop/me/channels', array( 'bearer_token' => 'member' ) ) );
		self::assertFalse( get_transient( 'agend_apps_rate_limit_remaining' ) );
	}

	#[Test]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function a_rejected_member_session_is_replaced_and_the_request_repeated_once(): void {
		define( 'AGEND_APPS_CORE_VERSION', '1.106.0' );
		$bearer = 'ended';
		$replacement = 'current';
		add_action( 'agend_apps_bearer_rejected', static function ( $token ) use ( &$bearer, &$replacement ) {
			self::assertSame( 'ended', $token );
			$bearer = $replacement;
		} );
		add_filter( 'agend_apps_bearer_token', static function () use ( &$bearer ) { return $bearer; } );
		Agend_Test_WP::$canned_responses[] = array( 'status' => 401, 'body' => '{"error":{"message":"Session ended"}}' );
		$this->queue_rows( array( 'success' => true, 'data' => array( 'id' => self::MESSAGE ) ) );
		$result = agend_loop_conversation_request( 'POST', '/loop/me/dms', array( 'bearer_token' => 'ended', 'body' => array( 'content' => 'Hello' ) ) );
		self::assertSame( self::MESSAGE, $result['data']['id'] );
		self::assertSame( array( 'Bearer ended', 'Bearer current' ), array_map( static fn( $sent ) => $sent['headers']['Authorization'], Agend_Test_WP::$requests ) );

		Agend_Test_WP::$requests = array();
		$bearer = 'ended';
		$replacement = 'ended';
		Agend_Test_WP::$canned_responses[] = array( 'status' => 401, 'body' => '{"error":{"message":"Session ended"}}' );
		$refused = agend_loop_conversation_request( 'POST', '/loop/me/dms', array( 'bearer_token' => 'ended', 'body' => array() ) );
		self::assertSame( 403, $refused->get_error_data()['status'] );
		self::assertCount( 1, Agend_Test_WP::$requests );
	}

	#[Test]
	public function a_page_opened_by_one_member_is_refused_after_another_member_signs_in(): void {
		$GLOBALS['agend_test_current_user_id'] = 12;
		self::assertStringContainsString( "add_filter( 'rest_request_before_callbacks', 'agend_loop_require_page_member', 10, 3 );",
			file_get_contents( AGEND_TESTS_ROOT . '/agend-loop-conversations/rest.php' ), 'WordPress must run the check on every request.' );
		$request = new \WP_REST_Request( 'POST', '/agend-loop/v1/dms/send' );
		self::assertSame( 403, agend_loop_require_page_member( null, array(), $request )->get_error_data()['status'] );
		$request->set_header( 'X-Agend-Loop-User', '11' );
		$refused = agend_loop_require_page_member( null, array(), $request );
		self::assertSame( 'loop_member_changed', $refused->get_error_code() );
		$request->set_header( 'X-Agend-Loop-User', '12' );
		self::assertNull( agend_loop_require_page_member( null, array(), $request ) );
		self::assertStringContainsString( 'data-user="12"', agend_loop_member_attributes() );

		self::assertNull( agend_loop_require_page_member( null, array(), new \WP_REST_Request( 'GET', '/agend-loop/v1/channels' ) ) );
		self::assertNull( agend_loop_require_page_member( null, array(), new \WP_REST_Request( 'POST', '/wp/v2/posts' ) ) );
	}

	#[Test]
	public function a_directory_link_preserves_its_named_route_and_uses_the_selected_listings_consent(): void {
		$named = array(
			'account' => array( 'slug' => 'organisation' ),
			'listing' => array( 'slug' => 'sample-member', 'directory' => array( 'path' => 'community-practice', 'is_default' => false ) ),
			'show_badges' => true,
		);
		$default = $named;
		$default['listing']['directory'] = array( 'path' => 'directory', 'is_default' => true );
		$default['show_badges'] = false;
		$unsafe = $default;
		$unsafe['listing']['slug'] = '../another-listing';
		$origin = 'https://directory.example.test';
		$page = array( 'status' => 200, 'body' => '', 'headers' => array( 'content-type' => 'text/html' ) );
		Agend_Test_WP::$canned_responses = array( $page, $page );

		self::assertSame(
			array( 'path' => '/organisation/community-practice/listing/sample-member', 'show_badges' => true ),
			agend_loop_profile_listing( array( $unsafe, $named ), $origin )
		);
		self::assertSame(
			array( 'path' => '/organisation/directory/listing/sample-member', 'show_badges' => false ),
			agend_loop_profile_listing( array( $named, $default ), $origin )
		);
		self::assertNull( agend_loop_profile_listing( array( $unsafe ), $origin ) );
		self::assertCount( 2, Agend_Test_WP::$requests );
	}

	#[Test]
	public function an_unavailable_default_and_named_listing_fall_back_to_the_first_working_listing(): void {
		$named = array(
			'account' => array( 'slug' => 'organisation' ),
			'listing' => array( 'slug' => 'sample-member', 'directory' => array( 'path' => 'community-practice', 'is_default' => false ) ),
			'show_badges' => true,
		);
		$default = $named;
		$default['listing']['directory'] = array( 'path' => 'directory', 'is_default' => true );
		$available = $named;
		$available['listing']['directory']['path'] = 'practitioners';
		$available['show_badges'] = false;
		$origin = 'https://directory.example.test';
		$unavailable = array( 'status' => 404, 'body' => '', 'headers' => array( 'content-type' => 'text/html' ) );
		$page = array( 'status' => 200, 'body' => '', 'headers' => array( 'content-type' => 'text/html' ) );
		Agend_Test_WP::$canned_responses = array( $unavailable, $unavailable, $page );
		Agend_Test_WP::$request_observer = static function () {
			usleep( 10000 );
		};

		self::assertSame(
			array( 'path' => '/organisation/practitioners/listing/sample-member', 'show_badges' => false ),
			agend_loop_profile_listing( array( $named, $default, $named, $default, $available ), $origin )
		);
		$requests = Agend_Test_WP::$requests;
		self::assertSame(
			array(
				$origin . '/organisation/directory/listing/sample-member',
				$origin . '/organisation/community-practice/listing/sample-member',
				$origin . '/organisation/practitioners/listing/sample-member',
			),
			array_column( $requests, 'url' )
		);
		self::assertLessThanOrEqual( 3, $requests[0]['timeout'] );
		self::assertLessThan( $requests[0]['timeout'], $requests[1]['timeout'] );
		self::assertLessThan( $requests[1]['timeout'], $requests[2]['timeout'] );
	}

	#[Test]
	public function the_profile_data_api_uses_the_viewer_token_only_for_private_reads(): void {
		$connection = array( 'url' => 'https://data.example.test', 'key' => 'sb_publishable_fixture' );
		Agend_Test_WP::$canned_responses = array(
			array( 'status' => 200, 'body' => '[{"author_id":"member"}]' ),
			array( 'status' => 200, 'body' => '[{"badge_name":"Sample badge"}]' ),
			array( 'status' => 403, 'body' => '[{"badge_name":"Private badge"}]' ),
			array( 'status' => 200, 'body' => '{"error":"Unexpected response"}' ),
		);

		self::assertSame( array( array( 'author_id' => 'member' ) ), agend_loop_profile_rows( $connection, 'messages', array( 'select' => 'author_id' ), 'viewer-token' ) );
		self::assertSame( 'Bearer viewer-token', Agend_Test_WP::$requests[0]['headers']['Authorization'] );
		self::assertSame( array( array( 'badge_name' => 'Sample badge' ) ), agend_loop_profile_rows( $connection, 'user_badges', array( 'select' => 'badge_name' ) ) );
		self::assertArrayNotHasKey( 'Authorization', Agend_Test_WP::$requests[1]['headers'] );
		self::assertSame( 'sb_publishable_fixture', Agend_Test_WP::$requests[1]['headers']['apikey'] );
		self::assertSame( array(), agend_loop_profile_rows( $connection, 'user_badges', array() ) );
		self::assertSame( array(), agend_loop_profile_rows( $connection, 'user_badges', array() ) );
	}

	#[Test]
	public function a_missing_or_reassigned_message_author_does_not_trigger_public_lookups(): void {
		$request = new \WP_REST_Request( 'POST' );
		$request->set_body( '{"message":"guessed-author","author_id":"' . self::AUTHOR . '"}' );
		$empty = array( 'badges' => array(), 'directoryUrl' => null );
		self::assertSame( $empty, agend_loop_conversation_profile( $request ) );
		self::assertSame( array(), Agend_Test_WP::$requests );

		$this->queue_rows( array() );
		self::assertSame( $empty, agend_loop_profile_enrichment( $this->committee_session(), self::MESSAGE ) );
		self::assertCount( 1, Agend_Test_WP::$requests );
		$message_url = rawurldecode( Agend_Test_WP::$requests[0]['url'] );
		self::assertStringContainsString( '&id=eq.' . self::MESSAGE, $message_url );
		self::assertStringContainsString( '&channel_id=eq.' . self::CHANNEL, $message_url );
		self::assertStringContainsString( '&channel.account_id=eq.' . self::ACCOUNT, $message_url );
		self::assertStringContainsString( '&is_deleted=eq.false', $message_url );
		self::assertStringContainsString( "&author.and=(display_name.match.[^[:space:]\u{FEFF}],display_name.not.match.[^[:space:]<>@]+@[^[:space:]<>@]+)", $message_url );

		$this->queue_rows( array( array( 'author_id' => self::AUTHOR ) ), array() );
		self::assertSame( $empty, agend_loop_profile_enrichment( $this->committee_session(), self::MESSAGE ) );
		self::assertCount( 3, Agend_Test_WP::$requests );
		self::assertStringContainsString( '&user_id=eq.' . self::AUTHOR, rawurldecode( Agend_Test_WP::$requests[2]['url'] ) );
	}

	#[Test]
	public function a_named_public_listing_controls_badges_and_uses_the_organisations_courses(): void {
		update_option( 'agend_apps_root_url_for_tests', 'https://api.agend.info' );
		$messages = array( array( 'author_id' => self::AUTHOR ) );
		$memberships = array( array( 'user_id' => self::AUTHOR ) );
		$listing = array(
			'account' => array( 'slug' => 'organisation' ),
			'listing' => array( 'slug' => 'sample-member', 'directory' => array( 'path' => 'community-practice', 'is_default' => false ) ),
			'show_badges' => false,
		);
		$directory_url = 'https://directory.agend.info/organisation/community-practice/listing/sample-member';
		$page = array( 'status' => 200, 'body' => '', 'headers' => array( 'content-type' => 'text/html; charset=utf-8' ) );

		$this->queue_rows( $messages, $memberships, array() );
		self::assertSame( array( 'badges' => array(), 'directoryUrl' => null ), agend_loop_profile_enrichment( $this->committee_session(), self::MESSAGE ) );
		$listing_query = rawurldecode( Agend_Test_WP::$requests[2]['url'] );
		self::assertStringContainsString( 'listing:directory_scoped_public_listings!inner', $listing_query );
		self::assertStringContainsString( '&account_id=eq.' . self::ACCOUNT, $listing_query );
		self::assertStringContainsString( '&user_id=eq.' . self::AUTHOR, $listing_query );
		self::assertStringContainsString( '&listing.listed=eq.true', $listing_query );
		self::assertStringContainsString( '&listing.directory.visibility=eq.public', $listing_query );

		$this->queue_rows( $messages, $memberships, array( $listing ) );
		Agend_Test_WP::$canned_responses[] = $page;
		self::assertSame( array( 'badges' => array(), 'directoryUrl' => $directory_url ), agend_loop_profile_enrichment( $this->committee_session(), self::MESSAGE ) );
		self::assertCount( 7, Agend_Test_WP::$requests );
		self::assertSame( 'HEAD', Agend_Test_WP::$requests[6]['method'] );
		self::assertSame( $directory_url, Agend_Test_WP::$requests[6]['url'] );
		self::assertSame( array( 'Accept' => 'text/html', 'Cache-Control' => 'no-cache' ), Agend_Test_WP::$requests[6]['headers'] );

		$listing['show_badges'] = true;
		$this->queue_rows( $messages, $memberships, array( $listing ) );
		Agend_Test_WP::$canned_responses[] = $page;
		$this->queue_rows( array( array( 'badge_name' => 'Sample badge' ) ) );
		self::assertSame( array( 'badges' => array( 'Sample badge' ), 'directoryUrl' => $directory_url ), agend_loop_profile_enrichment( $this->committee_session(), self::MESSAGE ) );
		$badge_query = rawurldecode( Agend_Test_WP::$requests[11]['url'] );
		self::assertStringContainsString( '&user_id=eq.' . self::AUTHOR, $badge_query );
		self::assertStringContainsString( '&is_public=eq.true', $badge_query );
		self::assertStringContainsString( '&course.owner_account_id=eq.' . self::ACCOUNT, $badge_query );

		$this->queue_rows( $messages, $memberships, array( $listing ) );
		$disabled_page = $page;
		$disabled_page['status'] = 404;
		Agend_Test_WP::$canned_responses[] = $disabled_page;
		self::assertSame( array( 'badges' => array(), 'directoryUrl' => null ), agend_loop_profile_enrichment( $this->committee_session(), self::MESSAGE ) );
		self::assertCount( 16, Agend_Test_WP::$requests );
	}

	#[Test]
	public function an_unreachable_or_redirecting_directory_page_fails_closed_without_retry(): void {
		$origin = 'https://directory.example.test';
		$path = '/organisation/directory/listing/sample-member';
		Agend_Test_WP::$canned_responses = array(
			array( 'error' => new \WP_Error( 'http_request_failed', 'Timeout' ) ),
			array( 'status' => 302, 'body' => '', 'headers' => array( 'content-type' => 'text/html' ) ),
			array( 'status' => 200, 'body' => '', 'headers' => array( 'content-type' => 'application/json' ) ),
		);
		Agend_Test_WP::$request_observer = static function ( $url, $args ) {
			self::assertSame( 0, $args['redirection'] );
			self::assertSame( 3, $args['timeout'] );
		};
		self::assertFalse( agend_loop_profile_directory_reachable( $origin, $path, 3 ) );
		self::assertFalse( agend_loop_profile_directory_reachable( $origin, $path, 3 ) );
		self::assertFalse( agend_loop_profile_directory_reachable( $origin, $path, 3 ) );
		self::assertCount( 3, Agend_Test_WP::$requests );
	}
}
