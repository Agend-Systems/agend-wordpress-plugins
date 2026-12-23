<?php
/**
 * Member-specific ticket eligibility for server-rendered event details.
 *
 * @package Agend_Apps_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Shares the tickets panel's source, held only for this request and identity. */
class Agend_Apps_Records_Event_Eligibility {

	/** @var array<string, array|WP_Error> */
	private static array $tickets = array();

	/** Whether this request has rendered an eligibility-dependent surface. */
	private static bool $private_render = false;

	/** The current detail event, never a request parameter or an editor preview. */
	public static function current_slug(): string {
		if ( ! class_exists( 'Agend_Apps_Records_Record_Context' ) || 'event' !== Agend_Apps_Records_Record_Context::type() || true !== Agend_Apps_Records_Record_Context::extra( 'is_detail', false ) ) {
			return '';
		}
		$record = Agend_Apps_Records_Record_Context::record();
		return (string) Agend_Apps_Records_Record_Context::extra( 'slug', $record['slug'] ?? '' );
	}

	/**
	 * The same endpoint and automatic member bearer as the tickets panel.
	 * No persistent cache here: a new page load must see a just-added contact tag.
	 *
	 * @return array|WP_Error
	 */
	public static function tickets( string $slug ) {
		$bearer = function_exists( 'agend_apps_get_bearer_token' ) ? agend_apps_get_bearer_token() : '';
		$key    = $slug . ':' . get_current_user_id() . ':' . hash( 'sha256', $bearer );
		if ( ! array_key_exists( $key, self::$tickets ) ) {
			try {
				self::$tickets[ $key ] = function_exists( 'agend_apps_events_get_tickets' )
					? agend_apps_events_get_tickets( $slug )
					: new WP_Error( 'agend_tickets_unavailable' );
			} catch ( Throwable $error ) {
				self::$tickets[ $key ] = new WP_Error( 'agend_tickets_unavailable' );
			}
		}
		return self::$tickets[ $key ];
	}

	/**
	 * Restricted tickets this member may use. Only a literal gateway true admits.
	 * The gateway resolves the contact from the bearer; a WordPress login or
	 * local contact metadata alone never establishes eligibility.
	 *
	 * @return array<int, array>
	 */
	public static function eligible_tickets( string $slug ): array {
		if ( '' === $slug || is_feed() || ! function_exists( 'agend_apps_get_bearer_token' ) || '' === agend_apps_get_bearer_token() ) {
			return array();
		}
		try {
			$response = self::tickets( $slug );
			$entries  = ! is_wp_error( $response ) && is_array( $response['data'] ?? null ) ? $response['data'] : array();
			return array_values( array_filter( $entries, static function ( $entry ): bool {
				return is_array( $entry ) && is_array( $entry['audience'] ?? null ) && true === ( $entry['audience']['eligible'] ?? null );
			} ) );
		} catch ( Throwable $error ) {
			return array();
		}
	}

	/** The current member qualifies for at least one restricted ticket. */
	public static function eligible(): bool {
		return array() !== self::eligible_tickets( self::current_slug() );
	}

	/** Text after a marker line, from eligible restricted tickets only. */
	public static function note( array $record, array $extra ): string {
		if ( true !== ( $extra['is_detail'] ?? false ) ) {
			return '';
		}
		self::mark_uncacheable( (int) ( $extra['host_page_id'] ?? get_queried_object_id() ) );
		$notes = array();
		foreach ( self::eligible_tickets( (string) ( $extra['slug'] ?? $record['slug'] ?? '' ) ) as $entry ) {
			$text = $entry['ticket']['description'] ?? '';
			if ( ! is_string( $text ) ) {
				continue;
			}
			$lines = preg_split( '/\r\n|\r|\n/', $text );
			$after = false;
			$note  = array();
			foreach ( $lines as $line ) {
				if ( '[when eligible]' === strtolower( trim( $line ) ) ) {
					$after = true;
				} elseif ( $after ) {
					$note[] = $line;
				}
			}
			if ( '' !== trim( implode( "\n", $note ) ) ) {
				$notes[] = trim( implode( "\n", $note ) );
			}
		}
		// Rich text is sanitised by the field formatter; preserve plain-text lines.
		return implode( "\n", array_map( 'wpautop', $notes ) );
	}

	/** Uses the existing Content Access cache integration hook as well. */
	public static function mark_uncacheable( int $post_id = 0 ): void {
		self::$private_render = true;
		if ( 0 === $post_id ) {
			$post_id = class_exists( 'Agend_Apps_Records_Record_Context' )
				? (int) Agend_Apps_Records_Record_Context::extra( 'host_page_id', get_queried_object_id() )
				: (int) get_queried_object_id();
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! headers_sent() ) {
			header( 'Cache-Control: private, no-store' );
		}
		do_action( 'agend_content_access_uncacheable_render', $post_id );
	}

	/** The virtual page must keep personalised HTML out of the posts cache too. */
	public static function is_private_render(): bool {
		return self::$private_render;
	}

	/** Clears request state for tests and explicit request boundaries. */
	public static function reset(): void {
		self::$tickets = array();
		self::$private_render = false;
	}
}
