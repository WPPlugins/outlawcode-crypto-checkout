<?php
/**
 * Uninstall handler for Outlawcode Crypto Checkout.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$cpay_uc_opts = get_option( 'cpay_uc_settings', array() );

if ( is_array( $cpay_uc_opts ) && isset( $cpay_uc_opts['delete_on_uninstall'] ) && 'yes' === $cpay_uc_opts['delete_on_uninstall'] ) {
	delete_option( 'cpay_uc_settings' );
	delete_option( 'cpay_uc_webhook_logs' );
	delete_option( 'cpay_uc_connection_status' );
}

$cpay_uc_ts = wp_next_scheduled( 'cpay_uc_daily_role_cleanup' );
if ( $cpay_uc_ts ) {
	wp_unschedule_event( $cpay_uc_ts, 'cpay_uc_daily_role_cleanup' );
}
