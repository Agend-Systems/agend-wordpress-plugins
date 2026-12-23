<?php
/**
 * Where staff map, preview, approve and repair.
 *
 * @package Agend_WP_Fusion
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The settings page. */
final class Agend_WP_Fusion_Admin {
	const PAGE = 'agend-wp-fusion';

	/** Registers the page and its actions. */
	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_agend_wp_fusion', array( __CLASS__, 'handle' ) );
	}

	/** Adds the page. */
	public static function menu(): void {
		add_options_page( 'Agend WP Fusion', 'Agend WP Fusion', 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
	}

	/** Handles every form on the page. */
	public static function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'agend-wp-fusion' ) );
		}
		check_admin_referer( 'agend_wp_fusion' );
		$input = wp_unslash( $_POST );
		$task  = sanitize_key( $input['task'] ?? '' );
		$said  = '';
		if ( 'publish' === $task ) {
			$days = array();
			foreach ( (array) ( $input['reminder_days'] ?? array() ) as $index => $value ) {
				$days[ absint( $value ) ] = (array) ( $input['reminder_tags'][ $index ] ?? array() );
			}
			// The plans were not on the form, so leaving them out does not mean clearing them.
			$kept = isset( $input['plans_unread'] ) ? array( 'tiers' => Agend_WP_Fusion_Settings::get()['tiers'] ) : array();
			$done = Agend_WP_Fusion_Settings::publish( array( 'reminders' => $days ) + $kept + $input, get_current_user_id() );
			$said = is_wp_error( $done ) ? $done->get_error_message() : __( 'Saved.', 'agend-wp-fusion' );
		} elseif ( 'restore' === $task ) {
			$done = Agend_WP_Fusion_Settings::restore( absint( $input['revision'] ?? 0 ), get_current_user_id() );
			$said = is_wp_error( $done ) ? $done->get_error_message() : __( 'The earlier mapping is back, in preview.', 'agend-wp-fusion' );
		} elseif ( 'person' === $task ) {
			$user    = get_user_by( 'email', sanitize_email( $input['email'] ?? '' ) );
			$contact = $user ? (string) get_user_meta( $user->ID, Agend_WP_Fusion_Worker::PEOPLE, true ) : '';
			$said    = __( 'No linked person has that email address.', 'agend-wp-fusion' );
			if ( '' !== $contact ) {
				Agend_WP_Fusion_Worker::refresh( $contact, 'staff-' . time() );
				Agend_WP_Fusion_Worker::run( 15 );
				$said = __( 'Checked. The result is at the top of the list.', 'agend-wp-fusion' );
			}
		} elseif ( 'everyone' === $task ) {
			Agend_WP_Fusion_Worker::compare_everyone();
			$said = __( 'Everyone is queued. Each person is checked once a day.', 'agend-wp-fusion' );
		} elseif ( 'settle' === $task ) {
			Agend_WP_Fusion_Worker::settle( absint( $input['row'] ?? 0 ), sanitize_key( $input['answer'] ?? '' ) );
			$said = __( 'Done.', 'agend-wp-fusion' );
		}
		set_transient( 'agend_wp_fusion_said_' . get_current_user_id(), $said, MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE ) );
		exit;
	}

	/** Renders the page. */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$settings = Agend_WP_Fusion_Settings::get();
		$health   = Agend_WP_Fusion_Store::health();
		$tags     = Agend_WP_Fusion_Gateway::available_tags();
		$said     = (string) get_transient( 'agend_wp_fusion_said_' . get_current_user_id() );
		delete_transient( 'agend_wp_fusion_said_' . get_current_user_id() );
		echo '<div class="wrap"><h1>' . esc_html__( 'Agend WP Fusion', 'agend-wp-fusion' ) . '</h1>';
		if ( '' !== $said ) {
			echo '<div class="notice notice-info"><p>' . esc_html( $said ) . '</p></div>';
		}
		foreach ( array_merge( Agend_WP_Fusion_Gateway::problems( $settings ), Agend_WP_Fusion_Gateway::warnings( $settings ) ) as $problem ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $problem ) . '</p></div>';
		}
		if ( $health['oldest_due'] && $health['oldest_due'] < time() - 5 * MINUTE_IN_SECONDS ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Changes are waiting for more than five minutes. Check that this site has a real server cron.', 'agend-wp-fusion' ) . '</p></div>';
		}
		/* translators: 1: waiting, 2: needing a decision, 3: mapping revision. */
		echo '<p>' . esc_html( sprintf( __( 'Waiting: %1$d. Need a decision: %2$d. Mapping revision: %3$d.', 'agend-wp-fusion' ), $health['waiting'], $health['review'], $settings['revision'] ) ) . '</p>';
		self::people( $tags );
		self::mapping( $settings, $tags );
		self::history();
		echo '</div>';
	}

	/** Shows what needs a decision and the latest checks. */
	private static function people( array $tags ): void {
		echo '<h2>' . esc_html__( 'Check one person', 'agend-wp-fusion' ) . '</h2>';
		self::form( 'person' );
		echo '<label for="agend-person">' . esc_html__( 'Email address', 'agend-wp-fusion' ) . '</label> <input type="email" id="agend-person" name="email" required class="regular-text" /> ';
		submit_button( __( 'Check', 'agend-wp-fusion' ), 'secondary', '', false );
		echo '</form>';
		self::form( 'everyone' );
		submit_button( __( 'Check everyone', 'agend-wp-fusion' ), 'secondary', '', false );
		echo '</form>';
		$rows = array_merge( Agend_WP_Fusion_Store::recent( array( 'review' ) ), Agend_WP_Fusion_Store::recent( array( 'waiting', 'done' ), 20 ) );
		if ( ! $rows ) {
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Person', 'agend-wp-fusion' ) . '</th><th>' . esc_html__( 'Why', 'agend-wp-fusion' ) . '</th><th>' . esc_html__( 'Result', 'agend-wp-fusion' ) . '</th><th>' . esc_html__( 'Changes', 'agend-wp-fusion' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$users = $row['contact_id'] ? get_users(
				array(
					'meta_key'   => Agend_WP_Fusion_Worker::PEOPLE, // phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_value' => $row['contact_id'], // phpcs:ignore WordPress.DB.SlowDBQuery
					'number'     => 1,
				)
			) : array();
			echo '<tr><td>' . esc_html( $users ? $users[0]->display_name : __( 'No account here', 'agend-wp-fusion' ) ) . '</td><td>' . esc_html( $row['detail']['event'] ?? $row['kind'] ) . '</td><td>' . esc_html( self::explain( $row ) ) . '</td><td>' . esc_html( self::changes( $row['result'], $tags ) ) . '</td><td>';
			if ( 'review' === $row['state'] ) {
				foreach ( array(
					'retry' => __( 'Try again', 'agend-wp-fusion' ),
					'close' => __( 'Leave it', 'agend-wp-fusion' ),
				) as $answer => $label ) {
					self::form( 'settle' );
					echo '<input type="hidden" name="row" value="' . esc_attr( (string) $row['id'] ) . '" /><input type="hidden" name="answer" value="' . esc_attr( $answer ) . '" />';
					submit_button( $label, 'small', '', false );
					echo '</form>';
				}
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/** Says what happened to a row in plain words. */
	private static function explain( array $row ): string {
		$words = array(
			'preview'                 => __( 'Preview only, nothing changed', 'agend-wp-fusion' ),
			'updated'                 => __( 'Up to date', 'agend-wp-fusion' ),
			'announced'               => __( 'Up to date, event tag applied', 'agend-wp-fusion' ),
			'overtaken'               => __( 'Up to date. No event tag, because things had changed again', 'agend-wp-fusion' ),
			'too_late_to_announce'    => __( 'Up to date. No event tag, because it happened more than three days ago', 'agend-wp-fusion' ),
			'reminder_no_longer_due'  => __( 'No reminder, because it is no longer due', 'agend-wp-fusion' ),
			'may_have_been_announced' => __( 'The event tag may already be applied. Check the person before trying again', 'agend-wp-fusion' ),
			'wrong_organisation'      => __( 'This change is for a different organisation', 'agend-wp-fusion' ),
			'two_site_accounts'       => __( 'Two accounts here are linked to this person', 'agend-wp-fusion' ),
			'person_not_found'        => __( 'Agend no longer has this person. Nothing was changed', 'agend-wp-fusion' ),
			'no_site_account'         => __( 'This person has no account here', 'agend-wp-fusion' ),
			'agend_needs_update'      => __( 'Agend needs an update before company seats can be read', 'agend-wp-fusion' ),
			'crm_contact_missing'     => __( 'Not in the CRM. Add the person there first, because this CRM may subscribe anyone the site adds', 'agend-wp-fusion' ),
			'event_tag_not_ours'      => __( 'The person already has the event tag, and this site did not add it. Remove it in the CRM, then try again', 'agend-wp-fusion' ),
			'event_tag_not_recorded'  => __( 'The event tag was applied, but this site could not record that it did so. Trying again records it and does not announce twice', 'agend-wp-fusion' ),
			'crm_write_not_seen'      => __( 'The CRM did not keep a change', 'agend-wp-fusion' ),
			'agend_api_error'         => __( 'Agend refused the request or could not be reached', 'agend-wp-fusion' ),
			'wp_fusion_not_ready'     => __( 'Waiting for WP Fusion', 'agend-wp-fusion' ),
			'closed_by_staff'         => __( 'Left as it was', 'agend-wp-fusion' ),
		);
		if ( 'waiting' === $row['state'] ) {
			$note = $words[ $row['note'] ] ?? $row['note'];
			/* translators: %s: reason. */
			return '' === $note ? __( 'Waiting', 'agend-wp-fusion' ) : sprintf( __( 'Waiting to try again: %s', 'agend-wp-fusion' ), $note );
		}
		return $words[ $row['note'] ] ?? $row['note'];
	}

	/** Lists the changes in a result. */
	private static function changes( $result, array $tags ): string {
		if ( ! is_array( $result ) || ! isset( $result['tags'] ) ) {
			return '';
		}
		$parts = array();
		foreach ( (array) $result['fields'] as $key => $pair ) {
			$parts[] = $key . ': ' . ( '' === $pair[0] ? '-' : $pair[0] ) . ' > ' . ( '' === $pair[1] ? '-' : $pair[1] );
		}
		foreach ( array(
			'add'    => __( 'add tag', 'agend-wp-fusion' ),
			'remove' => __( 'remove tag', 'agend-wp-fusion' ),
			'kept'   => __( 'tag already there, not ours', 'agend-wp-fusion' ),
		) as $key => $label ) {
			foreach ( $result['tags'][ $key ] as $tag ) {
				$parts[] = $label . ' ' . ( $tags[ $tag ] ?? $tag );
			}
		}
		return $parts ? implode( '; ', $parts ) : __( 'No changes', 'agend-wp-fusion' );
	}

	/** Shows the mapping form. */
	private static function mapping( array $settings, array $tags ): void {
		$tiers = Agend_WP_Fusion_Facts::tiers();
		echo '<h2>' . esc_html__( 'Mapping', 'agend-wp-fusion' ) . '</h2><p>' . esc_html__( 'Map the fields in WP Fusion, Contact Fields, under Agend membership. Choose tags here.', 'agend-wp-fusion' ) . '</p>';
		self::form( 'publish' );
		echo '<table class="form-table"><tbody>';
		$modes = array(
			'off'     => __( 'Off', 'agend-wp-fusion' ),
			'preview' => __( 'Preview: show changes, write nothing', 'agend-wp-fusion' ),
			'live'    => __( 'Live: update the CRM', 'agend-wp-fusion' ),
		);
		echo '<tr><th scope="row"><label for="agend-mode">' . esc_html__( 'Mode', 'agend-wp-fusion' ) . '</label></th><td><select id="agend-mode" name="mode">';
		foreach ( $modes as $mode => $label ) {
			echo '<option value="' . esc_attr( $mode ) . '"' . selected( $settings['mode'], $mode, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr>';
		if ( is_wp_error( $tiers ) ) {
			echo '<tr><td colspan="2">' . esc_html__( 'The plans could not be read from Agend. Saving keeps their tags as they are.', 'agend-wp-fusion' ) . '<input type="hidden" name="plans_unread" value="1" /></td></tr>';
		} else {
			foreach ( $tiers as $id => $tier ) {
				/* translators: %s: plan name. */
				self::tag_row( 'tiers[' . $id . ']', sprintf( __( 'Plan: %s', 'agend-wp-fusion' ), $tier['name'] ?? $id ), $settings['tiers'][ $id ] ?? array(), $tags );
			}
		}
		foreach ( Agend_WP_Fusion_Settings::STATUSES as $status ) {
			/* translators: %s: status. */
			self::tag_row( 'statuses[' . $status . ']', sprintf( __( 'While status is %s', 'agend-wp-fusion' ), $status ), $settings['statuses'][ $status ] ?? array(), $tags );
		}
		foreach ( Agend_WP_Fusion_Settings::EVENTS as $event ) {
			/* translators: %s: event. */
			self::tag_row( 'events[' . $event . ']', sprintf( __( 'Each time: %s', 'agend-wp-fusion' ), str_replace( '_', ' ', $event ) ), $settings['events'][ $event ] ?? array(), $tags );
		}
		$reminders = $settings['reminders'] + array_fill_keys( array_diff( array( 60, 30, 7, 1 ), array_keys( $settings['reminders'] ) ), array() );
		krsort( $reminders );
		foreach ( $reminders as $days => $chosen ) {
			echo '<tr><th scope="row"><input type="number" min="1" max="365" class="small-text" name="reminder_days[]" value="' . esc_attr( (string) $days ) . '" aria-label="' . esc_attr__( 'Days before renewal', 'agend-wp-fusion' ) . '" /> ' . esc_html__( 'days before renewal', 'agend-wp-fusion' ) . '</th><td>';
			self::tag_select( 'reminder_tags[' . array_search( $days, array_keys( $reminders ), true ) . '][]', $chosen, $tags, __( 'Reminder tag', 'agend-wp-fusion' ) );
			echo '</td></tr>';
		}
		echo '<tr><th scope="row"><label for="agend-hour">' . esc_html__( 'Send reminders from (hour, site time)', 'agend-wp-fusion' ) . '</label></th><td><input type="number" min="0" max="23" class="small-text" id="agend-hour" name="send_hour" value="' . esc_attr( (string) $settings['send_hour'] ) . '" /></td></tr>';
		echo '<tr><th scope="row"><label for="agend-number">' . esc_html__( 'Agend custom field holding the member number', 'agend-wp-fusion' ) . '</label></th><td><input type="text" id="agend-number" name="number_field" value="' . esc_attr( $settings['number_field'] ) . '" /></td></tr>';
		echo '<tr><th scope="row"><label for="agend-consent">' . esc_html__( 'New people in the CRM are', 'agend-wp-fusion' ) . '</label></th><td><select id="agend-consent" name="consent"><option value="1"' . selected( $settings['consent'], 1, false ) . '>' . esc_html__( 'Unconfirmed', 'agend-wp-fusion' ) . '</option><option value="2"' . selected( $settings['consent'], 2, false ) . '>' . esc_html__( 'Opted in to marketing', 'agend-wp-fusion' ) . '</option></select></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Existing tags', 'agend-wp-fusion' ) . '</th><td><label><input type="checkbox" name="adopt" value="1"' . checked( $settings['adopt'], true, false ) . ' /> ' . esc_html__( 'Take over a mapped tag the person already has, so it is removed when it no longer applies', 'agend-wp-fusion' ) . '</label></td></tr></tbody></table>';
		submit_button( __( 'Approve and save', 'agend-wp-fusion' ) );
		echo '</form>';
	}

	/** Lists earlier mappings. */
	private static function history(): void {
		$history = get_option( Agend_WP_Fusion_Settings::HISTORY, array() );
		if ( ! $history ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Earlier mappings', 'agend-wp-fusion' ) . '</h2>';
		foreach ( array_reverse( $history, true ) as $revision => $old ) {
			$user = get_userdata( (int) $old['published_by'] );
			self::form( 'restore' );
			/* translators: 1: revision, 2: date, 3: name. */
			echo esc_html( sprintf( __( 'Revision %1$d, %2$s, %3$s', 'agend-wp-fusion' ), $revision, wp_date( 'j M Y H:i', (int) $old['published_at'] ), $user ? $user->display_name : '-' ) ) . ' <input type="hidden" name="revision" value="' . esc_attr( (string) $revision ) . '" />';
			submit_button( __( 'Go back to this', 'agend-wp-fusion' ), 'small', '', false );
			echo '</form>';
		}
	}

	/** Opens a form. */
	private static function form( string $task ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:4px 8px 4px 0"><input type="hidden" name="action" value="agend_wp_fusion" /><input type="hidden" name="task" value="' . esc_attr( $task ) . '" />';
		wp_nonce_field( 'agend_wp_fusion', '_wpnonce', false );
	}

	/** Shows a labelled tag choice. */
	private static function tag_row( string $name, string $label, array $chosen, array $tags ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>';
		self::tag_select( $name . '[]', $chosen, $tags, $label );
		echo '</td></tr>';
	}

	/** Shows a tag choice. A chosen tag that no longer exists stays visible. */
	private static function tag_select( string $name, array $chosen, array $tags, string $label ): void {
		echo '<select multiple size="3" style="min-width:260px" name="' . esc_attr( $name ) . '" aria-label="' . esc_attr( $label ) . '">';
		foreach ( $tags + array_fill_keys( $chosen, __( 'Missing tag', 'agend-wp-fusion' ) ) as $id => $text ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( in_array( (string) $id, $chosen, true ), true, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select>';
	}
}
