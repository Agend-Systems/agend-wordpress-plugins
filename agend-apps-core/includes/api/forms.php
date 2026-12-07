<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function agend_apps_forms_published_links( bool $fresh = false ) {
	$response = agend_apps_sites_get_config( $fresh );

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$forms = array();

	foreach ( (array) ( $response['data']['forms'] ?? array() ) as $form ) {
		if (
			is_array( $form )
			&& is_string( $form['id'] ?? null ) && wp_is_uuid( $form['id'] )
			&& is_string( $form['slug'] ?? null ) && '' !== $form['slug']
			&& is_string( $form['name'] ?? null )
			&& is_string( $form['url'] ?? null )
		) {
			$forms[ $form['id'] ] = $form;
		}
	}

	return $forms;
}

function agend_apps_forms_definition( array $form ) {
	$response = agend_apps_api()->get_cached(
		'/crm/forms/' . rawurlencode( $form['slug'] ),
		array( 'anonymous' => true ),
		Agend_Apps_Cache::build_key( 'crm_form_definition', array( 'slug' => $form['slug'] ) ),
		Agend_Apps_Settings::get_cache_ttl( 'crm_form_definition' )
	);

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$definition = $response['data'] ?? null;

	if ( ! is_array( $definition ) || $form['id'] !== ( $definition['id'] ?? null ) || ! is_array( $definition['fields'] ?? null ) ) {
		return new WP_Error( 'NOT_FOUND' );
	}

	return $definition;
}

function agend_apps_forms_find( string $form_id, ?string $previous_slug = null ) {
	$forms = agend_apps_forms_published_links( null !== $previous_slug );
	$form  = is_wp_error( $forms ) ? null : ( $forms[ $form_id ] ?? null );

	if ( is_wp_error( $forms ) ) {
		return $forms;
	}

	if ( null === $form || $previous_slug === $form['slug'] ) {
		return new WP_Error( 'NOT_FOUND' );
	}

	$definition = agend_apps_forms_definition( $form );

	if ( is_wp_error( $definition ) ) {
		if ( null === $previous_slug && agend_apps_forms_not_found( $definition ) ) {
			return agend_apps_forms_find( $form_id, $form['slug'] );
		}
		return $definition;
	}

	return array( 'link' => $form, 'definition' => $definition );
}

function agend_apps_forms_not_found( WP_Error $error ): bool {
	return 'NOT_FOUND' === $error->get_error_code() || 404 === ( $error->get_error_data()['status_code'] ?? null );
}

function agend_apps_forms_unsupported_types( array $definition ): array {
	$supported = array(
		'text', 'textarea', 'email', 'phone', 'number', 'date', 'select', 'radio',
		'checkboxes', 'checkbox', 'consent', 'content_block', 'name', 'hidden', 'section_heading',
	);
	$unsupported = array();

	foreach ( $definition['fields'] as $field ) {
		$type = (string) ( $field['field_type'] ?? 'unknown' );
		if ( ! in_array( $type, $supported, true ) ) {
			$unsupported[] = $type;
		}
	}

	return array_values( array_unique( $unsupported ) );
}

function agend_apps_forms_can_render( array $definition ): bool {
	return empty( $definition['creates_login'] )
		&& in_array( $definition['confirmation_mode'] ?? '', array( 'message', 'redirect' ), true )
		&& array() === agend_apps_forms_unsupported_types( $definition );
}

function agend_apps_forms_submit( array $form, object $values, string $token, string $visitor_ip ) {
	$bearer = is_user_logged_in() ? agend_apps_get_bearer_token() : '';

	if ( is_user_logged_in() && '' === $bearer && '' !== agend_apps_current_user_external_id() ) {
		return new WP_Error( 'agend_forms_member_session_missing', '', array( 'status_code' => 401 ) );
	}

	return agend_apps_api()->request(
		'POST',
		'/crm/forms/' . rawurlencode( $form['slug'] ) . '/submissions',
		array(
			'body'                => array(
				'values'           => $values,
				'turnstile_token'  => $token,
				'expected_form_id' => $form['id'],
			),
			'headers'             => '' !== $visitor_ip ? array( 'x-agend-visitor-ip' => $visitor_ip ) : array(),
			'bearer_token'        => $bearer,
			'unattended'          => '' === $bearer,
			'isolated_rate_limit' => true,
			'private_payload'     => true,
		)
	);
}
