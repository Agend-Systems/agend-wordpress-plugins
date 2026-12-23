<?php
/**
 * The approved mapping. Each save is a new revision; earlier ones are kept.
 *
 * @package Agend_WP_Fusion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Reads and publishes the mapping. */
final class Agend_WP_Fusion_Settings {
	const OPTION   = 'agend_wp_fusion_settings';
	const HISTORY  = 'agend_wp_fusion_history';
	const MODES    = array( 'off', 'preview', 'live' );
	const STATUSES = array( 'active', 'grace', 'pending', 'lapsed', 'expired', 'cancelled', 'none' );
	const EVENTS   = array( 'created', 'renewed', 'reinstated', 'grace_started', 'lapsed', 'cancelled', 'seat_added', 'seat_removed' );

	/** Gets the current revision. Nothing is mapped until someone maps it. */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );
		return array_merge(
			array(
				'revision'     => 0,
				'mode'         => 'off',
				'account_id'   => '',
				'tiers'        => array(),
				'statuses'     => array(),
				'events'       => array(),
				'reminders'    => array(),
				'send_hour'    => 9,
				'adopt'        => false,
				'consent'      => 1,
				'number_field' => '',
				'published_at' => 0,
				'published_by' => 0,
			),
			is_array( $stored ) ? $stored : array()
		);
	}

	/**
	 * Publishes a revision.
	 *
	 * @param array $input   Proposed settings.
	 * @param int   $user_id Approver.
	 * @return array|WP_Error
	 */
	public static function publish( array $input, int $user_id ) {
		$current = self::get();
		$next    = self::clean( $input, $current );
		if ( 'live' === $next['mode'] ) {
			$problems = Agend_WP_Fusion_Gateway::problems( $next );
			if ( $problems ) {
				return new WP_Error( 'not_ready', implode( ' ', $problems ) );
			}
		}
		$next['revision']     = (int) $current['revision'] + 1;
		$next['published_at'] = time();
		$next['published_by'] = $user_id;
		$history              = get_option( self::HISTORY, array() );
		$history              = is_array( $history ) ? $history : array();
		if ( $current['revision'] ) {
			$history[ (int) $current['revision'] ] = $current;
		}
		update_option( self::HISTORY, array_slice( $history, -20, null, true ), false );
		update_option( self::OPTION, $next, false );
		return $next;
	}

	/**
	 * Returns to an earlier mapping, in preview, so it is checked before it writes.
	 *
	 * @param int $revision Earlier revision.
	 * @param int $user_id  Approver.
	 * @return array|WP_Error
	 */
	public static function restore( int $revision, int $user_id ) {
		$history = get_option( self::HISTORY, array() );
		if ( ! isset( $history[ $revision ] ) ) {
			return new WP_Error( 'not_found', __( 'That mapping is no longer kept.', 'agend-wp-fusion' ) );
		}
		return self::publish( array( 'mode' => 'preview' ) + $history[ $revision ], $user_id );
	}

	/** Remembers which organisation this site's key belongs to, once. */
	public static function bind( string $account_id ): void {
		$stored = self::get();
		if ( '' === $stored['account_id'] && '' !== $account_id ) {
			$stored['account_id'] = $account_id;
			update_option( self::OPTION, $stored, false );
		}
	}

	/** Keeps known keys and tag ids only. */
	private static function clean( array $input, array $current ): array {
		$tags      = static fn( $value ): array => array_values( array_unique( array_filter( array_map( 'strval', (array) $value ), 'strlen' ) ) );
		$group     = static fn( $values, ?array $allowed ): array => array_filter( array_map( $tags, null === $allowed ? (array) $values : array_intersect_key( (array) $values, array_flip( $allowed ) ) ) );
		$mode      = (string) ( $input['mode'] ?? 'off' );
		$reminders = array();
		foreach ( (array) ( $input['reminders'] ?? array() ) as $days => $value ) {
			if ( (int) $days > 0 && $tags( $value ) ) {
				$reminders[ (int) $days ] = $tags( $value );
			}
		}
		krsort( $reminders );
		return array(
			'mode'         => in_array( $mode, self::MODES, true ) ? $mode : 'off',
			'account_id'   => $current['account_id'],
			'tiers'        => $group( $input['tiers'] ?? array(), null ),
			'statuses'     => $group( $input['statuses'] ?? array(), self::STATUSES ),
			'events'       => $group( $input['events'] ?? array(), self::EVENTS ),
			'reminders'    => $reminders,
			'send_hour'    => max( 0, min( 23, (int) ( $input['send_hour'] ?? 9 ) ) ),
			'adopt'        => ! empty( $input['adopt'] ),
			'consent'      => 2 === (int) ( $input['consent'] ?? 1 ) ? 2 : 1,
			'number_field' => sanitize_text_field( (string) ( $input['number_field'] ?? '' ) ),
		);
	}
}
