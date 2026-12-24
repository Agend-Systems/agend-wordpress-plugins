<?php
/**
 * Durable captures, bounded batch delivery and one recurring queue drainer.
 *
 * @package Agend_WooCommerce_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Sends complete holding state; never updates WooCommerce data. */
final class Agend_WooCommerce_Bridge_Sync {
	const RETRY_HOOK     = 'agend_woocommerce_bridge_retry';
	const QUEUE_PREFIX   = 'agend_wc_bridge_queue_';
	const STATE_PREFIX   = 'agend_wc_bridge_delivered_';
	const ATTEMPT_PREFIX = 'agend_wc_bridge_attempted_';
	const WORK_OPTION    = 'agend_wc_bridge_has_work';
	const FANOUT_PREFIX  = 'agend_wc_bridge_fanout_';
	const RETRY_DELAY    = 60;
	const MAX_DELAY      = 3600;
	const BATCH_SIZE     = 100;
	const SCOPE_TTL      = 604800;

	/** Registers callbacks; optional dependencies are checked at use time. */
	public static function register(): void {
		add_action( 'wc_memberships_user_membership_status_changed', array( __CLASS__, 'membership_changed' ), 20, 3 );
		add_action( 'wc_memberships_user_membership_saved', array( __CLASS__, 'membership_saved' ), 20, 2 );
		add_action( 'wc_memberships_user_membership_deleted', array( __CLASS__, 'membership_deleted' ), 20, 1 );
		add_action( 'wc_memberships_user_membership_transferred', array( __CLASS__, 'membership_changed' ), 20, 3 );
		add_action( 'wc_memberships_for_teams_add_team_member', array( __CLASS__, 'seat_added' ), 20, 3 );
		add_action( 'wc_memberships_for_teams_after_remove_team_member', array( __CLASS__, 'seat_removed' ), 20, 3 );
		add_action( 'woocommerce_subscription_status_updated', array( __CLASS__, 'subscription_changed' ), 20, 3 );
		add_action( 'woocommerce_subscription_date_updated', array( __CLASS__, 'subscription_date_changed' ), 20, 2 );
		add_action( 'woocommerce_subscription_date_deleted', array( __CLASS__, 'subscription_date_changed' ), 20, 2 );
		add_action( 'woocommerce_subscription_deleted', array( __CLASS__, 'subscription_deleted' ), 20, 1 );
		add_action( 'woocommerce_subscription_trashed', array( __CLASS__, 'subscription_deleted' ), 20, 1 );
		add_action( 'before_delete_post', array( __CLASS__, 'before_delete' ), 20, 2 );
		add_action( 'wp_trash_post', array( __CLASS__, 'before_trash' ), 20, 1 );
		add_action( 'untrashed_post', array( __CLASS__, 'restored' ), 20, 1 );
		add_action( 'woocommerce_before_delete_order', array( __CLASS__, 'before_delete_order' ), 20, 2 );
		add_action( self::RETRY_HOOK, array( __CLASS__, 'flush' ) );
		add_action( 'admin_init', array( __CLASS__, 'ensure_cron' ) );
		// phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- One shared minute drainer provides the required delivery/recovery latency.
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
	}

	/**
	 * Adds the single minute schedule used by all holdings.
	 *
	 * @param array $schedules WordPress schedules.
	 * @return array Schedules including the bridge interval.
	 */
	public static function cron_schedules( array $schedules ): array {
		$schedules['agend_wc_bridge_minute'] = array(
			'interval' => 60,
			'display'  => 'Agend WooCommerce Bridge',
		);
		return $schedules;
	}

	/** Ensures a shared event exists after a capture has been persisted. */
	private static function schedule(): void {
		if ( 2 !== (int) get_option( 'agend_wc_bridge_cron_version', 0 ) ) {
			// Replace any events with legacy per-holding arguments once, including their autoloaded cron entries.
			wp_unschedule_hook( self::RETRY_HOOK );
			update_option( 'agend_wc_bridge_cron_version', 2, false );
		}
		if ( ! wp_next_scheduled( self::RETRY_HOOK ) ) {
			wp_schedule_event( time() + self::RETRY_DELAY, 'agend_wc_bridge_minute', self::RETRY_HOOK );
		}
	}

	/** Repairs a lost event using one work-marker option, without scanning the queue. */
	public static function ensure_cron(): void {
		if ( Agend_WooCommerce_Bridge_Collector::available() && get_option( self::WORK_OPTION, false ) ) {
			self::schedule();
		}
	}

