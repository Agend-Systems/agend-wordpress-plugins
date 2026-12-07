<?php
defined( 'ABSPATH' ) || exit;

/** Read the project's existing Data API as the viewer or as the public role. */
function agend_loop_profile_rows( $connection, $table, $filters, $token = '' ): array {
	$base = defined( 'AGEND_LOOP_SUPABASE_INTERNAL_URL' ) ? AGEND_LOOP_SUPABASE_INTERNAL_URL : $connection['url'];
	$base = agend_loop_profile_origin( $base, array( 'host.docker.internal', 'localhost', '127.0.0.1' ) );
	if ( ! $base ) {
		return array();
	}
	$headers = array( 'apikey' => $connection['key'], 'Cache-Control' => 'no-store' );
	if ( '' !== $token ) {
		$headers['Authorization'] = 'Bearer ' . $token;
	}
	$url = $base . '/rest/v1/' . $table . '?' . http_build_query( $filters, '', '&', PHP_QUERY_RFC3986 );
	$response = wp_remote_get( $url, array(
		'headers' => $headers,
		'timeout' => 3,
		'redirection' => 0,
		'limit_response_size' => 65536,
	) );
	if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return array();
	}
	$body = ltrim( wp_remote_retrieve_body( $response ) );
	$rows = '[' === ( $body[0] ?? '' ) ? json_decode( $body, true ) : null;
	return is_array( $rows ) ? $rows : array();
}

function agend_loop_profile_origin( $base, $local_hosts ): string {
	$url = wp_parse_url( $base );
	$scheme = $url['scheme'] ?? '';
	$host = $url['host'] ?? '';
	if ( ! $host || ( 'https' !== $scheme && ! ( 'http' === $scheme && in_array( $host, $local_hosts, true ) ) )
		|| isset( $url['user'] ) || isset( $url['pass'] ) || isset( $url['query'] ) || isset( $url['fragment'] )
		|| ! in_array( $url['path'] ?? '', array( '', '/' ), true ) ) {
		return '';
	}
	return untrailingslashit( $base );
}

function agend_loop_profile_directory_origin(): string {
	if ( defined( 'AGEND_LOOP_DIRECTORY_URL' ) ) {
		return agend_loop_profile_origin( AGEND_LOOP_DIRECTORY_URL, array( 'localhost', '127.0.0.1' ) );
	}
	$gateway_host = wp_parse_url( Agend_Apps_Settings::get_root_url(), PHP_URL_HOST );
	$origins = array(
		'api.agend.com.au' => 'https://directory.agend.com.au',
		'api.agend.info' => 'https://directory.agend.info',
		'api.agend.dev' => 'https://directory.agend.dev',
	);
	return $origins[ $gateway_host ] ?? '';
}

function agend_loop_profile_directory_reachable( $origin, $path, $timeout ): bool {
	// Directory owns its page switches. Confirm the actual page is public without forwarding any credentials.
	$response = wp_remote_request( $origin . $path, array(
		'method' => 'HEAD',
		'headers' => array( 'Accept' => 'text/html', 'Cache-Control' => 'no-cache' ),
		'timeout' => $timeout,
		'redirection' => 0,
	) );
	return ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response )
		&& 1 === preg_match( '/\Atext\/html(?:\s*;|\z)/i', wp_remote_retrieve_header( $response, 'Content-Type' ) );
}

function agend_loop_profile_listing( $rows, $public_origin ): ?array {
	$origin = defined( 'AGEND_LOOP_DIRECTORY_INTERNAL_URL' )
		? agend_loop_profile_origin( AGEND_LOOP_DIRECTORY_INTERNAL_URL, array( 'host.docker.internal', 'localhost', '127.0.0.1' ) )
		: $public_origin;
	if ( ! $public_origin || ! $origin ) {
		return null;
	}

	$default_listings = array();
	$named_listings = array();
	foreach ( $rows as $row ) {
		$account = $row['account']['slug'] ?? '';
		$slug = $row['listing']['slug'] ?? '';
		$directory = $row['listing']['directory'] ?? array();
		$path = $directory['path'] ?? '';
		if ( ! is_string( $account ) || ! preg_match( '/\A[a-z0-9][a-z0-9_-]*\z/i', $account )
			|| ! is_string( $slug ) || ! preg_match( '/\A[a-z0-9][a-z0-9_-]*\z/i', $slug )
			|| ! is_string( $path ) || ! preg_match( '/\A[a-z][a-z0-9-]{1,39}\z/', $path ) || wp_is_uuid( $path ) ) {
			continue;
		}
		$listing_path = '/' . $account . '/' . $path . '/listing/' . $slug;
		$show_badges = true === ( $row['show_badges'] ?? false );
		if ( true === ( $directory['is_default'] ?? false ) ) {
			$default_listings[ $listing_path ] ??= $show_badges;
		} else {
			$named_listings[ $listing_path ] ??= $show_badges;
		}
	}

	$deadline = hrtime( true ) / 1e9 + 3;
	foreach ( $default_listings + $named_listings as $path => $show_badges ) {
		$remaining = $deadline - hrtime( true ) / 1e9;
		// The WordPress HTTP transport can round subsecond timeouts up to one second.
		if ( $remaining < 1 ) {
			break;
		}
		if ( agend_loop_profile_directory_reachable( $origin, $path, $remaining ) ) {
			return array( 'path' => $path, 'show_badges' => $show_badges );
		}
	}
	return null;
}

