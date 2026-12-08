<?php
/** Server-side Workflows connection settings and signing. @package Agend_Apps_Core */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Agend_Apps_Workflows_Connection {
	const OPTION = 'agend_apps_workflows_connection_key';
	const INPUT = 'agend_apps_workflows_key_input';
	const ORGANISATION = 'agend_apps_workflows_organisation';

	/** Parse the versioned, unpadded base64url key without changing secret bytes. */
	public static function parse_key( $key ): ?array {
		if ( ! is_string( $key ) || strlen( $key ) > 8192 || ! preg_match( '/^agwp1\.([A-Za-z0-9_-]+)$/D', $key, $match ) ) {
			return null;
		}
		$decoded = base64_decode( strtr( $match[1], '-_', '+/' ), true );
		if ( false === $decoded || rtrim( strtr( base64_encode( $decoded ), '+/', '-_' ), '=' ) !== $match[1] ) {
			return null;
		}
		$data = json_decode( $decoded, true );
		if ( ! is_array( $data ) || ! isset( $data['u'], $data['c'], $data['s'] ) || ! is_string( $data['u'] ) || ! is_string( $data['c'] ) || ! is_string( $data['s'] ) ) {
			return null;
		}
		$url = parse_url( $data['u'] );
		if ( ! is_array( $url ) || empty( $url['host'] ) || isset( $url['user'] ) || isset( $url['pass'] ) || isset( $url['query'] ) || isset( $url['fragment'] ) || substr( $data['u'], -1 ) === '/' || preg_match( '/[\s\\\\]/', $data['u'] ) ) {
			return null;
		}
		$local = in_array( $url['host'], array( 'localhost', '127.0.0.1', '[::1]' ), true );
		$http_allowed = $local || 'custom' === get_option( 'agend_apps_environment' );
		if ( ( $url['scheme'] ?? '' ) !== 'https' && ( ! $http_allowed || ( $url['scheme'] ?? '' ) !== 'http' ) ) {
			return null;
		}
		if ( ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/iD', $data['c'] ) || ! preg_match( '/^whsec_[A-Za-z0-9_-]+$/D', $data['s'] ) ) {
			return null;
		}
		return array( 'u' => $data['u'], 'c' => $data['c'], 's' => $data['s'] );
	}

	public static function get(): ?array {
		return self::parse_key( get_option( self::OPTION, '' ) );
	}

	/** Pure PHP signing helper; callers must pass the final raw body. */
	public static function signature( string $secret, int $timestamp, string $body ): string {
		return 't=' . $timestamp . ',v1=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );
	}

	public static function endpoint( array $connection, string $path ): string {
		return $connection['u'] . '/api/wordpress/connections/' . $connection['c'] . $path;
	}

	/** Shared argument builder for the add-on's first delivery and cron sends. */
	public static function request_args( array $connection, string $method, string $body ): array {
		return array(
			'method' => $method,
			'body' => $body,
			'headers' => array( 'Content-Type' => 'application/json', 'X-Agend-Signature' => self::signature( $connection['s'], time(), $body ) ),
			'timeout' => 20,
			'redirection' => 0,
			'sslverify' => true,
			'blocking' => true,
			'data_format' => 'body',
		);
	}

	public static function request( string $method, string $path, string $body ) {
		$connection = self::get();
		if ( null === $connection ) {
			return new WP_Error( 'agend_workflows_not_connected', __( 'Agend Workflows is not connected.', 'agend-apps-core' ) );
		}
		return wp_remote_request( self::endpoint( $connection, $path ), self::request_args( $connection, $method, $body ) );
	}

	public static function verify(): bool {
		delete_option( self::ORGANISATION );
		$response = self::request( 'POST', '/verify', '{"version":1}' );
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		$connection = self::get();
		if ( ! is_array( $data ) || true !== ( $data['ok'] ?? false ) || ! is_string( $data['organisation'] ?? null ) || '' === trim( $data['organisation'] ) || null === $connection ) {
			return false;
		}
		// Never reflect a credential even if a remote response unexpectedly echoes it.
		if ( false !== strpos( $data['organisation'], $connection['s'] ) || false !== strpos( $data['organisation'], 'agwp1.' ) ) {
			return false;
		}
		update_option( self::ORGANISATION, sanitize_text_field( $data['organisation'] ), false );
		return true;
	}

	public static function register_settings(): void {
		// The input is write-only. The actual key option is never registered for rendering or REST.
		add_option( self::INPUT, '', '', false );
		register_setting( 'agend_apps_settings', self::INPUT, array( 'type' => 'string', 'sanitize_callback' => array( __CLASS__, 'save_setting' ), 'default' => '' ) );
		add_settings_section( 'agend_apps_workflows', __( 'Agend Workflows', 'agend-apps-core' ), '__return_false', 'agend-apps' );
		add_settings_field( self::INPUT, __( 'Agend Workflows connection key', 'agend-apps-core' ), array( __CLASS__, 'render_field' ), 'agend-apps', 'agend_apps_workflows' );
	}

	/** options.php has already checked manage_options and its settings nonce. */
	public static function save_setting( $value ): string {
		if ( ! empty( $_POST['agend_apps_workflows_key_clear'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			delete_option( self::OPTION );
			delete_option( self::ORGANISATION );
			return '';
		}
		$key = is_string( $value ) ? trim( $value ) : '';
		if ( '' === $key ) {
			return '';
		}
		if ( null === self::parse_key( $key ) ) {
			add_settings_error( self::INPUT, 'invalid_key', __( 'Enter a valid agwp1. connection key.', 'agend-apps-core' ) );
			return '';
		}
		update_option( self::OPTION, $key, false );
		if ( ! self::verify() ) {
			add_settings_error( self::INPUT, 'verification_failed', __( 'The key was saved, but Agend Workflows could not verify the connection. Test the connection again.', 'agend-apps-core' ) );
		}
		return '';
	}

	public static function render_field(): void {
		echo '<input type="password" id="agend_apps_workflows_key_input" name="agend_apps_workflows_key_input" value="" class="regular-text" autocomplete="new-password" /> ';
		printf( '<button type="button" id="agend-apps-workflows-test" class="button" data-nonce="%s" data-ajax-url="%s" data-failure="%s">%s</button>', esc_attr( wp_create_nonce( 'agend_apps_workflows_test' ) ), esc_attr( admin_url( 'admin-ajax.php' ) ), esc_attr__( 'Connection test failed.', 'agend-apps-core' ), esc_html__( 'Test connection', 'agend-apps-core' ) );
		$organisation = get_option( self::ORGANISATION, '' );
		$message = self::get() && $organisation
			/* translators: %s: The connected organisation's name. */
			? sprintf( __( 'Connected to %s', 'agend-apps-core' ), $organisation )
			: __( 'Not connected', 'agend-apps-core' );
		echo '<p id="agend-apps-workflows-result" role="status">' . esc_html( $message ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Save the connection key before testing. Leave this field blank to keep the saved key. The saved key is never shown.', 'agend-apps-core' ) . '</p>';
		echo '<p><label><input type="checkbox" name="agend_apps_workflows_key_clear" value="1" /> ' . esc_html__( 'Clear the stored connection key on save', 'agend-apps-core' ) . '</label></p>';
	}

	public static function test_connection(): void {
		check_ajax_referer( 'agend_apps_workflows_test', '_ajax_nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'agend-apps-core' ) ), 403 );
			return;
		}
		if ( ! self::verify() ) {
			wp_send_json_error( array( 'message' => __( 'Not connected. Check the saved key and try again.', 'agend-apps-core' ) ) );
			return;
		}
		/* translators: %s: The connected organisation's name. */
		wp_send_json_success( array( 'message' => sprintf( __( 'Connected to %s', 'agend-apps-core' ), get_option( self::ORGANISATION, '' ) ) ) );
	}
}
