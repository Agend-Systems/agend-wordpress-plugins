<?php
/** @package Agend\Tests */

declare( strict_types=1 );

namespace Agend\Tests\AppsCore;

use Agend\Tests\TestCase;
use Agend_Test_WP;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/fixtures/resources-fixtures.php';

final class SurveyPlacementTest extends TestCase {
	private const ID = '09600000-0000-4000-8000-000000000001';

	protected function setUp(): void {
		parent::setUp();
		agend_res_test_reset();
		require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/api/surveys.php';
		require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/render/survey.php';
		agend_res_test_know( array( 'crm.surveys.read' ) );
		update_option( 'agend_apps_portal_url', 'https://members.example.test' );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wp']->query_vars['rest_route'], $GLOBALS['agend_survey_test_preview'] );
		parent::tearDown();
	}

	private function publication( string $id = self::ID ): array {
		return array( 'id' => $id, 'title' => 'Member "feedback"', 'appearances' => array( 'website', 'conference' ) );
	}

	#[Test]
	public function should_list_every_page_of_surveys_for_an_editor_without_forwarding_a_member_session(): void {
		$GLOBALS['wp'] = (object) array( 'query_vars' => array( 'rest_route' => '/agend-apps/v1/surfaces/survey/schema' ) );
		Agend_Test_WP::set_filter( 'agend_apps_bearer_token', 'test-member' );
		$second = '09600000-0000-4000-8000-000000000002';
		foreach ( array( self::ID, $second ) as $id ) {
			Agend_Test_WP::queue_response( 200, array( 'data' => array( $this->publication( $id ) ), 'meta' => array( 'pagination' => array( 'total_pages' => 2 ) ) ) );
		}
		$options = agend_apps_survey_options();
		self::assertArrayHasKey( self::ID, $options );
		self::assertArrayHasKey( $second, $options );
		self::assertCount( 2, Agend_Test_WP::$requests );
		self::assertStringContainsString( 'page=2', Agend_Test_WP::$requests[1]['url'] );
		self::assertArrayNotHasKey( 'Authorization', Agend_Test_WP::$requests[0]['headers'] );
	}

	#[Test]
	public function should_withhold_the_picker_without_editor_capability(): void {
		$GLOBALS['agend_test_current_user_can']['edit_posts'] = false;
		self::assertSame( array( '' ), array_keys( agend_apps_survey_options() ) );
		self::assertSame( array(), Agend_Test_WP::$requests );
	}

	#[Test]
	public function should_use_the_configured_portal_for_both_links_after_confirmation_by_the_bound_site_key(): void {
		Agend_Test_WP::queue_response( 200, array( 'data' => array( $this->publication() ) ) );
		$html = agend_apps_records_render_survey( array( 'survey_id' => self::ID, 'appearance' => 'conference' ) );
		self::assertStringContainsString( 'https://members.example.test/embed/surveys/' . self::ID . '?appearance=conference', $html );
		self::assertStringContainsString( 'https://members.example.test/s/' . self::ID . '?appearance=conference', $html );
		self::assertStringContainsString( 'Member &quot;feedback&quot;', $html );
		self::assertStringContainsString( 'id=' . self::ID, Agend_Test_WP::$requests[0]['url'] );
		self::assertSame( $html, agend_apps_records_render_survey( array( 'survey_id' => self::ID, 'appearance' => 'conference' ) ) );
		self::assertCount( 1, Agend_Test_WP::$requests );
	}

	#[Test]
	public function should_omit_the_frame_and_fallback_link_for_foreign_closed_and_missing_surveys(): void {
		foreach ( array( array( $this->publication( '09600000-0000-4000-8000-000000000099' ) ), array() ) as $rows ) {
			Agend_Test_WP::queue_response( 200, array( 'data' => $rows ) );
			self::assertSame( '', agend_apps_records_render_survey( array( 'survey_id' => self::ID ) ) );
		}
		self::assertSame( '', agend_apps_records_render_survey( array( 'survey_id' => 'https://foreign.invalid/' ) ) );
		self::assertCount( 2, Agend_Test_WP::$requests );
	}

	#[Test]
	public function should_keep_the_wordpress_preview_free_of_live_links_and_iframes(): void {
		$GLOBALS['agend_survey_test_preview'] = true;
		$html = agend_apps_records_render_survey( array( 'survey_id' => self::ID ) );
		self::assertStringContainsString( 'Survey preview', $html );
		self::assertStringContainsString( 'Website appearance', $html );
		self::assertStringNotContainsString( '<iframe', $html );
		self::assertStringNotContainsString( 'href=', $html );
		self::assertSame( array(), Agend_Test_WP::$requests );
	}
}
