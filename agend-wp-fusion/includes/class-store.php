<?php
/**
 * Saved work. A row is written before Agend is told the change arrived, and is never dropped.
 *
 * @package Agend_WP_Fusion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- This class owns the table.

/** The work table. */
final class Agend_WP_Fusion_Store {
	const VERSION = '2';

	/** Names the table. */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'agend_wp_fusion_work';
	}

	/** Creates the table once per version. */
	public static function install(): void {
		if ( self::VERSION === get_option( 'agend_wp_fusion_table' ) ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id varchar(150) NOT NULL,
			occurrence varchar(150) DEFAULT NULL,
			kind varchar(20) NOT NULL,
			contact_id varchar(36) NOT NULL DEFAULT '',
			holding_id varchar(36) NOT NULL DEFAULT '',
			detail longtext NOT NULL,
			state varchar(10) NOT NULL DEFAULT 'waiting',
			effect varchar(10) NOT NULL DEFAULT '',
			attempts int(10) unsigned NOT NULL DEFAULT 0,
			due_at bigint(20) unsigned NOT NULL DEFAULT 0,
			happened_at bigint(20) unsigned NOT NULL DEFAULT 0,
			sequence bigint(20) unsigned NOT NULL DEFAULT 0,
			note varchar(190) NOT NULL DEFAULT '',
			result longtext,
			created_at bigint(20) unsigned NOT NULL DEFAULT 0,
			finished_at bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY event_id (event_id),
			UNIQUE KEY occurrence (occurrence),
			KEY due (state,due_at),
			KEY contact (contact_id)
		) " . $wpdb->get_charset_collate() . ';'
		);
		if ( self::table() === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', self::table() ) ) ) {
			update_option( 'agend_wp_fusion_table', self::VERSION, true );
		}
	}

	/**
	 * Saves work once. A repeat of the same delivery or the same business event is already saved.
	 *
	 * @param array $row Column values.
	 * @return bool True when the work is safely stored.
	 */
	public static function add( array $row ): bool {
		global $wpdb;
		$row += array(
			'occurrence'  => null,
			'contact_id'  => '',
			'holding_id'  => '',
			'happened_at' => time(),
			'sequence'    => 0,
			'due_at'      => time(),
			'detail'      => array(),
		);
		$hidden = $wpdb->suppress_errors( true );
		$done   = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . self::table() . ' (event_id, occurrence, kind, contact_id, holding_id, detail, due_at, happened_at, sequence, created_at) VALUES (%s, NULLIF(%s, \'\'), %s, %s, %s, %s, %d, %d, %d, %d) ON DUPLICATE KEY UPDATE id = id',
				$row['event_id'],
				(string) $row['occurrence'],
				$row['kind'],
				$row['contact_id'],
				$row['holding_id'],
				(string) wp_json_encode( $row['detail'] ),
				$row['due_at'],
				$row['happened_at'],
				$row['sequence'],
				time()
			)
		);
		$wpdb->suppress_errors( $hidden );
		return false !== $done;
	}

	/** Gets the next rows that are due, oldest first. */
	public static function due( int $limit ): array {
		global $wpdb;
		return array_map( array( __CLASS__, 'read' ), (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE state = 'waiting' AND due_at <= %d ORDER BY due_at, id LIMIT %d", time(), $limit ), ARRAY_A ) );
	}

	/** Gets one row. */
	public static function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A );
		return $row ? self::read( $row ) : null;
	}

	/** Gets the newest rows in some states. */
	public static function recent( array $states, int $limit = 50 ): array {
		global $wpdb;
		$marks = implode( ',', array_fill( 0, count( $states ), '%s' ) );
		return array_map( array( __CLASS__, 'read' ), (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE state IN ($marks) ORDER BY id DESC LIMIT %d", array_merge( $states, array( $limit ) ) ), ARRAY_A ) );
	}

	/** Counts rows by state, and finds when the oldest due row should have run. */
	public static function health(): array {
		global $wpdb;
		$counts = array_column( (array) $wpdb->get_results( 'SELECT state, COUNT(*) AS total FROM ' . self::table() . ' GROUP BY state', ARRAY_A ), 'total', 'state' );
		return array(
			'waiting'    => (int) ( $counts['waiting'] ?? 0 ),
			'review'     => (int) ( $counts['review'] ?? 0 ),
			'done'       => (int) ( $counts['done'] ?? 0 ),
			'oldest_due' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(due_at) FROM ' . self::table() . " WHERE state = 'waiting' AND due_at <= %d", time() ) ),
		);
	}

	/** Checks for a later event of the same kind about the same person and membership. Agend numbers each organisation's events in order. */
	public static function overtaken( array $row ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT 1 FROM ' . self::table() . " WHERE kind = 'event' AND contact_id = %s AND holding_id = %s AND occurrence LIKE %s AND detail LIKE %s AND sequence > %d LIMIT 1",
				$row['contact_id'],
				$row['holding_id'],
				$wpdb->esc_like( $row['detail']['event'] . ':' ) . '%',
				'%' . $wpdb->esc_like( '"account":' . wp_json_encode( $row['detail']['account'] ) ) . '%',
				$row['sequence']
			)
		);
	}

	/** Changes a row. */
	public static function change( int $id, array $values ): bool {
		global $wpdb;
		foreach ( array( 'result', 'detail' ) as $column ) {
			if ( isset( $values[ $column ] ) ) {
				$values[ $column ] = (string) wp_json_encode( $values[ $column ] );
			}
		}
		if ( in_array( $values['state'] ?? '', array( 'done', 'review' ), true ) ) {
			$values['finished_at'] = time();
		}
		return false !== $wpdb->update( self::table(), $values, array( 'id' => $id ) );
	}

	/** Removes finished refreshes after 30 days. Business events stay, so a late repeat is still recognised. */
	public static function prune(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . " WHERE state = 'done' AND occurrence IS NULL AND finished_at < %d", time() - 30 * DAY_IN_SECONDS ) );
	}

	/** Takes the single worker's lock. It is released if the process dies. */
	public static function lock(): bool {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', substr( md5( DB_NAME . self::table() ), 0, 32 ) ) );
	}

	/** Releases the lock. */
	public static function unlock(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', substr( md5( DB_NAME . self::table() ), 0, 32 ) ) );
	}

	/** Decodes a row. */
	private static function read( array $row ): array {
		$row['id']     = (int) $row['id'];
		$row['detail'] = (array) json_decode( (string) $row['detail'], true );
		$row['result'] = $row['result'] ? json_decode( (string) $row['result'], true ) : null;
		return $row;
	}
}
