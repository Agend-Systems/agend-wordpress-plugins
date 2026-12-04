<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Agend_Elementor_Form extends \Elementor\Widget_Base {

	public function get_name(): string {
		return 'agend-form';
	}

	public function get_title(): string {
		return __( 'Agend Form', 'agend-elementor' );
	}

	public function get_icon(): string {
		return 'eicon-form-horizontal';
	}

	public function get_categories(): array {
		return array( Agend_Elementor::CATEGORY );
	}

	public function get_keywords(): array {
		return array( 'agend', 'form', 'crm' );
	}

	public function get_script_depends(): array {
		return Agend_Elementor_Schema_Controls::depends( 'form', array( 'agend-apps-records-form' ) );
	}

	public function get_style_depends(): array {
		return Agend_Elementor_Schema_Controls::depends( 'form', array( 'agend-apps-records-form' ) );
	}

	protected function is_dynamic_content(): bool {
		return true;
	}

	protected function register_controls(): void {
		Agend_Elementor_Schema_Controls::register( $this, agend_apps_records_surface_schema( 'form' ), 'form' );
	}

	protected function render(): void {
		$gate = Agend_Elementor_Schema_Controls::render_gate( 'form' );

		if ( null !== $gate ) {
			echo $gate; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			return;
		}

		$elementor = \Elementor\Plugin::$instance;
		$preview   = $elementor->editor->is_edit_mode() || $elementor->preview->is_preview_mode();

		echo agend_apps_records_render_form( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			Agend_Elementor_Global_Colours::resolve( $this->get_settings_for_display() ),
			array( 'preview' => $preview )
		);
	}
}
