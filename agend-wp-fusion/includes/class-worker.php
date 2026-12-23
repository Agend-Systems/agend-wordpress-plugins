<?php
/**
 * Takes in changes from Agend and works through them.
 *
 * @package Agend_WP_Fusion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The queue worker. */
final class Agend_WP_Fusion_Worker {
	const RUN      = 'agend_wp_fusion_run';
	const COMPARE  = 'agend_wp_fusion_compare';
	const PEOPLE   = '_agend_apps_contact_id';
	const TOO_LATE = 3 * DAY_IN_SECONDS;

	/** Registers the intake and the schedules. */
	public static function register(): void {
		add_filter( 'agend_apps_webhook_save', array( __CLASS__, 'save' ), 10, 4 );
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( self::RUN, array( __CLASS__, 'run' ) );
		add_action( self::COMPARE, array( __CLASS__, 'compare_everyone' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	/** Adds a one-minute schedule. */
	public static function schedules( $schedules ) {
		$schedules['agend_wp_fusion_minute'] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => __( 'Every minute', 'agend-wp-fusion' ),
		);
		return $schedules;
	}

	/** Keeps both schedules in place. The daily comparison follows local time, so daylight saving does not move it. */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::RUN ) ) {
			wp_schedule_event( time(), 'agend_wp_fusion_minute', self::RUN );
		}
		if ( ! wp_next_scheduled( self::COMPARE ) ) {
			$next = current_datetime()->setTime( (int) Agend_WP_Fusion_Settings::get()['send_hour'], 0 );
			$next = $next <= current_datetime() ? $next->modify( '+1 day' ) : $next;
			wp_schedule_single_event( $next->getTimestamp(), self::COMPARE );
		}
	}

	/**
	 * Saves a membership change before Agend is told it arrived.
	 *
	 * @param true|WP_Error $saved    Whether the delivery is safe so far.
	 * @param string        $event_id Delivery id.
	 * @param string        $type     Event type.
	 * @param array         $envelope Delivery.
	 * @return true|WP_Error
	 */
	public static function save( $saved, string $event_id, string $type, array $envelope ) {
		if ( is_wp_error( $saved ) || ! preg_match( '/^crm\.(membership|seat)\.([a-z_]+)$/', $type, $part ) || 'off' === Agend_WP_Fusion_Settings::get()['mode'] ) {
			return $saved;
		}
		$data = isset( $envelope['data'] ) && is_array( $envelope['data'] ) ? $envelope['data'] : array();
		if ( '' === $event_id ) {
			return new WP_Error( 'missing_event_id' );
		}
		$seat    = 'seat' === $part[1];
		$event   = ( $seat ? 'seat_' : '' ) . $part[2];
		$holding = (string) ( $data[ $seat ? 'corporate_membership_id' : 'membership_id' ] ?? '' );
		$contact = (string) ( $data['contact_id'] ?? '' );
		$when    = (string) ( $data['order_id'] ?? $data[ $part[2] . '_at' ] ?? $envelope['created_at'] ?? '' );
		$moment  = strtotime( (string) ( $data[ $part[2] . '_at' ] ?? $envelope['created_at'] ?? '' ) );
		$known   = '' !== $contact && in_array( $event, Agend_WP_Fusion_Settings::EVENTS, true );
		$row     = array(
			'event_id'    => substr( $event_id, 0, 150 ),
			'kind'        => '' === $contact ? 'spread' : ( $known ? 'event' : 'refresh' ),
			'contact_id'  => $contact,
			'holding_id'  => $holding,
			'happened_at' => $moment ? $moment : time(),
			'sequence'    => max( 0, (int) ( $envelope['sequence'] ?? 0 ) ),
			'detail'      => array(
				'event'    => $event,
				'account'  => (string) ( $envelope['account_id'] ?? $data['account_id'] ?? '' ),
				'contacts' => array_values( array_filter( (array) ( $data['seat_contact_ids'] ?? array() ), 'is_string' ) ),
			),
		);
		if ( $known ) {
			$row['occurrence'] = implode( ':', array( $event, $seat ? (string) ( $data['seat_id'] ?? '' ) : $holding, 'created' === $event ? '' : $when ) );
		}
		return Agend_WP_Fusion_Store::add( $row ) ? $saved : new WP_Error( 'not_saved' );
	}

	/** Queues a check of every linked person, which also finds the reminders due today. */
	public static function compare_everyone(): void {
		$next = current_datetime()->modify( '+1 day' )->setTime( (int) Agend_WP_Fusion_Settings::get()['send_hour'], 0 );
		if ( ! wp_next_scheduled( self::COMPARE ) ) {
			wp_schedule_single_event( $next->getTimestamp(), self::COMPARE );
		}
		if ( 'off' === Agend_WP_Fusion_Settings::get()['mode'] ) {
			return;
		}
		global $wpdb;
		$day = current_datetime()->format( 'Ymd' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One column for every linked person.
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value <> ''", self::PEOPLE ) ) as $contact ) {
			self::refresh( (string) $contact, 'compare-' . $day );
		}
		Agend_WP_Fusion_Store::prune();
	}

	/** Queues one person. The same reason queues them once. */
	public static function refresh( string $contact_id, string $reason ): bool {
		return Agend_WP_Fusion_Store::add(
			array(
				'event_id'   => $reason . ':' . $contact_id,
				'kind'       => 'refresh',
				'contact_id' => $contact_id,
			)
		);
	}

	/**
	 * Works through what is due. Only one worker runs at a time.
	 *
	 * @param int $seconds Time budget.
	 */
	public static function run( $seconds = 45 ): void {
		if ( 'off' === Agend_WP_Fusion_Settings::get()['mode'] || ! Agend_WP_Fusion_Store::lock() ) {
			return;
		}
		$stop = time() + max( 1, (int) $seconds );
		try {
			do {
				$rows = Agend_WP_Fusion_Store::due( 20 );
				foreach ( $rows as $row ) {
					self::step( $row );
					if ( time() >= $stop ) {
						break 2;
					}
				}
			} while ( $rows );
		} finally {
			Agend_WP_Fusion_Store::unlock();
		}
	}

	/** Runs one row and records what happened. */
	private static function step( array $row ): void {
		try {
			$outcome = 'spread' === $row['kind'] ? self::spread( $row ) : self::person( $row );
		} catch ( Throwable $error ) {
			$outcome = array( 'retry', 'unexpected_error' );
		}
		list( $state, $note ) = $outcome;
		if ( 'retry' === $state ) {
			$attempts = (int) $row['attempts'] + 1;
			Agend_WP_Fusion_Store::change(
				$row['id'],
				array(
					'attempts' => $attempts,
					'note'     => $note,
					'due_at'   => time() + min( HOUR_IN_SECONDS, 30 * ( 2 ** min( 7, $attempts - 1 ) ) ),
				)
			);
			return;
		}
		Agend_WP_Fusion_Store::change(
			$row['id'],
			array(
				'state'  => $state,
				'note'   => $note,
				'result' => $outcome[2] ?? array(),
			)
		);
	}

	/** Turns a company change into one check for each person it covers. */
	private static function spread( array $row ): array {
		if ( self::is_foreign( (string) $row['detail']['account'] ) ) {
			return array( 'review', 'wrong_organisation' );
		}
		$people = $row['detail']['contacts'];
		if ( ! $people ) {
			$people = Agend_WP_Fusion_Facts::seat_holders( $row['holding_id'] );
			if ( is_wp_error( $people ) ) {
				return array( 'retry', $people->get_error_code() );
			}
		}
		foreach ( $people as $contact ) {
			if ( ! self::refresh( (string) $contact, 'spread-' . $row['id'] ) ) {
				return array( 'retry', 'not_saved' );
			}
		}
		return array( 'done', 'people_' . count( $people ) );
	}

	/** Brings one person's CRM record up to date, then announces the event if there is one. */
	private static function person( array $row ): array {
		$settings = Agend_WP_Fusion_Settings::get();
		if ( self::is_foreign( (string) ( $row['detail']['account'] ?? '' ) ) ) {
			return array( 'review', 'wrong_organisation' );
		}
		if ( 'sending' === $row['effect'] ) {
			return array( 'review', 'may_have_been_announced' );
		}
		$users = get_users(
			array(
				'meta_key'   => self::PEOPLE, // phpcs:ignore WordPress.DB.SlowDBQuery -- The only link between a person and Agend.
				'meta_value' => $row['contact_id'], // phpcs:ignore WordPress.DB.SlowDBQuery
				'number'     => 2,
				'fields'     => 'ID',
			)
		);
		if ( ! $users ) {
			return array( 'done', 'no_site_account' );
		}
		if ( count( $users ) > 1 ) {
			return array( 'review', 'two_site_accounts' );
		}
		$user_id = (int) $users[0];
		// A tag that went out is recorded first, whatever the mode or the mapping is by now.
		if ( 'sent' === $row['effect'] && ! Agend_WP_Fusion_Gateway::mark( $user_id, (array) ( $row['detail']['tags'] ?? array() ) ) ) {
			return array( 'review', 'event_tag_not_recorded' );
		}
		$facts   = Agend_WP_Fusion_Facts::read( $row['contact_id'] );
		if ( is_wp_error( $facts ) ) {
			return 404 === Agend_WP_Fusion_Facts::status( $facts ) ? array( 'review', 'person_not_found' ) : array( 'retry', $facts->get_error_code() );
		}
		if ( self::is_foreign( $facts['account_id'] ) ) {
			return array( 'review', 'wrong_organisation' );
		}
		Agend_WP_Fusion_Settings::bind( $facts['account_id'] );
		if ( ! Agend_WP_Fusion_Gateway::ready() ) {
			return array( 'retry', 'wp_fusion_not_ready' );
		}
		$plan = Agend_WP_Fusion_Plan::build( $facts, $settings );
		if ( 'live' !== $settings['mode'] ) {
			$change = Agend_WP_Fusion_Gateway::compare( $user_id, $plan, $settings );
			return is_wp_error( $change ) ? array( 'retry', $change->get_error_code() ) : array( 'done', 'preview', $change + array( 'revision' => $settings['revision'] ) );
		}
		$change = Agend_WP_Fusion_Gateway::apply( $user_id, $plan, $settings );
		if ( is_wp_error( $change ) ) {
			return array( 'crm_contact_missing' === $change->get_error_code() ? 'review' : 'retry', $change->get_error_code() );
		}
		$note = self::announce( $row, $user_id, $facts, $settings );
		if ( is_wp_error( $note ) ) {
			return array( in_array( $note->get_error_code(), array( 'event_tag_not_ours', 'event_tag_not_recorded' ), true ) ? 'review' : 'retry', $note->get_error_code(), $change );
		}
		if ( null === $note ) {
			return array( 'review', 'may_have_been_announced', $change );
		}
		if ( ! self::queue_reminders( $row['contact_id'], $facts, $settings ) ) {
			return array( 'retry', 'not_saved' );
		}
		return array( 'done', $note, $change + array( 'revision' => $settings['revision'] ) );
	}

	/**
	 * Announces an event or a reminder at most once.
	 *
	 * @return string|WP_Error|null What happened, an error when nothing was announced, or null when it cannot tell.
	 */
	private static function announce( array $row, int $user_id, array $facts, array $settings ) {
		if ( 'sent' === $row['effect'] ) {
			return 'announced';
		}
		if ( 'refresh' === $row['kind'] ) {
			return 'updated';
		}
		if ( 'reminder' === $row['kind'] ) {
			$wanted = array_intersect_key( $row['detail'], array_flip( array( 'holding', 'date', 'days' ) ) );
			$tags   = in_array( $wanted, Agend_WP_Fusion_Plan::reminders( $facts, $settings, current_datetime() ), false ) ? $settings['reminders'][ $wanted['days'] ] ?? array() : array(); // phpcs:ignore WordPress.PHP.StrictInArray -- Same keys in any order.
			$reason = 'reminder_no_longer_due';
		} else {
			$tags   = $settings['events'][ $row['detail']['event'] ] ?? array();
			$reason = $tags ? 'overtaken' : 'updated';
			if ( $tags && ( ! Agend_WP_Fusion_Plan::still_true( $row['detail']['event'], $row['holding_id'], $facts ) || Agend_WP_Fusion_Store::overtaken( $row ) ) ) {
				$tags = array();
			} elseif ( $tags && (int) $row['happened_at'] < time() - self::TOO_LATE ) {
				$tags   = array();
				$reason = 'too_late_to_announce';
			}
		}
		if ( ! $tags ) {
			return $reason;
		}
		$cleared = Agend_WP_Fusion_Gateway::clear( $user_id, $tags, (bool) $settings['adopt'] );
		if ( is_wp_error( $cleared ) ) {
			return $cleared;
		}
		// The tags are saved with the row, because the mapping may change before a retry.
		$sending = array(
			'effect' => 'sending',
			'detail' => array( 'tags' => $tags ) + $row['detail'],
		);
		if ( ! Agend_WP_Fusion_Store::change( $row['id'], $sending ) ) {
			return new WP_Error( 'not_saved' );
		}
		if ( ! Agend_WP_Fusion_Gateway::announce( $user_id, $tags ) ) {
			return null;
		}
		$sent   = Agend_WP_Fusion_Store::change( $row['id'], array( 'effect' => 'sent' ) );
		$marked = Agend_WP_Fusion_Gateway::mark( $user_id, $tags );
		if ( ! $sent ) {
			return null;
		}
		return $marked ? 'announced' : new WP_Error( 'event_tag_not_recorded' );
	}

	/** Saves the reminders due now, once for each membership, renewal date and offset. False when one was not saved. */
	private static function queue_reminders( string $contact_id, array $facts, array $settings ): bool {
		foreach ( Agend_WP_Fusion_Plan::reminders( $facts, $settings, current_datetime() ) as $due ) {
			$key = implode( ':', array( 'reminder', $due['holding'], $due['date'], $due['days'] ) );
			$saved = Agend_WP_Fusion_Store::add(
				array(
					'event_id'   => $key,
					'occurrence' => $key,
					'kind'       => 'reminder',
					'contact_id' => $contact_id,
					'holding_id' => $due['holding'],
					'detail'     => $due,
				)
			);
			if ( ! $saved ) {
				return false;
			}
		}
		return true;
	}

	/** Checks a change belongs to another organisation. */
	private static function is_foreign( string $account_id ): bool {
		$own = Agend_WP_Fusion_Settings::get()['account_id'];
		return '' !== $account_id && '' !== $own && $account_id !== $own;
	}

	/**
	 * Settles a row that needs a person.
	 *
	 * @param int    $id     Row.
	 * @param string $answer `retry`, or `close` to leave it as it is.
	 */
	public static function settle( int $id, string $answer ): bool {
		$row = Agend_WP_Fusion_Store::find( $id );
		if ( ! $row || 'review' !== $row['state'] ) {
			return false;
		}
		return Agend_WP_Fusion_Store::change(
			$id,
			'retry' === $answer
				? array(
					'state'  => 'waiting',
					// Staff decide about an uncertain announcement. One that is known to have gone out is never repeated.
					'effect' => 'sent' === $row['effect'] ? 'sent' : '',
					'due_at' => time(),
				)
				: array(
					'state' => 'done',
					'note'  => 'closed_by_staff',
				)
		);
	}
}
