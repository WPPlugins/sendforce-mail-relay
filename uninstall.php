<?php
/**
 * Uninstall SendForce Mail Relay.
 *
 * Fired when the plugin is uninstalled. Removes all plugin data.
 *
 * @package SendForce
 */

// If uninstall not called from WordPress, exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// Drop custom tables (new and legacy names).
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sendforce_logs" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sendforce_queue" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sendforce_routes" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}smtpflow_logs" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}smtpflow_queue" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

// Delete options (new and legacy names).
delete_option( 'sendforce_settings' );
delete_option( 'sendforce_connections' );
delete_option( 'sendforce_db_version' );
delete_option( 'sendforce_alerts' );
delete_option( 'smtpflow_settings' );
delete_option( 'smtpflow_connections' );
delete_option( 'smtpflow_db_version' );
delete_option( 'smtpflow_alerts' );
delete_option( 'sendforce_conflict_dismissed' ); // Legacy — now uses transients.
delete_option( 'sendforce_enc_key' );           // Credential encryption secret.
delete_option( 'sendforce_enc_key_migrated' );
delete_option( 'sendforce_routing_enabled' );   // Smart Routing master switch.

// Delete transients.
delete_transient( 'sendforce_broken_credentials' );

// Delete per-user meta (welcome-notice + conflict-notice dismissals).
delete_metadata( 'user', 0, 'sendforce_welcome_seen_version', '', true );
delete_metadata( 'user', 0, 'sendforce_conflict_dismissed', '', true );

// Delete per-plugin conflict dismiss transients.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_smm_conflict_dismissed_%' OR option_name LIKE '_transient_timeout_smm_conflict_dismissed_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

// Clear scheduled events (new and legacy names).
wp_clear_scheduled_hook( 'sendforce_process_queue' );
wp_clear_scheduled_hook( 'sendforce_cleanup_logs' );
wp_clear_scheduled_hook( 'sendforce_send_daily_summary' );
wp_clear_scheduled_hook( 'smtpflow_process_queue' );
wp_clear_scheduled_hook( 'smtpflow_cleanup_logs' );
wp_clear_scheduled_hook( 'smtpflow_send_daily_summary' );
