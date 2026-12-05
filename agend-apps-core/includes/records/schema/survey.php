<?php
/**
 * Survey placement settings shared by Gutenberg and Elementor.
 *
 * @package Agend_Apps_Core
 */

defined( 'ABSPATH' ) || exit;

function agend_apps_survey_builder_url(): string {
	$crm  = agend_apps_app_url( 'crm' );
	$slug = Agend_Apps_Settings::get_account_slug();
	return $crm && $slug ? $crm . '/home/' . rawurlencode( $slug ) . '/forms/event-surveys' : '';
}

function agend_apps_records_schema_survey(): array {
	return array(
		'builder_url' => agend_apps_survey_builder_url(),
		'sections'    => array(
			array(
				'id'     => 'section_survey',
				'label'  => __( 'Survey', 'agend-apps-core' ),
				'fields' => array(
					array(
						'name'    => 'survey_id',
						'label'   => __( 'Published survey', 'agend-apps-core' ),
						'type'    => 'select',
						'options' => 'agend_apps_survey_options',
						'default' => '',
					),
					array(
						'name'    => 'appearance',
						'label'   => __( 'Appearance', 'agend-apps-core' ),
						'type'    => 'select',
						'options' => array(
							'website'    => __( 'Website', 'agend-apps-core' ),
							'conference' => __( 'Conference', 'agend-apps-core' ),
						),
						'default' => 'website',
					),
				),
			),
		),
	);
}
