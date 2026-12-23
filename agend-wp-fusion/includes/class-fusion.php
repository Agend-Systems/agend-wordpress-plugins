<?php
/**
 * Every call to WP Fusion. WP Fusion stays connected to the CRM the site already uses.
 *
 * @package Agend_WP_Fusion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Reads and writes one person's CRM record. */
final class Agend_WP_Fusion_Gateway {
	const OWNED = '_agend_wp_fusion_tags';
	const MARKS = '_agend_wp_fusion_events';

	/** Lists the Agend fields in WP Fusion's own Contact Fields screen. */
	public static function register(): void {
		add_filter( 'wpf_meta_field_groups', array( __CLASS__, 'group' ) );
		add_filter( 'wpf_meta_fields', array( __CLASS__, 'fields' ) );
	}

	/** Adds the field group. */
	public static function group( $groups ) {
		$groups['agend'] = array(
			'title'  => __( 'Agend membership', 'agend-wp-fusion' ),
			'fields' => array(),
		);
		return $groups;
	}

	/** Adds the fields. None is mapped until someone maps it. */
	public static function fields( $fields ) {
		$labels = array(
			'agend_member_number' => __( 'Member number', 'agend-wp-fusion' ),
			'agend_member_status' => __( 'Membership status', 'agend-wp-fusion' ),
			'agend_plan_codes'    => __( 'Current plans, comma separated', 'agend-wp-fusion' ),
			'agend_paid_through'  => __( 'Paid through', 'agend-wp-fusion' ),
			'agend_renewal_date'  => __( 'Next renewal due', 'agend-wp-fusion' ),
			'agend_seat_role'     => __( 'Individual, company or seat', 'agend-wp-fusion' ),
		);
		foreach ( Agend_WP_Fusion_Plan::FIELDS as $key => $type ) {
			$fields[ $key ] = array(
				'label' => $labels[ $key ],
				'type'  => $type,
				'group' => 'agend',
			);
		}
		return $fields;
	}

	/** Checks WP Fusion is present and connected. */
	public static function ready(): bool {
		return function_exists( 'wp_fusion' ) && ! empty( wp_fusion()->crm ) && ! empty( wp_fusion()->user ) && wpf_get_option( 'connection_configured' ) && wpf_get_option( 'push' );
	}

	/** Lists the CRM's tags by id. */
	public static function available_tags(): array {
		if ( ! self::ready() ) {
			return array();
		}
		$tags = array();
		foreach ( (array) wpf_get_option( 'available_tags', array() ) as $id => $label ) {
			$tags[ (string) $id ] = is_array( $label ) ? (string) ( $label['label'] ?? $id ) : (string) $label;
		}
		return $tags;
	}

	/** Lists the Agend fields that have a destination. */
	private static function mapped(): array {
		$active = array_filter( (array) wpf_get_option( 'contact_fields', array() ), static fn( $field ): bool => is_array( $field ) && ! empty( $field['active'] ) && ! empty( $field['crm_field'] ) );
		return array_intersect_key( $active, Agend_WP_Fusion_Plan::FIELDS );
	}

