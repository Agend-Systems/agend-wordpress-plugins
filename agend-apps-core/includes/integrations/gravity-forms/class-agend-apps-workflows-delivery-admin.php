<?php
/** Staff delivery status and retry controls. @package Agend_Apps_Core */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Agend_Apps_Workflows_Delivery_Admin {
	const COLUMN = 'agend_delivery_status';
	const ACTION = 'agend_apps_workflows_retry_delivery';
	private static $retry_forms = array();

	public static function init(): void {
		add_filter( 'gform_entry_list_columns', array( __CLASS__, 'columns' ), 10, 2 );
		add_filter( 'gform_entries_column_filter', array( __CLASS__, 'column_value' ), 10, 5 );
		add_filter( 'gform_entries_action_links', array( __CLASS__, 'row_actions' ), 10, 4 );
		add_filter( 'gform_entry_detail_meta_boxes', array( __CLASS__, 'meta_boxes' ), 10, 3 );
		add_action( 'admin_footer', array( __CLASS__, 'retry_forms' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_retry' ) );
		// Both entry screens call GFForms::admin_header(), which displays GFCommon's
		// queued messages. Queue on admin_init before either screen renders.
		add_action( 'admin_init', array( __CLASS__, 'notice' ) );
	}

	private static function can_edit(): bool {
		return class_exists( 'GFCommon' ) && GFCommon::current_user_can_any( 'gravityforms_edit_entries' );
	}

	private static function visible( $form ): bool {
		return self::can_edit() && is_array( $form ) && ! empty( $form[ Agend_Apps_Workflows::SWITCH_KEY ] );
	}

	private static function form( int $id ) {
		return class_exists( 'GFAPI' ) ? GFAPI::get_form( $id ) : false;
	}

	public static function columns( $columns, $form_id ) {
		if ( self::visible( self::form( (int) $form_id ) ) ) {
			$columns[ self::COLUMN ] = esc_html__( 'Agend delivery', 'agend-apps-core' );
		}
		return $columns;
	}

	private static function attempts( int $id ): array {
		$attempts = json_decode( (string) gform_get_meta( $id, 'agend_delivery_attempts' ), true );
		return is_array( $attempts ) ? array_values( array_filter( $attempts, 'is_array' ) ) : array();
	}

	private static function reason( string $code ): string {
		$reasons = array(
			'accepted' => __( 'Agend accepted the entry.', 'agend-apps-core' ),
			'network_error' => __( 'Agend could not be reached.', 'agend-apps-core' ),
			'invalid_receipt' => __( 'Agend did not return a valid receipt.', 'agend-apps-core' ),
			'http_401' => __( 'Agend could not verify the connection signature.', 'agend-apps-core' ),
			'http_404' => __( 'The Agend connection could not be found.', 'agend-apps-core' ),
			'http_409' => __( 'Agend received different data for this entry identity.', 'agend-apps-core' ),
			'http_422' => __( 'Agend could not validate the entry.', 'agend-apps-core' ),
			'http_429' => __( 'Agend is receiving too many requests. Try again later.', 'agend-apps-core' ),
			'http_5xx' => __( 'Agend is temporarily unavailable.', 'agend-apps-core' ),
			'entry_not_active' => __( 'The entry is not active.', 'agend-apps-core' ),
			'form_not_connected' => __( 'The form is not connected to Agend Workflows.', 'agend-apps-core' ),
			'not_connected' => __( 'Agend Workflows is not connected.', 'agend-apps-core' ),
			'invalid_envelope' => __( 'The original entry data cannot be sent with this connection.', 'agend-apps-core' ),
			'entry_not_found' => __( 'The entry could not be found.', 'agend-apps-core' ),
		);
		if ( preg_match( '/^http_5[0-9]{2}$/D', $code ) ) {
			$code = 'http_5xx';
		}
		return $reasons[ $code ] ?? __( 'The delivery could not be completed.', 'agend-apps-core' );
	}

	private static function date( $value ): string {
		$timestamp = is_numeric( $value ) ? (int) $value : strtotime( (string) $value );
		return $timestamp ? (string) wp_date( get_option( 'date_format', 'j F Y' ) . ' ' . get_option( 'time_format', 'g:i a' ), $timestamp ) : __( 'Unknown time', 'agend-apps-core' );
	}

	/** Sender metadata is the last recorded outcome; never infer success from older attempts. */
	private static function status_text( int $id ): string {
		$status = gform_get_meta( $id, self::COLUMN );
		if ( 'delivered' === $status ) {
			return __( 'Delivered', 'agend-apps-core' ) . '. ' . __( 'Receipt:', 'agend-apps-core' ) . ' ' . (string) gform_get_meta( $id, 'agend_delivery_receipt' );
		}
		if ( 'retrying' === $status ) {
			return __( 'Retrying', 'agend-apps-core' ) . '. ' . __( 'Next attempt:', 'agend-apps-core' ) . ' ' . self::date( gform_get_meta( $id, 'agend_delivery_next_at' ) );
		}
		if ( 'failed' === $status ) {
			$attempts = self::attempts( $id );
			$last = end( $attempts );
			return __( 'Failed', 'agend-apps-core' ) . '. ' . self::reason( (string) ( $last['reason'] ?? '' ) );
		}
		return __( 'Not sent', 'agend-apps-core' );
	}

	public static function column_value( $value, $form_id, $field_id, $entry, $query_string = '' ) {
		if ( self::COLUMN !== $field_id ) {
			return $value;
		}
		return self::visible( self::form( (int) $form_id ) ) ? esc_html( self::status_text( (int) $entry['id'] ) ) : '';
	}

	private static function can_retry( array $entry ): bool {
		return self::visible( self::form( (int) $entry['form_id'] ) ) && in_array( gform_get_meta( (int) $entry['id'], self::COLUMN ), array( 'failed', 'retrying' ), true );
	}

	/** GF wraps both screens in forms. Associate buttons with separate footer forms. */
	private static function retry_button( array $entry, bool $detail ): string {
		if ( ! self::can_retry( $entry ) ) {
			return '';
		}
		$id = (int) $entry['id'];
		$form_id = 'agend-retry-' . $id . ( $detail ? '-detail' : '-list' );
		self::$retry_forms[ $form_id ] = array( 'entry_id' => $id, 'detail' => $detail );
		return '<button type="submit" class="' . ( $detail ? 'button' : 'button-link' ) . '" form="' . esc_attr( $form_id ) . '">' . esc_html__( 'Retry delivery', 'agend-apps-core' ) . '</button>';
	}

	public static function row_actions( $actions, $filter, $entry, $form_id ) {
		$button = self::retry_button( $entry, false );
		if ( '' !== $button ) {
			$actions['agend_retry_delivery'] = array( 'class' => 'agend-retry-delivery', 'link' => $button );
		}
		return $actions;
	}

	public static function meta_boxes( $boxes, $entry, $form ) {
		if ( self::visible( $form ) ) {
			$boxes['agend_delivery'] = array(
				'title' => esc_html__( 'Agend delivery', 'agend-apps-core' ),
				'callback' => array( __CLASS__, 'render_detail' ),
				'context' => 'side',
				'callback_args' => $entry,
			);
		}
		return $boxes;
	}

	public static function render_detail( $object, $box ): void {
		$entry = $box['args'];
		if ( ! self::visible( self::form( (int) $entry['form_id'] ) ) ) {
			return;
		}
		$id = (int) $entry['id'];
		$attempts = self::attempts( $id );
		echo '<p>' . esc_html( self::status_text( $id ) ) . '</p>';
		// The receipt and next attempt are included in the status above when applicable.
		echo '<p>' . esc_html__( 'Attempts:', 'agend-apps-core' ) . ' ' . esc_html( (string) count( $attempts ) ) . '</p><ol>';
		foreach ( $attempts as $attempt ) {
			echo '<li>' . esc_html( self::date( $attempt['at'] ?? '' ) ) . ': ' . esc_html( self::reason( (string) ( $attempt['reason'] ?? '' ) ) ) . '</li>';
		}
		echo '</ol>' . self::retry_button( $entry, true ); // Escaped HTML built locally.
	}

	public static function retry_forms(): void {
		foreach ( self::$retry_forms as $form_id => $request ) {
			echo '<form hidden id="' . esc_attr( $form_id ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
			echo '<input type="hidden" name="entry_id" value="' . esc_attr( (string) $request['entry_id'] ) . '" />';
			echo '<input type="hidden" name="detail" value="' . ( $request['detail'] ? '1' : '0' ) . '" />';
			echo '<input type="hidden" name="_agend_nonce" value="' . esc_attr( wp_create_nonce( self::ACTION . '_' . $request['entry_id'] ) ) . '" />';
			echo '</form>';
		}
		self::$retry_forms = array();
	}

	/** Validate a POST and use only the saved entry to select its form and identity. */
	public static function retry_request(): string {
		$id = isset( $_POST['entry_id'] ) && is_scalar( $_POST['entry_id'] ) ? absint( $_POST['entry_id'] ) : 0;
		$nonce = isset( $_POST['_agend_nonce'] ) && is_string( $_POST['_agend_nonce'] ) ? wp_unslash( $_POST['_agend_nonce'] ) : '';
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! self::can_edit() || ! wp_verify_nonce( $nonce, self::ACTION . '_' . $id ) ) {
			wp_die( esc_html__( 'You cannot retry this delivery.', 'agend-apps-core' ), '', array( 'response' => 403 ) );
		}
		$entry = class_exists( 'GFAPI' ) ? GFAPI::get_entry( $id ) : false;
		if ( ! is_array( $entry ) || ! self::can_retry( $entry ) ) {
			wp_die( esc_html__( 'This entry is not available for retry.', 'agend-apps-core' ), '', array( 'response' => 400 ) );
		}
		// Cancel before sending, not just after the request returns in record_outcome().
		wp_clear_scheduled_hook( Agend_Apps_Workflows::RETRY_HOOK, array( $id ) );
		Agend_Apps_Workflows::send_entry( $id );
		$args = array( 'page' => 'gf_entries', 'id' => (int) $entry['form_id'], 'agend_delivery_notice' => $id );
		if ( isset( $_POST['detail'] ) && '1' === $_POST['detail'] ) {
			$args['view'] = 'entry';
			$args['lid'] = $id;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	public static function handle_retry(): void {
		wp_safe_redirect( self::retry_request() );
		exit;
	}

	public static function notice(): void {
		if ( ! self::can_edit() || ( $_GET['page'] ?? '' ) !== 'gf_entries' || ! isset( $_GET['agend_delivery_notice'] ) || ! is_scalar( $_GET['agend_delivery_notice'] ) ) {
			return;
		}
		$id = absint( $_GET['agend_delivery_notice'] );
		$entry = class_exists( 'GFAPI' ) ? GFAPI::get_entry( $id ) : false;
		if ( ! is_array( $entry ) || ! self::visible( self::form( (int) $entry['form_id'] ) ) ) {
			return;
		}
		$status = gform_get_meta( $id, self::COLUMN );
		$message = esc_html__( 'Agend Workflows delivery:', 'agend-apps-core' ) . ' ' . esc_html( self::status_text( $id ) );
		if ( 'delivered' === $status ) {
			GFCommon::add_message( $message );
		} else {
			GFCommon::add_error_message( $message );
		}
	}
}
