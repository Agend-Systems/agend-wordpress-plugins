<?php
/**
 * The plans a shopper holds, read from Agend with the site key.
 *
 * @package Agend_Member_Prices
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Reads and briefly keeps a person's memberships. */
final class Agend_Member_Prices_Standing {
	const LINK  = '_agend_apps_contact_id';
	const KEPT  = '_agend_member_prices_standing';
	const FRESH = 10 * MINUTE_IN_SECONDS;

	/** Forgets a person as soon as Agend says their membership changed. */
	public static function register(): void {
		add_action( 'agend_apps_webhook_received', array( __CLASS__, 'forget' ), 10, 2 );
	}

	/**
	 * Gets a shopper's memberships.
	 *
	 * @param int $user_id WordPress user.
	 * @param int $age     Oldest answer to accept, in seconds.
	 * @return array|WP_Error Memberships. Empty for a visitor or a person with no link to Agend.
	 */
	public static function of( int $user_id, int $age = self::FRESH ) {
		$contact = $user_id ? (string) get_user_meta( $user_id, self::LINK, true ) : '';
		if ( '' === $contact ) {
			return array();
		}
		$kept = get_user_meta( $user_id, self::KEPT, true );
		if ( is_array( $kept ) && ( $kept['contact'] ?? '' ) === $contact && time() - (int) $kept['at'] <= $age ) {
			return $kept['failed'] ? new WP_Error( 'standing_unknown' ) : $kept['holdings'];
		}
		$holdings = self::read( $contact );
		update_user_meta(
			$user_id,
			self::KEPT,
			array(
				'contact'  => $contact,
				// A failure is kept for half a minute, so a slow Agend does not slow every page.
				'at'       => is_wp_error( $holdings ) ? time() - self::FRESH + 30 : time(),
				'failed'   => is_wp_error( $holdings ),
				'holdings' => is_wp_error( $holdings ) ? array() : $holdings,
			)
		);
		return $holdings;
	}

	/** Reads the memberships that cover a contact. */
	private static function read( string $contact ) {
		$answer = agend_apps_api()->request(
			'GET',
			'/crm/contacts/' . rawurlencode( $contact ) . '/memberships',
			array(
				'unattended'      => true,
				'private_payload' => true,
			)
		);
		$rows   = is_array( $answer ) ? $answer['data'] ?? $answer : null;
		if ( ! is_array( $rows ) ) {
			return new WP_Error( 'standing_unknown' );
		}
		$holdings = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || empty( $row['tier_id'] ) || empty( $row['status'] ) ) {
				return new WP_Error( 'standing_unknown' );
			}
			$holdings[] = array(
				'tier'   => (string) $row['tier_id'],
				'status' => (string) $row['status'],
				'seat'   => ! empty( $row['via_seat'] ),
			);
		}
		return $holdings;
	}

	/**
	 * Drops what is kept about the people a change names. A company change can name many.
	 *
	 * @param string $type     Event type.
	 * @param array  $envelope Delivery.
	 */
	public static function forget( $type, $envelope ): void {
		if ( ! preg_match( '/^crm\.(membership|seat)\./', (string) $type ) ) {
			return;
		}
		$data     = (array) ( $envelope['data'] ?? array() );
		$contacts = array_filter( array_merge( array( $data['contact_id'] ?? '' ), (array) ( $data['seat_contact_ids'] ?? array() ) ), 'is_string' );
		foreach ( array_filter( $contacts ) as $contact ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery -- The only link between a person and Agend.
			foreach ( get_users( array( 'meta_key' => self::LINK, 'meta_value' => $contact, 'fields' => 'ID' ) ) as $user_id ) {
				delete_user_meta( (int) $user_id, self::KEPT );
			}
		}
	}

	/** Lists the plans by id, for the settings page. */
	public static function plans() {
		$answer = agend_apps_api()->request(
			'GET',
			'/crm/tiers',
			array(
				'query'      => array( 'includeInactive' => 'true' ),
				'unattended' => true,
			)
		);
		$rows   = is_array( $answer ) ? $answer['data'] ?? $answer : null;
		return is_array( $rows ) ? array_column( $rows, 'name', 'id' ) : new WP_Error( 'plans_unknown' );
	}
}
