<?php
/** Synchronous contact tag feeds. @package Agend_Apps_Core */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Agend_Apps_Contact_Tag_Feed extends GFFeedAddOn {
	protected $_version = AGEND_APPS_CORE_VERSION;
	protected $_min_gravityforms_version = '2.9';
	protected $_slug = 'agend-contact-tag';
	protected $_path = 'agend-apps-core/agend-apps-core.php';
	protected $_full_path = AGEND_APPS_CORE_DIR . 'agend-apps-core.php';
	protected $_title = 'Agend Contact Tags';
	protected $_short_title = 'Agend Contact Tags';
	protected $_async_feed_processing = false;
	private static $_instance = null;
	private $failed_entries = array();

	public static function get_instance() {
		if ( null === self::$_instance ) {
			self::$_instance = new self();
		}
		return self::$_instance;
	}

	public function init() {
		parent::init();
		add_filter( 'gform_form_post_get_meta', array( $this, 'require_sign_in' ) );
		add_filter( 'gform_confirmation', array( $this, 'confirmation' ), 20, 4 );
	}

	public function feed_settings_fields() {
		return array( array(
			'title' => esc_html__( 'Agend contact tag', 'agend-apps-core' ),
			'fields' => array(
				array( 'name' => 'feedName', 'label' => esc_html__( 'Feed name', 'agend-apps-core' ), 'type' => 'text', 'required' => true ),
				array( 'name' => 'tag', 'label' => esc_html__( 'Contact tag', 'agend-apps-core' ), 'type' => 'text', 'required' => true ),
				array(
					'name' => 'feedCondition',
					'type' => 'feed_condition',
					'label' => esc_html__( 'Feed condition', 'agend-apps-core' ),
					'checkbox_label' => esc_html__( 'Enable condition', 'agend-apps-core' ),
					'instructions' => esc_html__( 'Add the tag if', 'agend-apps-core' ),
				),
			),
		) );
	}

	public function feed_list_columns() {
		return array( 'feedName' => esc_html__( 'Name', 'agend-apps-core' ), 'tag' => esc_html__( 'Contact tag', 'agend-apps-core' ) );
	}

	public function can_duplicate_feed( $feed_id ) {
		return true;
	}

	/** Eligibility must be recorded in this request, regardless of async filters. */
	public function is_asynchronous( $feed, $entry, $form ) {
		return false;
	}

	public function maybe_delay_feed( $entry, $form ) {
		return false;
	}

	/** Use Gravity Forms' own login gate for rendering and submission validation. */
	public function require_sign_in( $form ) {
		// The editor loads the same meta; injecting there would persist the flag on save.
		if ( is_admin() && ! wp_doing_ajax() ) {
			return $form;
		}
		foreach ( (array) $this->get_feeds( (int) $form['id'] ) as $feed ) {
			if ( empty( $feed['is_active'] ) ) {
				continue;
			}
			$form['requireLogin'] = true;
			if ( empty( $form['requireLoginMessage'] ) ) {
				$form['requireLoginMessage'] = esc_html__( 'Please sign in to complete this form.', 'agend-apps-core' );
			}
			break;
		}
		return $form;
	}

	/** The framework evaluates feedCondition before invoking this method. */
	public function process_feed( $feed, $entry, $form ) {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return $entry;
		}
		$identity = agend_apps_linked_identity_ids( $user_id );
		$contact_id = $identity['contact_id'];
		if ( '' === $contact_id ) {
			$this->add_note( $entry['id'], 'no Agend contact is linked' );
			return $entry;
		}
		// No merge tags or submitted fields: use the saved feed text exactly.
		$tag = $feed['meta']['tag'] ?? '';
		if ( ! is_string( $tag ) || '' === trim( $tag ) ) {
			$this->fail( $entry, 'the saved feed has no contact tag' );
			return $entry;
		}
		$response = agend_apps_crm_get_contact_with_site_key( $contact_id );
		if ( is_wp_error( $response ) ) {
			$this->fail( $entry, $this->failure_reason( 'contact read', $response ) );
			return $entry;
		}
		$tags = $response['data']['tags'] ?? null;
		if ( ! is_array( $tags ) || array_filter( $tags, static fn( $value ) => ! is_string( $value ) ) ) {
			$this->fail( $entry, 'the contact read returned an invalid tag list' );
			return $entry;
		}
		if ( in_array( $tag, $tags, true ) ) {
			return $entry;
		}
		$tags[] = $tag;
		$response = agend_apps_crm_update_contact_tags_with_site_key( $contact_id, $tags );
		if ( is_wp_error( $response ) ) {
			$this->fail( $entry, $this->failure_reason( 'contact update', $response ) );
		}
		return $entry;
	}

	/** Do not copy gateway messages or error data which might echo credentials. */
	private function failure_reason( string $operation, WP_Error $error ): string {
		$data = $error->get_error_data();
		$status = is_array( $data ) ? (int) ( $data['status_code'] ?? 0 ) : 0;
		if ( $status >= 400 && $status <= 599 ) {
			return $operation . ' failed (gateway HTTP ' . $status . ')';
		}
		$reasons = array(
			'agend_apps_rate_limited' => 'the gateway rate limit was reached',
			'agend_apps_invalid_response' => 'the gateway returned an invalid response',
			'http_request_failed' => 'the gateway could not be reached',
		);
		return $operation . ' failed: ' . ( $reasons[ $error->get_error_code() ] ?? 'the gateway request could not be completed' );
	}

	private function fail( array $entry, string $reason ): void {
		$this->failed_entries[ (int) $entry['id'] ] = true;
		$this->add_note( $entry['id'], 'Agend contact tag: ' . $reason . '.' );
	}

	public function confirmation( $confirmation, $form, $entry, $ajax ) {
		if ( empty( $this->failed_entries[ (int) $entry['id'] ] ) ) {
			return $confirmation;
		}
		$message = '<p role="alert">' . esc_html__( 'Your entry has been saved, but your eligibility could not be recorded yet. Please contact the association.', 'agend-apps-core' ) . '</p>';
		// A failed write must also be visible when staff chose a redirect confirmation.
		return is_string( $confirmation ) ? $confirmation . $message : $message;
	}
}
