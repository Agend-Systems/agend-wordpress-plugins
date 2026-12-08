<?php
/** Gravity Forms API contract for isolated Workflows tests. */

require_once __DIR__ . '/gravity-forms-stubs.php';

if ( ! defined( 'AGEND_TEST_NO_WEBHOOKS' ) ) {
	class GF_Webhooks {}
}

class GFAPI {
	public static array $forms = array();
	public static array $entries = array();
	public static array $feeds = array();
	public static array $meta = array();
	public static $feed_error = null;
	public static function get_form( $id ) { return self::$forms[ $id ] ?? false; }
	public static function get_entry( $id ) { return self::$entries[ $id ] ?? new WP_Error( 'not_found', 'Entry not found.' ); }
	public static function get_feeds( $ids = null, $form_ids = null, $slug = null, $active = true ) {
		if ( self::$feed_error ) { return self::$feed_error; }
		return array_values( array_filter( self::$feeds, static fn( $feed ) => ( null === $form_ids || $feed['form_id'] === $form_ids ) && ( null === $slug || $feed['addon_slug'] === $slug ) && ( null === $active || (bool) $feed['is_active'] === (bool) $active ) ) );
	}
	public static function add_feed( $form_id, $meta, $slug ) {
		$id = count( self::$feeds ) + 100;
		self::$feeds[ $id ] = array( 'id' => $id, 'form_id' => $form_id, 'meta' => $meta, 'addon_slug' => $slug, 'is_active' => 1 );
		return $id;
	}
	public static function update_feed( $id, $meta, $form_id = null ) {
		self::$feeds[ $id ]['meta'] = $meta;
		return 1;
	}
	public static function update_feed_property( $id, $key, $value ) {
		self::$feeds[ $id ][ $key ] = $value;
		return true;
	}
	public static function delete_feed( $id ) { unset( self::$feeds[ $id ] ); return true; }
}

class GFCommon {
	public static array $errors = array();
	public static array $messages = array();
	public static function current_user_can_any( $capability ) { return current_user_can( $capability ); }
	public static function is_pricing_field( $type ) { return in_array( $type, array( 'product', 'singleproduct', 'hiddenproduct', 'option', 'quantity', 'shipping', 'singleshipping', 'total', 'creditcard', 'donation' ), true ); }
	public static function add_message( $message, $is_error = false ) {
		if ( $is_error ) { self::$errors[] = $message; } else { self::$messages[] = $message; }
	}
	public static function add_error_message( $message ) { self::add_message( $message, true ); }
}

function gform_get_meta( $id, $key ) { return GFAPI::$meta[ $id ][ $key ] ?? ''; }
function gform_update_meta( $id, $key, $value ) { GFAPI::$meta[ $id ][ $key ] = $value; }
function gform_delete_meta( $id, $key ) { unset( GFAPI::$meta[ $id ][ $key ] ); }
function add_settings_error( $setting, $code, $message ) { $GLOBALS['workflows_settings_errors'][] = $code; }

class Workflows_Test_Json extends RuntimeException {
	public $payload;
	public $status;
	public function __construct( array $payload, int $status = 200 ) {
		$this->payload = $payload;
		$this->status = $status;
		parent::__construct( 'JSON response' );
	}
}
function check_ajax_referer( $action, $arg ) {
	$GLOBALS['workflows_checked_nonce'] = array( $action, $arg );
	if ( empty( $GLOBALS['workflows_nonce_valid'] ) ) { throw new RuntimeException( 'Invalid nonce' ); }
}
function wp_send_json_error( $data, $status = 200 ) { throw new Workflows_Test_Json( array( 'success' => false, 'data' => $data ), $status ); }
function wp_send_json_success( $data ) { throw new Workflows_Test_Json( array( 'success' => true, 'data' => $data ) ); }
