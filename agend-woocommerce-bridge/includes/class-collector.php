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
		return array(
			'type'                => 'user_membership',
			'external_id'         => (string) $id,
			'wp_user_id'          => (int) $membership->get_user_id(),
			'email'               => (string) $user->user_email,
			'first_name'          => (string) $user->first_name,
			'last_name'           => (string) $user->last_name,
			'plan_id'             => (string) $membership->get_plan_id(),
			'membership_status'   => 'trash' === get_post_status( $id ) ? 'deleted' : (string) get_post_status( $id ),
			'subscription_status' => $subscription_status ?? self::subscription_status( (int) get_post_meta( $id, '_subscription_id', true ) ),
			'start_date'          => self::date( $membership->get_start_date( 'timestamp' ) ),
			'end_date'            => self::date( $membership->get_end_date( 'timestamp' ) ),
		);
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
			$item['subscription_status'] = null;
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
		return array(
			'type'                => 'team',
			'external_id'         => 'team-' . $team_id,
			'team_id'             => $team_id,
			'plan_id'             => (string) $team->get_plan_id(),
			'subscription_status' => 'trash' === get_post_status( $team_id ) ? 'deleted' : ( $subscription_status ?? self::subscription_status( (int) get_post_meta( $team_id, '_subscription_id', true ) ) ),
			'start_date'          => self::date( get_post_meta( $team_id, '_membership_start_date', true ) ),
			'end_date'            => self::date( get_post_meta( $team_id, '_membership_end_date', true ) ),
		);
	}

	/**
	 * Uses the push collector so reconcile cannot drift from holding fields.
	 *
	 * @param callable $heartbeat Renews the run lease between bounded queries.
	 * @throws RuntimeException When a source holding or seat holder cannot be read.
	 * @return Generator Snapshot items.
	 */
	public static function snapshot( callable $heartbeat ): Generator {
		foreach ( self::snapshot_posts( 'wc_user_membership', $heartbeat ) as $id ) {
			if ( self::team_id( $id ) ) {
				continue;
			}
			$item = self::individual( $id );
			if ( ! $item ) {
				throw new RuntimeException( 'membership_unavailable' );
			}
			$item['fingerprint'] = hash( 'sha256', wp_json_encode( $item ) );
			yield $item;
		}
		foreach ( self::snapshot_posts( 'wc_memberships_team', $heartbeat ) as $id ) {
			$item = self::team( $id );
			if ( ! $item ) {
				throw new RuntimeException( 'team_unavailable' );
			}
			$item['members'] = array();
			$seen            = array();
			foreach ( self::snapshot_posts( 'wc_user_membership', $heartbeat, $id ) as $membership_id ) {
				if ( self::team_id( $membership_id ) !== $id ) {
					continue;
				}
				$membership = wc_memberships_get_user_membership( $membership_id );
				$user       = $membership && ! is_wp_error( $membership ) ? get_userdata( $membership->get_user_id() ) : false;
				if ( ! $user ) {
					throw new RuntimeException( 'seat_holder_unavailable' );
				}
				if ( isset( $seen[ $user->ID ] ) ) {
					continue;
				}
				$seen[ $user->ID ] = true;
				$item['members'][] = array(
					'wp_user_id' => (int) $user->ID,
					'email'      => (string) $user->user_email,
					'first_name' => (string) $user->first_name,
					'last_name'  => (string) $user->last_name,
				);
			}
			$item['fingerprint'] = hash( 'sha256', wp_json_encode( $item ) );
			yield $item;
		}
	}

	/**
	 * Pages all registered statuses, including statuses excluded by WordPress' any query.
	 *
	 * @param string   $type Post type.
	 * @param callable $heartbeat Run lease renewal.
	 * @param int      $team_id Optional current seat linkage.
	 * @return Generator Post ids.
	 */
	private static function snapshot_posts( string $type, callable $heartbeat, int $team_id = 0 ): Generator {
		$statuses = array_values( get_post_stati() );
		if ( $team_id ) {
			// Trashed seat memberships no longer allocate a current seat.
			$statuses = array_values( array_diff( $statuses, array( 'trash' ) ) );
		}
		$offset = 0;
		do {
			$heartbeat();
			$args = array(
				'post_type'              => $type,
				'post_status'            => $statuses,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'posts_per_page'         => 100,
				'offset'                 => $offset,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'update_post_meta_cache' => false,
			);
			if ( $team_id ) {
				$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Both supported links identify seats; an owner is included only when holding a seat.
					'relation' => 'OR',
					array(
						'key'   => '_team_id',
						'value' => (string) $team_id,
					),
					array(
						'key'   => '_wc_memberships_for_teams_team_id',
						'value' => (string) $team_id,
					),
				);
			}
			$ids     = get_posts( $args );
			$count   = count( $ids );
			$offset += $count;
			foreach ( $ids as $id ) {
				yield (int) $id;
			}
		} while ( 100 === $count );
	}

	/**
	 * Gets the raw subscription status. There is no membership status mapping.
	 *
	 * @param int $subscription_id Subscription id.
	 * @return string|null Raw status, or null when not linked.
	 */
	private static function subscription_status( int $subscription_id ): ?string {
		$subscription = $subscription_id ? wcs_get_subscription( $subscription_id ) : false;
		return $subscription && 'trash' !== $subscription->get_status() ? $subscription->get_status() : null;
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