	/** Marks durable work with a generation so an older drain cannot clear a newer capture. */
	private static function mark_work(): void {
		update_option( self::WORK_OPTION, bin2hex( random_bytes( 8 ) ), false );
		self::schedule();
	}

	/** Reconciles the event after draining, including captures racing with unscheduling. */
	private static function reconcile_cron(): void {
		$marker = self::fresh( self::WORK_OPTION );
		if ( ! self::options( self::QUEUE_PREFIX ) && ! self::options( self::FANOUT_PREFIX ) ) {
			wp_unschedule_hook( self::RETRY_HOOK );
			self::replace_job( self::WORK_OPTION, $marker );
		}
		// A capture may have persisted a row while the empty-queue event was being removed.
		if ( self::options( self::QUEUE_PREFIX ) || self::options( self::FANOUT_PREFIX ) ) {
			if ( ! self::fresh( self::WORK_OPTION ) ) {
				self::mark_work();
			} else {
				self::schedule();
			}
		}
	}

	/**
	 * Persists a membership immediately, then refreshes post-save fields at delivery.
	 *
	 * @param int|object $membership Membership id or object.
	 */
	public static function membership_changed( $membership ): void {
		self::capture_membership( $membership );
	}

	/**
	 * Captures an explicit removal without mapping other upstream statuses.
	 *
	 * @param int|object $membership Removed membership.
	 */
	public static function membership_deleted( $membership ): void {
		self::capture_membership( $membership, null, true );
	}

	/**
	 * Captures membership and replacement team, including an individual tombstone.
	 *
	 * @param int|object  $membership Membership id or object.
	 * @param string|null $status Optional subscription status.
	 * @param bool        $deleted Whether the individual holding was removed.
	 */
	private static function capture_membership( $membership, ?string $status = null, bool $deleted = false ): void {
		$item = Agend_WooCommerce_Bridge_Collector::individual( $membership, $status );
		if ( ! $item ) {
			return;
		}
		$id      = (int) $item['external_id'];
		$team_id = Agend_WooCommerce_Bridge_Collector::team_id( $id );
		$source  = array(
			'membership_id'       => $id,
			'deleted'             => $deleted,
			'subscription_status' => $status,
		);
		if ( ! $team_id || self::was_individual( (string) $id ) ) {
			self::enqueue( $deleted || $team_id ? Agend_WooCommerce_Bridge_Collector::deleted( $item ) : $item, $source );
		} elseif ( self::fresh( self::QUEUE_PREFIX . self::key( (string) $id ) ) ) {
			// Preserve an in-flight predecessor until its delivery outcome is known.
			$source['seat_team_id'] = $team_id;
			self::enqueue( Agend_WooCommerce_Bridge_Collector::deleted( $item ), $source );
		}
		if ( $team_id && ! $deleted ) {
			self::capture_team( $team_id, $status );
		}
	}

	/**
	 * Captures a team holding without roster data.
	 *
	 * @param int         $team_id Team id.
	 * @param string|null $status Optional subscription status.
	 * @param bool        $deleted Whether the holding was removed.
	 */
	private static function capture_team( int $team_id, ?string $status = null, bool $deleted = false ): void {
		$item = Agend_WooCommerce_Bridge_Collector::team( $team_id, $status );
		if ( $item ) {
			self::enqueue(
				$deleted ? Agend_WooCommerce_Bridge_Collector::deleted( $item ) : $item,
				array(
					'team_id'             => $team_id,
					'deleted'             => $deleted,
					'subscription_status' => $status,
				)
			);
		}
	}

	/**
	 * Adapts Memberships' saved hook.
	 *
	 * @param object|false $plan Plan (unused).
	 * @param array        $args Save context.
	 */
	public static function membership_saved( $plan, $args ): void {
		unset( $plan );
		if ( ! empty( $args['user_membership_id'] ) ) {
			self::membership_changed( $args['user_membership_id'] );
		}
	}

	/**
	 * Snapshots removals before WordPress erases metadata.
	 *
	 * @param int    $post_id Post id.
	 * @param object $post Post being deleted.
	 */
	public static function before_delete( $post_id, $post ): void {
		if ( 'wc_user_membership' === $post->post_type ) {
			self::membership_deleted( $post_id );
		} elseif ( 'wc_memberships_team' === $post->post_type ) {
			self::capture_team( (int) $post_id, null, true );
		} elseif ( 'shop_subscription' === $post->post_type ) {
			self::subscription_deleted( $post_id );
			self::expand_fanouts( true );
		}
	}

