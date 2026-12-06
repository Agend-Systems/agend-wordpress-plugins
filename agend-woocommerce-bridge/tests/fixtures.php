<?php
/**
 * Minimal read-only WooCommerce doubles, loaded on demand by bridge tests.
 *
 * @package Agend\Tests
 */

/** Membership methods used by the collector (get_status intentionally unprefixed). */
final class Agend_Test_WC_Bridge_Membership {
	private $id;
	private $start;
	private $end;
	public function __construct( int $id, ?int $start = null, ?int $end = null ) {
		$this->id    = $id;
		$this->start = $start ?? strtotime( '2026-01-01 UTC' );
		$this->end   = $end;
	}
	public function get_id(): int {
		return $this->id;
	}
	public function get_user_id(): int {
		return 10;
	}
	public function get_plan_id(): int {
		return 30;
	}
	public function get_status(): string {
		return 'active';
	}
	public function get_start_date( $format ) {
		unset( $format );
		return $this->start;
	}
	public function get_end_date( $format ) {
		unset( $format );
		return $this->end ?? false;
	}
}

/** Team methods used by the collector. */
final class Agend_Test_WC_Bridge_Team {
	public function get_id(): int {
		return 42;
	}
	public function get_plan_id(): int {
		return 31;
	}
}

/** Subscription methods used by capture and collection. */
final class Agend_Test_WC_Bridge_Subscription {
	private $status;
	public function __construct( string $status = 'on-hold' ) {
		$this->status = $status;
	}
	public function get_id(): int {
		return 70;
	}
	public function get_type(): string {
		return 'shop_subscription';
	}
	public function get_status(): string {
		return $this->status;
	}
}

function wc_memberships_get_user_membership( $id ) {
	$GLOBALS['agend_wc_bridge_membership_reads'][] = $id;
	return $GLOBALS['agend_wc_bridge_memberships'][ $id ] ?? false;
}

function wcs_get_subscription( $id ) {
	return $GLOBALS['agend_wc_bridge_subscriptions'][ $id ] ?? false;
}

function wc_memberships_for_teams_get_team( $id ) {
	return $GLOBALS['agend_wc_bridge_teams'][ $id ] ?? false;
}

/** Team member passed to seat-add hooks. */
final class Agend_Test_WC_Bridge_Team_Member {
	public function get_team_id(): int {
		return 42;
	}
}

function wc_memberships_get_user_membership_statuses(): array {
	return array(
		'wcm-active'  => array(),
		'wcm-expired' => array(),
		'wcm-delayed' => array(),
		'wcm-pending' => array(),
	);
}