	/**
	 * Lists what must be fixed before a mapping may write.
	 *
	 * @param array $settings Proposed mapping.
	 * @return string[]
	 */
	public static function problems( array $settings ): array {
		if ( ! self::ready() ) {
			return array( __( 'WP Fusion is not connected to a CRM.', 'agend-wp-fusion' ) );
		}
		$problems = array();
		if ( '' === $settings['account_id'] ) {
			$problems[] = __( 'Preview at least one person first, so the site knows which organisation it belongs to.', 'agend-wp-fusion' );
		}
		$state = array_merge( array(), ...array_values( $settings['tiers'] ), ...array_values( $settings['statuses'] ) );
		$once  = array_merge( array(), ...array_values( $settings['events'] ), ...array_values( $settings['reminders'] ) );
		$names = self::available_tags();
		$name  = static fn( array $tags ): string => implode( ', ', array_map( static fn( $tag ) => $names[ $tag ] ?? $tag, array_unique( $tags ) ) );
		if ( array_intersect( $state, $once ) ) {
			/* translators: %s: tag names. */
			$problems[] = sprintf( __( 'Use different tags for a lasting state and a one-off event: %s.', 'agend-wp-fusion' ), $name( array_intersect( $state, $once ) ) );
		}
		if ( count( $once ) !== count( array_unique( $once ) ) ) {
			$problems[] = __( 'Give each event and each reminder its own tag.', 'agend-wp-fusion' );
		}
		$missing = array_diff( array_merge( $state, $once ), array_map( 'strval', array_keys( $names ) ) );
		if ( $missing ) {
			/* translators: %s: tag ids. */
			$problems[] = sprintf( __( 'These tags no longer exist: %s.', 'agend-wp-fusion' ), implode( ', ', $missing ) );
		}
		$linked = array_intersect( array_merge( $state, $once ), self::linked_tags() );
		if ( $linked ) {
			/* translators: %s: tag names. */
			$problems[] = sprintf( __( 'These tags also grant or remove a membership or course on this site, so Agend must not set them: %s.', 'agend-wp-fusion' ), $name( $linked ) );
		}
		$targets = array();
		foreach ( (array) wpf_get_option( 'contact_fields', array() ) as $key => $field ) {
			if ( is_array( $field ) && ! empty( $field['active'] ) && ! empty( $field['crm_field'] ) && is_string( $field['crm_field'] ) ) {
				$targets[ $field['crm_field'] ][] = $key;
			}
		}
		foreach ( $targets as $target => $sources ) {
			if ( count( $sources ) > 1 && array_intersect( $sources, array_keys( Agend_WP_Fusion_Plan::FIELDS ) ) ) {
				/* translators: 1: CRM field, 2: source fields. */
				$problems[] = sprintf( __( 'More than one field writes to %1$s: %2$s. Turn the others off in WP Fusion.', 'agend-wp-fusion' ), $target, implode( ', ', $sources ) );
			}
		}
		return $problems;
	}

	/** Finds tags WP Fusion links to access on this site. Setting one could change a WooCommerce membership. */
	private static function linked_tags(): array {
		return self::tags_used_here( true );
	}

	/**
	 * Finds tags WP Fusion already uses in this site's own content, products and membership plans.
	 *
	 * @param bool $linked Whether to list only tags that grant access.
	 * @return string[]
	 */
	private static function tags_used_here( bool $linked ): array {
		global $wpdb;
		$tags = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WP Fusion offers no lookup for the tags in use.
		foreach ( $wpdb->get_col( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key LIKE 'wpf-settings%'" ) as $value ) {
			$settings = maybe_unserialize( $value );
			foreach ( is_array( $settings ) ? $settings : array() as $key => $chosen ) {
				if ( $linked ? 'tag_link' === $key : 0 === strpos( (string) $key, 'apply_tags' ) ) {
					$tags = array_merge( $tags, (array) $chosen );
				}
			}
		}
		return array_values( array_unique( array_map( 'strval', array_filter( $tags, 'is_scalar' ) ) ) );
	}

	/**
	 * Lists what to look at before going live. These do not stop it.
	 *
	 * @param array $settings Mapping.
	 * @return string[]
	 */
	public static function warnings( array $settings ): array {
		$names    = self::available_tags();
		$name     = static fn( array $tags ): string => implode( ', ', array_map( static fn( $tag ) => $names[ $tag ] ?? $tag, array_unique( $tags ) ) );
		$state    = array_merge( array(), ...array_values( $settings['tiers'] ), ...array_values( $settings['statuses'] ) );
		$once     = array_merge( array(), ...array_values( $settings['events'] ), ...array_values( $settings['reminders'] ) );
		$warnings = array();
		$shared   = array_intersect( array_merge( $state, $once ), self::tags_used_here( false ) );
		if ( $shared ) {
			/* translators: %s: tag names. */
			$warnings[] = sprintf( __( 'WP Fusion also adds these tags from a product, plan or page on this site. Turn that off before going live, or both will change them: %s.', 'agend-wp-fusion' ), $name( $shared ) );
		}
		$starting = array_intersect( $state, self::automation_tags() );
		if ( $starting ) {
			/* translators: %s: tag names. */
			$warnings[] = sprintf( __( 'These lasting tags start a Groundhogg automation. The first update could start it for everyone at once. Start it from an event tag instead: %s.', 'agend-wp-fusion' ), $name( $starting ) );
		}
		return $warnings;
	}

	/** Finds tags that start an active automation, when the CRM is Groundhogg on this site. */
	private static function automation_tags(): array {
		global $wpdb;
		$steps = $wpdb->prefix . 'gh_steps';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Groundhogg's own tables, read only.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $steps ) ) ) !== $steps ) {
			return array();
		}
		$values = $wpdb->get_col( "SELECT m.meta_value FROM {$steps} s JOIN {$wpdb->prefix}gh_stepmeta m ON m.step_id = s.ID WHERE s.step_type = 'tag_applied' AND s.step_status = 'active' AND m.meta_key = 'tags'" );
		// phpcs:enable
		$tags = array_merge( array(), ...array_map( static fn( $value ): array => (array) maybe_unserialize( $value ), $values ) );
		return array_values( array_unique( array_map( 'strval', array_filter( $tags, 'is_scalar' ) ) ) );
	}

