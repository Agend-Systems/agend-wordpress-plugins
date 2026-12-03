<?php
/**
 * Hosted survey placement for the block, shortcode and Elementor widget.
 *
 * @package Agend_Apps_Core
 */

defined( 'ABSPATH' ) || exit;

function agend_apps_records_render_survey( array $settings ): string {
	$id         = $settings['survey_id'] ?? '';
	$appearance = $settings['appearance'] ?? 'website';
	$preview    = is_preview() || is_customize_preview() || agend_apps_records_is_editor_request() || ( defined( 'REST_REQUEST' ) && REST_REQUEST );

	if ( $preview ) {
		$label = 'conference' === $appearance ? __( 'Conference appearance', 'agend-apps-core' ) : __( 'Website appearance', 'agend-apps-core' );
		return sprintf(
			'<div class="agend-survey-preview"><strong>%s</strong><p>%s</p></div>',
			esc_html( $label ),
			esc_html__( 'Survey preview. Responses are collected on the published page.', 'agend-apps-core' )
		);
	}
	if ( ! is_string( $id ) || ! in_array( $appearance, array( 'website', 'conference' ), true ) ) {
		return '';
	}
	$portal      = rtrim( Agend_Apps_Settings::get_portal_url(), '/' );
	$publication = $portal ? agend_apps_survey_publication( $id ) : null;
	if ( ! $publication || ! in_array( $appearance, $publication['appearances'], true ) ) {
		return '';
	}

	$frame  = add_query_arg( 'appearance', $appearance, $portal . '/embed/surveys/' . $publication['id'] );
	$hosted = add_query_arg( 'appearance', $appearance, $portal . '/s/' . $publication['id'] );
	return sprintf(
		'<div class="agend-survey"><iframe src="%s" title="%s" loading="lazy" style="width:100%%;height:80vh;min-height:24rem;border:0"></iframe><p><a href="%s">%s</a></p></div>',
		esc_url( $frame ),
		esc_attr( $publication['title'] ),
		esc_url( $hosted ),
		esc_html__( 'Open survey in a full page', 'agend-apps-core' )
	);
}

function agend_apps_survey_shortcode( $attributes ): string {
	$settings = shortcode_atts( array( 'id' => '', 'appearance' => 'website' ), $attributes, 'agend_survey' );
	return agend_apps_records_render_survey( array( 'survey_id' => $settings['id'], 'appearance' => $settings['appearance'] ) );
}
add_shortcode( 'agend_survey', 'agend_apps_survey_shortcode' );
