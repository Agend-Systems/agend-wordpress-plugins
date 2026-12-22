<?php
declare( strict_types=1 );

namespace Agend\Tests\Loop;

use Agend\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

require_once AGEND_TESTS_ROOT . '/agend-loop-conversations/agend-loop-conversations.php';

final class AttachmentTest extends TestCase {
	private const ATTACHMENT = 'b8adfd39-327c-43c7-8e7a-5d59c14654e3';
	private const MESSAGE = 'e9565832-c282-4b84-a850-9a2b3f52801c';
	private const REQUEST = '9ad50218-8bbd-4b50-8d10-c0e0c12d1706';

	#[Test]
	public function an_attachment_only_private_message_forwards_the_staged_ids(): void {
		$route = agend_loop_dm_route( 'start', array(
			'message' => self::MESSAGE,
			'requestId' => self::REQUEST,
			'content' => '',
			'attachments' => array( self::ATTACHMENT ),
		) );
		self::assertSame( array(
			'content' => '',
			'request_id' => self::REQUEST,
			'attachments' => array( self::ATTACHMENT ),
			'message_id' => self::MESSAGE,
		), $route[2]['body'] );
	}

	#[Test]
	public function attachment_references_are_an_ordered_list_of_distinct_uuids(): void {
		self::assertTrue( agend_loop_attachment_ids( array() ) );
		self::assertTrue( agend_loop_attachment_ids( array( self::ATTACHMENT ) ) );
		self::assertFalse( agend_loop_attachment_ids( array( 'file' => self::ATTACHMENT ) ) );
		self::assertFalse( agend_loop_attachment_ids( array( self::ATTACHMENT, strtoupper( self::ATTACHMENT ) ) ) );
		self::assertFalse( agend_loop_attachment_ids( array( 'https://example.invalid/private.pdf' ) ) );
	}
}
