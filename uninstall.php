<?php
/**
 * Remove all TBLID data when the plugin is deleted.
 *
 * @package tblid
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;
// phpcs:disable WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}tblid_sessions2" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}tblid_sessions" );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( 'tblid_cred_' ) . '%' ) );
// phpcs:enable

foreach ( array( 'tblid_settings', 'tblid_version', 'tblid_db_version', 'tblid_sessions_db_version', 'tblid_public_key', 'tblid_private_key' ) as $tblid_option ) {
	delete_option( $tblid_option );
}
wp_clear_scheduled_hook( 'tblid_cleanup' );
