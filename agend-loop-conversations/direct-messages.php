<?php
defined( 'ABSPATH' ) || exit;

function agend_loop_dm_denied(): WP_Error {
	return new WP_Error( 'private_conversation_unavailable', 'This private conversation is unavailable.', array( 'status' => 403 ) );
}

/** Translate only known WordPress actions and fields to the member-scoped gateway. */
function agend_loop_dm_route( $operation, array $body ) {
	$conversation = $body['conversation'] ?? '';
	$message = $body['message'] ?? '';
	$uuid = static fn( $value ) => is_string( $value ) && wp_is_uuid( $value );
	$base = '/loop/me/dms';
	if ( 'inbox' === $operation ) {
		$before_time = $body['beforeMessageAt'] ?? null;
		$before_id = $body['beforeConversationId'] ?? null;
		if ( null === $before_time && null === $before_id ) {
			return array( 'GET', $base, array() );
		}
		if ( ! is_string( $before_time ) || strlen( $before_time ) > 40 || ! $uuid( $before_id ) ) {
			return new WP_Error( 'invalid_private_inbox_cursor', 'This inbox page could not be loaded.', array( 'status' => 400 ) );
		}
		return array( 'GET', $base, array( 'query' => array(
			'beforeMessageAt' => $before_time,
			'beforeConversationId' => $before_id,
		) ) );
	}
	if ( 'eligibility' === $operation && $uuid( $message ) ) {
		return array( 'GET', $base . '/eligibility', array( 'query' => array( 'messageId' => $message ) ) );
	}
	if ( 'start' === $operation ) {
		if ( ! $uuid( $message ) ) {
			return agend_loop_dm_denied();
		}
	} elseif ( ! $uuid( $conversation ) ) {
		return agend_loop_dm_denied();
	} else {
		$base .= '/' . $conversation;
	}
	if ( 'transcript' === $operation ) {
		$before = $body['before'] ?? null;
		if ( null !== $before && ! $uuid( $before ) ) {
			return agend_loop_dm_denied();
		}
		return array( 'GET', $base, $before ? array( 'query' => array( 'beforeMessageId' => $before ) ) : array() );
	}
	if ( 'read' === $operation && $uuid( $message ) ) {
		return array( 'POST', $base . '/read', array( 'body' => array( 'message_id' => $message ) ) );
	}
	if ( ! in_array( $operation, array( 'start', 'send' ), true ) ) {
		return agend_loop_dm_denied();
	}
	$content = is_string( $body['content'] ?? null ) ? trim( $body['content'] ) : '';
	$request_id = $body['requestId'] ?? '';
	$attachments = $body['attachments'] ?? array();
	if ( ! agend_loop_attachment_ids( $attachments ) ) {
		return agend_loop_attachment_invalid();
	}
	if ( ( '' === $content && ! $attachments ) || mb_strlen( $content ) > 10000 || ! $uuid( $request_id ) ) {
		return new WP_Error( 'invalid_private_message', 'Enter a message of up to 10,000 characters.', array( 'status' => 400 ) );
	}
	$payload = array( 'content' => $content, 'request_id' => $request_id );
	if ( $attachments ) {
		$payload['attachments'] = $attachments;
	}
	if ( 'start' === $operation ) {
		$payload['message_id'] = $message;
	}
	return array( 'POST', $base, array( 'body' => $payload ) );
}

function agend_loop_dm_request( $operation, array $body ) {
	$route = agend_loop_dm_route( $operation, $body );
	$bearer = agend_apps_get_bearer_token();
	if ( '' === $bearer ) {
		return agend_loop_dm_denied();
	}
	if ( is_wp_error( $route ) ) {
		return $route;
	}
	list( $method, $path, $args ) = $route;
	$result = agend_loop_conversation_request( $method, $path, $args + array( 'bearer_token' => $bearer ) );
	if ( is_wp_error( $result ) ) {
		return 403 === ( $result->get_error_data()['status'] ?? null ) ? agend_loop_dm_denied() : $result;
	}
	if ( ! is_array( $result['data'] ?? null ) ) {
		return new WP_Error( 'private_conversations_unavailable', 'Private messages could not be loaded. Please try again.', array( 'status' => 502 ) );
	}
	return $result['data'];
}

