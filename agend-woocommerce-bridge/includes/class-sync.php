<?php
/**
 * Hook capture, durable per-holding queue, signed delivery and cron recovery.
 *
 * @package Agend_WooCommerce_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Sends complete holding state; never updates WooCommerce data. */
final class Agend_WooCommerce_Bridge_Sync {
	const RETRY_HOOK   = 'agend_woocommerce_bridge_retry';
	const QUEUE_PREFIX = 'agend_wc_bridge_queue_';
	const STATE_PREFIX = 'agend_wc_bridge_delivered_';
	const RETRY_DELAY  = 60;
	const MAX_DELAY    = 3600;

	/**
	 * Request-local captures, refreshed after WooCommerce finishes saving.
	 *
	 * @var array
	 */
	private static $pending = array();

	/** Registers hooks even when dependencies are absent; callbacks then no-op. */
	public static function register(): void {
		add_action( 'wc_memberships_user_membership_status_changed', array( __CLASS__, 'membership_changed' ), 20, 3 );
		add_action( 'wc_memberships_user_membership_saved', array( __CLASS__, 'membership_saved' ), 20, 2 );
		add_action( 'wc_memberships_user_membership_deleted', array( __CLASS__, 'membership_changed' ), 20, 1 );
		add_action( 'wc_memberships_user_membership_transferred', array( __CLASS__, 'membership_changed' ), 20, 3 );
		add_action( 'wc_memberships_for_teams_add_team_member', array( __CLASS__, 'seat_changed' ), 20, 3 );
		add_action( 'wc_memberships_for_teams_after_remove_team_member', array( __CLASS__, 'seat_changed' ), 20, 3 );
		add_action( 'woocommerce_subscription_status_updated', array( __CLASS__, 'subscription_changed' ), 20, 3 );
		add_action( 'woocommerce_subscription_deleted', array( __CLASS__, 'subscription_changed' ), 20, 1 );
		add_action( 'woocommerce_subscription_trashed', array( __CLASS__, 'subscription_changed' ), 20, 1 );
		// Keep a snapshot while metadata still exists for hard-deleted memberships.
		add_action( 'before_delete_post', array( __CLASS__, 'before_delete' ), 20, 2 );
		add_action( 'woocommerce_before_delete_order', array( __CLASS__, 'before_delete_order' ), 20, 2 );
		add_action( 'shutdown', array( __CLASS__, 'flush' ), 20 );
		add_action( self::RETRY_HOOK, array( __CLASS__, 'retry' ), 10, 1 );
	}

	/**
	 * Captures a membership hook; defers reading final meta until request shutdown.
	 *
	 * @param int|object $membership Membership id or object.
	 */
	public static function membership_changed( $membership ): void {
		if ( ! Agend_WooCommerce_Bridge_Collector::available() ) {
			return;
		}
		$id   = is_object( $membership ) ? (int) $membership->get_id() : (int) $membership;
		$item = Agend_WooCommerce_Bridge_Collector::membership( $membership );
		if ( $item ) {
			self::$pending[ 'membership-' . $id ] = array(
				'membership_id' => $id,
				'item'          => $item,
			);
		}
	}

	/**
	 * Adapts Memberships' (plan, args) saved hook.
	 *
	 * @param object|false $plan Membership plan (unused).
	 * @param array        $args Context containing user_membership_id.
	 */
	public static function membership_saved( $plan, $args ): void {
		unset( $plan );
		if ( ! empty( $args['user_membership_id'] ) ) {
			self::membership_changed( $args['user_membership_id'] );
		}
	}

	/**
	 * Captures before permanent deletion destroys the required source fields.
	 *
	 * @param int    $post_id Deleted post id.
	 * @param object $post Post being deleted.
	 */
	public static function before_delete( $post_id, $post ): void {
		if ( 'wc_user_membership' === $post->post_type ) {
			self::membership_changed( $post_id );
		} elseif ( 'shop_subscription' === $post->post_type ) {
			self::subscription_changed( $post_id );
		}
	}

