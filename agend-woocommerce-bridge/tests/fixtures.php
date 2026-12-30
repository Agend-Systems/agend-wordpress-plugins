<?php
/**
 * Minimal read-only WooCommerce doubles, loaded on demand by bridge tests.
 *
 * @package Agend\Tests
 */

declare( strict_types=1 );

require_once __DIR__ . '/fixtures-wordpress.php';

/** Membership methods used by the collector (get_status intentionally unprefixed). */
final class Agend_Test_WC_Bridge_Membership {
	private $id;
	private $start;
	private $end;
	private $user_id;
	public function __construct( int $id, ?int $start = null, ?int $end = null, int $user_id = 10 ) {
		$this->id      = $id;
		$this->user_id = $user_id;
		$this->start   = $start ?? strtotime( '2026-01-01 UTC' );
		$this->end     = $end;
	}
	public function get_id(): int {
		return $this->id;
	}
	public function get_user_id(): int {
		return $this->user_id;
	}
	public function get_plan_id(): int {
		return 30;
	}
	public function get_status(): string {
		return 'active';
	}
	public function get_start_date( $format ) {
		unset( $format );
		return $this->start;
	}
	public function get_end_date( $format ) {
		unset( $format );
		return $this->end ?? false;
	}
}

/** Team methods used by the collector. */
final class Agend_Test_WC_Bridge_Team {
	public function get_id(): int {
		return 42;
	}
	public function get_plan_id(): int {
		return 31;
	}
}

/** Subscription methods used by capture and collection. */
final class Agend_Test_WC_Bridge_Subscription {
	private $status;
	private $times;
	public function __construct( string $status = 'on-hold', array $times = array() ) {
		$this->status = $status;
		$this->times  = $times;
	}
	public function get_time( string $date_type ): int {
		return $this->times[ $date_type ] ?? 0;
	}
	public function get_id(): int {
		return 70;
	}
	public function get_type(): string {
		return 'shop_subscription';
	}
	public function get_status(): string {
		return $this->status;
	}
}

function wc_memberships_get_user_membership( $id ) {
	$GLOBALS['agend_wc_bridge_membership_reads'][] = $id;
	return $GLOBALS['agend_wc_bridge_memberships'][ $id ] ?? false;
}

function wcs_get_subscription( $id ) {
	return $GLOBALS['agend_wc_bridge_subscriptions'][ $id ] ?? false;
}

function wc_memberships_for_teams_get_team( $id ) {
	return $GLOBALS['agend_wc_bridge_teams'][ $id ] ?? false;
}

/** Team member passed to seat-add hooks. */
final class Agend_Test_WC_Bridge_Team_Member {
	public function get_team_id(): int {
		return 42;
	}
}

function wc_memberships_get_user_membership_statuses(): array {
	return array(
		'wcm-active'  => array(),
		'wcm-expired' => array(),
		'wcm-delayed' => array(),
		'wcm-pending' => array(),
	);
}

function agend_wc_bridge_test_report( string $id ): array {
	return array(
		'run_id'         => $id,
		'counts_before'  => array(
			'active'    => 1,
			'pending'   => 2,
			'cancelled' => 3,
			'expired'   => 4,
			'lapsed'    => 0,
		),
		'counts_after'   => array(
			'active'    => 2,
			'pending'   => 1,
			'cancelled' => 3,
			'expired'   => 4,
			'lapsed'    => 0,
		),
		'status_changes' => array(
			array(
				'external_id' => '20',
				'from'        => 'pending',
				'to'          => 'active',
			),
		),
		'skipped'        => array(
			array(
				'external_id' => '21',
				'outcome'     => 'skipped',
				'reason'      => 'unknown_plan',
			),
			array(
				'external_id' => '22',
				'outcome'     => 'skipped',
				'reason'      => 'unknown_plan',
			),
			array(
				'external_id' => '23',
				'outcome'     => 'refused',
				'reason'      => '23505',
			),
		),
		'superseded'     => array(
			array(
				'external_id'         => '24',
				'current_external_id' => '20',
			),
		),
		'absent'         => array( '25', '26' ),
		'seats'          => array(
			'added'      => 3,
			'removed'    => 1,
			'updated'    => 2,
			'unresolved' => array(
				array(
					'team_external_id' => 'team-42',
					'wp_user_id'       => 11,
					'reason'           => 'missing_user',
				),
			),
		),
	);
}

function agend_wc_bridge_test_respond( $url, array $args ): void {
	unset( $url );
	if ( Agend_Test_WP::$canned_responses ) {
		return;
	}
	$body     = json_decode( $args['body'], true );
	$response = array( 'results' => array() );
	if ( $body['run']['final'] ) {
		$response['report'] = agend_wc_bridge_test_report( $body['run']['id'] );
	}
	Agend_Test_WP::$canned_responses[] = array(
		'status' => 200,
		'body'   => wp_json_encode( $response ),
	);
}

final class Agend_Test_WC_Bridge_DB extends wpdb {
	public $snapshot_queries = array();
	public function get_col( string $query ): array {
		if ( ! str_starts_with( $query, 'SELECT p.ID FROM ' ) ) {
			return parent::get_col( $query );
		}
		$this->queries[] = $query;
		if ( ! preg_match( "/^SELECT p\\.ID FROM wp_posts p WHERE p\\.post_type = '([^']+)' AND p\\.ID > (\\d+) AND \\( (\\d+) = 0 OR \\( p\\.post_status <> '([^']+)' AND EXISTS \\( SELECT 1 FROM wp_postmeta m WHERE m\\.post_id = p\\.ID AND m\\.meta_key IN \\('([^']+)', '([^']+)'\\) AND m\\.meta_value = '([^']+)' \\) \\) \\) ORDER BY p\\.ID ASC LIMIT (\\d+)$/", $query, $matches ) ) {
			throw new RuntimeException( 'Unsupported snapshot query.' );
		}
		$this->snapshot_queries[] = array(
			'post_type' => $matches[1],
			'after_id'  => (int) $matches[2],
			'team_id'   => (int) $matches[3],
			'limit'     => (int) $matches[8],
		);
		$ids                      = array();
		foreach ( $GLOBALS['agend_test_posts'] as $id => $post ) {
			if ( $post->post_type !== $matches[1] || $id <= (int) $matches[2] ) {
				continue;
			}
			if ( (int) $matches[3] ) {
				$meta = $GLOBALS['agend_test_post_meta'][ $id ] ?? array();
				if ( $post->post_status === $matches[4] || ( (string) ( $meta[ $matches[5] ] ?? '' ) !== $matches[7] && (string) ( $meta[ $matches[6] ] ?? '' ) !== $matches[7] ) ) {
					continue;
				}
			}
			$ids[] = (int) $id;
		}
		sort( $ids );
		return array_slice( $ids, 0, (int) $matches[8] );
	}
}
