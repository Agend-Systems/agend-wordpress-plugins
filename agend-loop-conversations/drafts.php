<?php
defined( 'ABSPATH' ) || exit;

// This key can only decrypt this site's local drafts for this linked member
// and WordPress login session. It is never accepted as an API credential.
function agend_loop_draft_session( $account, $member ) {
	$session = wp_get_session_token();
	if ( '' === $session ) {
		return null;
	}
	$site = substr( hash( 'sha256', home_url( '/' ) ), 0, 16 );
	$key = hash_hmac( 'sha256', implode( '|', array( 'loop-text-draft-v1', $site, $account, $member, $session ) ), wp_salt( 'auth' ), true );
	return array( 'site' => $site, 'slot' => substr( hash( 'sha256', $key ), 0, 24 ), 'key' => base64_encode( $key ) );
}

// Also remove the ciphertext when WordPress renders the signed-out destination.
function agend_loop_forget_signed_out_drafts() {
	if ( is_user_logged_in() ) {
		return;
	}
	$prefix = 'agend-loop-draft:' . substr( hash( 'sha256', home_url( '/' ) ), 0, 16 ) . ':';
	wp_print_inline_script_tag( 'try { for (const k of Object.keys(localStorage)) if (k.startsWith(' . wp_json_encode( $prefix ) . ')) localStorage.removeItem(k); } catch {}' );
}
add_action( 'login_footer', 'agend_loop_forget_signed_out_drafts' );
add_action( 'wp_footer', 'agend_loop_forget_signed_out_drafts' );
