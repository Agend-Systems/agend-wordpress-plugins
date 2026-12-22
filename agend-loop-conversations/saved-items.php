<?php
defined( 'ABSPATH' ) || exit;

add_action( 'rest_api_init', static function () {
	register_rest_route( 'agend-loop/v1', '/saved-items', array(
		'methods' => 'POST',
		'permission_callback' => static function () {
			return is_user_logged_in() && function_exists( 'agend_apps_get_bearer_token' );
		},
		'callback' => static function ( $request ) {
			$bearer = agend_apps_get_bearer_token();
			if ( '' === $bearer ) { return agend_loop_conversation_denied(); }
			$body = $request->get_json_params();
			$kind = $body['kind'] ?? '';
			if ( ! in_array( $kind, array( 'dm', 'committee' ), true ) ) { return new WP_Error( 'invalid_item', 'Invalid saved item.', array( 'status' => 400 ) ); }
			$response = agend_loop_conversation_request( 'POST', '/loop/me/saved-items/' . $kind, array(
				'bearer_token' => $bearer, 'body' => $body,
			) );
			return is_wp_error( $response ) ? $response : ( $response['data'] ?? agend_loop_conversation_denied() );
		},
	) );
} );

function agend_loop_saved_mount( $pages ): string {
	return sprintf( '<div class="agend-conversation-saved" data-loop-saved data-saved-url="%s" data-inbox-url="%s" data-attachments-url="%s" data-placements="%s" data-nonce-url="%s" data-nonce="%s"></div>',
		esc_url( rest_url( 'agend-loop/v1/saved-items' ) ), esc_url( agend_loop_dm_url() ),
		esc_url( rest_url( 'agend-loop/v1/attachments' ) ), esc_attr( wp_json_encode( (object) agend_loop_committee_placements( $pages ) ) ),
		esc_url( admin_url( 'admin-ajax.php?action=rest-nonce' ) ), esc_attr( wp_create_nonce( 'wp_rest' ) ) );
}
