<?php
defined( 'ABSPATH' ) || exit;

function agend_loop_conversation_denied(): WP_Error {
	return new WP_Error( 'community_access', 'This conversation is available to committee members.', array( 'status' => 403 ) );
}

/** Never return upstream bodies or emit private conversation payloads in the site log. */
function agend_loop_conversation_request( $method, $path, $args ) {
	if ( ! defined( 'AGEND_APPS_CORE_VERSION' ) || version_compare( AGEND_APPS_CORE_VERSION, '1.106.0', '<' ) ) {
		return new WP_Error( 'community_configuration', 'Update Agend Apps Core to 1.106.0 or later to connect Loop.', array( 'status' => 503 ) );
	}
	$args['private_payload'] = true;
	// A busy conversation must not make Core pause the site's other Agend features.
	$args['isolated_rate_limit'] = true;
	$result = agend_apps_api()->request( $method, $path, $args );
	$bearer = $args['bearer_token'] ?? '';
	if ( '' !== $bearer && 401 === agend_loop_conversation_error_status( $result ) ) {
		// Core only replaces a rejected bearer that it resolved itself. The gateway
		// authenticates before it runs a request, so repeating a write is safe.
		do_action( 'agend_apps_bearer_rejected', $bearer, 401, $path );
		$fresh = agend_apps_get_bearer_token();
		if ( '' !== $fresh && $fresh !== $bearer ) {
			$args['bearer_token'] = $fresh;
			$result = agend_apps_api()->request( $method, $path, $args );
		}
	}
	return is_wp_error( $result ) ? agend_loop_conversation_gateway_error( $result ) : $result;
}

function agend_loop_conversation_error_status( $result ): int {
	$data = is_wp_error( $result ) ? $result->get_error_data() : null;
	return is_array( $data ) ? (int) ( $data['status_code'] ?? $data['status'] ?? 0 ) : 0;
}

function agend_loop_conversation_gateway_error( WP_Error $error ): WP_Error {
	$status = agend_loop_conversation_error_status( $error );
	if ( in_array( $status, array( 401, 403, 404, 409 ), true ) ) {
		return agend_loop_conversation_denied();
	}
	$status = in_array( $status, array( 400, 422, 429 ), true ) ? $status : 503;
	return new WP_Error( 'community_request_failed', 'Loop could not complete the request.', array( 'status' => $status ) );
}

function agend_loop_conversation_channels() {
	$bearer = agend_apps_get_bearer_token();
	if ( '' === $bearer ) {
		return agend_loop_conversation_denied();
	}
	$result = agend_loop_conversation_request( 'GET', '/loop/me/channels', array( 'bearer_token' => $bearer ) );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	if ( ! is_array( $result['data'] ?? null ) ) {
		return new WP_Error( 'community_unavailable', 'The channel directory is unavailable.', array( 'status' => 502 ) );
	}
	return array_values( array_filter( $result['data'], static function ( $row ) {
		return isset( $row['id'], $row['name'] ) && 'private' === ( $row['privacy'] ?? '' ) && empty( $row['is_archived'] );
	} ) );
}

function agend_loop_conversation_access( $id ) {
	$channels = agend_loop_conversation_channels();
	if ( is_wp_error( $channels ) ) {
		return $channels;
	}
	foreach ( $channels as $channel ) {
		if ( $channel['id'] === $id ) {
			return $channel;
		}
	}
	return agend_loop_conversation_denied();
}

// Public connection settings are installed alongside the Core gateway connection.
// Never publish an arbitrary legacy JWT or an sb_secret key as the browser key.
function agend_loop_conversation_public_key( $key ): bool {
	if ( str_starts_with( $key, 'sb_publishable_' ) ) {
		return true;
	}
	$claims = agend_loop_conversation_claims( $key );
	return 'anon' === ( $claims['role'] ?? '' );
}

function agend_loop_conversation_claims( $token ): array {
	$parts = explode( '.', $token );
	if ( 3 !== count( $parts ) ) {
		return array();
	}
	$json = base64_decode( strtr( $parts[1], '-_', '+/' ), true );
	return $json ? (array) json_decode( $json, true ) : array();
}

