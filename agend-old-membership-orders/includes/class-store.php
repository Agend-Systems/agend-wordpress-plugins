<?php
/**
 * The items finance settles, in their own table.
 *
 * @package Agend_Old_Membership_Orders
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** One row for each payment, refund or new order. The key stops a second row for the same one. */
final class Agend_Old_Membership_Orders_Store {
	const VERSION = 1;

	/** Gets the table name. */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'agend_old_membership_orders';
	}

	/** Creates the table. */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL,
			change_key varchar(64) NOT NULL,
			kind varchar(16) NOT NULL,
			amount decimal(26,8) NOT NULL DEFAULT 0,
			currency char(3) NOT NULL DEFAULT '',
			owner_id bigint(20) unsigned NOT NULL DEFAULT 0,
			note text NULL,
			found_at datetime NOT NULL,
			settled_at datetime NULL,
			settled_by bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY order_change (order_id,change_key),
			KEY settled_at (settled_at)
			) " . $wpdb->get_charset_collate() . ';'
		);
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- This plugin's own table.
	/** Adds an item once. */
	public static function add( int $order_id, array $change, string $currency, int $owner ): bool {
		global $wpdb;
		return false !== $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . self::table() . ' (order_id, change_key, kind, amount, currency, owner_id, found_at) VALUES (%d, %s, %s, %s, %s, %d, %s)', $order_id, $change['key'], $change['kind'], number_format( (float) $change['amount'], 8, '.', '' ), $currency, $owner, current_time( 'mysql', true ) ) );
	}

	/** Lists items, open ones first. */
	public static function recent( bool $settled, int $limit = 200 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE settled_at IS ' . ( $settled ? 'NOT NULL ORDER BY settled_at DESC' : 'NULL ORDER BY id' ) . ' LIMIT %d', $limit ), ARRAY_A );
	}

	/** Gives an item to someone, or settles it with a note. A settled item stays as it is. */
	public static function update( int $id, int $owner, string $note, bool $settle, int $by ): bool {
		global $wpdb;
		$fields = array(
			'owner_id' => $owner,
			'note'     => $note,
		);
		if ( $settle ) {
			$fields += array(
				'settled_at' => current_time( 'mysql', true ),
				'settled_by' => $by,
			);
		}
		return 1 === $wpdb->update( self::table(), $fields, array( 'id' => $id, 'settled_at' => null ) );
	}
	// phpcs:enable
}
