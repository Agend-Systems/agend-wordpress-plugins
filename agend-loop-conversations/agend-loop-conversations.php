<?php
/**
 * Plugin Name: Agend Loop Conversations
 * Plugin URI: https://agend.com.au
 * Update URI: https://agend-systems.github.io/agend-wordpress-plugins/agend-loop-conversations
 * Description: A live, member-only Loop conversation on a WordPress page.
 * Version: 0.8.0
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: agend-apps-core
 * Author: Agend
 * Author URI: https://agend.com.au
 * Text Domain: agend-loop-conversations
 */
defined( 'ABSPATH' ) || exit;

define( 'AGEND_LOOP_CONVERSATIONS_VERSION', '0.8.0' );

require_once __DIR__ . '/attachments.php';
require_once __DIR__ . '/attention.php';
require_once __DIR__ . '/drafts.php';
require_once __DIR__ . '/saved-items.php';
require_once __DIR__ . '/rest.php';
require_once __DIR__ . '/profile.php';
require_once __DIR__ . '/directory.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/fast-requests-loader.php';
require_once __DIR__ . '/fast-requests.php';
require_once __DIR__ . '/direct-messages.php';
require_once __DIR__ . '/safety.php';

function agend_loop_conversation_render( $attributes ): string {
	$id = (string) ( $attributes['channel'] ?? '' );
	if ( ! wp_is_uuid( $id ) ) {
		return '';
	}
	if ( ! is_user_logged_in() ) {
		return sprintf( '<p><a href="%s">%s</a></p>', esc_url( wp_login_url( agend_loop_reader_url( get_permalink() ) ) ), esc_html__( 'Sign in to join this conversation', 'agend-loop-conversations' ) );
	}
	return agend_loop_dm_mount( 'link' ) . sprintf(
		'<div class="agend-conversation" data-permalink="%s" %s><p role="status">%s</p></div>',
		esc_url( get_permalink() ),
		agend_loop_connection_attributes( $id ),
		esc_html__( 'Opening conversation…', 'agend-loop-conversations' )
	);
}

add_action( 'init', static function () {
	wp_register_style( 'agend-loop-attachments', plugins_url( 'attachments.css', __FILE__ ), array(), AGEND_LOOP_CONVERSATIONS_VERSION );
	wp_register_style( 'agend-loop-conversation', plugins_url( 'conversation.css', __FILE__ ), array( 'agend-loop-attachments' ), AGEND_LOOP_CONVERSATIONS_VERSION );
	wp_register_script( 'agend-loop-conversation', plugins_url( 'conversation.js', __FILE__ ), array( 'wp-element' ), AGEND_LOOP_CONVERSATIONS_VERSION, true );
	wp_register_script( 'agend-loop-editor', plugins_url( 'editor.js', __FILE__ ), array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-api-fetch' ), AGEND_LOOP_CONVERSATIONS_VERSION, true );
	register_block_type( 'agend/loop-conversation', array(
		'api_version' => 3, 'title' => 'Loop Conversation', 'category' => 'widgets',
		'attributes' => array( 'channel' => array( 'type' => 'string' ) ),
		'editor_script' => 'agend-loop-editor', 'render_callback' => 'agend_loop_conversation_render',
	) );
	add_shortcode( 'agend_loop_conversation', 'agend_loop_conversation_render' );
} );