	/**
	 * Captures tombstones while a trashed holding is still readable.
	 *
	 * @param int $post_id Post being trashed.
	 */
	public static function before_trash( $post_id ): void {
		$post = get_post( $post_id );
		if ( $post ) {
			self::before_delete( $post_id, $post );
		}
	}

	/**
	 * Restoring a holding or subscription re-captures its current source state.
	 *
	 * @param int $post_id Restored post id.
	 */
	public static function restored( $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}
		if ( 'wc_user_membership' === $post->post_type ) {
			self::membership_changed( $post_id );
		} elseif ( 'wc_memberships_team' === $post->post_type ) {
			self::capture_team( (int) $post_id );
		} elseif ( 'shop_subscription' === $post->post_type ) {
			self::subscription_changed( $post_id );
		}
	}

	/**
	 * Captures subscriptions before HPOS destroys their linkage source.
	 *
	 * @param int    $order_id Order id (unused).
	 * @param object $order Order being deleted.
	 */
	public static function before_delete_order( $order_id, $order ): void {
		unset( $order_id );
		if ( is_object( $order ) && method_exists( $order, 'get_type' ) && 'shop_subscription' === $order->get_type() ) {
			self::subscription_deleted( $order );
			self::expand_fanouts( true );
		}
	}

	/**
	 * Teams passes (member, team, user_membership); retire only the individual holding.
	 *
	 * @param object      $member Team member (unused).
	 * @param object      $team Team object (unused).
	 * @param object|null $user_membership Membership receiving the seat.
	 */
	public static function seat_added( $member, $team, $user_membership = null ): void {
		unset( $member, $team );
		if ( $user_membership ) {
			self::membership_changed( $user_membership );
		}
	}

	/**
	 * Seat removal does not publish a roster; that belongs to the later reconcile.
	 *
	 * @param int         $user_id Removed user id (unused).
	 * @param object      $member Removed team member (unused).
	 * @param object|null $team Team object (unused).
	 */
	public static function seat_removed( $user_id, $member, $team = null ): void {
		unset( $user_id, $member, $team );
	}

	/**
	 * Persists a resumable subscription fan-out instead of loading every seat.
	 *
	 * @param int|object  $subscription Subscription id or object.
	 * @param string|null $new_status Optional new raw status.
	 * @param string|null $old_status Previous status (unused).
	 */
	public static function subscription_changed( $subscription, ?string $new_status = null, $old_status = null ): void {
		unset( $old_status );
		unset( $new_status );
		self::queue_subscription( $subscription );
	}

	/**
	 * Captures a renewal or edit that moves the schedule without changing the status.
	 *
	 * @param int|object $subscription Subscription id or object.
	 * @param string     $date_type Schedule date that was set or removed.
	 */
	public static function subscription_date_changed( $subscription, string $date_type ): void {
		if ( in_array( $date_type, array( 'next_payment', 'end' ), true ) ) {
			self::queue_subscription( $subscription );
		}
	}

	/**
	 * Stores a resumable subscription descriptor before doing any fan-out work.
	 *
	 * @param int|object $subscription Subscription id or object.
	 */
	private static function queue_subscription( $subscription ): void {
		if ( ! Agend_WooCommerce_Bridge_Collector::available() ) {
			return;
		}
		$id = is_object( $subscription ) ? (int) $subscription->get_id() : (int) $subscription;
		if ( $id <= 0 ) {
			return;
		}
		update_option(
			self::FANOUT_PREFIX . self::key( 'subscription-' . $id ),
			array(
				'subscription_id' => $id,
				'phase'           => 0,
				'offset'          => 0,
				'scope'           => self::scope(),
				'created_at'      => time(),
			),
			false
		);
		self::mark_work();
	}

	/**
	 * Records a removed subscription without inventing another raw status.
	 *
	 * @param int|object $subscription Subscription id or object.
	 */
	public static function subscription_deleted( $subscription ): void {
		self::queue_subscription( $subscription );
	}

	/**
	 * Expands one page per drain; pre-delete capture can snapshot all linkage.
	 *
	 * @param bool $all Expand all pages before subscription linkage can disappear.
	 */
	private static function expand_fanouts( bool $all ): void {
		$budget = $all ? PHP_INT_MAX : 1;
		foreach ( self::options( self::FANOUT_PREFIX ) as $option ) {
			while ( $budget > 0 ) {
				$job = self::fresh( $option );
				if ( ! $job || self::orphaned( $option, $job ) ) {
					break;
				}
				--$budget;
				$args = array(
					'post_type'              => 0 === $job['phase'] ? 'wc_user_membership' : 'wc_memberships_team',
					'post_status'            => array_merge( array_keys( wc_memberships_get_user_membership_statuses() ), array( 'publish', 'private', 'draft', 'trash' ) ),
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'posts_per_page'         => self::BATCH_SIZE,
					'offset'                 => $job['offset'],
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'update_post_meta_cache' => false,
					'meta_key'               => '_subscription_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Documented holding linkage, including HPOS subscriptions.
					'meta_value'             => $job['subscription_id'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Query only this subscription's holdings.
				);
				if ( 0 === $job['phase'] ) {
					$args['meta_query'] = array( 'relation' => 'AND' ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Exclude team seats before loading membership objects.
					foreach ( array( '_team_id', '_wc_memberships_for_teams_team_id' ) as $meta_key ) {
						$args['meta_query'][] = array(
							'relation' => 'OR',
							array(
								'key'     => $meta_key,
								'compare' => 'NOT EXISTS',
							),
							array(
								'key'     => $meta_key,
								'value'   => array( '', '0' ),
								'compare' => 'IN',
							),
						);
					}
				}
				$ids = get_posts( $args );
				foreach ( $ids as $id ) {
					if ( 0 === $job['phase'] ) {
						self::capture_membership( (int) $id );
					} else {
						self::capture_team( (int) $id );
					}
				}
				$next            = $job;
				$next['offset'] += count( $ids );
				if ( count( $ids ) < self::BATCH_SIZE ) {
					++$next['phase'];
					$next['offset'] = 0;
				}
				self::replace_job( $option, $job, $next['phase'] > 1 ? null : $next );
				if ( $next['phase'] > 1 ) {
					break;
				}
			}
		}
	}

	/** WP-Cron entry point: processes at most 100 due queue rows. */
	public static function flush(): void {
		self::ensure_cron();
		self::run();
	}

	/**
	 * Persists one item without doing network work on the capturing request.
	 *
	 * @param array $item Contract item.
	 * @return bool Whether capture is available.
	 */
	public static function push( array $item ): bool {
		if ( ! Agend_WooCommerce_Bridge_Collector::available() ) {
			return false;
		}
		self::enqueue( $item );
		return true;
	}

	/**
	 * Writes captures without ever starting network work.
	 *
	 * @param array $item Holding fields.
	 * @param array $source Optional post-save refresh context.
	 * @return string Storage key.
	 */
	private static function enqueue( array $item, array $source = array() ): string {
		unset( $item['fingerprint'] );
		$item['fingerprint'] = hash( 'sha256', wp_json_encode( $item ) );
		$key                 = self::key( $item['external_id'] );
		$previous            = self::fresh( self::QUEUE_PREFIX . $key );
		$same                = ( $previous['item']['fingerprint'] ?? '' ) === $item['fingerprint'];
		$job                 = array(
			'item'            => $item,
			'source'          => $source,
			'scope'           => self::scope(),
			'created_at'      => $previous['created_at'] ?? time(),
			'attempts'        => $same ? (int) $previous['attempts'] : 0,
			'next_attempt_at' => $same ? (int) ( $previous['next_attempt_at'] ?? 0 ) : 0,
			'permanent'       => $same && ! empty( $previous['permanent'] ),
			'http_status'     => $same ? (int) ( $previous['http_status'] ?? 0 ) : 0,
		);
		update_option( self::QUEUE_PREFIX . $key, $job, false );
		self::mark_work();
		return $key;
	}

	/**
	 * Refreshes final metadata, retiring individuals that have become team seats.
	 *
	 * @param string $option Queue option.
	 * @param array  $job Captured state.
	 * @return array Additional team option names.
	 */
	private static function refresh( string $option, array $job ): array {
		$source = $job['source'] ?? array();
		$item   = $job['item'];
		$extra  = array();
		if ( ! empty( $source['seat_team_id'] ) && ! self::was_individual( $item['external_id'] ) ) {
			self::replace_job( $option, $job );
			return $extra;
		}
		if ( empty( $source['deleted'] ) ) {
			if ( 'user_membership' === $item['type'] ) {
				$id      = (int) $item['external_id'];
				$team_id = Agend_WooCommerce_Bridge_Collector::team_id( $id );
				if ( $team_id ) {
					$item = Agend_WooCommerce_Bridge_Collector::deleted( $item );
					self::capture_team( $team_id, $source['subscription_status'] ?? null );
					$extra[] = self::QUEUE_PREFIX . self::key( 'team-' . $team_id );
					if ( ! self::was_individual( (string) $id ) ) {
						self::replace_job( $option, $job );
						return $extra;
					}
				} elseif ( isset( $source['membership_id'] ) ) {
					$item = Agend_WooCommerce_Bridge_Collector::individual( $id, $source['subscription_status'] ?? null ) ?? $item;
				}
			} elseif ( isset( $source['team_id'] ) ) {
				$item = Agend_WooCommerce_Bridge_Collector::team( $source['team_id'], $source['subscription_status'] ?? null ) ?? $item;
			}
		}
		unset( $item['fingerprint'] );
		$item['fingerprint'] = hash( 'sha256', wp_json_encode( $item ) );
		if ( $item['fingerprint'] !== $job['item']['fingerprint'] ) {
			$next                    = $job;
			$next['item']            = $item;
			$next['attempts']        = 0;
			$next['next_attempt_at'] = 0;
			$next['permanent']       = false;
			self::replace_job( $option, $job, $next );
		}
		return $extra;
	}

	/**
	 * Processes at most 100 due rows, including unchanged rows, per cron/CLI run.
	 *
	 * @param bool $retry_permanent Requeue parked jobs before selecting due work.
	 * @return array Count-only outcomes, with contention separate from failures.
	 */
	private static function run( bool $retry_permanent = false ): array {
		$counts = array(
			'delivered' => 0,
			'failed'    => 0,
			'permanent' => 0,
			'orphaned'  => 0,
			'busy'      => 0,
		);
		if ( ! Agend_WooCommerce_Bridge_Collector::available() ) {
			return $counts;
		}
		$worker = self::lock( 'agend_wc_bridge_worker_lock' );
		if ( null === $worker ) {
			$counts['busy'] = 1;
			return $counts;
		}
		$batch = array();
		$locks = array();
		try {
			self::expand_fanouts( false );
			$options = self::options( self::QUEUE_PREFIX );
			if ( $retry_permanent ) {
				foreach ( $options as $option ) {
					$job = self::fresh( $option );
					if ( ! empty( $job['permanent'] ) && ! self::orphaned( $option, $job ) ) {
						$next                    = $job;
						$next['permanent']       = false;
						$next['attempts']        = 0;
						$next['next_attempt_at'] = 0;
						self::replace_job( $option, $job, $next );
					}
				}
			}
			$i         = 0;
			$processed = 0;
			while ( isset( $options[ $i ] ) && $processed < self::BATCH_SIZE ) {
				$option = $options[ $i++ ];
				$job    = self::fresh( $option );
				if ( ! $job ) {
					continue;
				}
				if ( self::orphaned( $option, $job ) ) {
					++$counts['orphaned'];
					continue;
				}
				if ( ! empty( $job['permanent'] ) ) {
					++$counts['failed'];
					++$counts['permanent'];
					continue;
				}
				if ( ( $job['next_attempt_at'] ?? 0 ) > time() ) {
					continue;
				}
				if ( '' === $job['scope'] && '' !== self::scope() ) {
					$key = self::enqueue( $job['item'], $job['source'] ?? array() );
					self::replace_job( $option, $job );
					$options[] = self::QUEUE_PREFIX . $key;
					continue;
				}
				++$processed;
				$extra   = self::refresh( $option, $job );
				$options = array_values( array_unique( array_merge( $options, $extra ) ) );
				$job     = self::fresh( $option );
				if ( ! $job ) {
					continue;
				}
				$key  = substr( $option, strlen( self::QUEUE_PREFIX ) );
				$lock = self::lock( 'agend_wc_bridge_lock_' . $key );
				if ( null === $lock ) {
					++$counts['failed'];
					continue;
				}
				$locks[ 'agend_wc_bridge_lock_' . $key ] = $lock;
				$job                                     = self::fresh( $option );
				if ( self::fresh( self::STATE_PREFIX . $key ) === $job['item']['fingerprint'] ) {
					self::replace_job( $option, $job );
					++$counts['delivered'];
				} else {
					$batch[ $option ] = $job;
				}
			}
			if ( $batch ) {
				self::send_batch( $batch, $counts, $worker );
			}
		} finally {
			foreach ( $locks as $name => $token ) {
				self::replace_job( $name, $token );
			}
			self::replace_job( 'agend_wc_bridge_worker_lock', $worker );
			self::reconcile_cron();
		}
		return $counts;
	}

	/**
	 * Signs one bounded batch and records each outcome without remote messages.
	 *
	 * @param array  $batch Queue options and jobs.
	 * @param array  $counts Running outcomes.
	 * @param string $worker Current worker lease, renewed before each request.
	 */
	private static function send_batch( array $batch, array &$counts, string &$worker ): void {
		$renewed = time() . ':' . bin2hex( random_bytes( 8 ) );
		if ( ! self::replace_job( 'agend_wc_bridge_worker_lock', $worker, $renewed ) ) {
			++$counts['busy'];
			return;
		}
		$worker    = $renewed;
		$timestamp = time();
		$body      = wp_json_encode(
			array(
				'version'  => 1,
				'kind'     => 'membership_change',
				'site_url' => home_url(),
				'sent_at'  => gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ),
				'items'    => array_values( array_column( $batch, 'item' ) ),
			)
		);
		$headers   = array(
			'Content-Type'     => 'application/json',
			'Agend-Connection' => Agend_WooCommerce_Bridge_Settings::connection(),
			'Agend-Signature'  => 't=' . $timestamp . ',v1=' . hash_hmac( 'sha256', $timestamp . '.' . $body, Agend_WooCommerce_Bridge_Settings::secret() ),
		);
		if ( class_exists( 'Agend_Apps_Settings' ) && '' !== Agend_Apps_Settings::get_vercel_bypass_token() ) {
			$headers['x-vercel-protection-bypass'] = Agend_Apps_Settings::get_vercel_bypass_token();
		}
		$status = 0;
		if ( '' !== Agend_WooCommerce_Bridge_Settings::base_url() && '' !== $headers['Agend-Connection'] && '' !== Agend_WooCommerce_Bridge_Settings::secret() ) {
			foreach ( $batch as $option => $job ) {
				if ( 'user_membership' === $job['item']['type'] ) {
					$key = substr( $option, strlen( self::QUEUE_PREFIX ) );
					update_option( self::ATTEMPT_PREFIX . $key, time(), false );
				}
			}
			$response = wp_remote_request(
				Agend_WooCommerce_Bridge_Settings::base_url() . '/webhooks/woocommerce',
				array(
					'method'      => 'POST',
					'timeout'     => 10,
					'redirection' => 0,
					'headers'     => $headers,
					'body'        => $body,
				)
			);
			$status   = is_wp_error( $response ) ? 0 : wp_remote_retrieve_response_code( $response );
		}
		if ( 422 === $status && count( $batch ) > 1 ) {
			foreach ( $batch as $option => $job ) {
				self::send_batch( array( $option => $job ), $counts, $worker );
				if ( $counts['busy'] ) {
					break;
				}
			}
			return;
		}
		foreach ( $batch as $option => $job ) {
			if ( 200 === $status ) {
				$key = substr( $option, strlen( self::QUEUE_PREFIX ) );
				update_option( self::STATE_PREFIX . $key, $job['item']['fingerprint'], false );
				self::replace_job( $option, $job );
				++$counts['delivered'];
			} else {
				$next = $job;
				++$next['attempts'];
				$next['http_status']     = $status;
				$next['permanent']       = $status >= 400 && $status < 500 && ! in_array( $status, array( 401, 403, 404, 408, 409, 429 ), true );
				$next['next_attempt_at'] = $next['permanent'] ? 0 : time() + min( self::MAX_DELAY, self::RETRY_DELAY * ( 2 ** min( 6, $next['attempts'] - 1 ) ) );
				self::replace_job( $option, $job, $next );
				++$counts['failed'];
				if ( $next['permanent'] ) {
					++$counts['permanent'];
				}
			}
		}
	}

	/**
	 * Obtains an atomic insert-only lease, deleting expired leases by exact value.
	 *
	 * @param string $name Lock option.
	 * @return string|null Unique owner token, or null if already held.
	 */
	private static function lock( string $name ): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lease reads must bypass request-local option caches.
		$old = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( null !== $old && (int) $old < time() - 60 ) {
			self::replace_job( $name, $old );
		}
		$token = time() . ':' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- INSERT IGNORE is atomic; add_option() uses an upsert.
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $token ) );
		wp_cache_delete( $name, 'options' );
		return 1 === $inserted ? $token : null;
	}

	/**
	 * Compares exact stored state before replacing or deleting a queue row or lease.
	 *
	 * @param string $option Option name.
	 * @param mixed  $original Captured value.
	 * @param mixed  $replacement Replacement, or null to delete.
	 * @return bool Whether the original still existed.
	 */
	private static function replace_job( string $option, $original, $replacement = null ): bool {
		global $wpdb;
		$sql = null === $replacement
			? $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $option, maybe_serialize( $original ) )
			: $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", maybe_serialize( $replacement ), $option, maybe_serialize( $original ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Both alternatives are prepared above; invalidate the option cache below.
		$result = $wpdb->query( $sql );
		wp_cache_delete( $option, 'options' );
		return 1 === $result;
	}

	/**
	 * Reads current database-backed state instead of a stale request-local value.
	 *
	 * @param string $name Option name.
	 * @return mixed Option value or empty array.
	 */
	private static function fresh( string $name ) {
		wp_cache_delete( $name, 'options' );
		return get_option( $name, array() );
	}

	/**
	 * Lists this plugin's independent option names, without loading their payloads.
	 *
	 * @param string $prefix Owned option prefix.
	 * @return array Option names.
	 */
	private static function options( string $prefix ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Enumerate durable captures including deleted source records.
		return $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name", $wpdb->esc_like( $prefix ) . '%' ) );
	}

	/**
	 * Excludes old scopes from delivery/failure counts and removes them after seven days.
	 *
	 * @param string $option Queue or fan-out option.
	 * @param array  $job Stored capture.
	 * @return bool Whether this capture is bound to another scope.
	 */
	private static function orphaned( string $option, array $job ): bool {
		if ( '' === $job['scope'] || self::scope() === $job['scope'] ) {
			return false;
		}
		if ( ! isset( $job['created_at'] ) ) {
			$next               = $job;
			$next['created_at'] = time();
			self::replace_job( $option, $job, $next );
		} elseif ( $job['created_at'] <= time() - self::SCOPE_TTL ) {
			self::replace_job( $option, $job );
		}
		return true;
	}

	/**
	 * Attempts at most 100 due jobs; optionally requeues permanent failures.
	 *
	 * @param bool $retry_permanent Requeue parked jobs.
	 *
	 * @return array Delivered, failed, permanent, orphaned and busy counts.
	 */
	public static function sweep( bool $retry_permanent = false ): array {
		self::ensure_cron();
		$counts = self::run( $retry_permanent );
		if ( ! $counts['busy'] ) {
			$permanent = 0;
			$scope     = self::scope();
			foreach ( self::options( self::QUEUE_PREFIX ) as $option ) {
				$job = self::fresh( $option );
				if ( ! empty( $job['permanent'] ) && ( '' === $job['scope'] || $scope === $job['scope'] ) ) {
					++$permanent;
				}
			}
			$counts['failed']   += $permanent - $counts['permanent'];
			$counts['permanent'] = $permanent;
		}
		return $counts;
	}

	/**
	 * A seat can retire an individual after this site attempted delivery, even if its reply was lost.
	 *
	 * @param string $external_id Membership id.
	 * @return bool Whether an individual attempt or a legacy successful fingerprint exists.
	 */
	private static function was_individual( string $external_id ): bool {
		$key = self::key( $external_id );
		return (bool) self::fresh( self::ATTEMPT_PREFIX . $key ) || (bool) self::fresh( self::STATE_PREFIX . $key );
	}

	/**
	 * Resolves connection isolation without including the secret in persisted keys.
	 *
	 * @return string Scope hash or empty for initial unconfigured capture.
	 */
	private static function scope(): string {
		$root       = Agend_WooCommerce_Bridge_Settings::base_url();
		$connection = Agend_WooCommerce_Bridge_Settings::connection();
		return '' !== $root && '' !== $connection ? hash( 'sha256', $root . '|' . $connection ) : '';
	}

	/**
	 * Resolves a per-scope holding or subscription key.
	 *
	 * @param string $external_id External id.
	 * @return string Opaque storage key.
	 */
	private static function key( string $external_id ): string {
		return hash( 'sha256', self::scope() . '|' . $external_id );
	}
}
