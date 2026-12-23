<?php
/**
 * The page finance uses, under WooCommerce.
 *
 * @package Agend_Old_Membership_Orders
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Admin page. */
final class Agend_Old_Membership_Orders_Admin {
	const PAGE = 'agend-old-membership-orders';

	/** Registers the page. */
	public static function register(): void {
		add_action(
			'admin_menu',
			static function (): void {
				$open  = Agend_Old_Membership_Orders_Watch::settings()['started'] ? count( Agend_Old_Membership_Orders_Store::recent( false ) ) : 0;
				$badge = $open ? ' <span class="awaiting-mod">' . $open . '</span>' : '';
				add_submenu_page( 'woocommerce', __( 'Old membership orders', 'agend-old-membership-orders' ), __( 'Old memberships', 'agend-old-membership-orders' ) . $badge, 'manage_woocommerce', self::PAGE, array( __CLASS__, 'render' ) );
			}
		);
		add_action( 'admin_post_agend_old_membership_orders', array( __CLASS__, 'handle' ) );
	}

	/** Handles both forms. */
	public static function handle(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'agend-old-membership-orders' ) );
		}
		check_admin_referer( 'agend_old_membership_orders' );
		$input = wp_unslash( $_POST );
		$owner = absint( $input['owner'] ?? 0 );
		$owner = $owner && user_can( $owner, 'manage_woocommerce' ) ? $owner : get_current_user_id();
		if ( 'start' === ( $input['task'] ?? '' ) ) {
			$products = wp_parse_id_list( $input['products'] ?? '' );
			if ( $products && ! Agend_Old_Membership_Orders_Watch::settings()['started'] ) {
				Agend_Old_Membership_Orders_Watch::start( $products, $owner );
			}
		} else {
			$note = sanitize_textarea_field( $input['note'] ?? '' );
			Agend_Old_Membership_Orders_Store::update( absint( $input['item'] ?? 0 ), $owner, $note, ! empty( $input['settle'] ) && '' !== $note, get_current_user_id() );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}

	/** Renders the page. */
	public static function render(): void {
		$settings = Agend_Old_Membership_Orders_Watch::settings();
		echo '<div class="wrap"><h1>' . esc_html__( 'Old membership orders', 'agend-old-membership-orders' ) . '</h1>';
		if ( ! $settings['started'] ) {
			echo '<p>' . esc_html__( 'Start this when memberships move to Agend, before the old membership plugins are turned off. It lists the orders as they are now, then adds an item here each time one is paid, refunded or cancelled, or a new one appears. It changes no order and no membership.', 'agend-old-membership-orders' ) . '</p>';
			self::form( 'start' );
			echo '<p><label>' . esc_html__( 'Products that sold memberships', 'agend-old-membership-orders' ) . '<br /><input type="text" class="large-text" name="products" value="' . esc_attr( implode( ', ', Agend_Old_Membership_Orders_Watch::products() ) ) . '" /></label></p><p>';
			self::people( get_current_user_id() );
			echo '</p>';
			submit_button( __( 'Make the list and start watching', 'agend-old-membership-orders' ) );
			echo '</form></div>';
			return;
		}
		$progress = Agend_Old_Membership_Orders_Watch::progress();
		/* translators: 1: date, 2: number of orders. */
		echo '<p>' . esc_html( sprintf( __( 'Watching since %1$s. %2$d old orders could still be paid or refunded then.', 'agend-old-membership-orders' ), wp_date( 'j M Y H:i', $settings['started'] ), $progress['listed'] ) ) . '</p>';
		if ( $progress['listing'] ) {
			echo '<p>' . esc_html__( 'The list is still being made, so this number will go up. Payments and refunds are already being recorded.', 'agend-old-membership-orders' ) . '</p>';
		}
		self::items( __( 'To settle', 'agend-old-membership-orders' ), Agend_Old_Membership_Orders_Store::recent( false ), true );
		self::items( __( 'Settled', 'agend-old-membership-orders' ), Agend_Old_Membership_Orders_Store::recent( true, 50 ), false );
		echo '</div>';
	}

	/** Lists items. */
	private static function items( string $title, array $items, bool $open ): void {
		$kinds = array(
			'paid'     => array( __( 'Paid', 'agend-old-membership-orders' ), __( 'Extend the membership in Agend if it was not already, or refund this payment. Do not raise another invoice.', 'agend-old-membership-orders' ) ),
			'refunded' => array( __( 'Refunded', 'agend-old-membership-orders' ), __( 'Check in Agend whether the membership this paid for should end.', 'agend-old-membership-orders' ) ),
			'reversed' => array( __( 'Cancelled after payment', 'agend-old-membership-orders' ), __( 'Check whether the money was returned, then whether the membership should end in Agend.', 'agend-old-membership-orders' ) ),
			'unsure'   => array( __( 'Cancelled, before or after the switch', 'agend-old-membership-orders' ), __( 'The order notes say when it was cancelled. If that was before the switch, settle this. If it was after, check whether the money was returned, then whether the membership should end in Agend.', 'agend-old-membership-orders' ) ),
			'new'      => array( __( 'New order after the switch', 'agend-old-membership-orders' ), __( 'Memberships are no longer sold here. Find the subscription or product still selling them and stop it. Then settle this order.', 'agend-old-membership-orders' ) ),
		);
		echo '<h2>' . esc_html( $title ) . '</h2>';
		if ( ! $items ) {
			echo '<p>' . esc_html__( 'Nothing here.', 'agend-old-membership-orders' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Order', 'agend-old-membership-orders' ) . '</th><th>' . esc_html__( 'What happened', 'agend-old-membership-orders' ) . '</th><th>' . esc_html__( 'Amount', 'agend-old-membership-orders' ) . '</th><th>' . esc_html__( 'What to do', 'agend-old-membership-orders' ) . '</th><th>' . esc_html__( 'Owner and note', 'agend-old-membership-orders' ) . '</th></tr></thead><tbody>';
		foreach ( $items as $item ) {
			$order = wc_get_order( $item['order_id'] );
			$owner = get_userdata( (int) $item['owner_id'] );
			$link  = $order ? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a>' : '#' . esc_html( $item['order_id'] );
			echo '<tr><td>' . $link . '</td><td>' . esc_html( $kinds[ $item['kind'] ][0] ) . '<br />' . esc_html( get_date_from_gmt( $item['found_at'], 'j M Y H:i' ) ) . '</td><td>' . wp_kses_post( wc_price( $item['amount'], array( 'currency' => $item['currency'] ) ) ) . '</td><td>' . esc_html( $kinds[ $item['kind'] ][1] ) . '</td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- The link is escaped above.
			if ( $open ) {
				self::form( 'item' );
				echo '<input type="hidden" name="item" value="' . esc_attr( $item['id'] ) . '" />';
				self::people( (int) $item['owner_id'] );
				echo '<br /><textarea name="note" rows="2" cols="34" aria-label="' . esc_attr__( 'Note', 'agend-old-membership-orders' ) . '">' . esc_textarea( (string) $item['note'] ) . '</textarea><br /><label><input type="checkbox" name="settle" value="1" /> ' . esc_html__( 'Settled. The note says how.', 'agend-old-membership-orders' ) . '</label> ';
				submit_button( __( 'Save', 'agend-old-membership-orders' ), 'small', '', false );
				echo '</form>';
			} else {
				echo esc_html( $owner ? $owner->display_name : '-' ) . '<br />' . esc_html( (string) $item['note'] );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/** Shows the people who can own an item. */
	private static function people( int $chosen ): void {
		wp_dropdown_users(
			array(
				'name'       => 'owner',
				'selected'   => $chosen,
				'capability' => 'manage_woocommerce',
				'id'         => 'agend-owner-' . wp_unique_id(),
			)
		);
	}

	/** Opens a form. */
	private static function form( string $task ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="agend_old_membership_orders" /><input type="hidden" name="task" value="' . esc_attr( $task ) . '" />';
		wp_nonce_field( 'agend_old_membership_orders', '_wpnonce', false );
	}
}
