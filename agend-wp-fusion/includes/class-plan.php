<?php
/**
 * Works out what a person's CRM record should say. Reads and writes nothing.
 *
 * @package Agend_WP_Fusion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Pure rules. */
final class Agend_WP_Fusion_Plan {
	const CURRENT = array( 'active', 'grace' );
	const FIELDS  = array(
		'agend_member_number' => 'text',
		'agend_member_status' => 'text',
		'agend_plan_codes'    => 'text',
		'agend_paid_through'  => 'date',
		'agend_renewal_date'  => 'date',
		'agend_seat_role'     => 'text',
	);

	/**
	 * Works out fields and tags from every membership, so losing one keeps what another still justifies.
	 *
	 * @param array $facts    Person from Agend.
	 * @param array $settings Published mapping.
	 * @return array{fields: array<string, string>, tags: string[]}
	 */
	public static function build( array $facts, array $settings ): array {
		$holdings = $facts['holdings'];
		$current  = array_values( array_filter( $holdings, static fn( array $h ): bool => in_array( $h['status'], self::CURRENT, true ) ) );
		$primary  = self::primary( $current ? $current : $holdings );
		$statuses = array_unique( $current ? array_column( $current, 'status' ) : array( $primary['status'] ?? 'none' ) );
		$codes    = array_unique( array_column( $current, 'code' ) );
		sort( $codes );
		$tags = array();
		foreach ( $current as $holding ) {
			$tags = array_merge( $tags, $settings['tiers'][ $holding['tier'] ] ?? array() );
		}
		foreach ( $statuses as $status ) {
			$tags = array_merge( $tags, $settings['statuses'][ $status ] ?? array() );
		}
		$number = $facts['custom'][ $settings['number_field'] ] ?? '';
		return array(
			'fields' => array(
				'agend_member_number' => is_scalar( $number ) ? (string) $number : '',
				'agend_member_status' => $primary['status'] ?? 'none',
				'agend_plan_codes'    => implode( ',', $codes ),
				'agend_paid_through'  => $primary['expiry'] ?? '',
				'agend_renewal_date'  => $primary && ! $primary['seat'] && $current ? $primary['renewal'] : '',
				'agend_seat_role'     => ! $primary ? '' : ( $primary['seat'] ? 'seat' : ( $primary['company'] ? 'company' : 'individual' ) ),
			),
			'tags'   => array_values( array_unique( array_map( 'strval', $tags ) ) ),
		);
	}

	/** Chooses the membership shown in single-value fields: own before a seat, then the latest end, where no end is latest. */
	private static function primary( array $holdings ): ?array {
		usort(
			$holdings,
			static fn( array $a, array $b ): int => array( (int) $a['seat'], '' === $b['expiry'] ? '9999' : $b['expiry'], $a['id'] ) <=> array( (int) $b['seat'], '' === $a['expiry'] ? '9999' : $a['expiry'], $b['id'] )
		);
		return $holdings[0] ?? null;
	}

	/**
	 * Compares wanted tags with what is there. Only tags this plugin added are ever removed.
	 *
	 * @param string[] $wanted Tags the person should have.
	 * @param string[] $held   Tags the person has.
	 * @param string[] $owned  Tags this plugin added.
	 * @param bool     $adopt  Whether to take over wanted tags someone else added.
	 * @return array{add: string[], remove: string[], kept: string[], owned: string[]}
	 */
	public static function tags( array $wanted, array $held, array $owned, bool $adopt ): array {
		$add    = array_values( array_diff( $wanted, $held ) );
		$remove = array_values( array_intersect( array_diff( $owned, $wanted ), $held ) );
		$kept   = array_values( array_diff( array_intersect( $wanted, $held ), $owned ) );
		$owned  = array_merge( array_intersect( $owned, $wanted ), $add, $adopt ? $kept : array() );
		return array(
			'add'    => $add,
			'remove' => $remove,
			'kept'   => $adopt ? array() : $kept,
			'owned'  => array_values( array_unique( $owned ) ),
		);
	}

	/**
	 * Checks an event still describes the membership, so an overtaken one announces nothing.
	 *
	 * @param string $event   Event name.
	 * @param string $holding Membership id.
	 * @param array  $facts   Person from Agend.
	 */
	public static function still_true( string $event, string $holding, array $facts ): bool {
		$match  = array_values( array_filter( $facts['holdings'], static fn( array $h ): bool => $h['id'] === $holding ) );
		$status = $match[0]['status'] ?? null;
		switch ( $event ) {
			case 'seat_removed':
				return null === $status || ! in_array( $status, self::CURRENT, true );
			case 'lapsed':
				return in_array( $status, array( 'lapsed', 'expired' ), true );
			case 'cancelled':
				return 'cancelled' === $status;
			case 'grace_started':
				return 'grace' === $status;
			default:
				return in_array( $status, self::CURRENT, true );
		}
	}

	/**
	 * Finds the one reminder due today for each membership the person pays for.
	 *
	 * A reminder missed by more than a day is not sent late, and two are never due together.
	 *
	 * @param array             $facts    Person from Agend.
	 * @param array             $settings Published mapping.
	 * @param DateTimeImmutable $now      Site time.
	 * @return array<int, array{holding: string, date: string, days: int}>
	 */
	public static function reminders( array $facts, array $settings, DateTimeImmutable $now ): array {
		$due = array();
		foreach ( $facts['holdings'] as $holding ) {
			if ( $holding['seat'] || '' === $holding['renewal'] || ! in_array( $holding['status'], self::CURRENT, true ) ) {
				continue;
			}
			$offsets = array_keys( $settings['reminders'] );
			sort( $offsets );
			foreach ( $offsets as $days ) {
				$start = ( new DateTimeImmutable( $holding['renewal'], $now->getTimezone() ) )->modify( '-' . $days . ' days' )->setTime( (int) $settings['send_hour'], 0 );
				if ( $now >= $start ) {
					if ( $now < $start->modify( '+1 day' ) ) {
						$due[] = array(
							'holding' => $holding['id'],
							'date'    => $holding['renewal'],
							'days'    => $days,
						);
					}
					break;
				}
			}
		}
		return $due;
	}
}
