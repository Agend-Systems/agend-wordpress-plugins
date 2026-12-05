<?php
/**
 * Website-enabled survey publications for the connected site.
 *
 * @package Agend_Apps_Core
 */

defined( 'ABSPATH' ) || exit;

function agend_apps_survey_id( $id ): string {
	return is_string( $id ) && 1 === preg_match( '/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $id ) ? strtolower( $id ) : '';
}

/** Use the configured public home, including on sites installed under a subdirectory. */
function agend_apps_survey_site_origin(): string {
	$parts = wp_parse_url( home_url( '/' ) );
	if ( ! is_array( $parts ) || 'https' !== strtolower( $parts['scheme'] ?? '' ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
		return '';
	}
	$host = strtolower( $parts['host'] ?? '' );
	$port = $parts['port'] ?? 443;
	if ( '' === $host || '.' === substr( $host, -1 ) || ! filter_var( $host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) || $port < 1 || $port > 65535 ) {
		return '';
	}
	return 'https://' . $host . ( 443 === $port ? '' : ':' . $port );
}

/** Read discovery metadata with the site's key even if the visitor is signed in. */
function agend_apps_survey_page( array $query ) {
	$query['origin'] = agend_apps_survey_site_origin();
	if ( '' === $query['origin'] ) {
		return new WP_Error( 'agend_survey_invalid_origin', __( 'Set a valid HTTPS site address before publishing surveys.', 'agend-apps-core' ) );
	}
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
		if ( is_wp_error( $result ) && 'agend_survey_invalid_origin' === $result->get_error_code() ) {
			return array( '' => $result->get_error_message() );
		}
		if ( is_wp_error( $result ) || ! isset( $result['data'] ) || ! is_array( $result['data'] ) ) {
			return array( '' => __( 'Survey list unavailable. Check the connection and crm.surveys.read permission.', 'agend-apps-core' ) );
		}
		foreach ( $result['data'] as $item ) {
			$id = agend_apps_survey_id( $item['id'] ?? null );
			if ( '' !== $id && is_string( $item['title'] ?? null ) ) {
				$options[ $id ] = $item['title'];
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
	$id     = agend_apps_survey_id( $id );
	$origin = agend_apps_survey_site_origin();
	if ( '' === $id || '' === $origin || agend_apps_records_surface_gated( 'survey' ) ) {
		return null;
	}

	$cache_key = 'agend_survey_' . hash( 'sha256', implode( '|', array( Agend_Apps_Settings::get_root_url(), Agend_Apps_Settings::get_api_key(), $origin, $id ) ) );
	$checked   = $cache_key . '_checked';
	if ( false !== get_transient( $checked ) ) {
		$last_good = get_transient( $cache_key );
		return is_array( $last_good ) ? $last_good : null;
	}

	$result = agend_apps_survey_page( array( 'id' => $id, 'page' => 1, 'per_page' => 1 ) );
	if ( is_wp_error( $result ) ) {
		$status    = (int) ( $result->get_error_data()['status_code'] ?? 0 );
		$transport = 0 === $status && 'http_request_failed' === $result->get_error_code();
		if ( $transport || in_array( $status, array( 408, 429 ), true ) || ( $status >= 500 && $status < 600 ) ) {
			// Retry shortly without extending the lifetime of the last confirmed publication.
			set_transient( $checked, 1, 15 );
			$last_good = get_transient( $cache_key );
			return is_array( $last_good ) ? $last_good : null;
		}
		delete_transient( $cache_key );
		if ( in_array( $status, array( 401, 403, 404, 410 ), true ) ) {
			set_transient( $checked, 1, MINUTE_IN_SECONDS );
		}
		return null;
	}

	$row = $result['data'][0] ?? null;
	if ( $id !== agend_apps_survey_id( $row['id'] ?? null ) || ! is_string( $row['title'] ?? null ) || ! is_array( $row['appearances'] ?? null ) ) {
		delete_transient( $cache_key );
		if ( array() === ( $result['data'] ?? null ) ) {
			set_transient( $checked, 1, MINUTE_IN_SECONDS );
		}
		return null;
	}

	$publication = array( 'id' => $id, 'title' => $row['title'], 'appearances' => $row['appearances'] );
	// Agend rechecks the publication on load and submission, even during a discovery outage.
	set_transient( $cache_key, $publication, 10 * MINUTE_IN_SECONDS );
	set_transient( $checked, 1, MINUTE_IN_SECONDS );
	return $publication;
}
