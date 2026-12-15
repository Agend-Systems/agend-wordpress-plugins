<?php
/** Managed Gravity Forms Workflows feeds and entry delivery. @package Agend_Apps_Core */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Agend_Apps_Workflows {
	const SWITCH_KEY = 'agendWorkflowsEnabled';
	const ADDON = 'gravityformswebhooks';
	const RETRY_HOOK = 'agend_apps_workflows_retry_entry';
	const RETRY_DELAYS = array( 60, 300, 1800, 7200, 43200 );
	const BODY_META = '_agend_delivery_body';
	const CONNECTION_META = '_agend_delivery_connection';

	public static function init(): void {
		add_filter( 'gform_form_settings_fields', array( __CLASS__, 'form_settings_fields' ), 10, 2 );
		add_filter( 'gform_pre_form_settings_save', array( __CLASS__, 'normalise_switch' ) );
		// Verified in Gravity Forms 2.10.5: settings saves use GFFormDetail::save_form_info(),
		// whose CRUD handler fires this action, as does the form editor save path.
		add_action( 'gform_after_save_form', array( __CLASS__, 'save_form' ), 10, 2 );
		add_filter( 'gform_addon_pre_process_feeds', array( __CLASS__, 'filter_feeds' ), 10, 3 );
		add_filter( 'gform_webhooks_request_url', array( __CLASS__, 'request_url' ), PHP_INT_MAX, 4 );
		add_filter( 'gform_webhooks_request_args', array( __CLASS__, 'webhook_request_args' ), PHP_INT_MAX, 4 );
		add_action( 'gform_webhooks_post_request', array( __CLASS__, 'post_request' ), 10, 4 );
		add_filter( 'pre_http_request', array( __CLASS__, 'block_request' ), PHP_INT_MAX, 3 );
		add_action( self::RETRY_HOOK, array( __CLASS__, 'retry_entry' ) );
	}

	public static function available(): bool {
		return class_exists( 'GF_Webhooks' ) && class_exists( 'GFAPI' );
	}

	public static function form_settings_fields( $sections, $form ) {
		$available = self::available();
		$sections['agend_workflows'] = array(
			'title' => esc_html__( 'Agend Workflows', 'agend-apps-core' ),
			'fields' => array( array(
				'name' => self::SWITCH_KEY,
				'type' => 'toggle',
				'label' => esc_html__( 'Send entries to Agend Workflows', 'agend-apps-core' ),
				'disabled' => ! $available,
				'description' => $available
					? esc_html__( 'Publishes this form and sends active entries through the Gravity Forms Webhooks add-on. Connect Agend Workflows in Agend Apps settings first.', 'agend-apps-core' )
					: esc_html__( 'The Gravity Forms Webhooks add-on must be active to send entries to Agend Workflows.', 'agend-apps-core' ),
			) ),
		);
		return $sections;
	}

	public static function normalise_switch( $form ) {
		if ( ! self::available() ) {
			$previous = GFAPI::get_form( (int) $form['id'] );
			$form[ self::SWITCH_KEY ] = ! empty( $previous[ self::SWITCH_KEY ] );
		} else {
			$form[ self::SWITCH_KEY ] = ! empty( $form[ self::SWITCH_KEY ] );
		}
		return $form;
	}

	/** Public descriptors and entry values share the same field exclusions. */
	public static function fields( array $form ): array {
		$fields = array();
		$excluded = array( 'page', 'section', 'html', 'captcha', 'fileupload', 'post_image', 'creditcard', 'stripe_creditcard', 'square_creditcard', 'mollie_creditcard', 'product', 'option', 'quantity', 'shipping', 'total', 'coupon', 'donation' );
		foreach ( $form['fields'] ?? array() as $field ) {
			$field = (array) $field;
			$type = (string) ( $field['type'] ?? '' );
			if ( '' === $type || ! isset( $field['id'] ) || in_array( $type, $excluded, true ) || ( class_exists( 'GFCommon' ) && GFCommon::is_pricing_field( $type ) ) ) {
				continue;
			}
			$descriptor = array( 'id' => (string) $field['id'], 'label' => (string) ( $field['label'] ?? '' ), 'type' => $type );
			if ( ! empty( $field['inputs'] ) ) {
				$descriptor['inputs'] = array();
				foreach ( $field['inputs'] as $input ) {
					$input = (array) $input;
					if ( isset( $input['id'] ) ) {
						$descriptor['inputs'][] = array( 'id' => (string) $input['id'], 'label' => (string) ( $input['label'] ?? '' ) );
					}
				}
			}
			$fields[] = $descriptor;
		}
		return $fields;
	}

	/** A failed publish is visible to staff without reflecting remote error text. */
	private static function form_error(): void {
		if ( class_exists( 'GFCommon' ) ) {
			GFCommon::add_error_message( esc_html__( 'Agend Workflows could not synchronise this form. Check the connection in Agend Apps settings and save the form again.', 'agend-apps-core' ) );
		}
	}

	public static function save_form( $form, $is_new = false ): void {
		if ( ! self::available() ) {
			return;
		}
		$id = (int) $form['id'];
		$feeds = GFAPI::get_feeds( null, $id, self::ADDON, null );
		if ( is_wp_error( $feeds ) ) {
			if ( 'not_found' !== $feeds->get_error_code() ) {
				self::form_error();
				return;
			}
			$feeds = array();
		}
		$managed = array_values( array_filter( $feeds, array( __CLASS__, 'is_managed' ) ) );
		$enabled = ! empty( $form[ self::SWITCH_KEY ] );
		$state_key = 'agend_apps_workflows_form_' . $id;
		if ( ! $enabled && ! $managed && ! get_option( $state_key, false ) ) {
			return;
		}
		$body = wp_json_encode( array( 'version' => 1, 'form' => array( 'id' => $id, 'title' => (string) ( $form['title'] ?? '' ), 'active' => $enabled, 'fields' => self::fields( $form ) ) ) );
		$response = Agend_Apps_Workflows_Connection::request( 'PUT', '/forms/' . $id, $body );
		$data = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
		$published = ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) && true === ( $data['ok'] ?? false );
		if ( ! $enabled ) {
			// Stop local delivery even if the remote service is temporarily unavailable.
			foreach ( $managed as $feed ) {
				if ( is_wp_error( GFAPI::delete_feed( $feed['id'] ) ) ) {
					self::form_error();
				}
			}
			if ( $published ) {
				delete_option( $state_key );
			} else {
				update_option( $state_key, true, false );
				self::form_error();
			}
			return;
		}
		if ( ! $published ) {
			self::form_error();
			return;
		}
		update_option( $state_key, true, false );
		$meta = array(
			'agendManaged' => true,
			'feedName' => 'Agend Workflows',
			'requestURL' => Agend_Apps_Workflows_Connection::endpoint( Agend_Apps_Workflows_Connection::get(), '/entries' ),
			'requestMethod' => 'POST',
			'requestFormat' => 'json',
			'requestBodyType' => 'select_fields',
			'fieldValues' => array(),
			'requestHeaders' => array(),
			'feed_condition_conditional_logic' => false,
		);
		if ( $managed ) {
			$first = array_shift( $managed );
			// Activate first: older GFAPI::update_feed() only looks up active feeds.
			$active = GFAPI::update_feed_property( $first['id'], 'is_active', 1 );
			$result = is_wp_error( $active ) ? $active : GFAPI::update_feed( $first['id'], $meta, $id );
		} else {
			$result = GFAPI::add_feed( $id, $meta, self::ADDON );
		}
		if ( is_wp_error( $result ) ) {
			self::form_error();
			return;
		}
		foreach ( $managed as $duplicate ) {
			if ( is_wp_error( GFAPI::delete_feed( $duplicate['id'] ) ) ) {
				self::form_error();
			}
		}
	}

	public static function is_managed( $feed ): bool {
		return ( $feed['addon_slug'] ?? '' ) === self::ADDON && ! empty( $feed['meta']['agendManaged'] );
	}

	public static function envelope( array $entry, array $form ): ?array {
		if ( ( $entry['status'] ?? '' ) !== 'active' || empty( $entry['id'] ) || empty( $form['id'] ) || (int) ( $entry['form_id'] ?? 0 ) !== (int) $form['id'] ) {
			return null;
		}
		$submitted = strtotime( (string) ( $entry['date_created'] ?? '' ) . ' UTC' );
		if ( false === $submitted || empty( $entry['date_created'] ) ) {
			return null;
		}
		$values = array();
		foreach ( self::fields( $form ) as $field ) {
			$ids = isset( $field['inputs'] ) ? array_column( $field['inputs'], 'id' ) : array( $field['id'] );
			foreach ( $ids as $id ) {
				if ( isset( $entry[ $id ] ) && is_scalar( $entry[ $id ] ) ) {
					$values[ $id ] = (string) $entry[ $id ];
				}
			}
		}
		return array( 'version' => 1, 'kind' => 'entry', 'form_id' => (int) $form['id'], 'entry_id' => (int) $entry['id'], 'entry_status' => 'active', 'submitted_at' => gmdate( 'Y-m-d\TH:i:s\Z', $submitted ), 'fields' => (object) $values );
	}

	public static function filter_feeds( $feeds, $entry, $form ) {
		// This filter runs for every feed add-on. Single-submission add-ons (for example
		// payment add-ons) pass false rather than an array when no feed matches the entry.
		if ( ! is_array( $feeds ) ) {
			return $feeds;
		}
		foreach ( $feeds as $key => $feed ) {
			if ( ! self::is_managed( $feed ) ) {
				continue;
			}
			$reason = self::blocked_reason( $entry, $form );
			if ( '' !== $reason ) {
				self::record_failure( (int) $entry['id'], $reason );
				unset( $feeds[ $key ] );
			}
		}
		return $feeds;
	}

	private static function blocked_reason( array $entry, array $form ): string {
		if ( ( $entry['status'] ?? '' ) !== 'active' ) {
			return 'entry_not_active';
		}
		if ( ! self::available() || empty( $form[ self::SWITCH_KEY ] ) ) {
			return 'form_not_connected';
		}
		return null === Agend_Apps_Workflows_Connection::get() ? 'not_connected' : '';
	}

	public static function request_url( $url, $feed, $entry, $form ) {
		$connection = Agend_Apps_Workflows_Connection::get();
		return self::is_managed( $feed ) && $connection ? Agend_Apps_Workflows_Connection::endpoint( $connection, '/entries' ) : $url;
	}

	/** Store final JSON once; even an edited entry or form must replay identical bytes. */
	private static function prepare_body( array $entry, array $form ): ?string {
		$id = (int) $entry['id'];
		$connection = Agend_Apps_Workflows_Connection::get();
		$saved = gform_get_meta( $id, self::BODY_META );
		if ( is_string( $saved ) && '' !== $saved ) {
			return gform_get_meta( $id, self::CONNECTION_META ) === $connection['c'] ? $saved : null;
		}
		$envelope = self::envelope( $entry, $form );
		$body = null === $envelope ? false : wp_json_encode( $envelope );
		if ( ! is_string( $body ) ) {
			return null;
		}
		gform_update_meta( $id, self::CONNECTION_META, $connection['c'] );
		gform_update_meta( $id, self::BODY_META, $body );
		return $body;
	}

	public static function webhook_request_args( $args, $feed, $entry, $form ) {
		if ( ! self::is_managed( $feed ) ) {
			return $args;
		}
		$reason = self::blocked_reason( $entry, $form );
		$body = '' === $reason ? self::prepare_body( $entry, $form ) : null;
		if ( null === $body ) {
			self::record_failure( (int) $entry['id'], $reason ?: 'invalid_envelope' );
			// Defence for direct process_feed() calls which bypass pre_process_feeds.
			return array( 'agend_workflows_blocked' => true, 'body' => '' );
		}
		// Replace rather than amend the add-on's data; sign the exact string sent.
		return Agend_Apps_Workflows_Connection::request_args( Agend_Apps_Workflows_Connection::get(), 'POST', $body );
	}

	public static function block_request( $preempt, $args, $url ) {
		return ! empty( $args['agend_workflows_blocked'] ) ? new WP_Error( 'agend_workflows_skipped', 'Agend Workflows delivery skipped.' ) : $preempt;
	}

	/** Only controlled reason codes go into entry meta, never response messages. */
	public static function classify( $response ): array {
		if ( is_wp_error( $response ) ) {
			return array( 'status' => null, 'reason' => 'network_error', 'transient' => true, 'receipt' => '' );
		}
		$status = wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		$receipt = is_array( $data ) ? ( $data['receipt'] ?? '' ) : '';
		$accepted = 200 === $status && is_string( $receipt ) && 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/iD', $receipt );
		return array( 'status' => $status, 'reason' => $accepted ? 'accepted' : ( 200 === $status ? 'invalid_receipt' : 'http_' . $status ), 'transient' => ! $accepted && ( 200 === $status || 0 === $status || 429 === $status || $status >= 500 ), 'receipt' => $accepted ? $receipt : '' );
	}

	private static function record_failure( int $id, string $reason ): void {
		self::record_outcome( $id, array( 'status' => null, 'reason' => $reason, 'transient' => false, 'receipt' => '' ) );
	}

	public static function record_outcome( int $id, array $outcome ): void {
		$attempts = json_decode( (string) gform_get_meta( $id, 'agend_delivery_attempts' ), true );
		$attempts = is_array( $attempts ) ? $attempts : array();
		$attempts[] = array( 'at' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'status' => $outcome['status'], 'reason' => $outcome['reason'] );
		gform_update_meta( $id, 'agend_delivery_attempts', wp_json_encode( $attempts ) );
		wp_clear_scheduled_hook( self::RETRY_HOOK, array( $id ) );
		gform_delete_meta( $id, 'agend_delivery_next_at' );
		gform_delete_meta( $id, 'agend_delivery_receipt' );
		$status = 'failed';
		if ( '' !== $outcome['receipt'] ) {
			$status = 'delivered';
			gform_update_meta( $id, 'agend_delivery_receipt', $outcome['receipt'] );
		} elseif ( $outcome['transient'] && count( $attempts ) <= count( self::RETRY_DELAYS ) ) {
			$next = time() + self::RETRY_DELAYS[ count( $attempts ) - 1 ];
			if ( wp_schedule_single_event( $next, self::RETRY_HOOK, array( $id ) ) ) {
				$status = 'retrying';
				gform_update_meta( $id, 'agend_delivery_next_at', $next );
			}
		}
		gform_update_meta( $id, 'agend_delivery_status', $status );
	}

	public static function post_request( $response, $feed, $entry, $form ): void {
		if ( ! self::is_managed( $feed ) || ( is_wp_error( $response ) && 'agend_workflows_skipped' === $response->get_error_code() ) ) {
			return;
		}
		self::record_outcome( (int) $entry['id'], self::classify( $response ) );
	}

	public static function retry_entry( $entry_id ): void {
		if ( 'retrying' === gform_get_meta( (int) $entry_id, 'agend_delivery_status' ) ) {
			self::send_entry( (int) $entry_id );
		}
	}

	/** Shared server sender, also callable by entry ID for a future staff retry. */
	public static function send_entry( int $entry_id ) {
		if ( ! class_exists( 'GFAPI' ) ) {
			return new WP_Error( 'agend_workflows_unavailable', 'Gravity Forms is unavailable.' );
		}
		$entry = GFAPI::get_entry( $entry_id );
		if ( is_wp_error( $entry ) ) {
			self::record_failure( $entry_id, 'entry_not_found' );
			return $entry;
		}
		$form = GFAPI::get_form( (int) $entry['form_id'] );
		$reason = ! is_array( $form ) ? 'form_not_connected' : self::blocked_reason( $entry, $form );
		$body = '' === $reason ? self::prepare_body( $entry, $form ) : null;
		if ( null === $body ) {
			self::record_failure( $entry_id, $reason ?: 'invalid_envelope' );
			return new WP_Error( 'agend_workflows_skipped', 'Agend Workflows delivery skipped.' );
		}
		$response = Agend_Apps_Workflows_Connection::request( 'POST', '/entries', $body );
		self::record_outcome( $entry_id, self::classify( $response ) );
		return $response;
	}
}
