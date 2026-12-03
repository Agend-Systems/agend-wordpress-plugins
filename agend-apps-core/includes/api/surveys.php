<?php
/**
 * Website-enabled survey publications for the connected site.
 *
 * @package Agend_Apps_Core
 */

defined( 'ABSPATH' ) || exit;

function agend_apps_survey_valid_id( $id ): bool {
	return is_string( $id ) && 1 === preg_match( '/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $id );
}

/** Read discovery metadata with the site's key even if the visitor is signed in. */
function agend_apps_survey_page( array $query ) {
	return agend_apps_api()->request( 'GET', '/crm/surveys', array( 'query' => $query, 'unattended' => true ) );
}

/** Only editor requests can enumerate the catalogue. */
function agend_apps_survey_options(): array {
	$options = array( '' => __( 'Choose a published survey', 'agend-apps-core' ) );
	if ( ! current_user_can( 'edit_posts' ) || ! agend_apps_records_is_editor_request() || agend_apps_records_surface_gated( 'survey' ) ) {
		return $options;
	}

	$page = 1;
	do {
		$result = agend_apps_survey_page( array( 'page' => $page, 'per_page' => 25 ) );
		if ( is_wp_error( $result ) || ! isset( $result['data'] ) || ! is_array( $result['data'] ) ) {
			return array( '' => __( 'Survey list unavailable. Check the connection and crm.surveys.read permission.', 'agend-apps-core' ) );
		}
		foreach ( $result['data'] as $item ) {
			if ( agend_apps_survey_valid_id( $item['id'] ?? null ) && is_string( $item['title'] ?? null ) ) {
				$options[ $item['id'] ] = $item['title'];
			}
		}
		$pagination = $result['meta']['pagination'] ?? array();
		++$page;
	} while ( ! empty( $result['data'] ) && $page <= (int) ( $pagination['total_pages'] ?? 1 ) );

	if ( 1 === count( $options ) ) {
		$options[''] = __( 'No published surveys are enabled for this website.', 'agend-apps-core' );
	}
	return $options;
}

/** A placement may have been pasted from another organisation or saved before a site changed its key. */
function agend_apps_survey_publication( string $id ): ?array {
	if ( ! agend_apps_survey_valid_id( $id ) || agend_apps_records_surface_gated( 'survey' ) ) {
		return null;
	}

	$cache_key = 'agend_survey_' . hash( 'sha256', implode( '|', array( Agend_Apps_Settings::get_root_url(), Agend_Apps_Settings::get_api_key(), $id ) ) );
	$cached    = get_transient( $cache_key );
	if ( is_array( $cached ) ) {
		return $cached;
	}

	$result = agend_apps_survey_page( array( 'id' => $id, 'page' => 1, 'per_page' => 1 ) );
	if ( is_wp_error( $result ) || empty( $result['data'][0] ) ) {
		return null;
	}

	$row = $result['data'][0];
	if ( $id !== ( $row['id'] ?? null ) || ! is_string( $row['title'] ?? null ) || ! is_array( $row['appearances'] ?? null ) ) {
		return null;
	}

	$publication = array( 'title' => $row['title'], 'appearances' => $row['appearances'] );
	// Agend checks publication status and access again when loading and submitting.
	set_transient( $cache_key, $publication, 60 );
	return $publication;
}
