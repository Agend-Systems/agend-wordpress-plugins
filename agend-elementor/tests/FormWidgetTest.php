<?php

declare( strict_types=1 );

namespace Agend\Tests\Elementor;

use Agend_Elementor_Form;
use Agend\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

require_once AGEND_TESTS_ROOT . '/agend-apps-core/tests/fixtures/form-fixtures.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/schema.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/render/form.php';
require_once AGEND_TESTS_ROOT . '/agend-elementor/includes/class-agend-elementor.php';
require_once AGEND_TESTS_ROOT . '/agend-elementor/includes/class-agend-elementor-schema-controls.php';
require_once AGEND_TESTS_ROOT . '/agend-elementor/includes/widgets/class-agend-elementor-form.php';

final class FormWidgetTest extends TestCase {

	private function widget(): object {
		return new class( array(), null, array( 'form_id' => AGEND_TEST_FORM_ID ) ) extends Agend_Elementor_Form {
			public function record_controls(): array {
				$this->register_controls();
				return $this->recordings;
			}

			public function renders_per_request(): bool {
				return $this->is_dynamic_content();
			}

			public function render_html(): string {
				ob_start();
				$this->render();
				return (string) ob_get_clean();
			}
		};
	}

	#[Test]
	public function should_expose_the_shared_form_picker_in_elementor(): void {
		agend_test_queue_form();
		$widget = $this->widget();

		self::assertSame( 'agend-form', $widget->get_name() );
		self::assertTrue( $widget->renders_per_request() );
		self::assertSame( array( 'agend-apps-records-form' ), $widget->get_script_depends() );
		self::assertSame( array( 'agend-apps-records-form' ), $widget->get_style_depends() );
		$controls = array_column( $widget->record_controls(), 'args', 'id' );
		self::assertSame( 'Eligibility', $controls['form_id']['options'][ AGEND_TEST_FORM_ID ] );
		self::assertArrayHasKey( 'button_label', $controls );
		self::assertArrayHasKey( 'button_colour', $controls );
	}

	#[Test]
	public function should_render_the_core_widget_and_its_fallback_on_the_configured_form(): void {
		agend_test_queue_form( array( 'fields' => array( array( 'field_type' => 'file' ) ) ) );

		$html = $this->widget()->render_html();

		self::assertStringContainsString( '/f/renamed-eligibility">Eligibility</a>', $html );
		self::assertStringNotContainsString( '<form', $html );
	}
}
