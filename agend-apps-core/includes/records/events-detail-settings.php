<?php
/**
 * Shared heading options for the built-in event detail layouts.
 *
 * @package Agend_Apps_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalises saved block attributes or Elementor-shaped surface settings.
 *
 * @param array $settings Events catalogue settings.
 * @return array{show: bool, title: string}
 */
function agend_apps_records_events_about_heading( array $settings ): array {
	$title = trim( (string) ( $settings['about_heading_text'] ?? '' ) );
	if ( '' === $title ) {
		$title = __( 'About This Event', 'agend-apps-core' );
	}
	return array(
		'show'  => in_array( $settings['show_about_heading'] ?? 'yes', array( true, 'yes' ), true ),
		'title' => $title,
	);
}

/**
 * Reads the first Events catalogue on the host page for the built-in SSR detail.
 *
 * SSR replaces the host content without rendering its catalogue. Read saved
 * block attributes, or the saved Elementor tree for a page it still builds.
 * Only the page's own content is searched, as with the Directory detail; saved
 * templates and global widgets are not expanded. No builder document API is
 * called, since creating a document can write during a read.
 *
 * @param WP_Post $host The catalogue page.
 * @return array Events catalogue settings, or empty when none is found.
 */
function agend_apps_records_events_detail_settings( WP_Post $host ): array {
	if ( 'builder' === get_post_meta( (int) $host->ID, '_elementor_edit_mode', true ) ) {
		$data = get_post_meta( (int) $host->ID, '_elementor_data', true );
		if ( is_string( $data ) ) {
			$data = json_decode( $data, true );
		}
		return is_array( $data ) ? ( agend_apps_records_events_elementor_settings( $data ) ?? array() ) : array();
	}

	$content = (string) $host->post_content;
	if ( false !== strpos( $content, 'wp:agend-apps/events-catalogue' ) ) {
		return agend_apps_records_ssr_first_block_attrs( parse_blocks( $content ), 'agend-apps/events-catalogue' ) ?? array();
	}
	return array();
}

/**
 * Finds the first Events catalogue in a saved Elementor element tree.
 *
 * @param array $elements Saved elements.
 * @return array|null Settings, or null when no catalogue is present.
 */
function agend_apps_records_events_elementor_settings( array $elements ): ?array {
	foreach ( $elements as $element ) {
		if ( ! is_array( $element ) ) {
			continue;
		}
		if ( 'widget' === ( $element['elType'] ?? '' ) && 'agend-events-catalogue' === ( $element['widgetType'] ?? '' ) ) {
			return is_array( $element['settings'] ?? null ) ? $element['settings'] : array();
		}
		if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
			$found = agend_apps_records_events_elementor_settings( $element['elements'] );
			if ( null !== $found ) {
				return $found;
			}
		}
	}
	return null;
}
