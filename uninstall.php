<?php
/**
 * Removes List & Sync's tables, settings and the stored Whatnot token. Stock in your shops is untouched.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;
foreach ( array( 'links', 'refs', 'log', 'sales' ) as $lavacards_ls_table ) {
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'lavacards_ls_' . $lavacards_ls_table ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
}
foreach ( array( 'lavacards_ls_settings', 'lavacards_ls_state', 'lavacards_ls_errors', 'lavacards_ls_on', 'lavacards_ls_checked', 'lavacards_ls_whatnot_key', 'lavacards_ls_tick', 'lavacards_ls_last_run', 'lavacards_ls_running', 'lavacards_ls_db', 'lavacards_ls_every' ) as $lavacards_ls_option ) {
	delete_option( $lavacards_ls_option );
}
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'lavacards_ls_q_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_lavacards_ls_cat_' ) . '%', $wpdb->esc_like( '_transient_timeout_lavacards_ls_cat_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'lavacards_ls_run' );
	as_unschedule_all_actions( 'lavacards_ls_run_now' );
}
