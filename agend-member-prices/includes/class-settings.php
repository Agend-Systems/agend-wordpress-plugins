<?php
/**
 * Saved rules. Each save is a revision, kept so an order can be traced to the rules that priced it.
 *
 * @package Agend_Member_Prices
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Settings. */
final class Agend_Member_Prices_Settings {
	const OPTION  = 'agend_member_prices_settings';
	const HISTORY = 'agend_member_prices_history';
	const MODES   = array( 'off', 'compare', 'live' );

	/** Gets the settings. */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );
		return ( is_array( $stored ) ? $stored : array() ) + array(
			'mode'         => 'off',
			'stack'        => false,
			'skip_on_sale' => false,
			'plans'        => array(),
			'rules'        => array(),
			'excluded'     => array(),
			'revision'     => 0,
			'saved_at'     => 0,
			'saved_by'     => 0,
		);
	}

	/** Checks prices are in force. */
	public static function live(): bool {
		return 'live' === self::get()['mode'];
	}

	/**
	 * Saves changed settings as a new revision.
	 *
	 * @param array $changes Changed keys.
	 * @param int   $user_id Who approved them.
	 */
	public static function save( array $changes, int $user_id ): array {
		$current = self::get();
		$next    = self::clean( $changes + $current );
		$history = get_option( self::HISTORY, array() );
		$history = is_array( $history ) ? $history : array();
		if ( $current['revision'] ) {
			$history[ (int) $current['revision'] ] = $current;
		}
		$next += array(
			'revision' => (int) $current['revision'] + 1,
			'saved_at' => time(),
			'saved_by' => $user_id,
		);
		update_option( self::HISTORY, array_slice( $history, -20, null, true ), false );
		update_option( self::OPTION, $next, true );
		return $next;
	}

	/** Keeps known values only. */
	private static function clean( array $input ): array {
		$rules = array();
		foreach ( (array) $input['rules'] as $rule ) {
			$value = (float) ( $rule['value'] ?? 0 );
			$type  = 'percentage' === ( $rule['type'] ?? '' ) ? 'percentage' : 'amount';
			$tier  = (string) ( $rule['tier'] ?? '' );
			if ( '' === $tier || $value <= 0 || ( 'percentage' === $type && $value > 100 ) ) {
				continue;
			}
			$rules[] = array(
				'id'         => (string) ( $rule['id'] ?? wp_generate_uuid4() ),
				'tier'       => $tier,
				'who'        => in_array( $rule['who'] ?? '', array( 'own', 'seat' ), true ) ? $rule['who'] : 'any',
				'products'   => array_values( array_filter( array_map( 'absint', (array) ( $rule['products'] ?? array() ) ) ) ),
				'categories' => array_values( array_filter( array_map( 'absint', (array) ( $rule['categories'] ?? array() ) ) ) ),
				'type'       => $type,
				'value'      => $value,
			);
		}
		return array(
			'mode'         => in_array( $input['mode'], self::MODES, true ) ? $input['mode'] : 'off',
			'stack'        => ! empty( $input['stack'] ),
			'skip_on_sale' => ! empty( $input['skip_on_sale'] ),
			'plans'        => array_filter( array_map( 'strval', (array) $input['plans'] ), 'strlen' ),
			'rules'        => $rules,
			'excluded'     => array_values( array_filter( array_map( 'absint', (array) $input['excluded'] ) ) ),
		);
	}
}
