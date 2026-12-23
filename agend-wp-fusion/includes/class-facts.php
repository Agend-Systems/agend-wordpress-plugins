<?php
/**
 * Current membership facts, read from Agend with the site key. A webhook only says that something changed.
 *
 * @package Agend_WP_Fusion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Reads one person. */
final class Agend_WP_Fusion_Facts {
	/**
	 * Reads a person and every membership that covers them.
	 *
	 * @param string $contact_id Agend contact id.
	 * @return array|WP_Error
	 */
	public static function read( string $contact_id ) {
		$contact = self::data( agend_apps_crm_get_contact_with_site_key( $contact_id ) );
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}
		if ( ( $contact['id'] ?? '' ) !== $contact_id || empty( $contact['account_id'] ) ) {
			return new WP_Error( 'unexpected_answer' );
		}
		$rows = self::data( self::get( '/crm/contacts/' . rawurlencode( $contact_id ) . '/memberships', array() ) );
		if ( is_wp_error( $rows ) ) {
			// The person was found a moment ago, so this means Agend cannot answer the question yet.
			return new WP_Error( 404 === self::status( $rows ) ? 'agend_needs_update' : $rows->get_error_code() );
		}
		$tiers = self::tiers();
		if ( is_wp_error( $tiers ) ) {
			return $tiers;
		}
		$holdings = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || empty( $row['id'] ) || empty( $row['status'] ) ) {
				return new WP_Error( 'unexpected_answer' );
			}
			$tier       = (string) ( $row['tier_id'] ?? '' );
			$holdings[] = array(
				'id'      => (string) $row['id'],
				'tier'    => $tier,
				'code'    => (string) ( $tiers[ $tier ]['slug'] ?? $tier ),
				'status'  => (string) $row['status'],
				'renewal' => substr( (string) ( $row['renewal_date'] ?? '' ), 0, 10 ),
				'expiry'  => substr( (string) ( $row['expiry_date'] ?? '' ), 0, 10 ),
				'seat'    => ! empty( $row['via_seat'] ),
				'company' => ! empty( $row['company_id'] ),
			);
		}
		return array(
			'account_id' => (string) $contact['account_id'],
			'custom'     => (array) ( $contact['custom_fields'] ?? array() ),
			'holdings'   => $holdings,
		);
	}

	/**
	 * Lists the people who hold a seat on a company's membership.
	 *
	 * @param string $membership_id Membership id.
	 * @return string[]|WP_Error
	 */
	public static function seat_holders( string $membership_id ) {
		$rows = self::data( self::get( '/crm/seats', array( 'membershipId' => $membership_id ) ) );
		return is_wp_error( $rows ) ? $rows : array_values( array_unique( array_filter( array_column( $rows, 'contact_id' ) ) ) );
	}

	/** Gets the plans, kept for five minutes. */
	public static function tiers() {
		$cached = get_transient( 'agend_wp_fusion_tiers' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$rows = self::data( self::get( '/crm/tiers', array( 'includeInactive' => 'true' ) ) );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$tiers = array_column( $rows, null, 'id' );
		set_transient( 'agend_wp_fusion_tiers', $tiers, 5 * MINUTE_IN_SECONDS );
		return $tiers;
	}

	/** Gets the HTTP status behind an error, or 0. */
	public static function status( WP_Error $error ): int {
		$data = $error->get_error_data();
		return is_array( $data ) ? (int) ( $data['status_code'] ?? $data['status'] ?? 0 ) : 0;
	}

	/** Reads with the site key only, never a member's session. */
	private static function get( string $path, array $query ) {
		return agend_apps_api()->request(
			'GET',
			$path,
			array(
				'query'           => $query,
				'unattended'      => true,
				'private_payload' => true,
			)
		);
	}

	/** Unwraps an answer. */
	private static function data( $answer ) {
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$data = is_array( $answer ) && array_key_exists( 'data', $answer ) ? $answer['data'] : $answer;
		return is_array( $data ) ? $data : new WP_Error( 'unexpected_answer' );
	}
}
