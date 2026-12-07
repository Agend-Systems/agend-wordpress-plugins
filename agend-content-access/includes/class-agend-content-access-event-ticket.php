<?php
/**
 * Conditions for the restricted tickets of the event detail being rendered.
 *
 * @package Agend_Content_Access
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Agend_Content_Access_Event_Ticket {
	const PROVIDER = 'agend_event_ticket';

	/** Both choices are local vocabulary and require no catalogue lookup. */
	public static function conditions(): array {
		return array(
			'eligible' => __( "Eligible for this event's restricted ticket", 'agend-content-access' ),
			'not_eligible' => __( "Not yet eligible for this event's restricted ticket", 'agend-content-access' ),
		);
	}

	/**
	 * A missing link, an outage or a ticket without an audience is not eligible.
	 * Every section is removed before HTML is sent by the existing rule engine.
	 */
	public static function facts( bool $anonymous = false ): array {
		if ( ! class_exists( 'Agend_Apps_Records_Event_Eligibility' ) ) {
			return array( 'eligible' => false );
		}
		if ( '' !== Agend_Apps_Records_Event_Eligibility::current_slug() ) {
			Agend_Apps_Records_Event_Eligibility::mark_uncacheable();
		}
		return array( 'eligible' => ! $anonymous && Agend_Apps_Records_Event_Eligibility::eligible() );
	}
}