	/**
	 * Captures subscriptions before HPOS deletes their order data.
	 *
	 * @param int    $order_id Order id.
	 * @param object $order Order being deleted.
	 */
	public static function before_delete_order( $order_id, $order ): void {
		if ( is_object( $order ) && method_exists( $order, 'get_type' ) && 'shop_subscription' === $order->get_type() ) {
			self::subscription_changed( $order );
		}
		unset( $order_id );
	}

	/**
	 * Records membership-state dirtiness only. No roster is sent in this version.
	 *
	 * @param object|int  $member Team member (add) or user id (remove).
	 * @param object|null $context Team (add) or team member (remove).
	 * @param object|null $team Team supplied by the removal hook.
	 */
	public static function seat_changed( $member, $context = null, $team = null ): void {
		if ( ! Agend_WooCommerce_Bridge_Collector::available() ) {
			return;
		}
		if ( ! $team && is_object( $context ) && method_exists( $context, 'get_plan_id' ) ) {
			$team = $context;
		}
		if ( $team && method_exists( $team, 'get_id' ) ) {
			$id = (int) $team->get_id();
		} elseif ( is_object( $member ) && method_exists( $member, 'get_team_id' ) ) {
			$id = (int) $member->get_team_id();
		} elseif ( is_object( $member ) && method_exists( $member, 'get_team' ) ) {
			$team = $member->get_team();
			$id   = $team ? (int) $team->get_id() : 0;
		} else {
			return;
		}
		if ( $id > 0 ) {
			update_option( 'agend_wc_bridge_seats_dirty_' . $id, time(), false );
		}
	}

	/**
	 * Fans a subscription out to all individual memberships and team holdings.
	 *
	 * @param object|int  $subscription Subscription object or id.
	 * @param string|null $new_status Raw hook status, when present.
	 */
	public static function subscription_changed( $subscription, ?string $new_status = null ): void {
		if ( ! Agend_WooCommerce_Bridge_Collector::available() ) {
			return;
		}
		$id           = is_object( $subscription ) ? (int) $subscription->get_id() : (int) $subscription;
		$subscription = is_object( $subscription ) ? $subscription : wcs_get_subscription( $id );
		if ( ! $subscription && null === $new_status ) {
			return; // Keep the pre-delete capture when the post/HPOS order is already gone.
		}
		$status   = $new_status ?? $subscription->get_status();
		$statuses = function_exists( 'wc_memberships_get_user_membership_statuses' )
			? array_merge( array_keys( wc_memberships_get_user_membership_statuses() ), array( 'publish', 'private', 'draft' ) )
			: 'any';
		$posts    = get_posts(
			array(
				'post_type'      => array( 'wc_user_membership', 'wc_memberships_team' ),
				'post_status'    => $statuses,
				'posts_per_page' => -1,
				'meta_key'       => '_subscription_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Documented linkage for membership and team posts; subscription storage may be HPOS.
				'meta_value'     => $id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Only holdings of this subscription are read.
			)
		);
		foreach ( $posts as $post ) {
			$item = 'wc_memberships_team' === $post->post_type
				? Agend_WooCommerce_Bridge_Collector::team( (int) $post->ID, $status )
				: Agend_WooCommerce_Bridge_Collector::membership( (int) $post->ID, $status );
			if ( $item ) {
				$capture = array(
					'item'                => $item,
					'subscription_status' => $status,
				);
				$capture[ 'wc_memberships_team' === $post->post_type ? 'team_id' : 'membership_id' ] = (int) $post->ID;
				self::$pending[ 'subscription-' . $item['external_id'] ]                             = $capture;
			}
		}
	}

	/** Sends in the originating request, without depending on cron traffic. */
	public static function flush(): void {
		$pending       = self::$pending;
		self::$pending = array();
		$items         = array();
		foreach ( $pending as $capture ) {
			$item = $capture['item'];
			if ( isset( $capture['membership_id'] ) ) {
				// The final lookup avoids sending pre-save status, owner or team meta.
				$current = Agend_WooCommerce_Bridge_Collector::membership( $capture['membership_id'], $capture['subscription_status'] ?? null );
				if ( ! $current && Agend_WooCommerce_Bridge_Collector::team_id( $capture['membership_id'] ) ) {
					continue; // An unavailable team must never fall back to an individual snapshot.
				}
				$item = $current ?? $item;
			} elseif ( isset( $capture['team_id'] ) ) {
				$item = Agend_WooCommerce_Bridge_Collector::team( $capture['team_id'], $capture['subscription_status'] ?? null ) ?? $item;
			}
			$items[ $item['external_id'] ] = $item;
		}
		foreach ( $items as $item ) {
			self::push( $item );
		}
	}

