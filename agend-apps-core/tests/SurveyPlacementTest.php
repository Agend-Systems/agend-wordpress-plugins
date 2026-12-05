<?php
/** @package Agend\Tests */

declare( strict_types=1 );

namespace Agend\Tests\AppsCore;

use Agend\Tests\TestCase;
use Agend_Test_WP;
use PHPUnit\Framework\Attributes\DataProvider;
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
		unset( $GLOBALS['wp']->query_vars['rest_route'], $GLOBALS['agend_survey_test_preview'], $GLOBALS['agend_test_home_url'] );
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
	public function should_use_the_sites_canonical_origin_for_every_page_and_isolate_cached_permissions_between_sites(): void {
		$first  = 'abcdef00-0000-4000-8000-000000000001';
		$second = 'abcdef00-0000-4000-8000-000000000002';
		$GLOBALS['wp'] = (object) array( 'query_vars' => array( 'rest_route' => '/agend-apps/v1/surfaces/survey/schema' ) );
		$GLOBALS['agend_test_home_url'] = 'https://FIRST.example.test:443/chapters/local';
		Agend_Test_WP::queue_response( 200, array( 'data' => array( $this->publication( $first ) ) ) );
		self::assertSame( array( '', $first ), array_keys( agend_apps_survey_options() ) );
		Agend_Test_WP::queue_response( 200, array( 'data' => array( $this->publication( $first ) ) ) );
		unset( $GLOBALS['wp']->query_vars['rest_route'] );
		$html = agend_apps_records_render_survey( array( 'survey_id' => strtoupper( $first ) ) );
		self::assertStringContainsString( '/s/' . $first . '?', $html );
		self::assertSame( $html, agend_apps_records_render_survey( array( 'survey_id' => $first ) ) );

		$GLOBALS['agend_test_home_url'] = 'https://second.example.test:8443/news';
		$GLOBALS['wp']->query_vars['rest_route'] = '/agend-apps/v1/surfaces/survey/schema';
		Agend_Test_WP::queue_response( 200, array( 'data' => array( $this->publication( $second ) ) ) );
		self::assertSame( array( '', $second ), array_keys( agend_apps_survey_options() ) );
		unset( $GLOBALS['wp']->query_vars['rest_route'] );
		Agend_Test_WP::queue_response( 200, array( 'data' => array() ) );
		self::assertSame( '', agend_apps_records_render_survey( array( 'survey_id' => $first ) ) );

		$origins = array();
		foreach ( Agend_Test_WP::$requests as $request ) {
			parse_str( wp_parse_url( $request['url'], PHP_URL_QUERY ), $query );
			$origins[] = $query['origin'];
			if ( isset( $query['id'] ) ) {
				self::assertSame( $first, $query['id'] );
			}
		}
		self::assertSame( array( 'https://first.example.test', 'https://first.example.test', 'https://second.example.test:8443', 'https://second.example.test:8443' ), $origins );
	}

	#[Test]
	public function should_withhold_discovery_and_placements_for_an_invalid_site_origin(): void {
		foreach ( array( 'http://example.test', 'https://bad_host.test', 'https://user:pass@example.test', 'https://example.test:0', 'https://example.test./', 'https://example.test?profile=1' ) as $home ) {
			$GLOBALS['agend_test_home_url'] = $home;
			self::assertSame( '', agend_apps_survey_site_origin() );
			self::assertTrue( is_wp_error( agend_apps_survey_page( array( 'origin' => 'https://spoof.test' ) ) ) );
			self::assertSame( '', agend_apps_records_render_survey( array( 'survey_id' => self::ID ) ) );
		}
		self::assertSame( array(), Agend_Test_WP::$requests );
	}

	private function cache_keys(): array {
		$key = 'agend_survey_' . hash( 'sha256', implode( '|', array( \Agend_Apps_Settings::get_root_url(), \Agend_Apps_Settings::get_api_key(), agend_apps_survey_site_origin(), self::ID ) ) );
		return array( $key, $key . '_checked' );
	}

	public static function temporary_failures(): array {
		return array( 'transport' => array( 0 ), 'timeout' => array( 408 ), 'local rate limit' => array( -1 ), 'gateway rate limit' => array( 429 ), 'gateway outage' => array( 503 ), 'non-JSON proxy error' => array( 502 ) );
	}

	#[Test]
	#[DataProvider( 'temporary_failures' )]
	public function should_keep_both_links_only_until_the_last_confirmation_expires_when_discovery_is_temporarily_unavailable( int $status ): void {
		list( $last_good, $checked ) = $this->cache_keys();
		Agend_Test_WP::queue_response( 200, array( 'data' => array( $this->publication() ) ) );
		$html = agend_apps_survey_shortcode( array( 'id' => self::ID ) );
		self::assertStringContainsString( '/embed/surveys/' . self::ID . '?appearance=website', $html );
		self::assertStringContainsString( '/s/' . self::ID . '?appearance=website', $html );
		self::assertSame( 600, Agend_Test_WP::$transient_ttls[ $last_good ] );
		self::assertSame( 60, Agend_Test_WP::$transient_ttls[ $checked ] );

		delete_transient( $checked );
		Agend_Test_WP::$transient_ttls[ $last_good ] = 25;
		if ( 0 === $status ) {
			Agend_Test_WP::queue_transport_error( 'http_request_failed', 'Connection timed out' );
		} elseif ( -1 === $status ) {
			set_transient( 'agend_apps_rate_limit_remaining', 0, 15 );
		} else {
			Agend_Test_WP::queue_response( $status, 502 === $status ? '<p>Bad gateway</p>' : array( 'error' => array( 'message' => 'Temporarily unavailable' ) ) );
		}

		self::assertSame( $html, agend_apps_survey_shortcode( array( 'id' => self::ID ) ) );
		self::assertSame( 25, Agend_Test_WP::$transient_ttls[ $last_good ] );
		self::assertSame( 15, Agend_Test_WP::$transient_ttls[ $checked ] );
		delete_transient( $last_good );
		self::assertSame( '', agend_apps_survey_shortcode( array( 'id' => self::ID ) ) );
		self::assertCount( -1 === $status ? 1 : 2, Agend_Test_WP::$requests );
	}

	public static function definitive_misses(): array {
		return array( 'withdrawn or foreign' => array( 200 ), 'invalid key' => array( 401 ), 'revoked scope' => array( 403 ), 'missing' => array( 404 ), 'gone' => array( 410 ) );
	}

	#[Test]
	#[DataProvider( 'definitive_misses' )]
	public function should_forget_an_old_confirmation_and_cache_a_miss_when_the_survey_is_no_longer_available( int $status ): void {
		list( $last_good, $checked ) = $this->cache_keys();
		Agend_Test_WP::queue_response( 200, array( 'data' => array( $this->publication() ) ) );
		self::assertSame( $this->publication(), agend_apps_survey_publication( self::ID ) );
		delete_transient( $checked );
		Agend_Test_WP::queue_response( $status, 403 === $status ? '<p>Forbidden</p>' : array( 'data' => array() ) );
		self::assertNull( agend_apps_survey_publication( self::ID ) );
		self::assertFalse( get_transient( $last_good ) );
		self::assertSame( 60, Agend_Test_WP::$transient_ttls[ $checked ] );
		self::assertNull( agend_apps_survey_publication( self::ID ) );
		self::assertCount( 2, Agend_Test_WP::$requests );
		delete_transient( $checked );
		Agend_Test_WP::queue_transport_error( 'http_request_failed', 'Connection timed out' );
		self::assertNull( agend_apps_survey_publication( self::ID ) );
	}

	#[Test]
	public function should_show_the_site_address_error_when_an_editor_opens_the_picker_on_an_http_site(): void {
		$GLOBALS['wp'] = (object) array( 'query_vars' => array( 'rest_route' => '/agend-apps/v1/surfaces/survey/schema' ) );
		$GLOBALS['agend_test_home_url'] = 'http://example.test';
		self::assertSame( 'Set a valid HTTPS site address before publishing surveys.', agend_apps_survey_options()[''] );
		self::assertSame( array(), Agend_Test_WP::$requests );
	}

	#[Test]
	public function should_show_the_publication_state_without_live_links_when_previewing(): void {
		$GLOBALS['agend_survey_test_preview'] = true;
		self::assertStringContainsString( 'Choose a published survey', agend_apps_records_render_survey( array() ) );
		self::assertCount( 0, Agend_Test_WP::$requests );
		Agend_Test_WP::queue_response( 200, array( 'data' => array() ) );
		self::assertStringContainsString( 'unavailable on this website', agend_apps_records_render_survey( array( 'survey_id' => self::ID ) ) );

		delete_transient( $this->cache_keys()[1] );
		Agend_Test_WP::queue_response( 200, array( 'data' => array( $this->publication() ) ) );
		$html = agend_apps_survey_shortcode( array( 'id' => self::ID ) );
		self::assertStringContainsString( 'Survey preview', $html );
		self::assertStringContainsString( 'Website appearance', $html );
		self::assertStringNotContainsString( '<iframe', $html );
		self::assertStringNotContainsString( 'href=', $html );

		agend_res_test_know( array( 'crm.contacts.read' ) );
		self::assertStringContainsString( 'Survey (disabled)', agend_apps_records_render_survey( array( 'survey_id' => self::ID ) ) );
		unset( $GLOBALS['agend_survey_test_preview'] );
		self::assertSame( '', agend_apps_survey_shortcode( array( 'id' => self::ID ) ) );
		self::assertCount( 2, Agend_Test_WP::$requests );
	}

	#[Test]
	public function should_accept_only_supported_shortcode_appearances_and_derive_the_block_attributes_from_the_schema(): void {
		self::assertSame( array(
			'survey_id'  => array( 'type' => 'string', 'default' => '' ),
			'appearance' => array( 'type' => 'string', 'default' => 'website' ),
		), agend_apps_records_block_attributes( agend_apps_records_surface_schema( 'survey' ) ) );
		self::assertSame( '', agend_apps_survey_shortcode( array( 'id' => self::ID, 'appearance' => 'Conference' ) ) );
		self::assertSame( '', agend_apps_survey_shortcode( array( 'id' => self::ID, 'appearance' => 'other' ) ) );
		self::assertCount( 0, Agend_Test_WP::$requests );
		Agend_Test_WP::queue_response( 200, array( 'data' => array( $this->publication() ) ) );
		self::assertStringContainsString( '?appearance=conference', agend_apps_survey_shortcode( array( 'id' => self::ID, 'appearance' => 'conference' ) ) );
	}
}
