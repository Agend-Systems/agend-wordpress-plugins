<?php
/** @package Agend\Tests */

declare( strict_types=1 );

namespace Agend\Tests\Elementor;

use Agend\Tests\TestCase;
use Agend_Elementor_Survey;
use Agend_Test_WP;
use PHPUnit\Framework\Attributes\Test;

require_once AGEND_TESTS_ROOT . '/agend-apps-core/tests/fixtures/resources-fixtures.php';

final class SurveyWidgetTest extends TestCase {
	private const ID = '09600000-0000-4000-8000-000000000001';

	protected function setUp(): void {
		parent::setUp();
		agend_res_test_reset();
		require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/api/surveys.php';
		require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/render/survey.php';
		require_once AGEND_TESTS_ROOT . '/agend-elementor/includes/class-agend-elementor-schema-controls.php';
		require_once AGEND_TESTS_ROOT . '/agend-elementor/includes/widgets/class-agend-elementor-survey.php';
		agend_res_test_know( array( 'crm.surveys.read' ) );
		update_option( 'agend_apps_portal_url', 'https://members.example.test' );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wp']->query_vars['rest_route'] );
		parent::tearDown();
	}

	#[Test]
	public function should_offer_the_site_picker_and_builder_link_to_an_editor_and_render_the_chosen_survey_to_a_visitor(): void {
		$widget = new class( array(), null, array( 'survey_id' => self::ID, 'appearance' => 'conference' ) ) extends Agend_Elementor_Survey {
			public function controls(): array {
				$this->register_controls();
				return array_column( $this->recordings, 'args', 'id' );
			}

			public function html(): string {
				ob_start();
				$this->render();
				return (string) ob_get_clean();
			}
		};
		$GLOBALS['wp'] = (object) array( 'query_vars' => array( 'rest_route' => '/agend-apps/v1/surfaces/survey/schema' ) );
		$response = array( 'data' => array( array( 'id' => self::ID, 'title' => 'Conference review', 'appearances' => array( 'conference' ) ) ) );
		Agend_Test_WP::queue_response( 200, $response );
		$controls = $widget->controls();
		self::assertSame( 'Conference review', $controls['survey_id']['options'][ self::ID ] );
		self::assertSame( 'website', $controls['appearance']['default'] );
		self::assertStringContainsString( 'https://crm.agend.info/home/wdaa/forms/event-surveys', $controls['survey_builder']['raw'] );

		unset( $GLOBALS['wp']->query_vars['rest_route'] );
		Agend_Test_WP::queue_response( 200, $response );
		self::assertStringContainsString( '/embed/surveys/' . self::ID . '?appearance=conference', $widget->html() );
	}
}
