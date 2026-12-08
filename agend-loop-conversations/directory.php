<?php
defined( 'ABSPATH' ) || exit;

function agend_loop_reader_url( $url ) {
	$args = array();
	foreach ( array( 'loop_channel', 'loop_thread', 'loop_message' ) as $key ) {
		$value = $_GET[ $key ] ?? null;
		if ( is_string( $value ) && wp_is_uuid( $value ) ) {
			$args[ $key ] = $value;
		}
	}
	return add_query_arg( $args, $url );
}

function agend_loop_connection_attributes( $id ) {
	return sprintf(
		'data-saved-url="%s" data-attachments-url="%s" data-safety-url="%s" data-channel="%s" data-session-url="%s" data-post-url="%s" data-profile-url="%s" data-nonce-url="%s" data-nonce="%s"',
		esc_url( rest_url( 'agend-loop/v1/saved-items' ) ), esc_url( rest_url( 'agend-loop/v1/attachments' ) ), esc_url( rest_url( 'agend-loop/v1/safety' ) ), esc_attr( $id ), esc_url( rest_url( 'agend-loop/v1/channels/' . $id . '/session' ) ),
		esc_url( rest_url( 'agend-loop/v1/channels/' . $id . '/post' ) ), esc_url( rest_url( 'agend-loop/v1/channels/' . $id . '/profile' ) ),
		esc_url( admin_url( 'admin-ajax.php?action=rest-nonce' ) ), esc_attr( wp_create_nonce( 'wp_rest' ) )
	);
}

function agend_loop_placement_channels( $blocks ) {
	$channels = array();
	foreach ( $blocks as $block ) {
		if ( 'agend/loop-conversation' === $block['blockName'] ) {
			$channels[] = $block['attrs']['channel'] ?? '';
		}
		if ( ! empty( $block['innerBlocks'] ) ) {
			$channels = array_merge( $channels, agend_loop_placement_channels( $block['innerBlocks'] ) );
		}
	}
	return $channels;
}

function agend_loop_committee_placements( $pages ) {
	$placements = array();
	foreach ( wp_parse_id_list( $pages ) as $id ) {
		$page = get_post( $id );
		if ( ! $page || ! is_post_publicly_viewable( $page ) || '' !== $page->post_password ) {
			continue;
		}
		$channels = agend_loop_placement_channels( parse_blocks( $page->post_content ) );
		preg_match_all( '/' . get_shortcode_regex( array( 'agend_loop_conversation' ) ) . '/s', $page->post_content, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			if ( '[' !== $match[1] ) {
				$channels[] = shortcode_parse_atts( $match[3] )['channel'] ?? '';
			}
		}
		foreach ( $channels as $channel ) {
			if ( is_string( $channel ) && wp_is_uuid( $channel ) && ! isset( $placements[ $channel ] ) ) {
				$placements[ $channel ] = get_permalink( $page );
			}
		}
	}
	return $placements;
}

function agend_loop_committee_shell( $pages, $menu = false ) {
	$entries = '';
	foreach ( agend_loop_committee_placements( $pages ) as $channel => $url ) {
		$entries .= sprintf( '<span hidden data-loop-entry data-url="%s" %s></span>', esc_url( $url ), agend_loop_connection_attributes( $channel ) );
	}
	wp_enqueue_script( 'agend-loop-conversation' );
	wp_enqueue_style( 'agend-loop-conversation' );
	if ( $menu ) {
		return '<span data-loop-menu>' . $entries . '<span data-loop-count hidden></span></span>';
	}
	return agend_loop_dm_mount( 'link' ) . agend_loop_attention_mount( $pages, true ) . agend_loop_saved_mount( $pages ) . '<div class="agend-committees" data-loop-directory><p role="status">Loading committees…</p>' . $entries . '</div>';
}

add_shortcode( 'agend_loop_committees', static function ( $attributes ) {
	if ( ! is_user_logged_in() ) {
		return sprintf( '<a href="%s">%s</a>', esc_url( wp_login_url( get_permalink() ) ), esc_html__( 'Sign in to view your committees', 'agend-loop-conversations' ) );
	}
	return agend_loop_committee_shell( $attributes['pages'] ?? '' );
} );

function agend_loop_menu_badge( $page_id ) {
	if ( ! is_user_logged_in() || ! $page_id ) {
		return '';
	}
	$page = get_post( $page_id );
	if ( ! $page || ! is_post_publicly_viewable( $page ) || '' !== $page->post_password ) {
		return '';
	}
	if ( ! preg_match( '/' . get_shortcode_regex( array( 'agend_loop_committees' ) ) . '/s', $page->post_content, $match ) || '[' === $match[1] ) {
		return '';
	}
	return agend_loop_committee_shell( shortcode_parse_atts( $match[3] )['pages'] ?? '', true );
}

add_filter( 'nav_menu_item_title', static function ( $title, $item ) {
	return $title . ( 'post_type' === $item->type ? agend_loop_menu_badge( $item->object_id ) : '' );
}, 10, 2 );

add_filter( 'render_block_core/navigation-link', static function ( $html, $block ) {
	$badge = agend_loop_menu_badge( $block['attrs']['id'] ?? 0 );
	return '' === $badge ? $html : preg_replace_callback( '~</a>~i', static function () use ( $badge ) { return $badge . '</a>'; }, $html, 1 );
}, 10, 2 );
