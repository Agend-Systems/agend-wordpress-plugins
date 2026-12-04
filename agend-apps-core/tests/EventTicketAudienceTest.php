<?php
/** @package Agend\Tests */
declare( strict_types=1 );

namespace Agend\Tests\Core;

use Agend_Test_WP;
use Agend\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use WP_Post;

require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/assets.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/palette.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/format.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/ssr-detail.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/fragments.php';

/**
 * A ticket restricted to a group carries `audience: { label, eligible }`. The
 * server-rendered Tickets panel names who it is for, the same for every
 * viewer, and a
 * member's own eligibility never reaches the ticket list shared by visitors
 * without a member token.
 */
final class EventTicketAudienceTest extends TestCase {

	private const SLUG  = 'clinical-skills-day';
	private const LABEL = 'People who have confirmed their eligibility for this course';

	protected function tearDown(): void {
		unset( $GLOBALS['agend_test_current_user_id'] );
		parent::tearDown();
	}

	private function event(): array {
		return array(
			'slug'               => self::SLUG,
			'name'               => 'Clinical Skills Day',
			'timezone'           => 'Australia/Brisbane',
			'start_date'         => '2027-03-13T08:00:00+10:00',
			'end_date'           => '2027-03-13T16:00:00+10:00',
			'viewer_price_group' => 'member',
		);
	}

	private function ticket( string $name, $audience ): array {
		$entry = array( 'ticket' => array( 'name' => $name, 'price' => 120 ) );
		if ( false !== $audience ) {
			$entry['audience'] = $audience;
		}
		return $entry;
	}

	private function render( array $tickets ): string {
		update_option( 'agend_apps_member_auth_mode', 'wordpress' );
		return agend_apps_records_render_events_detail( $this->event(), self::SLUG, new WP_Post( array( 'ID' => 1, 'post_content' => '' ) ), $tickets );
	}

	/**
	 * The server-rendered detail is stored in the shared `posts` object cache,
	 * so its Tickets panel must not differ by viewer or by eligibility.
	 */
	#[Test]
	public function should_show_the_same_label_only_line_to_every_viewer(): void {
		update_option( 'agend_apps_member_auth_mode', 'wordpress' );
		$panels = array();
		foreach ( array( 0, 7 ) as $user_id ) {
			$GLOBALS['agend_test_current_user_id'] = $user_id;
			foreach ( array( false, true, null, 'absent' ) as $eligible ) {
				$audience = array( 'label' => self::LABEL . '.' );
				if ( 'absent' !== $eligible ) {
					$audience['eligible'] = $eligible;
				}
				$panels[] = agend_apps_records_fragment_event_tickets( $this->event(), array( $this->ticket( 'Course Place', $audience ) ) );
			}
		}

		self::assertCount( 1, array_unique( $panels ) );
		self::assertStringContainsString(
			'<p class="agend-ev-audience agend-ev-audience--label"><span class="agend-ev-audience__label">' . self::LABEL . '</span></p>',
			$panels[0]
		);
		self::assertStringNotContainsString( 'eligible', strtolower( str_replace( self::LABEL, '', $panels[0] ) ) );
		self::assertStringNotContainsString( 'Sign in', $panels[0] );
	}

	#[Test]
	public function should_never_print_a_ticket_description_in_the_server_rendered_panel(): void {
		$entry                          = $this->ticket( 'Course Place', array( 'label' => self::LABEL, 'eligible' => false ) );
		$entry['ticket']['description'] = '<img src=x onerror="alert(1)">Complete the form at https://forms.example.test/eligibility';

		$html = $this->render( array( $entry ) );

		self::assertStringNotContainsString( 'onerror', $html );
		self::assertStringNotContainsString( 'Complete the form', $html );
	}