function agend_loop_conversation_profile( $request ) {
	$body = $request->get_json_params();
	$message = $body['message'] ?? '';
	$session = is_string( $message ) && wp_is_uuid( $message ) ? agend_loop_conversation_session( $request ) : null;
	if ( ! $session || is_wp_error( $session ) ) {
		return array( 'badges' => array(), 'directoryUrl' => null );
	}
	return agend_loop_profile_enrichment( $session, $message, static function () use ( $message ) {
		$eligibility = agend_loop_dm_request( 'eligibility', array( 'message' => $message ) );
		return ! is_wp_error( $eligibility ) && true === ( $eligibility['can_start'] ?? null );
	} );
}

function agend_loop_profile_enrichment( $session, $message, $can_message = null ): array {
	$result = array( 'badges' => array(), 'directoryUrl' => null );
	$account = agend_loop_conversation_claims( $session['token'] )['mobile_account_id'] ?? '';
	if ( ! wp_is_uuid( $account ) ) {
		return $result;
	}

	// Let the viewer's RLS session resolve the author from one visible message.
	$messages = agend_loop_profile_rows( $session, 'messages', array(
		'select' => 'author_id,channel:channels!messages_channel_id_fkey!inner(id),author:users!messages_author_id_fkey!inner(id)',
		'id' => 'eq.' . $message,
		'channel_id' => 'eq.' . $session['channel'],
		'channel.account_id' => 'eq.' . $account,
		'channel.is_archived' => 'eq.false',
		'channel.privacy' => 'eq.private',
		'author.and' => "(display_name.match.[^[:space:]\u{FEFF}],display_name.not.match.[^[:space:]<>@]+@[^[:space:]<>@]+)",
		'is_deleted' => 'eq.false',
		'system_event' => 'is.null',
		'limit' => 1,
	), $session['token'] );
	$author = $messages[0]['author_id'] ?? '';
	if ( ! wp_is_uuid( $author ) ) {
		return $result;
	}
	$memberships = agend_loop_profile_rows( $session, 'channel_memberships', array(
		'select' => 'user_id',
		'channel_id' => 'eq.' . $session['channel'],
		'user_id' => 'eq.' . $author,
		'limit' => 1,
	), $session['token'] );
	if ( $author !== ( $memberships[0]['user_id'] ?? null ) ) {
		return $result;
	}

	if ( $can_message && $author !== ( $session['member'] ?? null ) && $can_message() ) {
		$result['canMessage'] = true;
	}

	// The scoped public view already checks approval, publication, expiry and deletion.
	$directory_origin = agend_loop_profile_directory_origin();
	$listing = agend_loop_profile_listing( agend_loop_profile_rows( $session, 'member_listings', array(
		'select' => 'show_badges,account:accounts!inner(slug),listing:directory_scoped_public_listings!inner(slug,directory:directory_routes!inner(path,is_default))',
		'account_id' => 'eq.' . $account,
		'user_id' => 'eq.' . $author,
		'listing.account_id' => 'eq.' . $account,
		'listing.listed' => 'eq.true',
		'listing.directory.account_id' => 'eq.' . $account,
		'listing.directory.visibility' => 'eq.public',
		'order' => 'listing_id.asc',
	) ), $directory_origin );
	if ( ! $listing ) {
		return $result;
	}
	$result['directoryUrl'] = $directory_origin . $listing['path'];
	if ( $listing['show_badges'] ) {
		$badges = agend_loop_profile_rows( $session, 'user_badges', array(
			'select' => 'badge_name,course:courses!inner(id)',
			'user_id' => 'eq.' . $author,
			'is_public' => 'eq.true',
			'course.owner_account_id' => 'eq.' . $account,
			'order' => 'badge_name.asc',
		) );
		foreach ( $badges as $badge ) {
			$name = $badge['badge_name'] ?? null;
			if ( is_string( $name ) && '' !== trim( $name ) ) {
				$result['badges'][] = trim( $name );
			}
		}
		$result['badges'] = array_values( array_unique( $result['badges'] ) );
	}
	return $result;
}