	/**
	 * Compares a person's CRM record with what it should say, without changing anything.
	 *
	 * @param int   $user_id  WordPress user.
	 * @param array $plan     Wanted fields and tags.
	 * @param array $settings Published mapping.
	 * @return array|WP_Error
	 */
	public static function compare( int $user_id, array $plan, array $settings ) {
		$contact = wp_fusion()->user->get_contact_id( $user_id );
		$held    = array();
		$values  = array();
		if ( $contact ) {
			$held   = wp_fusion()->crm->get_tags( $contact );
			$values = wp_fusion()->crm->load_contact( $contact );
			if ( is_wp_error( $held ) || is_wp_error( $values ) ) {
				return new WP_Error( 'crm_read_failed' );
			}
		}
		$fields = array();
		foreach ( array_keys( self::mapped() ) as $key ) {
			$old = self::plain( $key, $values[ $key ] ?? '' );
			if ( $old !== $plan['fields'][ $key ] ) {
				$fields[ $key ] = array( $old, $plan['fields'][ $key ] );
			}
		}
		return array(
			'contact' => $contact ? (string) $contact : '',
			'fields'  => $fields,
			'tags'    => Agend_WP_Fusion_Plan::tags( $plan['tags'], array_map( 'strval', (array) $held ), self::owned( $user_id ), $settings['adopt'] ),
		);
	}

	/**
	 * Writes the difference, then reads it back.
	 *
	 * @param int   $user_id  WordPress user.
	 * @param array $plan     Wanted fields and tags.
	 * @param array $settings Published mapping.
	 * @return array|WP_Error The difference that was written.
	 */
	public static function apply( int $user_id, array $plan, array $settings ) {
		$contact = self::ensure_contact( $user_id, (int) $settings['consent'] );
		if ( is_wp_error( $contact ) ) {
			return $contact;
		}
		$change = self::compare( $user_id, $plan, $settings );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		// Ownership is recorded first: after a crash, a tag this plugin added must still be one it may remove.
		update_user_meta( $user_id, self::OWNED, array_values( array_unique( array_merge( self::owned( $user_id ), $change['tags']['owned'] ) ) ) );
		if ( $change['fields'] ) {
			// WP Fusion leaves a blank out, and the old value would stay, unless the filter returns null. A one-time word marks our blanks, so another write in the same request is not changed.
			$word  = 'blank-' . wp_generate_password( 20, false );
			$found = array();
			$start = static function ( $value ) use ( $word, &$found ) {
				$found[] = $word === $value;
				return end( $found ) ? '' : $value;
			};
			$end   = static function ( $value ) use ( &$found ) {
				// Formatting one field can format another inside it, so each answer belongs to the latest start.
				return array_pop( $found ) ? null : $value;
			};
			add_filter( 'wpf_format_field_value', $start, PHP_INT_MIN );
			add_filter( 'wpf_format_field_value', $end, PHP_INT_MAX );
			try {
				wp_fusion()->user->push_user_meta( $user_id, array_map( static fn( array $pair ): string => '' === $pair[1] ? $word : $pair[1], $change['fields'] ) );
			} finally {
				remove_filter( 'wpf_format_field_value', $start, PHP_INT_MIN );
				remove_filter( 'wpf_format_field_value', $end, PHP_INT_MAX );
			}
		}
		if ( $change['tags']['remove'] ) {
			wp_fusion()->user->remove_tags( $change['tags']['remove'], $user_id );
		}
		if ( $change['tags']['add'] ) {
			wp_fusion()->user->apply_tags( $change['tags']['add'], $user_id );
		}
		$after = self::compare( $user_id, $plan, $settings );
		if ( is_wp_error( $after ) ) {
			return $after;
		}
		if ( $after['fields'] || $after['tags']['add'] || $after['tags']['remove'] ) {
			return new WP_Error( 'crm_write_not_seen' );
		}
		update_user_meta( $user_id, self::OWNED, $change['tags']['owned'] );
		return $change;
	}

