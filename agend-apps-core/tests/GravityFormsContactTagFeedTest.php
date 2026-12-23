<?php
/** @package Agend\Tests */
declare( strict_types=1 );

namespace Agend\Tests\Core;

use Agend\Tests\TestCase;
use Agend_Test_WP;
use Agend_Apps_Contact_Tag_Feed;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class GravityFormsContactTagFeedTest extends TestCase {
	private Agend_Apps_Contact_Tag_Feed $addon;
	private array $entry = array( 'id' => 23, 'form_id' => 4, 'created_by' => 99, '1' => 'yes' );
	private array $form = array( 'id' => 4 );

	protected function setUp(): void {
		parent::setUp();
		define( 'AGEND_APPS_CORE_VERSION', '1.107.0' );
		define( 'AGEND_APPS_CORE_DIR', AGEND_TESTS_ROOT . '/agend-apps-core/' );
		require_once __DIR__ . '/fixtures/gravity-forms-stubs.php';
		require_once AGEND_APPS_CORE_DIR . 'includes/identity.php';
		require_once AGEND_APPS_CORE_DIR . 'includes/integrations/gravity-forms/class-agend-apps-contact-tag-feed.php';
		// As in CrmEntitlementTypesWrapperTest, use the genuine wrapper source
		// without redeclaring the unrelated wrappers doubled by the bootstrap.
		$source = file_get_contents( AGEND_APPS_CORE_DIR . 'includes/api/crm.php' );
		foreach ( array( 'agend_apps_crm_get_contact_with_site_key', 'agend_apps_crm_update_contact_tags_with_site_key' ) as $function ) {
			preg_match( '/^function ' . $function . '\(.*?^}/ms', $source, $match );
			eval( $match[0] );
		}
		$this->addon = new Agend_Apps_Contact_Tag_Feed();
		$this->addon->init();
		$this->addon->feeds = array( $this->feed() );
		$GLOBALS['agend_test_current_user_id'] = 7;
		update_user_meta( 7, AGEND_APPS_CONTACT_ID_META, 'linked-contact' );
		Agend_Test_WP::set_filter( 'agend_apps_bearer_token', static function () { throw new \RuntimeException( 'A site-key request must not resolve a member token.' ); } );
	}

	private function feed( string $tag = 'Course Eligible' ): array {
		return array( 'id' => 10, 'is_active' => true, 'addon_slug' => 'agend-contact-tag', 'meta' => array( 'tag' => $tag ) );
	}

	private function submit(): array {
		return $this->addon->maybe_process_feed( $this->entry, $this->form );
	}

	private function queueContact( array $tags ): void {
		Agend_Test_WP::queue_response( 200, array( 'data' => array( 'id' => 'linked-contact', 'tags' => $tags ) ) );
	}

	#[Test]
	public function should_merge_existing_tags_using_only_the_linked_identity_and_saved_feed(): void {
		$this->addon->feeds = array( $this->feed( ' Course Eligible ' ) );
		$_POST = $_REQUEST = array( 'contact_id' => 'attacker', 'tag' => 'Injected', 'organisation' => 'other', 'user_id' => 99 );
		$this->entry['contact_id'] = 'entry-contact';
		$this->queueContact( array( 'Member', 'Other course' ) );
		Agend_Test_WP::queue_response( 200, array( 'data' => array( 'id' => 'linked-contact' ) ) );
		self::assertSame( $this->entry, $this->submit() );
		self::assertCount( 2, Agend_Test_WP::$requests );
		foreach ( Agend_Test_WP::$requests as $request ) {
			self::assertStringEndsWith( '/crm/contacts/linked-contact', $request['url'] );
			self::assertArrayNotHasKey( 'Authorization', $request['headers'] );
			self::assertSame( 'test-api-key', $request['headers']['x-api-key'] );
		}
		$write = Agend_Test_WP::$requests[1];
		self::assertSame( 'PATCH', $write['method'] );
		self::assertSame( array( 'tags' => array( 'Member', 'Other course', ' Course Eligible ' ) ), json_decode( $write['body'], true ) );
		self::assertSame( array(), $this->addon->notes );
	}

	#[Test]
	public function should_not_write_when_the_exact_tag_is_already_present(): void {
		$this->queueContact( array( 'Member', 'Course Eligible' ) );
		$this->submit();
		self::assertCount( 1, Agend_Test_WP::$requests );
	}

	#[Test]
	public function should_process_a_feed_only_when_its_field_condition_is_met(): void {
		$this->addon->feeds[0]['meta'] += array(
			'feed_condition_conditional_logic' => true,
			'feed_condition_conditional_logic_object' => array( 'conditionalLogic' => array( 'logicType' => 'all', 'rules' => array( array( 'fieldId' => '1', 'value' => 'yes' ) ) ) ),
		);
		$this->entry['1'] = 'no';
		self::assertSame( $this->entry, $this->submit() );
		self::assertSame( array(), Agend_Test_WP::$requests );
		$this->entry['1'] = 'yes';
		$this->queueContact( array() );
		Agend_Test_WP::queue_response( 200, array( 'data' => array() ) );
		$this->submit();
		self::assertCount( 2, Agend_Test_WP::$requests );
	}

	#[Test]
	public function should_keep_tags_added_by_an_earlier_feed_on_the_same_form(): void {
		$this->addon->feeds[] = $this->feed( 'Second Course Eligible' );
		$this->queueContact( array( 'Member' ) );
		Agend_Test_WP::queue_response( 200, array( 'data' => array() ) );
		$this->queueContact( array( 'Member', 'Course Eligible' ) );
		Agend_Test_WP::queue_response( 200, array( 'data' => array() ) );
		$this->submit();
		self::assertCount( 4, Agend_Test_WP::$requests );
		self::assertSame( array( 'tags' => array( 'Member', 'Course Eligible', 'Second Course Eligible' ) ), json_decode( Agend_Test_WP::$requests[3]['body'], true ) );
	}

	#[Test]
	public function should_keep_the_entry_and_confirmation_when_no_contact_is_linked(): void {
		delete_user_meta( 7, AGEND_APPS_CONTACT_ID_META );
		self::assertSame( $this->entry, $this->submit() );
		self::assertSame( array( array( 23, 'no Agend contact is linked' ) ), $this->addon->notes );
		self::assertSame( 'Thank you', $this->addon->confirmation( 'Thank you', $this->form, $this->entry, false ) );
		self::assertSame( array(), Agend_Test_WP::$requests );
	}

	#[Test]
	public function should_keep_a_failed_entry_and_show_a_safe_reason_and_member_message(): void {
		$this->queueContact( array( 'Member' ) );
		Agend_Test_WP::queue_response( 403, array( 'error' => array( 'message' => 'x-api-key test-api-key Bearer secret-token' ) ) );
		self::assertSame( $this->entry, $this->submit() );
		self::assertSame( array( array( 23, 'Agend contact tag: contact update failed (gateway HTTP 403).' ) ), $this->addon->notes );
		foreach ( array( false, true ) as $ajax ) {
			$confirmation = $this->addon->confirmation( 'Thank you', $this->form, $this->entry, $ajax );
			self::assertStringContainsString( 'eligibility could not be recorded yet', $confirmation );
			self::assertStringContainsString( 'contact the association', $confirmation );
			self::assertStringNotContainsString( 'test-api-key', $confirmation );
		}
		self::assertIsString( $this->addon->confirmation( array( 'redirect' => 'https://example.test/' ), $this->form, $this->entry, true ) );
	}

	#[Test]
	public function should_not_write_after_a_failed_or_malformed_read(): void {
		Agend_Test_WP::queue_transport_error( 'http_request_failed', 'Could not connect with test-api-key and Bearer secret-token' );
		$this->submit();
		self::assertCount( 1, Agend_Test_WP::$requests );
		self::assertSame( 'Agend contact tag: contact read failed: the gateway could not be reached.', $this->addon->notes[0][1] );
		Agend_Test_WP::queue_response( 200, array( 'data' => array( 'id' => 'linked-contact' ) ) );
		$this->submit();
		self::assertCount( 2, Agend_Test_WP::$requests );
		self::assertStringContainsString( 'invalid tag list', $this->addon->notes[1][1] );
	}

	#[Test]
	public function should_use_the_builtin_login_gate_and_refuse_signed_out_writes(): void {
		$GLOBALS['agend_test_current_user_id'] = 0;
		$form = $this->addon->require_sign_in( $this->form );
		self::assertTrue( $form['requireLogin'] );
		self::assertSame( 'Please sign in to complete this form.', $form['requireLoginMessage'] );
		$this->submit();
		self::assertSame( array(), Agend_Test_WP::$requests );
		$this->addon->feeds[0]['is_active'] = false;
		self::assertSame( $this->form, $this->addon->require_sign_in( $this->form ) );
	}

	#[Test]
	public function should_never_queue_or_delay_a_contact_tag_feed(): void {
		self::assertFalse( $this->addon->is_asynchronous( $this->feed(), $this->entry, $this->form ) );
		self::assertFalse( $this->addon->maybe_delay_feed( $this->entry, $this->form ) );
		self::assertTrue( $this->addon->can_duplicate_feed( 10 ) );
	}

	#[Test]
	public function should_render_events_after_gravity_forms_without_moving_other_records(): void {
		require_once AGEND_APPS_CORE_DIR . 'includes/records/ssr-detail.php';
		Agend_Test_WP::$query_vars['event'] = 'course-day';
		agend_apps_records_ssr_maybe_render_detail();
		$index = array_search( 'agend_apps_records_ssr_render_detail', Agend_Test_WP::$actions['wp'], true );
		self::assertNotFalse( $index );
		self::assertGreaterThan( 9, Agend_Test_WP::$action_priorities['wp'][ $index ] );
		$early = array_search( 'agend_apps_records_ssr_maybe_render_detail', Agend_Test_WP::$actions['wp'], true );
		self::assertSame( 5, Agend_Test_WP::$action_priorities['wp'][ $early ] );
		// Other record routes enter the existing renderer immediately.
		Agend_Test_WP::$query_vars = array( 'course' => 'other-course' );
		$GLOBALS['agend_test_is_admin'] = true;
		$count = count( Agend_Test_WP::$actions['wp'] );
		agend_apps_records_ssr_maybe_render_detail();
		self::assertCount( $count, Agend_Test_WP::$actions['wp'] );
	}
}
