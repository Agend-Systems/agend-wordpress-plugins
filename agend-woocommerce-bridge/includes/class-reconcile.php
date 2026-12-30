<?php
/**
 * Complete snapshots use a separate lease and never mutate the push queue.
 *
 * @package Agend_WooCommerce_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Owns one ordered snapshot run and the last completed remote report. */
final class Agend_WooCommerce_Bridge_Reconcile {
	const HOOK         = 'agend_woocommerce_bridge_reconcile';
	const LOCK         = 'agend_wc_bridge_reconcile_lock';
	const REPORT       = 'agend_wc_bridge_reconcile_report';
	const REPORT_TIME  = 'agend_wc_bridge_reconcile_report_time';
	const OUTCOME      = 'agend_wc_bridge_reconcile_outcome';
	const MAX_ATTEMPTS = 3;
	const BATCH_LIMIT  = 100;
	const LEASE_TTL    = 120;

	/** Registers daily delivery and repairs a missing schedule on admin requests. */
	public static function register(): void {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'admin_init', array( __CLASS__, 'ensure_cron' ) );
	}

	/** Ensures the snapshot schedule independently of whether push work exists. */
	public static function ensure_cron(): void {
		if ( Agend_WooCommerce_Bridge_Collector::available() && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/** Clears all bridge schedules, including legacy retry arguments. */
	public static function deactivate(): void {
		wp_unschedule_hook( self::HOOK );
		wp_unschedule_hook( Agend_WooCommerce_Bridge_Sync::RETRY_HOOK );
	}

	/**
	 * Retains at most one outgoing batch and one lookahead item.
	 *
	 * @throws RuntimeException When configuration or the final report is unavailable.
	 * @return array Outcome with a report only after successful final delivery.
	 */
	public static function run(): array {
		wp_raise_memory_limit( 'cron' );
		if ( function_exists( 'set_time_limit' ) && ! in_array( 'set_time_limit', array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) ), true ) ) {
			set_time_limit( 0 );
		}
		$worker = self::lock();
		if ( null === $worker ) {
			return array( 'outcome' => 'busy' );
		}
		$id            = wp_generate_uuid4();
		$skipped_posts = array();
		try {
			if ( ! Agend_WooCommerce_Bridge_Collector::available() ) {
				throw new RuntimeException( 'dependencies_unavailable' );
			}
			if ( '' === Agend_WooCommerce_Bridge_Settings::base_url() || '' === Agend_WooCommerce_Bridge_Settings::connection() || '' === Agend_WooCommerce_Bridge_Settings::secret() ) {
				throw new RuntimeException( 'connection_unconfigured' );
			}
			$heartbeat = static function () use ( &$worker ): void {
				self::renew( $worker );
			};
			$skip      = static function ( int $post_id ) use ( &$skipped_posts ): void {
				$skipped_posts[] = array(
					'post_id' => $post_id,
					'reason'  => 'user_missing',
				);
			};
			$batch     = array();
			$size      = 0;
			$number    = 1;
			$total     = 0;
			foreach ( Agend_WooCommerce_Bridge_Collector::snapshot( $heartbeat, $skip ) as $item ) {
				// Seats count too: Agend applies a batch in one time-limited statement, and a team can carry hundreds.
				$weight = 1 + count( $item['members'] ?? array() );
				if ( $batch && $size + $weight > self::BATCH_LIMIT ) {
					self::send( $id, $number++, false, null, $batch, $worker );
					$batch = array();
					$size  = 0;
				}
				$batch[] = $item;
				$size   += $weight;
				++$total;
			}
			$response = self::send( $id, $number, true, $total, $batch, $worker );
			$report   = $response['report'] ?? null;
			if ( ! self::valid_report( $report, $id ) ) {
				throw new RuntimeException( 'invalid_final_report' );
			}
			self::renew( $worker );
			update_option( self::REPORT, $report, false );
			update_option( self::REPORT_TIME, time(), false );
			$outcome = array(
				'run_id'        => $id,
				'skipped_posts' => $skipped_posts,
				'outcome'       => 'completed',
				'time'          => time(),
			);
			update_option( self::OUTCOME, $outcome, false );
			return $outcome + array( 'report' => $report );
		} catch ( Throwable $error ) {
			$reason  = $error instanceof RuntimeException ? $error->getMessage() : 'snapshot_failed';
			$outcome = array(
				'run_id'        => $id,
				'skipped_posts' => $skipped_posts,
				'outcome'       => 'failed',
				'reason'        => $reason,
				'time'          => time(),
			);
			update_option( self::OUTCOME, $outcome, false );
			error_log( 'Agend WooCommerce Bridge reconcile failed: ' . $reason ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Cron failures need a log entry as well as the saved outcome.
			return $outcome;
		} finally {
			self::replace_lock( $worker );
		}
	}

	/**
	 * Refuses incomplete reports rather than replacing the last usable report.
	 *
	 * @param mixed  $report Decoded final report.
	 * @param string $id Current run id.
	 * @return bool Whether the report has the contracted shape.
	 */
	private static function valid_report( $report, string $id ): bool {
		if ( ! is_array( $report ) || ( $report['run_id'] ?? null ) !== $id ) {
			return false;
		}
		foreach ( array( 'counts_before', 'counts_after', 'status_changes', 'skipped', 'superseded', 'absent', 'seats' ) as $field ) {
			if ( ! isset( $report[ $field ] ) || ! is_array( $report[ $field ] ) ) {
				return false;
			}
		}
		return isset( $report['seats']['added'], $report['seats']['removed'], $report['seats']['unresolved'] ) && is_array( $report['seats']['unresolved'] );
	}

	/**
	 * Retries the same batch only for transport and server failures.
	 *
	 * @param string   $id Run id.
	 * @param int      $number Ordered batch number.
	 * @param bool     $is_final Whether this completes the run.
	 * @param int|null $total Final total, otherwise null.
	 * @param array    $items Snapshot items.
	 * @param string   $worker Current lease token.
	 * @throws RuntimeException When a batch is refused or retries are exhausted.
	 * @return array Decoded successful response.
	 */
	private static function send( string $id, int $number, bool $is_final, ?int $total, array $items, string &$worker ): array {
		for ( $attempt = 0; $attempt < self::MAX_ATTEMPTS; ++$attempt ) {
			self::renew( $worker );
			$timestamp = time();
			$body      = wp_json_encode(
				array(
					'version'  => 1,
					'kind'     => 'membership_snapshot',
					'site_url' => home_url(),
					'sent_at'  => gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ),
					'run'      => array(
						'id'          => $id,
						'batch'       => $number,
						'final'       => $is_final,
						'total_items' => $total,
					),
					'items'    => $items,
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
			$response = wp_remote_request(
				Agend_WooCommerce_Bridge_Settings::base_url() . '/webhooks/woocommerce',
				array(
					'method'      => 'POST',
					'timeout'     => 30,
					'redirection' => 0,
					'headers'     => $headers,
					'body'        => $body,
				)
			);
			$status   = is_wp_error( $response ) ? 0 : wp_remote_retrieve_response_code( $response );
			$decoded  = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
			if ( 200 === $status ) {
				if ( ! is_array( $decoded ) || ! isset( $decoded['results'] ) || ! is_array( $decoded['results'] ) ) {
					throw new RuntimeException( 'invalid_batch_response' );
				}
				return $decoded;
			}
			$reason = 0 === $status ? 'transport_error' : 'http_' . $status;
			if ( 409 === $status && is_array( $decoded ) && 'run_conflict' === ( $decoded['error'] ?? null ) ) {
				$detail = isset( $decoded['reason'] ) && is_string( $decoded['reason'] ) ? substr( sanitize_text_field( $decoded['reason'] ), 0, 200 ) : '';
				$reason = 'run_conflict' . ( '' !== $detail ? ': ' . $detail : '' );
			}
			if ( ( 0 !== $status && ( $status < 500 || $status > 599 ) ) || self::MAX_ATTEMPTS - 1 === $attempt ) {
				throw new RuntimeException( $reason ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This is a stored diagnostic, escaped at display time.
			}
			sleep( 2 ** $attempt );
		}
		throw new RuntimeException( 'transport_error' );
	}

	/**
	 * Summarises only report counts, suitable for CLI and the settings page.
	 *
	 * @param array $report Completed report.
	 * @return string Read-only summary.
	 */
	public static function summary( array $report ): string {
		$counts = array();
		foreach ( array( 'counts_before', 'counts_after' ) as $field ) {
			$statuses = array();
			foreach ( $report[ $field ] as $status => $count ) {
				$statuses[] = $status . ': ' . (int) $count;
			}
			$counts[] = implode( ', ', $statuses );
		}
		$skips = array();
		foreach ( $report['skipped'] as $item ) {
			$reason           = isset( $item['reason'] ) && is_string( $item['reason'] ) ? $item['reason'] : 'unspecified';
			$skips[ $reason ] = ( $skips[ $reason ] ?? 0 ) + 1;
		}
		ksort( $skips, SORT_STRING );
		$reasons = array();
		foreach ( $skips as $reason => $count ) {
			$reasons[] = $reason . ': ' . $count;
		}
		return sprintf(
			'Before [%s]; after [%s]; status changes: %d; skips [%s]; absent: %d; superseded: %d; seats added: %d; removed: %d; updated: %d; unresolved: %d.',
			$counts[0],
			$counts[1],
			count( $report['status_changes'] ),
			$reasons ? implode( ', ', $reasons ) : 'none',
			count( $report['absent'] ),
			count( $report['superseded'] ),
			$report['seats']['added'],
			$report['seats']['removed'],
			(int) ( $report['seats']['updated'] ?? 0 ),
			count( $report['seats']['unresolved'] )
		);
	}

	/**
	 * Uses the drain's atomic insert and exact-value lease pattern.
	 *
	 * @return string|null Owner token, or null when another run holds the lease.
	 */
	private static function lock(): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lease reads bypass request-local caches.
		$old = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) );
		if ( null !== $old && (int) $old < time() - self::LEASE_TTL ) {
			self::replace_lock( $old );
		}
		$token = time() . ':' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- INSERT IGNORE avoids add_option's upsert race.
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK, $token ) );
		wp_cache_delete( self::LOCK, 'options' );
		return 1 === $inserted ? $token : null;
	}

	/**
	 * Stops a stale owner before it can send another batch or publish a report.
	 *
	 * @param string $worker Current owner token.
	 * @throws RuntimeException When another process owns the run lease.
	 */
	private static function renew( string &$worker ): void {
		$next = time() . ':' . bin2hex( random_bytes( 8 ) );
		if ( ! self::replace_lock( $worker, $next ) ) {
			throw new RuntimeException( 'run_lock_lost' );
		}
		$worker = $next;
	}

	/**
	 * Exact comparisons prevent stale runs deleting a successor's lease.
	 *
	 * @param string      $worker Expected owner token.
	 * @param string|null $next Replacement token, or null to release.
	 * @return bool Whether the token still belonged to this run.
	 */
	private static function replace_lock( string $worker, ?string $next = null ): bool {
		global $wpdb;
		$sql = null === $next
			? $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK, $worker )
			: $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $next, self::LOCK, $worker );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Both statements are prepared; invalidate the option cache below.
		$result = $wpdb->query( $sql );
		wp_cache_delete( self::LOCK, 'options' );
		return 1 === $result;
	}
}