	/**
	 * Takes event tags off, so putting them back starts the automation again.
	 *
	 * @param int      $user_id WordPress user.
	 * @param string[] $tags    Event tags.
	 * @param bool     $adopt   Whether to take over a tag someone else added.
	 * @return true|WP_Error True once the CRM shows they are off.
	 */
	public static function clear( int $user_id, array $tags, bool $adopt ) {
		$held = self::held( $user_id );
		if ( null === $held ) {
			return new WP_Error( 'crm_read_failed' );
		}
		$on = array_values( array_intersect( $tags, $held ) );
		if ( ! $adopt && array_diff( $on, self::marks( $user_id ) ) ) {
			return new WP_Error( 'event_tag_not_ours' );
		}
		if ( $on ) {
			wp_fusion()->user->get_tags( $user_id, true, false );
			wp_fusion()->user->remove_tags( $on, $user_id );
			$held = self::held( $user_id );
			if ( null === $held || array_intersect( $on, $held ) ) {
				return new WP_Error( 'crm_write_not_seen' );
			}
		}
		return true;
	}

	/** Puts cleared event tags on, and checks the CRM has them. */
	public static function announce( int $user_id, array $tags ): bool {
		wp_fusion()->user->get_tags( $user_id, true, false );
		wp_fusion()->user->apply_tags( $tags, $user_id );
		$held = self::held( $user_id );
		if ( null === $held || array_diff( $tags, $held ) ) {
			return false;
		}
		return true;
	}

	/** Records event tags as put on by this plugin, and checks that was saved. */
	public static function mark( int $user_id, array $tags ): bool {
		update_user_meta( $user_id, self::MARKS, array_values( array_unique( array_merge( self::marks( $user_id ), $tags ) ) ) );
		wp_cache_delete( $user_id, 'user_meta' );
		return ! array_diff( $tags, self::marks( $user_id ) );
	}

	/** Gets the event tags this plugin has put on a person. */
	private static function marks( int $user_id ): array {
		$marks = get_user_meta( $user_id, self::MARKS, true );
		return is_array( $marks ) ? array_map( 'strval', $marks ) : array();
	}

	/** Reads a person's tags from the CRM, or null when it cannot. */
	private static function held( int $user_id ): ?array {
		$held = wp_fusion()->crm->get_tags( wp_fusion()->user->get_contact_id( $user_id ) );
		return is_array( $held ) ? array_map( 'strval', $held ) : null;
	}

	/** Gets the tags this plugin added to a person. */
	public static function owned( int $user_id ): array {
		$owned = get_user_meta( $user_id, self::OWNED, true );
		return is_array( $owned ) ? array_map( 'strval', $owned ) : array();
	}

	/** Finds the person's CRM record, or creates it without assuming they agreed to marketing. */
	private static function ensure_contact( int $user_id, int $consent ) {
		if ( wp_fusion()->user->get_contact_id( $user_id, true ) ) {
			// Loads the person's real tags: WP Fusion skips tags its own copy says they already have.
			wp_fusion()->user->get_tags( $user_id, true, false );
			return true;
		}
		// Only Groundhogg takes a consent status here. Another CRM could subscribe a new person to its lists.
		if ( 'groundhogg' !== wp_fusion()->crm->slug ) {
			return new WP_Error( 'crm_contact_missing' );
		}
		$status = static fn(): int => $consent;
		add_filter( 'wpf_get_setting_gh_default_status', $status );
		try {
			$made = wp_fusion()->user->user_register( $user_id, null, true );
		} finally {
			remove_filter( 'wpf_get_setting_gh_default_status', $status );
		}
		return is_wp_error( $made ) || ! $made ? new WP_Error( 'crm_contact_not_created' ) : true;
	}

	/** Puts a CRM value in the form Agend uses. */
	private static function plain( string $key, $value ): string {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( '' === $value || 'date' !== Agend_WP_Fusion_Plan::FIELDS[ $key ] ) {
			return $value;
		}
		$time = is_numeric( $value ) && strlen( $value ) > 8 ? (int) $value : strtotime( $value . ' UTC' );
		return $time ? gmdate( 'Y-m-d', $time ) : $value;
	}
}