function agend_loop_conversation_session( $request ) {
	$channel = agend_loop_conversation_access( $request['channel'] );
	if ( is_wp_error( $channel ) ) {
		return $channel;
	}
	$session = agend_loop_wordpress_session();
	return is_wp_error( $session ) ? $session : $session + array( 'channel' => $channel['id'], 'name' => $channel['name'] );
}

/** The organisation behind the site's API key. A key never moves between organisations. */
function agend_loop_conversation_account() {
	$cache_key = 'agend_loop_account_' . hash_hmac( 'sha256', Agend_Apps_Settings::get_root_url() . '|' . Agend_Apps_Settings::get_api_key(), wp_salt( 'auth' ) );
	$account = get_transient( $cache_key );
	if ( is_string( $account ) && wp_is_uuid( $account ) ) {
		return $account;
	}
	$health = agend_loop_conversation_request( 'GET', '/health', array( 'unattended' => true ) );
	if ( is_wp_error( $health ) ) {
		return $health;
	}
	$account = $health['data']['account_id'] ?? '';
	if ( wp_is_uuid( $account ) ) {
		set_transient( $cache_key, $account, HOUR_IN_SECONDS );
	}
	return $account;
}

function agend_loop_wordpress_session() {
	$connection = agend_loop_conversation_connection();
	$url = $connection['url'];
	$key = $connection['key'];
	if ( ! $url || ! agend_loop_conversation_public_key( $key ) ) {
		return new WP_Error( 'community_configuration', 'The site administrator needs to connect Loop.', array( 'status' => 503 ) );
	}
	$account = agend_loop_conversation_account();
	if ( is_wp_error( $account ) ) {
		return $account;
	}
	$bearer = agend_apps_get_bearer_token();
	if ( ! wp_is_uuid( $account ) || '' === $bearer ) {
		return agend_loop_conversation_denied();
	}
	$claims = agend_loop_conversation_claims( $bearer );
	$member = $claims['sub'] ?? '';
	if ( ! wp_is_uuid( $member ) ) {
		return agend_loop_conversation_denied();
	}
	$now = time();
	// The database refuses this token once its parent Agend session ends.
	$cache_key = 'agend_loop_wp_' . hash( 'sha256', $account . $member . ( $claims['session_id'] ?? '' ) . wp_get_session_token() );
	$token = get_transient( $cache_key );
	$expiry = agend_loop_wordpress_session_expiry( $token, $member, $account );
	if ( $expiry <= $now + 90 ) {
		$mint = agend_loop_conversation_request( 'POST', '/mobile/me/session', array(
			'bearer_token' => $bearer, 'body' => array( 'account_id' => $account, 'purpose' => 'wordpress_loop' ),
		) );
		if ( is_wp_error( $mint ) ) {
			return $mint;
		}
		$token = $mint['data']['access_token'] ?? '';
		$expiry = agend_loop_wordpress_session_expiry( $token, $member, $account );
		$now = time();
		if ( $expiry <= $now ) {
			return agend_loop_conversation_denied();
		}
		set_transient( $cache_key, $token, $expiry - $now );
	}
	return array( 'draft' => agend_loop_draft_session( $account, $member ), 'token' => $token, 'expires_in' => $expiry - $now,
		'url' => $url, 'key' => $key, 'member' => $member, 'account' => $account );
}

/** Only forward an account-bound browser credential returned by the gateway. */
function agend_loop_wordpress_session_expiry( $token, $member, $account ): int {
	$claims = is_string( $token ) ? agend_loop_conversation_claims( $token ) : array();
	if ( 'wordpress_loop' !== ( $claims['role'] ?? null )
		|| 'wordpress_loop' !== ( $claims['mobile_purpose'] ?? null )
		|| 'agend-mobile' !== ( $claims['aud'] ?? null )
		|| 'member' !== ( $claims['mobile_scope'] ?? null )
		|| 2 !== ( $claims['mobile_contract_version'] ?? null )
		|| $member !== ( $claims['sub'] ?? null )
		|| $account !== ( $claims['mobile_account_id'] ?? null )
		|| ! is_int( $claims['exp'] ?? null ) ) {
		return 0;
	}
	return $claims['exp'];
}

