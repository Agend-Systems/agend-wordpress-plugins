<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function agend_apps_register_forms_routes(): void {
	$controller = new Agend_Apps_Forms_REST_Controller();
	$controller->register_routes();
}

class Agend_Apps_Forms_REST_Controller extends Agend_Apps_REST_Controller {

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/forms/(?P<form_id>[0-9a-fA-F-]{36})/submissions',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'submit' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public function submit( WP_REST_Request $request ): WP_REST_Response {
		$data = json_decode( $request->get_body(), false, 32 );

		if (
			! is_object( $data ) || ! is_object( $data->values ?? null )
			|| ! is_string( $data->turnstile_token ?? null ) || '' === trim( $data->turnstile_token )
			|| strlen( $data->turnstile_token ) > 2048
		) {
			return $this->refusal( 'validation_failed', 422 );
		}

		$form_id = $request->get_url_params()['form_id'] ?? '';
		$result  = $this->submit_form( $form_id, $data, agend_apps_visitor_ip( $request ) );

		if ( is_wp_error( $result ) ) {
			return $this->gateway_refusal( $result );
		}

		$submission = $result['data'] ?? array();
		$confirmed  = $submission['confirmation'] ?? array();

		if (
			! is_string( $submission['submission_id'] ?? null )
			|| ! in_array( $confirmed['mode'] ?? '', array( 'message', 'redirect' ), true )
		) {
			return $this->refusal( 'send_failed', 502 );
		}

		return new WP_REST_Response(
			array(
				'success' => true,
				'data'    => array(
					'submission_id' => $submission['submission_id'],
					'confirmation'  => $confirmed,
				),
			),
			201
		);
	}

	private function submit_form( string $form_id, object $data, string $ip, ?string $previous_slug = null ) {
		$resolved = agend_apps_forms_find( $form_id, $previous_slug );

		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		$form       = $resolved['link'];
		$definition = $resolved['definition'];

		if ( ! agend_apps_forms_can_render( $definition ) ) {
			return new WP_Error( 'unsupported_on_website', '', array( 'status_code' => 409 ) );
		}

		if ( empty( $definition['organisation_turnstile_site_key'] ) ) {
			return new WP_Error( 'not_accepting', '', array( 'status_code' => 409 ) );
		}

		$result = agend_apps_forms_submit( $form, $data->values, $data->turnstile_token, $ip );

		if ( is_wp_error( $result ) && null === $previous_slug && agend_apps_forms_not_found( $result ) ) {
			return $this->submit_form( $form_id, $data, $ip, $form['slug'] );
		}

		return $result;
	}

	private function gateway_refusal( WP_Error $error ): WP_REST_Response {
		$data   = $error->get_error_data();
		$status = (int) ( $data['status_code'] ?? 0 );
		$body   = $data['body']['error'] ?? array();
		$code   = $body['code'] ?? $error->get_error_code();

		switch ( true ) {
			case 422 === $status && 'captcha_failed' === strtolower( (string) $code ):
				return $this->refusal( 'captcha_failed', 422 );
			case 422 === $status:
				$fields = array();
				foreach ( (array) ( $body['details']['fields'] ?? array() ) as $field_id => $messages ) {
					$message = is_array( $messages ) ? ( $messages[0] ?? null ) : null;
					if ( is_string( $message ) ) {
						$fields[ $field_id ] = $message;
					}
				}
				return $this->refusal( 'validation_failed', 422, $fields );
			case 429 === $status || 'agend_apps_rate_limited' === $code:
				return $this->refusal( 'rate_limited', 429 );
			case 404 === $status || 'NOT_FOUND' === $code:
				return $this->refusal( 'NOT_FOUND', 404 );
			case 409 === $status:
				return $this->refusal( 'unsupported_on_website' === $code ? $code : 'not_accepting', 409 );
			case 401 === $status || 403 === $status:
				return $this->refusal( 'send_failed', $status );
			default:
				return $this->refusal( 'send_failed', 502 );
		}
	}

	private function refusal( string $code, int $status, array $fields = array() ): WP_REST_Response {
		$messages = array(
			'validation_failed'      => __( 'Check your answers and try again.', 'agend-apps-core' ),
			'captcha_failed'          => __( 'Complete the security check and try again.', 'agend-apps-core' ),
			'rate_limited'            => __( 'Too many attempts. Wait a moment and try again.', 'agend-apps-core' ),
			'NOT_FOUND'               => __( 'This form is no longer available.', 'agend-apps-core' ),
			'not_accepting'           => __( 'This form cannot accept submissions right now.', 'agend-apps-core' ),
			'unsupported_on_website'  => __( 'This form cannot accept submissions right now.', 'agend-apps-core' ),
			'send_failed'             => __( 'We could not submit the form. Please try again.', 'agend-apps-core' ),
		);

		return new WP_REST_Response(
			array( 'code' => $code, 'message' => $messages[ $code ], 'fields' => (object) $fields ),
			$status
		);
	}
}
