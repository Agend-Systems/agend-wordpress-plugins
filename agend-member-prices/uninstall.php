<?php
/**
 * Removes this plugin's settings. The note on past order lines stays, because it explains what was charged.
 *
 * @package Agend_Member_Prices
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

foreach ( array( 'settings', 'history', 'comparison' ) as $agend_member_prices_name ) {
	delete_option( 'agend_member_prices_' . $agend_member_prices_name );
}
delete_metadata( 'user', 0, '_agend_member_prices_standing', '', true );
