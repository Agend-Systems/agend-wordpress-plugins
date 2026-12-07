<?php
declare( strict_types=1 );

namespace Agend\Tests\Loop;

use Agend\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/class-agend-apps-api.php';
require_once AGEND_TESTS_ROOT . '/agend-loop-conversations/agend-loop-conversations.php';

final class ConversationTest extends TestCase {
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
}
