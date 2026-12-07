<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function agend_apps_records_form_options(): array {
	$options = array( '' => __( 'Select a form', 'agend-apps-core' ) );
	$forms   = agend_apps_forms_published_links();

	if ( is_wp_error( $forms ) ) {
		return $options;
	}

	foreach ( $forms as $form ) {
		$options[ $form['id'] ] = $form['name'];
	}

	return $options;
}

function agend_apps_records_schema_form(): array {
	return array(
		'sections' => array(
			array(
				'id'     => 'section_form',
				'label'  => __( 'Form', 'agend-apps-core' ),
				'fields' => array(
					array(
						'name'    => 'form_id',
						'label'   => __( 'Published form', 'agend-apps-core' ),
						'type'    => 'select',
						'options' => 'agend_apps_records_form_options',
						'default' => '',
					),
					array(
						'name'    => 'button_label',
						'label'   => __( 'Submit button text', 'agend-apps-core' ),
						'type'    => 'text',
						'default' => __( 'Submit', 'agend-apps-core' ),
					),
				),
			),
			array(
				'id'     => 'section_style',
				'label'  => __( 'Form style', 'agend-apps-core' ),
				'tab'    => 'style',
				'fields' => array(
					array(
						'name'    => 'button_colour',
						'label'   => __( 'Submit button background', 'agend-apps-core' ),
						'type'    => 'colour',
						'default' => '',
					),
				),
			),
		),
	);
}
