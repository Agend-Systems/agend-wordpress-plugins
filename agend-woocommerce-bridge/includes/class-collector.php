<?php
/**
 * Read-only WooCommerce adapters. No WooCommerce records are updated.
 *
 * @package Agend_WooCommerce_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Builds the fixed membership_change item shapes, using raw upstream states. */
final class Agend_WooCommerce_Bridge_Collector {
	/** Checks optional dependencies at use time, including cron and CLI. */
	public static function available(): bool {
		return function_exists( 'wc_memberships_get_user_membership' ) && function_exists( 'wcs_get_subscription' );
	}

	/**
	 * Resolves an individual membership, replacing team seats with the holding.
	 *
	 * @param int|object  $membership Membership id or object (also usable during deletion).
	 * @param string|null $subscription_status Status supplied by a subscription hook.
	 * @return array|null Item or null if unavailable.
	 */
	public static function membership( $membership, ?string $subscription_status = null ): ?array {
		if ( ! self::available() ) {
			return null;
		}
		$membership = is_object( $membership ) ? $membership : wc_memberships_get_user_membership( (int) $membership );
		if ( ! $membership || is_wp_error( $membership ) ) {
			return null;
		}
		$id      = (int) $membership->get_id();
		$team_id = self::team_id( $id );
		if ( $team_id ) {
			return self::team( $team_id, $subscription_status );
		}
		return self::individual( $membership, $subscription_status );
	}

	/**
	 * Reads individual fields, including the identity needed to retire a former individual.
	 *
	 * @param int|object  $membership Membership id or object.
	 * @param string|null $subscription_status Optional hook status.
	 * @return array|null Individual fields; callers must never publish an active team seat.
	 */
	public static function individual( $membership, ?string $subscription_status = null ): ?array {
		if ( ! self::available() ) {
			return null;
		}
		$membership = is_object( $membership ) ? $membership : wc_memberships_get_user_membership( (int) $membership );
		if ( ! $membership || is_wp_error( $membership ) ) {
			return null;
		}
		$id   = (int) $membership->get_id();
		$user = get_userdata( $membership->get_user_id() );
		if ( ! $user ) {
			return null;
		}
		$subscription = self::subscription( (int) get_post_meta( $id, '_subscription_id', true ) );
		return array(
			'type'                => 'user_membership',
			'external_id'         => (string) $id,
			'wp_user_id'          => (int) $membership->get_user_id(),
			'email'               => (string) $user->user_email,
			'first_name'          => (string) $user->first_name,
			'last_name'           => (string) $user->last_name,
			'plan_id'             => (string) $membership->get_plan_id(),
			'membership_status'   => 'trash' === get_post_status( $id ) ? 'deleted' : (string) get_post_status( $id ),
			'subscription_status' => $subscription_status ?? ( $subscription ? $subscription->get_status() : null ),
			'start_date'          => self::date( $membership->get_start_date( 'timestamp' ) ),
			'end_date'            => self::date( $membership->get_end_date( 'timestamp' ) ),
			'installment_plan'    => (int) get_post_meta( $id, '_has_installment_plan', true ) > 0,
		) + self::subscription_dates( $subscription );
	}

	/**
	 * Applies the contract's sole synthetic status when a holding is removed.
	 *
	 * @param array $item Last known holding fields.
	 * @return array Tombstone without an outdated fingerprint.
	 */
	public static function deleted( array $item ): array {
		unset( $item['fingerprint'] );
		$item[ 'team' === $item['type'] ? 'subscription_status' : 'membership_status' ] = 'deleted';
		if ( 'user_membership' === $item['type'] ) {
			// The retired individual holding no longer owns a subscription; do not send a raw trash state.
			$item['subscription_status']            = null;
			$item['subscription_next_payment_date'] = null;
			$item['subscription_end_date']          = null;
		}
		return $item;
	}

	/**
	 * Reads both the contract meta and Teams' native membership link.
	 *
	 * @param int $membership_id Membership id.
	 * @return int Team id, or zero for an individual membership.
	 */
	public static function team_id( int $membership_id ): int {
		$team_id = (int) get_post_meta( $membership_id, '_team_id', true );
		return $team_id ? $team_id : (int) get_post_meta( $membership_id, '_wc_memberships_for_teams_team_id', true );
	}

	/**
	 * Builds a holding without team names, owners or roster data.
	 *
	 * @param int         $team_id Team id.
	 * @param string|null $subscription_status Hook status, if supplied.
	 * @return array|null Team item.
	 */
	public static function team( int $team_id, ?string $subscription_status = null ): ?array {
		if ( ! self::available() || ! function_exists( 'wc_memberships_for_teams_get_team' ) ) {
			return null;
		}
		$team = wc_memberships_for_teams_get_team( $team_id );
		if ( ! $team || is_wp_error( $team ) ) {
			return null;
		}
		$subscription = self::subscription( (int) get_post_meta( $team_id, '_subscription_id', true ) );
		return array(
			'type'                => 'team',
			'external_id'         => 'team-' . $team_id,
			'team_id'             => $team_id,
			'plan_id'             => (string) $team->get_plan_id(),
			'subscription_status' => 'trash' === get_post_status( $team_id ) ? 'deleted' : ( $subscription_status ?? ( $subscription ? $subscription->get_status() : null ) ),
			'start_date'          => self::date( get_post_meta( $team_id, '_membership_start_date', true ) ),
			'end_date'            => self::date( get_post_meta( $team_id, '_membership_end_date', true ) ),
		) + self::subscription_dates( $subscription );
	}