	/**
	 * Queues the latest full state durably before attempting a signed request.
	 *
	 * @param array $item Contract item, without fingerprint.
	 * @return bool Delivered or already delivered.
	 */
	public static function push( array $item ): bool {
		if ( ! Agend_WooCommerce_Bridge_Collector::available() ) {
			return false;
		}
		unset( $item['fingerprint'] );
		$item['fingerprint'] = hash( 'sha256', wp_json_encode( $item ) );
		$key                 = self::key( $item['external_id'] );
		$previous            = get_option( self::QUEUE_PREFIX . $key, array() );
		$job                 = array(
			'item'     => $item,
			'scope'    => self::scope(),
			'attempts' => ( $previous['item']['fingerprint'] ?? '' ) === $item['fingerprint'] ? (int) $previous['attempts'] : 0,
		);
		update_option( self::QUEUE_PREFIX . $key, $job, false );
		return self::retry( $key );
	}

	/**
	 * Attempts a queued payload. Only HTTP 200 advances the last-success state.
	 *
	 * @param string $key Opaque per-connection holding key, never a credential.
	 * @return bool Delivered or already delivered.
	 */
	public static function retry( string $key ): bool {
		if ( ! Agend_WooCommerce_Bridge_Collector::available() || ! preg_match( '/^[a-f0-9]{64}$/D', $key ) ) {
			return false;
		}
		$option = self::QUEUE_PREFIX . $key;
		$job    = get_option( $option, array() );
		if ( empty( $job['item'] ) ) {
			return false;
		}
		if ( self::scope() !== $job['scope'] ) {
			if ( '' !== $job['scope'] ) {
				return false; // Never redirect a previously bound job to another account or environment.
			}
			// Jobs captured before initial setup bind to the first configured connection.
			$delivered = self::push( $job['item'] );
			if ( self::replace_job( $option, $job ) ) {
				wp_clear_scheduled_hook( self::RETRY_HOOK, array( $key ) );
			}
			return $delivered;
		}
		// A failed individual may have become a team seat before its retry.
		if ( 'user_membership' === $job['item']['type'] && Agend_WooCommerce_Bridge_Collector::team_id( (int) $job['item']['external_id'] ) ) {
			$team = Agend_WooCommerce_Bridge_Collector::team( Agend_WooCommerce_Bridge_Collector::team_id( (int) $job['item']['external_id'] ) );
			if ( ! $team ) {
				self::schedule( $key, self::RETRY_DELAY );
				return false;
			}
			$delivered = self::push( $team );
			if ( self::replace_job( $option, $job ) ) {
				wp_clear_scheduled_hook( self::RETRY_HOOK, array( $key ) );
			}

			return $delivered;
		}
		$args = array( $key );
		$lock = 'agend_wc_bridge_lock_' . $key;
		if ( (int) get_option( $lock, 0 ) < time() - 60 ) {
			delete_option( $lock );
		}
		if ( ! add_option( $lock, time(), '', false ) ) {
			self::schedule( $key, self::RETRY_DELAY );
			return false;
		}
		try {
			$fingerprint = $job['item']['fingerprint'];
			$delivered   = get_option( self::STATE_PREFIX . $key, '' ) === $fingerprint;
			$status      = 0;
			if ( ! $delivered && '' !== Agend_WooCommerce_Bridge_Settings::connection() && '' !== Agend_WooCommerce_Bridge_Settings::secret() && '' !== Agend_WooCommerce_Bridge_Settings::base_url() ) {
				$timestamp = time();
				$body      = wp_json_encode(
					array(
						'version'  => 1,
						'kind'     => 'membership_change',
						'site_url' => home_url(),
						'sent_at'  => gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ),
						'items'    => array( $job['item'] ),
					)
				);
				$response  = wp_remote_request(
					Agend_WooCommerce_Bridge_Settings::base_url() . '/webhooks/woocommerce',
					array(
						'method'      => 'POST',
						'timeout'     => 10,
						'redirection' => 0,
						'headers'     => array(
							'Content-Type'     => 'application/json',
							'Agend-Connection' => Agend_WooCommerce_Bridge_Settings::connection(),
							'Agend-Signature'  => 't=' . $timestamp . ',v1=' . hash_hmac( 'sha256', $timestamp . '.' . $body, Agend_WooCommerce_Bridge_Settings::secret() ),
						),
						'body'        => $body,
					)
				);
				$status    = is_wp_error( $response ) ? 0 : wp_remote_retrieve_response_code( $response );
				$delivered = 200 === $status;
			}
			if ( $delivered ) {
				update_option( self::STATE_PREFIX . $key, $fingerprint, false );
				// Compare in the database: get_option() can retain a stale request-local cache.
				if ( self::replace_job( $option, $job ) ) {
					wp_clear_scheduled_hook( self::RETRY_HOOK, $args );
				} else {
					self::schedule( $key, 1 );
				}
				return true;
			}
			$original = $job;
			++$job['attempts'];
			$job['http_status'] = $status;
			self::replace_job( $option, $original, $job );
			self::schedule( $key, min( self::MAX_DELAY, self::RETRY_DELAY * ( 2 ** min( 6, $job['attempts'] - 1 ) ) ) );
			return false;
		} finally {
			delete_option( $lock );
		}
	}


	/**
	 * Replaces only the exact captured job, preserving concurrent newer changes.
	 *
	 * @param string     $option Queue option name.
	 * @param array      $original Job read for this attempt.
	 * @param array|null $replacement Updated failure, or null to remove delivery.
	 * @return bool Whether the database still held this job.
	 */
	private static function replace_job( string $option, array $original, ?array $replacement = null ): bool {
		global $wpdb;
		if ( null === $replacement ) {
			$sql = $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $option, maybe_serialize( $original ) );
		} else {
			$sql = $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", maybe_serialize( $replacement ), $option, maybe_serialize( $original ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Prepared above; compare-and-set cannot use update_option(). Cache is invalidated below.
		$changed = $wpdb->query( $sql );
		wp_cache_delete( $option, 'options' );
		return 1 === $changed;
	}

	/**
	 * Schedules one retry, allowing WP-Cron failures to remain sweep-recoverable.
	 *
	 * @param string $key Queue key.
	 * @param int    $delay Backoff in seconds.
	 */
	private static function schedule( string $key, int $delay ): void {
		if ( ! wp_next_scheduled( self::RETRY_HOOK, array( $key ) ) ) {
			wp_schedule_single_event( time() + $delay, self::RETRY_HOOK, array( $key ) );
		}
	}

	/**
	 * Retries every outstanding holding, including captured deletions.
	 *
	 * @return array Counts only; no credentials or personal data are printed.
	 */
	public static function sweep(): array {
		global $wpdb;
		$counts = array(
			'delivered' => 0,
			'failed'    => 0,
		);
		// Queue keys are independent options, so simultaneous hooks cannot lose a shared failure index.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Enumerate durable queue records, including ones whose WooCommerce post no longer exists.
		$options = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name", $wpdb->esc_like( self::QUEUE_PREFIX ) . '%' ) );
		foreach ( $options as $option ) {
			$result = self::retry( substr( $option, strlen( self::QUEUE_PREFIX ) ) );
			++$counts[ $result ? 'delivered' : 'failed' ];
		}
		return $counts;
	}

	/**
	 * Separates environments and connections so a new target receives full state.
	 *
	 * @return string Scope hash (never the connection secret).
	 */
	private static function scope(): string {
		$base       = Agend_WooCommerce_Bridge_Settings::base_url();
		$connection = Agend_WooCommerce_Bridge_Settings::connection();
		return '' !== $base && '' !== $connection ? hash( 'sha256', $base . '|' . $connection ) : '';
	}

	/**
	 * Builds a per-holding storage key.
	 *
	 * @param string $external_id Holding identifier.
	 * @return string Queue/state key.
	 */
	private static function key( string $external_id ): string {
		return hash( 'sha256', self::scope() . '|' . $external_id );
	}
}