add_action( 'rest_api_init', static function () {
	register_rest_route( 'agend-loop/v1', '/dms/(?P<operation>inbox|session|transcript|start|send|read)', array(
		'methods' => 'POST',
		'permission_callback' => static function () {
			return is_user_logged_in() && function_exists( 'agend_apps_get_bearer_token' );
		},
		'callback' => static function ( $request ) {
			$operation = $request->get_url_params()['operation'];
			if ( 'session' === $operation ) {
				$inbox = agend_loop_dm_request( 'inbox', array() );
				if ( is_wp_error( $inbox ) ) {
					return $inbox;
				}
				$session = agend_loop_wordpress_session();
				return is_wp_error( $session ) && 403 === ( $session->get_error_data()['status'] ?? null ) ? agend_loop_dm_denied() : $session;
			}
			$result = agend_loop_dm_request( $operation, (array) $request->get_json_params() );
			if ( 'inbox' !== $operation || is_wp_error( $result ) ) {
				return $result;
			}
			$claims = agend_loop_conversation_claims( agend_apps_get_bearer_token() );
			return array( 'conversations' => $result, 'member' => $claims['sub'] ?? null );
		},
	) );
} );

function agend_loop_dm_url( $conversation = '' ): string {
	$args = array( 'loop_inbox' => '1' );
	if ( is_string( $conversation ) && wp_is_uuid( $conversation ) ) {
		$args['loop_dm'] = $conversation;
	}
	return add_query_arg( $args, home_url( '/' ) );
}

function agend_loop_dm_mount( $mode ): string {
	wp_enqueue_style( 'agend-loop-conversation' );
	wp_enqueue_script( 'agend-loop-conversation' );
	return sprintf(
		'<div class="agend-loop-dm" data-loop-dm="%s" data-saved-url="%s" data-attachments-url="%s" data-safety-url="%s" data-endpoint="%s" data-inbox-url="%s" data-nonce-url="%s" data-nonce="%s"></div>',
		esc_attr( $mode ), esc_url( rest_url( 'agend-loop/v1/saved-items' ) ), esc_url( rest_url( 'agend-loop/v1/attachments' ) ), esc_url( rest_url( 'agend-loop/v1/safety' ) ), esc_url( rest_url( 'agend-loop/v1/dms/' ) ), esc_url( agend_loop_dm_url() ),
		esc_url( admin_url( 'admin-ajax.php?action=rest-nonce' ) ), esc_attr( wp_create_nonce( 'wp_rest' ) )
	);
}

add_shortcode( 'agend_loop_messages_link', static function () {
	return is_user_logged_in() ? agend_loop_dm_mount( 'link' ) : '';
} );

add_action( 'template_redirect', static function () {
	if ( '1' !== ( $_GET['loop_inbox'] ?? null ) || ! is_front_page() ) {
		return;
	}
	$conversation = $_GET['loop_dm'] ?? '';
	nocache_headers();
	if ( ! is_user_logged_in() ) {
		$return_url = agend_loop_dm_url( $conversation );
		foreach ( array( 'loop_dm_message', 'loop_saved_file' ) as $key ) {
			if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) && wp_is_uuid( $_GET[ $key ] ) ) {
				$return_url = add_query_arg( $key, sanitize_text_field( wp_unslash( $_GET[ $key ] ) ), $return_url );
			}
		}
		wp_safe_redirect( wp_login_url( $return_url ) );
		exit;
	}
	$inbox = agend_loop_dm_mount( 'inbox' );
	status_header( 200 );
	?>
	<!doctype html>
	<html <?php language_attributes(); ?>>
	<head>
		<meta charset="<?php bloginfo( 'charset' ); ?>">
		<meta name="viewport" content="width=device-width, initial-scale=1">
		<meta name="robots" content="noindex">
		<title><?php echo esc_html__( 'Private messages', 'agend-loop-conversations' ); ?> | <?php bloginfo( 'name' ); ?></title>
		<?php wp_head(); ?>
	</head>
	<body <?php body_class(); ?>>
	<?php wp_body_open(); ?>
	<main class="agend-loop-dm-page">
		<a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php bloginfo( 'name' ); ?></a>
		<h1><?php echo esc_html__( 'Private messages', 'agend-loop-conversations' ); ?></h1>
		<?php echo $inbox; // All generated attributes are escaped in agend_loop_dm_mount(). ?>
	</main>
	<?php wp_footer(); ?>
	</body>
	</html>
	<?php
	exit;
}, 0 );
