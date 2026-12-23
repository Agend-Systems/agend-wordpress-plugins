<?php
/**
 * Removes the settings. The items stay, because they are finance records.
 *
 * @package Agend_Old_Membership_Orders
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'agend_old_membership_orders' );
delete_option( 'agend_old_membership_orders_progress' );
wp_unschedule_hook( 'agend_old_membership_orders_next' );
wp_unschedule_hook( 'agend_old_membership_orders_sweep' );
