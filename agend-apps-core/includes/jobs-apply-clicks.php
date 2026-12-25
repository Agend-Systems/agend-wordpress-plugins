<?php
/**
 * Counts Apply clicks made on this site's jobs board, and decides when a
 * member may be shown the count on their own job.
 *
 * The board is a browser script, so a click arrives through a public REST
 * route that anyone can call. This file stands between that route and the
 * gateway: it drops cross-site calls, declared bots and repeat clicks, caps
 * what the whole site may send, and stops calling for a while when the gateway
 * refuses or is down. Nothing about the visitor is sent to Agend, and what is
 * kept here is a salted hash and a count that expire within the hour.
 *
 * @package Agend_Apps_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Agend_Apps_Jobs_Apply_Clicks' ) ) {

	/**
	 * Apply click counting for the jobs board.
	 */
	class Agend_Apps_Jobs_Apply_Clicks {

		/**
		 * Option holding when counting began: `api` (the gateway it began on),
		 * `since` (Unix time of the first click the gateway confirmed, 0 when
		 * counting is not known to work) and `refused` (refusals in a row).
		 */
		const OPTION = 'agend_apps_jobs_apply_clicks';

		/**
		 * Transient present while clicks are dropped without calling Agend.
		 */
		const PAUSE = 'agend_apps_jobs_apply_clicks_pause';

		/**
		 * Statuses, as the member sees them, of a job that has been live.
		 *
		 * @var string[]
		 */
		const LIVE_STATUSES = array( 'published', 'expired', 'closed', 'filled' );

		/**
		 * Records one Apply click, unless it is a repeat, a bot or over a limit.
		 *
		 * @param string          $job_id  Job id.
		 * @param WP_REST_Request $request Current request.
		 * @param int             $now     Unix time.
		 * @return bool Whether Agend confirmed that it counted the click.
		 */
		public static function record( string $job_id, WP_REST_Request $request, int $now ): bool {
			$job_id = strtolower( $job_id );
			$agent  = trim( (string) $request->get_header( 'user-agent' ) );

			if (
				! Agend_Apps_Jobs_Submissions::is_uuid( $job_id )
				|| self::is_bot( $agent )
				|| self::is_cross_site( $request )
				|| false !== get_transient( self::PAUSE )
				|| agend_apps_public_throttle_take( self::counters( $job_id, $agent, agend_apps_visitor_ip( $request ) ), $now ) > 0
			) {
				return false;
			}

			return self::settle( agend_apps_jobs_record_apply_click( $job_id ), $now );
		}

		/**
		 * The number to show a member on their own job, or null for none.
		 *
		 * Null unless the job has been live and was submitted after this site
		 * began counting, so a job with uncounted clicks never shows a figure
		 * that is too low, and null while Agend is refusing the clicks.
		 *
		 * @param array  $item   Gateway submission item.
		 * @param string $status Status as the member sees it.
		 * @return int|null
		 */
		public static function count_for_member( array $item, string $status ): ?int {
			$count = $item['apply_click_count'] ?? null;
			$state = self::state();

			if (
				! is_int( $count )
				|| $count < 0
				|| $state['since'] < 1
				|| $state['refused'] > 0
				|| ! in_array( $status, self::LIVE_STATUSES, true )
				|| empty( $item['published_at'] )
			) {
				return null;
			}

			$submitted = strtotime( (string) ( $item['submitted_at'] ?? '' ) );

			return false !== $submitted && $submitted > $state['since'] ? $count : null;
		}

		/**
		 * When counting began on the gateway this site is connected to.
		 *
		 * A site moved to another environment starts again: what one gateway
		 * counted says nothing about the other.
		 *
		 * @return array{api: string, since: int, refused: int}
		 */
		public static function state(): array {
			$api    = Agend_Apps_Settings::get_base_url();
			$stored = get_option( self::OPTION, array() );
			$stored = is_array( $stored ) && ( $stored['api'] ?? '' ) === $api ? $stored : array();

			return array(
				'api'     => $api,
				'since'   => (int) ( $stored['since'] ?? 0 ),
				'refused' => (int) ( $stored['refused'] ?? 0 ),
			);
		}

		/**
		 * Reads Agend's answer to one click and remembers what it means.
		 *
		 * - Counted: counting works, from now if it was not known to before.
		 * - `404 JOB_NOT_FOUND`: the job is not live. Nothing changes.
		 * - Refused (the key lost its access, or the gateway has no such route
		 *   yet): no member count is shown until a click is counted again. The
		 *   first refusal waits five minutes. A second in a row also forgets
		 *   when counting began, because clicks have been missed, and waits an
		 *   hour, so a site on an older gateway makes 24 calls a day at most.
		 * - Anything else is a passing fault, waited out for a minute.
		 *
		 * @param array|WP_Error $response Gateway answer.
		 * @param int            $now      Unix time.
		 * @return bool Whether the click was counted.
		 */
		private static function settle( $response, int $now ): bool {
			$state = self::state();

			if ( ! is_wp_error( $response ) ) {
				if ( 'recorded' !== ( $response['data']['status'] ?? '' ) ) {
					set_transient( self::PAUSE, 1, MINUTE_IN_SECONDS );
					return false;
				}

				if ( $state['since'] < 1 || $state['refused'] > 0 ) {
					$state['since']   = $state['since'] > 0 ? $state['since'] : $now;
					$state['refused'] = 0;
					update_option( self::OPTION, $state, false );
				}

				return true;
			}

			$status = Agend_Apps_Jobs_Submissions::status( $response );
			$data   = $response->get_error_data();
			$code   = is_array( $data ) ? (string) ( $data['body']['error']['code'] ?? '' ) : '';

			if ( 404 === $status && 'JOB_NOT_FOUND' === $code ) {
				return false;
			}

			if ( ! in_array( $status, array( 401, 403, 404, 405 ), true ) ) {
				set_transient( self::PAUSE, 1, MINUTE_IN_SECONDS );
				return false;
			}

			$repeated         = $state['refused'] > 0;
			$state['refused'] = $repeated ? 2 : 1;
			$state['since']   = $repeated ? 0 : $state['since'];
			update_option( self::OPTION, $state, false );
			set_transient( self::PAUSE, 1, $repeated ? HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );

			return false;
		}

		/**
		 * The limits one click must pass, read and advanced together.
		 *
		 * The visitor is an address and a browser, so two people behind one
		 * office address count apart when their browsers differ. The browser is
		 * the caller's own claim, so the address has limits of its own.
		 *
		 * @param string $job_id Job id, lower case.
		 * @param string $agent  User agent.
		 * @param string $ip     Visitor address, or ''.
		 * @return array<int, array{key: string, limit: int, window: int}>
		 */
		private static function counters( string $job_id, string $agent, string $ip ): array {
			$defaults = array(
				'visitor_job' => array( HOUR_IN_SECONDS => 1 ),
				'address_job' => array( HOUR_IN_SECONDS => 10 ),
				'address'     => array( HOUR_IN_SECONDS => 60 ),
				'site'        => array(
					MINUTE_IN_SECONDS => 30,
					HOUR_IN_SECONDS   => 600,
				),
			);

			/**
			 * Filters the limits on counting Apply clicks.
			 *
			 * @param array<string, array<int, int>> $limits Counter name => (window in seconds => clicks).
			 */
			$limits  = (array) apply_filters( 'agend_apps_jobs_apply_click_limits', $defaults );
			$address = agend_apps_visitor_bucket( $ip );
			$parts   = array(
				'visitor_job' => $address . '|' . $job_id . '|' . $agent,
				'address_job' => $address . '|' . $job_id,
				'address'     => $address,
				'site'        => '',
			);
			$all     = array();

			foreach ( $parts as $name => $part ) {
				$scope    = 'jobs-apply-click-' . $name;
				$counters = agend_apps_public_throttle_counters( $scope, $part, (array) ( $limits[ $name ] ?? array() ) );
				$all      = array_merge( $all, $counters ? $counters : agend_apps_public_throttle_counters( $scope, $part, $defaults[ $name ] ) );
			}

			return $all;
		}

		/**
		 * Whether the caller says it is a program rather than a person.
		 *
		 * `CUBOT` is a phone brand, not a bot.
		 *
		 * @param string $agent User agent.
		 * @return bool
		 */
		private static function is_bot( string $agent ): bool {
			return '' === $agent || 1 === preg_match( '/(?<!cu)bot|crawl|spider|slurp|headless|facebookexternalhit|lighthouse|curl|wget|python|libwww|httpclient/i', $agent );
		}

		/**
		 * Whether a browser says the click came from a page on another site.
		 *
		 * `Sec-Fetch-Site` is set by the browser and out of a page's reach; an
		 * older browser is judged on `Origin`. Neither header is proof, since a
		 * script can send what it likes: this only stops another website from
		 * spending its own visitors' clicks here.
		 *
		 * @param WP_REST_Request $request Current request.
		 * @return bool
		 */
		private static function is_cross_site( WP_REST_Request $request ): bool {
			$fetch_site = strtolower( (string) $request->get_header( 'sec-fetch-site' ) );

			if ( '' !== $fetch_site ) {
				return ! in_array( $fetch_site, array( 'same-origin', 'same-site' ), true );
			}

			$origin = wp_parse_url( (string) $request->get_header( 'origin' ), PHP_URL_HOST );

			if ( ! is_string( $origin ) || '' === $origin ) {
				return false;
			}

			$hosts = array( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( site_url(), PHP_URL_HOST ) );

			return ! in_array( strtolower( $origin ), array_map( 'strtolower', array_filter( $hosts, 'is_string' ) ), true );
		}
	}
}