	/**
	 * Uses the push collector so reconcile cannot drift from holding fields.
	 *
	 * @param callable $heartbeat Renews the run lease between bounded queries.
	 * @param callable $skip Records orphaned post ids without personal data.
	 * @throws RuntimeException When a source holding or seat holder cannot be read.
	 * @return Generator Snapshot items.
	 */
	public static function snapshot( callable $heartbeat, callable $skip ): Generator {
		foreach ( self::snapshot_posts( 'wc_user_membership', $heartbeat ) as $id ) {
			if ( self::team_id( $id ) ) {
				continue;
			}
			$membership = wc_memberships_get_user_membership( $id );
			if ( ! $membership || is_wp_error( $membership ) ) {
				throw new RuntimeException( 'membership_unavailable: ' . $id ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Numeric post ids identify unreadable source records.
			}
			if ( ! get_userdata( $membership->get_user_id() ) ) {
				$skip( $id );
				continue;
			}
			$item                = self::individual( $membership );
			$item['fingerprint'] = hash( 'sha256', wp_json_encode( $item ) );
			yield $item;
		}
		foreach ( self::snapshot_posts( 'wc_memberships_team', $heartbeat ) as $id ) {
			$item = self::team( $id );
			if ( ! $item ) {
				throw new RuntimeException( 'team_unavailable: ' . $id ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Numeric post ids identify unreadable source records.
			}
			$item['members'] = array();
			$seen            = array();
			foreach ( self::snapshot_posts( 'wc_user_membership', $heartbeat, $id ) as $membership_id ) {
				if ( self::team_id( $membership_id ) !== $id ) {
					continue;
				}
				$membership = wc_memberships_get_user_membership( $membership_id );
				if ( ! $membership || is_wp_error( $membership ) ) {
					throw new RuntimeException( 'membership_unavailable: ' . $membership_id ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Numeric post ids identify unreadable source records.
				}
				$user = get_userdata( $membership->get_user_id() );
				if ( ! $user ) {
					$skip( $membership_id );
					continue;
				}
				if ( isset( $seen[ $user->ID ] ) ) {
					continue;
				}
				$seen[ $user->ID ] = true;
				$item['members'][] = array(
					'wp_user_id'        => (int) $user->ID,
					'email'             => (string) $user->user_email,
					'first_name'        => (string) $user->first_name,
					'last_name'         => (string) $user->last_name,
					'membership_status' => (string) get_post_status( $membership_id ),
				);
			}
			$item['fingerprint'] = hash( 'sha256', wp_json_encode( $item ) );
			yield $item;
		}
	}

	/**
	 * An id cursor survives deletions and avoids loading every holding at once.
	 *
	 * @param string   $type Post type.
	 * @param callable $heartbeat Run lease renewal.
	 * @param int      $team_id Optional current seat linkage.
	 * @throws RuntimeException When a source page cannot be read.
	 * @return Generator Post ids.
	 */
	private static function snapshot_posts( string $type, callable $heartbeat, int $team_id = 0 ): Generator {
		global $wpdb;
		$last_id = 0;
		do {
			$heartbeat();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Cursor pages include every status; EXISTS avoids duplicate ids from the two seat links.
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = %s AND p.ID > %d AND ( %d = 0 OR ( p.post_status <> %s AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key IN (%s, %s) AND m.meta_value = %s ) ) ) ORDER BY p.ID ASC LIMIT 100",
					$type,
					$last_id,
					$team_id,
					'trash',
					'_team_id',
					'_wc_memberships_for_teams_team_id',
					(string) $team_id
				)
			);
			if ( '' !== $wpdb->last_error ) {
				throw new RuntimeException( 'snapshot_query_failed' );
			}
			$count = count( $ids );
			foreach ( $ids as $id ) {
				$last_id = (int) $id;
				yield $last_id;
			}
			wp_cache_flush_runtime();
		} while ( 100 === $count );
	}

	/**
	 * Gets the linked subscription, treating a trashed one as not linked.
	 *
	 * @param int $subscription_id Subscription id.
	 * @return object|null Subscription, or null when not linked.
	 */
	private static function subscription( int $subscription_id ): ?object {
		$subscription = $subscription_id ? wcs_get_subscription( $subscription_id ) : false;
		return $subscription && 'trash' !== $subscription->get_status() ? $subscription : null;
	}

	/**
	 * Reads the schedule of a subscription-tied holding, whose own end date is normally empty.
	 *
	 * @param object|null $subscription Linked subscription.
	 * @return array Site-local next payment and end dates, null when not scheduled.
	 */
	private static function subscription_dates( ?object $subscription ): array {
		return array(
			'subscription_next_payment_date' => $subscription ? self::date( $subscription->get_time( 'next_payment' ) ) : null,
			'subscription_end_date'          => $subscription ? self::date( $subscription->get_time( 'end' ) ) : null,
		);
	}

	/**
	 * Formats UTC source timestamps in the site timezone, preserving missing dates as null.
	 *
	 * @param int|string|false $date UTC timestamp or stored UTC date.
	 * @return string|null ISO 8601 site-local date with its timezone offset.
	 */
	private static function date( $date ): ?string {
		if ( ! $date || '0000-00-00 00:00:00' === $date ) {
			return null;
		}
		$timestamp = is_numeric( $date ) ? (int) $date : strtotime( $date . ' UTC' );
		return false !== $timestamp ? wp_date( 'c', $timestamp ) : null;
	}
}
