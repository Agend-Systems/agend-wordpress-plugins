<?php
defined( 'ABSPATH' ) || exit;

add_action( 'rest_api_init', static function () {
	register_rest_route( 'agend-loop/v1', '/attention/session', array(
		'methods' => 'POST',
		'permission_callback' => static function () {
			return is_user_logged_in() && function_exists( 'agend_apps_get_bearer_token' );
		},
		'callback' => 'agend_loop_wordpress_session',
	) );
} );

function agend_loop_attention_mount( $pages, $include_catchup = false ): string {
	wp_enqueue_style( 'agend-loop-conversation' );
	wp_enqueue_script( 'agend-loop-conversation' );
	return sprintf(
		'<div class="agend-loop-attention" data-loop-attention data-catchup="%s" data-session-url="%s" data-nonce-url="%s" data-nonce="%s" data-placements="%s"></div>',
		$include_catchup ? '1' : '0',
		esc_url( rest_url( 'agend-loop/v1/attention/session' ) ),
		esc_url( admin_url( 'admin-ajax.php?action=rest-nonce' ) ),
		esc_attr( wp_create_nonce( 'wp_rest' ) ),
		esc_attr( wp_json_encode( (object) agend_loop_committee_placements( $pages ) ) )
	);
}

add_shortcode( 'agend_loop_attention', static function ( $attributes ) {
	if ( ! is_user_logged_in() ) {
		return sprintf(
			'<a href="%s">%s</a>',
			esc_url( wp_login_url( get_permalink() ) ),
			esc_html__( 'Sign in to view committee notifications', 'agend-loop-conversations' )
		);
	}
	return agend_loop_attention_mount( $attributes['pages'] ?? '' );
} );
