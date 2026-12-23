<?php
/**
 * Signed messages to Agend, using the bridge's saved connection.
 *
 * @package Agend_Course_Shop
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Sends one signed message and returns the decoded answer. */
final class Agend_Course_Shop_Client {
	const SITE = 'agend_course_shop_site';

	/**
	 * Gets this site's identity. A copied database gets a new one, because its address differs.
	 */
	public static function site_key(): string {
		$home = untrailingslashit( home_url() );
		$site = get_option( self::SITE, array() );
		if ( is_array( $site ) && ! empty( $site['key'] ) && ( $site['home'] ?? '' ) === $home ) {
			return (string) $site['key'];
		}
		$key = wp_generate_uuid4();
		update_option(
			self::SITE,
			array(
				'key'  => $key,
				'home' => $home,
			),
			false
		);
		return $key;
	}

	/**
	 * Sends a message.
	 *
	 * @param string $kind    Message kind.
	 * @param array  $fields  Message fields.
	 * @param int    $timeout Seconds to wait.
	 * @return array{status: int, body: array}
	 */
	public static function send( string $kind, array $fields = array(), int $timeout = 15 ): array {
		$failed     = array(
			'status' => 0,
			'body'   => array(),
		);
		$base       = Agend_WooCommerce_Bridge_Settings::base_url();
		$connection = Agend_WooCommerce_Bridge_Settings::connection();
		$secret     = Agend_WooCommerce_Bridge_Settings::secret();
		if ( '' === $base || '' === $connection || '' === $secret ) {
			return $failed;
		}
		$body = wp_json_encode(
			array_merge(
				array(
					'version'  => 2,
					'kind'     => $kind,
					'site_key' => self::site_key(),
					'sent_at'  => gmdate( 'Y-m-d\TH:i:s\Z' ),
				),
				$fields
			)
		);
		if ( ! is_string( $body ) ) {
			return $failed;
		}
		$timestamp = (string) time();
		$response  = wp_remote_request(
			$base . '/webhooks/woocommerce',
			array(
				'method'      => 'POST',
				'timeout'     => $timeout,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'     => 'application/json',
					'Agend-Connection' => $connection,
					'Agend-Signature'  => 't=' . $timestamp . ',v1=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $secret ),
				),
				'body'        => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $failed;
		}
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => is_array( $decoded ) ? $decoded : array(),
		);
	}

	/**
	 * Names a buyer by the identity this site proves when they sign in to Agend.
	 *
	 * @param int $user_id WordPress user id.
	 * @return array|null
	 */
	public static function buyer( int $user_id ): ?array {
		if ( $user_id <= 0 ) {
			return null;
		}
		$external = trim( agend_apps_user_external_id( $user_id ) );
		return array(
			'wp_user_id'    => $user_id,
			'idp_entity_id' => agend_apps_idp_entity_id(),
			'external_id'   => '' === $external ? null : $external,
		);
	}
}
