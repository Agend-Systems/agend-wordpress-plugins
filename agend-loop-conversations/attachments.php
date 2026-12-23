<?php
defined( 'ABSPATH' ) || exit;

function agend_loop_attachment_invalid(): WP_Error {
	return new WP_Error( 'invalid_attachment', 'Choose an image or PDF up to 3 MB.', array( 'status' => 400 ) );
}

function agend_loop_attachment_ids( $value ): bool {
	if ( ! is_array( $value ) || array_values( $value ) !== $value || count( $value ) > 5 ) {
		return false;
	}
	foreach ( $value as $id ) {
		if ( ! is_string( $id ) || ! wp_is_uuid( $id ) ) {
			return false;
		}
	}
	return count( array_unique( array_map( 'strtolower', $value ) ) ) === count( $value );
}

function agend_loop_attachment_post( $channel, $parent, $content, array $body, array $auth ) {
	$request_id = $body['request_id'] ?? '';
	$attachments = $body['attachments'] ?? array();
	if ( ! is_string( $request_id ) || ! wp_is_uuid( $request_id ) || ! agend_loop_attachment_ids( $attachments ) || ( ! $attachments && '' === $content ) ) {
		return agend_loop_attachment_invalid();
	}
	$result = agend_loop_conversation_request( 'POST', '/loop/me/attachments/post', $auth + array( 'timeout' => 35, 'body' => array(
		'channel_id' => $channel,
		'parent_id' => $parent,
		'content' => $content,
		'request_id' => $request_id,
		'attachments' => $attachments,
	) ) );
	return is_wp_error( $result ) ? $result : ( $result['data'] ?? agend_loop_attachment_invalid() );
}

function agend_loop_attachment_request( $request ) {
	$operation = $request['operation'];
	$body = (array) $request->get_json_params();
	$kind = $body['kind'] ?? null;
	$id = $body['id'] ?? null;
	if ( ! in_array( $kind, array( 'committee', 'dm', 'dm-start' ), true ) || ! is_string( $id ) || ! wp_is_uuid( $id ) ) {
		return agend_loop_attachment_invalid();
	}
	$payload = array( 'kind' => $kind, 'id' => $id );
	if ( 'upload' === $operation ) {
		$filename = $body['filename'] ?? null;
		$mime_type = $body['mime_type'] ?? null;
		$bytes = $body['bytes'] ?? null;
		$upload_id = $body['upload_id'] ?? null;
		if ( ! is_string( $filename ) || '' === $filename || strlen( $filename ) > 720
			|| ! in_array( $mime_type, array( 'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'application/pdf' ), true )
			|| ! is_string( $bytes ) || '' === $bytes || strlen( $bytes ) > 4194304
			|| ! is_string( $upload_id ) || ! wp_is_uuid( $upload_id ) ) {
			return agend_loop_attachment_invalid();
		}
		$payload += compact( 'filename', 'mime_type', 'bytes', 'upload_id' );
	} elseif ( 'dm-start' === $kind || ! is_bool( $body['download'] ?? null ) ) {
		return agend_loop_attachment_invalid();
	} else {
		$payload['download'] = $body['download'];
	}
	$bearer = agend_apps_get_bearer_token();
	if ( '' === $bearer ) {
		return agend_loop_conversation_denied();
	}
	$result = agend_loop_conversation_request( 'POST', '/loop/me/attachments/' . $operation, array(
		'bearer_token' => $bearer,
		'timeout' => 35,
		'body' => $payload,
	) );
	if ( 400 === agend_loop_conversation_error_status( $result ) ) {
		return agend_loop_attachment_invalid();
	}
	return is_wp_error( $result ) ? $result : ( $result['data'] ?? agend_loop_attachment_invalid() );
}

add_action( 'rest_api_init', static function () {
	register_rest_route( 'agend-loop/v1', '/attachments/(?P<operation>upload|resolve)', array(
		'methods' => 'POST',
		'permission_callback' => static function () {
			return is_user_logged_in() && function_exists( 'agend_apps_get_bearer_token' );
		},
		'callback' => 'agend_loop_attachment_request',
	) );
} );