	/**
	 * A `[when eligible]` line splits a description by viewer. The script picks
	 * the part to show from the viewer's own ticket list; the server-rendered
	 * detail, shared between viewers, prints neither part.
	 */
	#[Test]
	public function should_print_neither_part_of_a_split_description_in_the_server_rendered_panel(): void {
		foreach ( array( false, true, null ) as $eligible ) {
			$entry                          = $this->ticket( 'Course Place', array( 'label' => self::LABEL, 'eligible' => $eligible ) );
			$entry['ticket']['description'] = "Complete the form first.\n[when eligible]\nBring your certificate.";

			$html = $this->render( array( $entry ) );

			self::assertStringNotContainsString( 'Complete the form first', $html );
			self::assertStringNotContainsString( 'Bring your certificate', $html );
			self::assertStringNotContainsStringIgnoringCase( '[when eligible]', $html );
		}
	}

	#[Test]
	public function should_add_nothing_to_an_unrestricted_ticket_and_escape_the_label(): void {
		$GLOBALS['agend_test_current_user_id'] = 7;

		$html = $this->render(
			array(
				$this->ticket( 'Observer', false ),
				$this->ticket( 'Fellows Dinner', null ),
				$this->ticket( 'Course Place', array( 'label' => '<b>Fellows</b>', 'eligible' => true ) ),
			)
		);

		self::assertSame( 1, substr_count( $html, 'agend-ev-audience__label' ) );
		self::assertStringContainsString( '&lt;b&gt;Fellows&lt;/b&gt;', $html );
		self::assertStringNotContainsString( '<b>Fellows</b>', $html );
	}

	/** The one place this change could show one person's eligibility to another. */
	#[Test]
	public function should_never_serve_a_members_eligibility_to_a_visitor_without_a_token(): void {
		$source = (string) file_get_contents( AGEND_TESTS_ROOT . '/agend-apps-core/includes/api/events.php' );
		self::assertSame( 1, preg_match( '/^function agend_apps_events_get_tickets\(.*?^}$/ms', $source, $match ) );
		// The bootstrap doubles the wrapper, so the real body runs under another name.
		if ( ! function_exists( 'agend_apps_events_get_tickets_under_test' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged
			eval( str_replace( 'function agend_apps_events_get_tickets(', 'function agend_apps_events_get_tickets_under_test(', $match[0] ) );
		}

		$member    = array( 'success' => true, 'data' => array( $this->ticket( 'Course Place', array( 'label' => self::LABEL, 'eligible' => true ) ) ) );
		$anonymous = array( 'success' => true, 'data' => array( $this->ticket( 'Course Place', array( 'label' => self::LABEL, 'eligible' => null ) ) ) );

		Agend_Test_WP::set_filter( 'agend_apps_bearer_token', 'member-a-token' );
		Agend_Test_WP::queue_response( 200, $member );
		$forMember = \agend_apps_events_get_tickets_under_test( self::SLUG );

		Agend_Test_WP::set_filter( 'agend_apps_bearer_token', '' );
		Agend_Test_WP::queue_response( 200, $anonymous );
		$forVisitor = \agend_apps_events_get_tickets_under_test( self::SLUG );
		$forNextVisitor = \agend_apps_events_get_tickets_under_test( self::SLUG );

		self::assertTrue( $forMember['data'][0]['audience']['eligible'] );
		self::assertNull( $forVisitor['data'][0]['audience']['eligible'] );
		self::assertSame( $forVisitor, $forNextVisitor );
		self::assertCount( 2, Agend_Test_WP::$requests, 'the member read is never served to the visitor' );
		self::assertSame( 'Bearer member-a-token', Agend_Test_WP::$requests[0]['headers']['Authorization'] ?? null );
		self::assertArrayNotHasKey( 'Authorization', Agend_Test_WP::$requests[1]['headers'] );
		$shared = array_filter(
			Agend_Test_WP::$transients,
			static fn( $key ): bool => str_starts_with( (string) $key, 'agend_apps_events_tickets' ),
			ARRAY_FILTER_USE_KEY
		);
		self::assertCount( 1, $shared );
		self::assertNull( current( $shared )['data'][0]['audience']['eligible'], 'the shared copy holds only the tokenless answer' );
	}
}
