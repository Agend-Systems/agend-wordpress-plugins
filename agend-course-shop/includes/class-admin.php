<?php
/**
 * Shows an administrator whether course sales are working.
 *
 * @package Agend_Course_Shop
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The status page. */
final class Agend_Course_Shop_Admin {
	/** Registers the page and its actions. */
	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_agend_course_shop_run', array( __CLASS__, 'run' ) );
	}

	/** Adds the page. */
	public static function menu(): void {
		add_options_page( 'Agend Course Shop', 'Agend Course Shop', 'manage_options', 'agend-course-shop', array( __CLASS__, 'render' ) );
	}

	/** Collects products and sends waiting orders now. */
	public static function run(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'agend-course-shop' ) );
		}
		check_admin_referer( 'agend_course_shop_run' );
		Agend_Course_Shop_Offers::refresh();
		Agend_Course_Shop_Orders::sweep();
		Agend_Course_Shop_Orders::drain();
		wp_safe_redirect( admin_url( 'options-general.php?page=agend-course-shop' ) );
		exit;
	}

	/** Renders the status without customer details. */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$stored = Agend_Course_Shop_Offers::stored();
		$jobs   = Agend_Course_Shop_Orders::jobs();
		echo '<div class="wrap"><h1>' . esc_html__( 'Agend Course Shop', 'agend-course-shop' ) . '</h1><p>';
		echo esc_html( Agend_Course_Shop_Offers::selling() ? __( 'Courses are on sale.', 'agend-course-shop' ) : __( 'Courses are not on sale.', 'agend-course-shop' ) ) . ' ';
		/* translators: 1: number of products, 2: date. */
		echo esc_html( sprintf( __( '%1$d course products, last collected %2$s.', 'agend-course-shop' ), count( $stored['offers'] ), $stored['collected_at'] ? wp_date( 'c', (int) $stored['collected_at'] ) : __( 'never', 'agend-course-shop' ) ) );
		echo '</p>';
		if ( '' !== $stored['error'] ) {
			/* translators: %s: error code. */
			echo '<div class="notice notice-error inline"><p>' . esc_html( sprintf( __( 'The last collection failed: %s.', 'agend-course-shop' ), $stored['error'] ) ) . '</p></div>';
		}
		/* translators: %d: number of orders. */
		echo '<p>' . esc_html( sprintf( __( 'Orders waiting to be sent: %d.', 'agend-course-shop' ), count( $jobs ) ) ) . '</p>';
		foreach ( $jobs as $option => $job ) {
			if ( '' !== (string) $job['error'] ) {
				/* translators: 1: order id, 2: error code, 3: attempts. */
				echo '<p>' . esc_html( sprintf( __( 'Order %1$s: %2$s after %3$d attempts.', 'agend-course-shop' ), substr( $option, strlen( Agend_Course_Shop_Orders::JOB ) ), $job['error'], (int) $job['attempts'] ) ) . '</p>';
			}
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="agend_course_shop_run" />';
		wp_nonce_field( 'agend_course_shop_run' );
		submit_button( __( 'Collect products and send orders now', 'agend-course-shop' ) );
		echo '</form></div>';
	}
}
