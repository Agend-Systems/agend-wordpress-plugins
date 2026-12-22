<?php
declare( strict_types=1 );

namespace Agend\Tests\Loop;

use Agend\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

require_once AGEND_TESTS_ROOT . '/agend-loop-conversations/agend-loop-conversations.php';

final class DirectMessagesTest extends TestCase {
	private const MESSAGE = 'e9565832-c282-4b84-a850-9a2b3f52801c';
	private const REQUEST = '9ad50218-8bbd-4b50-8d10-c0e0c12d1706';

	#[Test]
	public function an_inbox_page_passes_both_cursor_values_to_the_gateway(): void {
		$cursor = array(
			'beforeMessageAt' => '2026-12-07T01:00:00.123456+00:00',
			'beforeConversationId' => self::MESSAGE,
		);
		self::assertSame( array( 'GET', '/loop/me/dms', array( 'query' => $cursor ) ),
			agend_loop_dm_route( 'inbox', $cursor ) );
		self::assertInstanceOf( \WP_Error::class,
			agend_loop_dm_route( 'inbox', array( 'beforeConversationId' => self::MESSAGE ) ) );
	}

	#[Test]
	public function a_private_link_round_trips_through_sign_in_only_with_a_valid_conversation(): void {
		self::assertSame( 'https://example.test/?loop_inbox=1&loop_dm=' . self::MESSAGE, agend_loop_dm_url( self::MESSAGE ) );
		self::assertSame( 'https://example.test/?loop_inbox=1', agend_loop_dm_url( 'https://untrusted.example' ) );
	}

	#[Test]
	public function a_first_send_uses_the_visible_message_and_retry_id_from_the_request(): void {
		$route = agend_loop_dm_route( 'start', array(
			'message' => self::MESSAGE,
			'requestId' => self::REQUEST,
			'content' => "  A private\nmessage  ",
			'user_id' => self::REQUEST,
			'account_id' => self::REQUEST,
		) );
		self::assertSame( array( 'POST', '/loop/me/dms', array( 'body' => array(
			'content' => "A private\nmessage",
			'request_id' => self::REQUEST,
			'message_id' => self::MESSAGE,
		) ) ), $route );
	}

	#[Test]
	public function untrusted_identifiers_do_not_become_gateway_routes(): void {
		foreach ( array( 'send', 'read', 'transcript' ) as $operation ) {
			$result = agend_loop_dm_route( $operation, array( 'conversation' => '../another-path' ) );
			self::assertInstanceOf( \WP_Error::class, $result );
			self::assertSame( 403, $result->get_error_data()['status'] );
		}
	}
}
