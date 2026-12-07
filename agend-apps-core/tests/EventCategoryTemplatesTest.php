<?php
/** @package Agend\Tests */
declare( strict_types=1 );
namespace Agend\Tests\Core;

use Agend\Tests\TestCase;
use Agend_Apps_Records_Pages as Pages;
use Agend_Apps_Templates;
use PHPUnit\Framework\Attributes\Test;
use WP_Post;

require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/settings.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/pages.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/assets.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/palette.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/ssr-detail.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/fragments.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/render/events-catalogue.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/tests/fixtures/enquiry-stubs.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/templates/interface-agend-apps-template-renderer.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/templates/class-agend-apps-templates.php';

final class EventCategoryTemplatesTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Agend_Apps_Templates::reset();
		update_option( 'agend_elementor_event_detail_template', 99 );
		update_option( Pages::EVENT_CATEGORY_TEMPLATES_OPTION, array(
			array( 'category_id' => 'course-a', 'template_id' => 12 ),
			array( 'category_id' => 'course-b', 'template_id' => 34 ),
		) );
	}

	protected function tearDown(): void {
		Agend_Apps_Templates::reset();
		parent::tearDown();
	}

	#[Test]
	public function mapped_events_use_the_first_settings_category_not_event_order(): void {
		self::assertSame( 34, Pages::event_detail_template_id( array( 'categories' => array( array( 'id' => 'course-b' ) ) ) ) );
		self::assertSame( 12, Pages::event_detail_template_id( array( 'categories' => array( array( 'id' => 'course-b' ), array( 'id' => 'course-a' ) ) ) ) );
		self::assertSame( 99, Pages::event_detail_template_id( array( 'categories' => array( array( 'id' => 'other' ) ) ) ) );
		self::assertSame( 99, Pages::event_detail_template_id( array() ) );
	}

	#[Test]
	public function saving_order_and_removing_empty_rows_changes_precedence(): void {
		$rows = Pages::sanitize_event_category_templates( array(
			array( 'category_id' => 'course-a', 'template_id' => '12', 'order' => 2 ),
			array( 'category_id' => 'course-b', 'template_id' => '34', 'order' => 1 ),
			array( 'category_id' => '', 'template_id' => 99 ),
			array( 'category_id' => 'unused', 'template_id' => 0 ),
			array( 'category_id' => array( 'bad' ), 'template_id' => 10 ),
			'bad',
		) );
		self::assertSame( array(
			array( 'category_id' => 'course-b', 'template_id' => 34 ),
			array( 'category_id' => 'course-a', 'template_id' => 12 ),
		), $rows );
		update_option( Pages::EVENT_CATEGORY_TEMPLATES_OPTION, $rows );
		self::assertSame( 34, Pages::event_detail_template_id( array( 'categories' => array( 'course-a', 'course-b' ) ) ) );
		self::assertSame( array(), Pages::sanitize_event_category_templates( 'bad' ) );
	}

	#[Test]
	public function category_only_configuration_enables_event_ssr_and_preserves_other_types(): void {
		update_option( 'agend_elementor_event_detail_template', 0 );
		self::assertTrue( Pages::has_detail_template( 'event' ) );
		self::assertTrue( agend_apps_records_ssr_any_detail_template() );
		self::assertFalse( Pages::has_detail_template( 'course' ) );
		self::assertFalse( Pages::has_detail_template( 'listing' ) );
		self::assertSame( 0, Pages::event_detail_template_id( array() ) );
		self::assertSame( 0, Pages::detail_template_id( 'course' ) );
	}

	#[Test]
	public function the_event_content_path_uses_the_resolved_template_and_keeps_the_default(): void {
		Agend_Apps_Templates::register_renderer( new class implements \Agend_Apps_Template_Renderer {
			public function is_valid_template( int $id ): bool { return in_array( $id, array( 12, 34, 99 ), true ); }
			public function ensure_styles( int $id ): void {}
			public function render( int $id, string $type, array $record, array $extra = array(), bool $with_css = false ): string { return '<p>Template ' . $id . '</p>'; }
			public function render_plain( int $id, bool $with_css = false ): string { return ''; }
		} );
		$host = new WP_Post( array( 'ID' => 1 ) );
		self::assertStringContainsString( '<p>Template 12</p>', agend_apps_records_ssr_event_content( array( 'categories' => array( array( 'id' => 'course-a' ) ) ), 'intake', $host, array() ) );
		self::assertStringContainsString( '<p>Template 99</p>', agend_apps_records_ssr_event_content( array(), 'ordinary', $host, array() ) );
		Agend_Apps_Templates::reset();
		self::assertStringContainsString( 'agend-events-catalogue--ssr', agend_apps_records_ssr_event_content( array( 'name' => 'Event' ), 'ordinary', $host, array() ) );
	}

	#[Test]
	public function staff_can_see_the_ordered_mapping_controls_and_an_empty_row(): void {
		ob_start();
		agend_apps_records_settings_field_event_category_templates();
		$html = ob_get_clean();
		self::assertStringContainsString( 'agend_apps_event_category_templates[0][category_id]', $html );
		self::assertStringContainsString( 'agend_apps_event_category_templates[1][order]', $html );
		self::assertStringContainsString( 'agend_apps_event_category_templates[2][template_id]', $html );
		self::assertStringContainsString( 'first listed matching category wins', $html );
	}
}
