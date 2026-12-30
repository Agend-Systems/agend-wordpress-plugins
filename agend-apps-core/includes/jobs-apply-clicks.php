<?php
/**
 * Counts Apply clicks made on this site's jobs board, and decides when a
 * member may be shown the count on their own job.
 *
 * The board is a browser script, so a click arrives through a public REST
 * route that anyone can call. This file stands between that route and the
 * gateway: it drops cross-site calls, declared bots and repeat clicks, caps
 * what the whole site may send, and stops calling for a while when the gateway
 * refuses or is down. Nothing about the visitor is sent to Agend. What is kept
 * here is a salted hash of the address and browser with a count, which expires
 * within the hour; the API log's row for the call leaves out the visitor's
 * network and user.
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
		 * Option holding when counting began: `for` (which site and key it is
		 * about, hashed), `since` (Unix time of the first click the gateway
		 * confirmed, or 0), and the current run of refusals: `refused_from` and
		 * `refused_at` (the first and the latest, or 0) and `retry_at` (when the
		 * gateway may be asked again).
		 */
		const OPTION = 'agend_apps_jobs_apply_clicks';

		/**
		 * Transient present for a minute after a passing fault, while clicks are
		 * dropped without calling Agend. Its name ends with the connection it is
		 * about ({@see fault_key()}). The longer wait after a refusal is `retry_at`
		 * in {@see OPTION}, so neither a lost transient nor a later fault can
		 * shorten it.
		 */
		const FAULT_PAUSE = 'agend_apps_jobs_apply_clicks_pause_';

		/**
		 * Answers that mean the gateway will not count for this site for now: a
		 * key it does not accept (which is also its answer when its own key
		 * lookup fails), a lapsed subscription, a missing scope, no such route.
		 *
		 * @var int[]
		 */
		const REFUSALS = array( 401, 402, 403, 404, 405 );

		/**
		 * How far apart the first and latest refusals must be, with no click
		 * counted between, before the old start is given up.
		 */
		const LOST_AFTER = DAY_IN_SECONDS;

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
				|| self::is_paused( $now )
				|| agend_apps_public_throttle_take( self::counters( $job_id, $agent, agend_apps_visitor_ip( $request ) ), $now ) > 0
			) {
				return false;
			}

			return self::settle( agend_apps_jobs_record_apply_click( $job_id ), $now );
		}

		/**
		 * The number to show a member on their own job, or null for none.
		 *
		 * Null for a job that has not been live, one submitted before this site
		 * began counting, and any job while Agend is refusing the clicks. Null
		 * for none too: a click can fail to reach Agend, so nought is never
		 * certain. A number can still be a little low for the same reason, and
		 * because the limits drop some real clicks.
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
				|| $count < 1
				|| $state['since'] < 1
				|| $state['refused_from'] > 0
				|| ! in_array( $status, self::LIVE_STATUSES, true )
				|| empty( $item['published_at'] )
			) {
				return null;
			}

			$submitted = strtotime( (string) ( $item['submitted_at'] ?? '' ) );

			return false !== $submitted && $submitted > $state['since'] ? $count : null;
		}

		/**
		 * When counting began for this site and key, and any refusals since.
		 *
		 * A copy of the site at another address, a site pointed at another
		 * gateway and a site given another key all start again: what was
		 * counted before says nothing about them.
		 *
		 * @return array{for: string, since: int, refused_from: int, refused_at: int, retry_at: int}
		 */
		public static function state(): array {
			$for    = self::identity();
			$stored = get_option( self::OPTION, array() );
			$stored = is_array( $stored ) && ( $stored['for'] ?? '' ) === $for ? $stored : array();

			return array(
				'for'          => $for,
				'since'        => (int) ( $stored['since'] ?? 0 ),
				'refused_from' => (int) ( $stored['refused_from'] ?? 0 ),
				'refused_at'   => (int) ( $stored['refused_at'] ?? 0 ),
				'retry_at'     => (int) ( $stored['retry_at'] ?? 0 ),
			);
		}

		/**
		 * A salted hash of the site's address, its gateway and its key.
		 *
		 * Hashed so the key is not stored, and so a search and replace of the
		 * address when a copy is pushed live cannot rewrite it into a match. The
		 * stored `home` option is read because a language plugin may change
		 * `home_url()` from page to page.
		 *
		 * @return string
		 */
		private static function identity(): string {
			$home = (string) get_option( 'home', '' );
			$home = '' !== $home ? $home : home_url();
			$home = strtolower( untrailingslashit( (string) preg_replace( '#^https?://#i', '', $home ) ) );

			return hash_hmac( 'sha256', $home . '|' . Agend_Apps_Settings::get_base_url() . '|' . Agend_Apps_Settings::get_api_key(), wp_salt() );
		}

		/**
		 * The state as stored now, not as this request first read it.
		 *
		 * WordPress remembers an option for the length of a request, and another
		 * click may have been answered while this one waited on Agend.
		 *
		 * @return array{for: string, since: int, refused_from: int, refused_at: int, retry_at: int}
		 */
		private static function fresh_state(): array {
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( self::OPTION, 'options' );

			return self::state();
		}

		/**
		 * Whether this connection is waiting before it asks Agend again.
		 *
		 * @param int $now Unix time.
		 * @return bool
		 */
		private static function is_paused( int $now ): bool {
			$state = self::state();

			return $now < $state['retry_at'] || false !== get_transient( self::fault_key( $state['for'] ) );
		}

		/**
		 * The name of a connection's {@see FAULT_PAUSE} transient.
		 *
		 * @param string $connection The state's `for`.
		 * @return string
		 */
		private static function fault_key( string $connection ): string {
			return self::FAULT_PAUSE . substr( $connection, 0, 16 );
		}

		/**
		 * Waits out a passing fault for a minute.
		 */
		private static function faulted(): void {
			set_transient( self::fault_key( self::identity() ), 1, MINUTE_IN_SECONDS );
		}

		/**
		 * Reads Agend's answer to one click and remembers what it means.
		 *
		 * - Counted: counting works, from now if it was not known to before.
		 * - `404 JOB_NOT_FOUND`: the job is not live. Nothing changes.
		 * - Refused ({@see REFUSALS}): no member count is shown until a click is
		 *   counted again. The first refusal waits five minutes and each later
		 *   one an hour, so a site on an older gateway makes about 24 calls a
		 *   day. When counting works again it carries on from where it began,
		 *   unless the first and latest refusals are {@see LOST_AFTER} apart.
		 * - Anything else is a passing fault, waited out for a minute.
		 *
		 * @param array|WP_Error $response Gateway answer.
		 * @param int            $now      Unix time at which the click arrived.
		 * @return bool Whether the click was counted.
		 */
		private static function settle( $response, int $now ): bool {
			if ( ! is_wp_error( $response ) ) {
				if ( 'recorded' !== ( $response['data']['status'] ?? '' ) ) {
					self::faulted();
					return false;
				}

				self::counted( $now );

				return true;
			}

			$status = Agend_Apps_Jobs_Submissions::status( $response );
			$data   = $response->get_error_data();
			$code   = is_array( $data ) ? (string) ( $data['body']['error']['code'] ?? '' ) : '';

			if ( 404 === $status && 'JOB_NOT_FOUND' === $code ) {
				return false;
			}

			if ( in_array( $status, self::REFUSALS, true ) ) {
				self::refused( $now );
			} else {
				self::faulted();
			}

			return false;
		}

		/**
		 * Notes that Agend counted a click.
		 *
		 * @param int $now Unix time at which the click arrived.
		 */
		private static function counted( int $now ): void {
			$state = self::fresh_state();

			if ( $state['since'] > 0 && $state['refused_from'] < 1 ) {
				return;
			}

			if ( $state['since'] < 1 || $state['refused_at'] - $state['refused_from'] >= self::LOST_AFTER ) {
				$state['since'] = $now;
			}

			$state['refused_from'] = 0;
			$state['refused_at']   = 0;
			$state['retry_at']     = 0;
			update_option( self::OPTION, $state, false );
			delete_transient( self::fault_key( $state['for'] ) );
		}

		/**
		 * Notes that Agend refused a click, and stops asking for a while.
		 *
		 * A click that arrived before the pause ended was already on its way when
		 * the refusal that began the pause came back, so it adds nothing.
		 *
		 * @param int $now Unix time at which the click arrived.
		 */
		private static function refused( int $now ): void {
			$state = self::fresh_state();

			if ( $now < $state['retry_at'] ) {
				return;
			}

			$first                 = $state['refused_from'] < 1;
			$pause                 = $first ? 5 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS;
			$state['refused_from'] = $first ? $now : $state['refused_from'];
			$state['refused_at']   = $now;
			$state['retry_at']     = $now + $pause;
			update_option( self::OPTION, $state, false );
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
		 * `Sec-Fetch-Site: same-origin` settles it. `same-site` does not, since
		 * another subdomain sends it too, so anything else must carry an `Origin`
		 * that is this site's own address. A browser that sends neither header is
		 * let through to the limits. None of this is proof, since a script can
		 * send what it likes: it only stops another website from spending its own
		 * visitors' clicks here.
		 *
		 * @param WP_REST_Request $request Current request.
		 * @return bool
		 */
		private static function is_cross_site( WP_REST_Request $request ): bool {
			$fetch_site = strtolower( trim( (string) $request->get_header( 'sec-fetch-site' ) ) );
			$origin     = trim( (string) $request->get_header( 'origin' ) );

			if ( 'same-origin' === $fetch_site || ( '' === $fetch_site && '' === $origin ) ) {
				return false;
			}

			$origin = self::origin( $origin );

			return '' === $origin || ! in_array( $origin, array( self::origin( home_url() ), self::origin( site_url() ) ), true );
		}

		/**
		 * The scheme, host and port of an address, as a browser writes an origin.
		 *
		 * @param string $url Address.
		 * @return string '' when it has no scheme or host.
		 */
		private static function origin( string $url ): string {
			$parts  = wp_parse_url( $url );
			$scheme = is_array( $parts ) ? strtolower( (string) ( $parts['scheme'] ?? '' ) ) : '';
			$host   = is_array( $parts ) ? strtolower( (string) ( $parts['host'] ?? '' ) ) : '';

			if ( '' === $scheme || '' === $host ) {
				return '';
			}

			$port    = (int) ( $parts['port'] ?? 0 );
			$default = 'https' === $scheme ? 443 : 80;

			return $scheme . '://' . $host . ( $port > 0 && $port !== $default ? ':' . $port : '' );
		}
	}
}
