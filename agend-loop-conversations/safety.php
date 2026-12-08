<?php
defined( 'ABSPATH' ) || exit;

function agend_loop_safety_payload( array $body ) {
	$invalid = new WP_Error( 'invalid_loop_safety_request', 'Check the request and try again.', array( 'status' => 400 ) );
	$uuid = static fn( $value ) => is_string( $value ) && wp_is_uuid( $value );
	$operation = $body['operation'] ?? null;

	if ( 'status' === $operation || 'block' === $operation ) {
		$conversation = $body['conversation_id'] ?? null;
		if ( ! $uuid( $conversation ) || ( 'block' === $operation && ! is_bool( $body['blocked'] ?? null ) ) ) {
			return $invalid;
		}
		$payload = array( 'operation' => $operation, 'conversation_id' => $conversation );
		if ( 'block' === $operation ) {
			$payload['blocked'] = $body['blocked'];
		}
		return $payload;
	}

	$kind = $body['kind'] ?? null;
	$content = $body['expected_content'] ?? null;
	$details = $body['details'] ?? '';
	$reason = $body['reason'] ?? null;
	if ( 'report' !== $operation || ! in_array( $kind, array( 'committee', 'dm' ), true )
		|| ! $uuid( $body['location_id'] ?? null ) || ! $uuid( $body['message_id'] ?? null )
		|| ! $uuid( $body['request_id'] ?? null ) || ! is_string( $content ) || mb_strlen( $content ) > 64000
		|| ! in_array( $reason, array( 'spam', 'harassment', 'off_topic', 'other' ), true )
		|| ! is_string( $details ) || mb_strlen( $details ) > 2000 ) {
		return $invalid;
	}

	return array(
		'operation' => $operation,
		'kind' => $kind,
		'location_id' => $body['location_id'],
		'message_id' => $body['message_id'],
		'expected_content' => $content,
		'reason' => $reason,
		'details' => $details,
		'request_id' => $body['request_id'],
	);
}

add_action( 'rest_api_init', static function () {
	register_rest_route( 'agend-loop/v1', '/safety', array(
		'methods' => 'POST',
		'permission_callback' => static function () {
			return is_user_logged_in() && function_exists( 'agend_apps_get_bearer_token' );
		},
		'callback' => static function ( $request ) {
			$token = agend_apps_get_bearer_token();
			if ( '' === $token ) {
				return agend_loop_conversation_denied();
			}
			$payload = agend_loop_safety_payload( (array) $request->get_json_params() );
			if ( is_wp_error( $payload ) ) {
				return $payload;
			}
			$path = '/loop/me/safety';
			if ( 'status' === $payload['operation'] ) {
				$path .= '/dm/status';
			} elseif ( 'block' === $payload['operation'] || 'dm' === $payload['kind'] ) {
				$path .= '/dm';
			}
			$response = agend_loop_conversation_request( 'POST', $path, array(
				'bearer_token' => $token,
				'body' => $payload,
			) );
			if ( is_wp_error( $response ) ) {
				return $response;
			}
			return $response['data'] ?? new WP_Error( 'loop_safety_unavailable', 'Loop could not complete the request.', array( 'status' => 502 ) );
		},
	) );
} );
