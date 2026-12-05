<?php
/**
 * Elementor placement for an Agend survey.
 *
 * @package Agend_Elementor
 */

defined( 'ABSPATH' ) || exit;

class Agend_Elementor_Survey extends \Elementor\Widget_Base {
	public function get_name(): string {
		return 'agend-survey';
	}

	public function get_title(): string {
		return __( 'Agend Survey', 'agend-elementor' );
	}

	public function get_icon(): string {
		return 'eicon-form-horizontal';
	}

	public function get_categories(): array {
		return array( Agend_Elementor::CATEGORY );
	}

	protected function register_controls(): void {
		$schema = agend_apps_records_surface_schema( 'survey' );
		if ( ! empty( $schema['builder_url'] ) ) {
			$schema['sections'][0]['fields'][] = array(
				'name'    => 'survey_builder',
				'type'    => 'note',
				'content' => sprintf(
					'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
					esc_url( $schema['builder_url'] ),
					esc_html__( 'Create or manage surveys in Agend', 'agend-elementor' )
				),
			);
		}
		Agend_Elementor_Schema_Controls::register( $this, $schema, 'survey' );
	}

	protected function render(): void {
		echo agend_apps_records_render_survey( $this->get_settings_for_display() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the core survey renderer.
	}
}
