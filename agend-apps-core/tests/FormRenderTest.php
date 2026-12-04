<?php

declare( strict_types=1 );

namespace Agend\Tests\Core;

use Agend\Tests\TestCase;
use Agend_Test_WP;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/fixtures/form-fixtures.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/schema.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/blocks.php';
require_once AGEND_TESTS_ROOT . '/agend-apps-core/includes/records/render/form.php';

final class FormRenderTest extends TestCase {

	#[Test]
	public function should_list_published_forms_by_id_and_resolve_the_current_slug_at_render_time(): void {
		agend_test_queue_form();

		$schema = agend_apps_records_block_editor_schema( 'form' );

		self::assertSame( 'Eligibility', $schema['sections'][0]['fields'][0]['options'][ AGEND_TEST_FORM_ID ] );
		self::assertSame( 'string', agend_apps_records_block_attributes( $schema )['form_id']['type'] );

		$html = agend_apps_records_render_block( 'form', array( 'form_id' => AGEND_TEST_FORM_ID ) );

		self::assertStringEndsWith( '/crm/forms/renamed-eligibility', Agend_Test_WP::$requests[1]['url'] );
		self::assertStringContainsString( '/forms/' . AGEND_TEST_FORM_ID . '/submissions', $html );
		self::assertStringContainsString( 'data-site-key="public-website-key"', $html );
		self::assertStringContainsString( 'data-agend-form-captcha', $html );
		self::assertStringNotContainsString( 'test-key', $html );
		self::assertContains( 'agend-apps-records-form', Agend_Test_WP::$enqueued_styles );
		self::assertContains( 'agend-apps-records-form', Agend_Test_WP::$enqueued_scripts );
	}

	#[Test]
	#[DataProvider( 'field_controls' )]
	public function should_render_each_website_supported_field_type( string $type, string $expected ): void {
		$html = agend_apps_records_render_form_field(
			array(
				'id'            => 'field-1',
				'field_type'    => $type,
				'label'         => 'Application details',
				'help_text'     => 'Helpful guidance',
				'placeholder'   => 'Example placeholder',
				'required'      => true,
				'options'       => array( 'Option A', 'Option B' ),
				'default_value' => 'Option A',
				'rich_text'     => '<strong>Agreement</strong> <a href="https://example.org/privacy">Privacy policy</a><script>malicious</script>',
				'terms_url'     => 'https://example.org/terms',
			),
			'agend-field-1'
		);

		self::assertStringContainsString( $expected, $html );
		self::assertStringNotContainsString( '<script>', $html );

		if ( ! in_array( $type, array( 'hidden', 'content_block', 'section_heading' ), true ) ) {
			self::assertStringContainsString( 'Helpful guidance', $html );
			self::assertStringContainsString( 'aria-hidden="true">*</span>', $html );
			self::assertStringContainsString( 'data-agend-form-error', $html );
		}

		if ( 'consent' === $type ) {
			self::assertStringContainsString( 'Read the terms', $html );
			self::assertStringContainsString( 'https://example.org/privacy', $html );
			self::assertStringContainsString( 'https://example.org/terms', $html );
		}
	}

	public static function field_controls(): array {
		return array(
			'text'            => array( 'text', 'type="text"' ),
			'textarea'        => array( 'textarea', '<textarea' ),
			'email'           => array( 'email', 'type="email"' ),
			'phone'           => array( 'phone', 'type="tel"' ),
			'number'          => array( 'number', 'inputmode="decimal"' ),
			'date'            => array( 'date', 'type="date"' ),
			'select'          => array( 'select', '<option value="Option A" selected>' ),
			'radio'           => array( 'radio', 'type="radio"' ),
			'checkboxes'      => array( 'checkboxes', 'type="checkbox"' ),
			'checkbox'        => array( 'checkbox', 'type="checkbox"' ),
			'consent'         => array( 'consent', '<strong>Agreement</strong>' ),
			'content block'   => array( 'content_block', '<strong>Agreement</strong>' ),
			'name'            => array( 'name', 'data-part="last"' ),
			'hidden'          => array( 'hidden', 'type="hidden"' ),
			'section heading' => array( 'section_heading', '<h3 class="agend-form__heading">Application details' ),
		);
	}

	#[Test]
	#[DataProvider( 'unsupported_definitions' )]
	public function should_link_to_the_hosted_form_and_explain_why_in_the_editor( array $definition, string $reason ): void {
		agend_test_queue_form( $definition );

		$preview = agend_apps_records_render_form( array( 'form_id' => AGEND_TEST_FORM_ID ), array( 'preview' => true ) );
		$public  = agend_apps_records_render_form( array( 'form_id' => AGEND_TEST_FORM_ID ) );

		self::assertStringContainsString( $reason, $preview );
		self::assertStringNotContainsString( 'Features unavailable', $public );
		self::assertStringContainsString( '/f/renamed-eligibility">Eligibility</a>', $public );
		self::assertStringNotContainsString( '<form', $public );
		self::assertNotContains( 'agend-apps-records-form', Agend_Test_WP::$enqueued_scripts );
	}

	public static function unsupported_definitions(): array {
		return array(
			'file field'   => array( array( 'fields' => array( array( 'field_type' => 'file' ) ) ), 'file' ),
			'create login' => array( array( 'creates_login' => true ), 'Create a login' ),
			'cart mode'    => array( array( 'confirmation_mode' => 'cart' ), 'Add to cart' ),
		);
	}

	#[Test]
	public function should_only_tell_administrators_when_the_security_check_is_unconfigured(): void {
		agend_test_queue_form( array( 'organisation_turnstile_site_key' => null ) );
		$GLOBALS['agend_test_current_user_can']['manage_options'] = false;

		self::assertSame( '', agend_apps_records_render_form( array( 'form_id' => AGEND_TEST_FORM_ID ) ) );
		self::assertSame( array(), Agend_Test_WP::$enqueued_scripts );

		$GLOBALS['agend_test_current_user_can']['manage_options'] = true;

		self::assertStringContainsString( 'Bot protection', agend_apps_records_render_form( array( 'form_id' => AGEND_TEST_FORM_ID ) ) );
	}
}