function agend_loop_conversation_post( $request ) {
	$channel = agend_loop_conversation_access( $request['channel'] );
	if ( is_wp_error( $channel ) ) {
		return $channel;
	}
	$body = $request->get_json_params();
	$content = is_string( $body['content'] ?? null ) ? trim( $body['content'] ) : '';
	$parent = $body['parent'] ?? null;
	$attachments = $body['attachments'] ?? array();
	if ( ! agend_loop_attachment_ids( $attachments ) ) {
		return agend_loop_attachment_invalid();
	}
	if ( ( '' === $content && ! $attachments ) || mb_strlen( $content ) > 10000 || ( null !== $parent && ( ! is_string( $parent ) || ! wp_is_uuid( $parent ) ) ) ) {
		return new WP_Error( 'invalid_message', 'Enter a message of up to 10,000 characters.', array( 'status' => 400 ) );
	}
	$auth = array( 'bearer_token' => agend_apps_get_bearer_token() );
	if ( '' === $auth['bearer_token'] ) {
		return agend_loop_conversation_denied();
	}
	if ( $attachments || isset( $body['request_id'] ) ) {
		return agend_loop_attachment_post( $channel['id'], $parent, $content, $body, $auth );
	}
	if ( $parent ) {
		$thread = agend_loop_conversation_request( 'GET', '/loop/threads/' . $parent, $auth );
		if ( is_wp_error( $thread ) ) {
			return $thread;
		}
		if ( ( $thread['data']['channel_id'] ?? '' ) !== $channel['id'] ) {
			return agend_loop_conversation_denied();
		}
		$path = '/loop/threads/' . $parent . '/messages';
		$args = array( 'content' => $content );
	} else {
		$path = '/loop/threads';
		$args = array( 'channel_id' => $channel['id'], 'title' => mb_substr( $content, 0, 200 ), 'content' => $content );
	}
	$result = agend_loop_conversation_request( 'POST', $path, $auth + array( 'body' => $args ) );
	return is_wp_error( $result ) ? $result : array( 'id' => $result['data']['thread_id'] ?? $result['data']['id'] );
}

add_action( 'rest_api_init', static function () {
	$member = static function () { return is_user_logged_in() && function_exists( 'agend_apps_get_bearer_token' ); };
	register_rest_route( 'agend-loop/v1', '/channels', array(
		'methods' => 'GET', 'permission_callback' => static function () use ( $member ) { return $member() && current_user_can( 'edit_posts' ); },
		'callback' => 'agend_loop_conversation_channels',
	) );
	foreach ( array( 'session', 'post', 'profile' ) as $operation ) {
		register_rest_route( 'agend-loop/v1', '/channels/(?P<channel>[a-f0-9-]{36})/' . $operation, array(
			'methods' => 'POST', 'permission_callback' => $member, 'callback' => 'agend_loop_conversation_' . $operation,
		) );
	}
} );

/** Connection details for the member who loaded the page. */
function agend_loop_member_attributes(): string {
	return sprintf( 'data-user="%d" data-nonce-url="%s" data-nonce="%s"', get_current_user_id(),
		esc_url( admin_url( 'admin-ajax.php?action=rest-nonce' ) ), esc_attr( wp_create_nonce( 'wp_rest' ) ) );
}

// A page can renew its nonce after someone else signs in on the same browser.
// Refuse it, so one member's page never reads or posts as another member.
add_filter( 'rest_request_before_callbacks', 'agend_loop_require_page_member', 10, 3 );
function agend_loop_require_page_member( $response, $handler, $request ) {
	if ( is_wp_error( $response ) || 'POST' !== $request->get_method() || ! is_user_logged_in()
		|| ! str_starts_with( $request->get_route(), '/agend-loop/v1/' )
		|| (string) get_current_user_id() === (string) $request->get_header( 'X-Agend-Loop-User' ) ) {
		return $response;
	}
	return new WP_Error( 'loop_member_changed', 'You are signed in as a different member. Reload this page to continue.', array( 'status' => 403 ) );
}

add_filter( 'rest_post_dispatch', static function ( $response, $server, $request ) {
	if ( str_starts_with( $request->get_route(), '/agend-loop/v1/' ) ) {
		$response->header( 'Cache-Control', 'private, no-store' );
		$response->header( 'Vary', 'Cookie' );
	}
	return $response;
}, 10, 3 );
