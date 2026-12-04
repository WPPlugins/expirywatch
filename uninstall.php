<?php
/**
 * Runs when the plugin is deleted. Removes data only if
 * "Delete all ExpiryWatch data" is ticked in Settings (off by default).
 *
 * @package ExpiryWatch
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

wp_clear_scheduled_hook( 'expirywatch_tick' );

$expirywatch_settings = get_option( 'expirywatch_settings', array() );
if ( ! is_array( $expirywatch_settings ) || empty( $expirywatch_settings['delete_data_on_uninstall'] ) ) {
	return; // Keep the register: deleting and reinstalling should not lose it.
}

global $wpdb;
foreach ( array( 'items', 'reminders', 'events', 'results', 'notifications' ) as $expirywatch_table ) {
	$expirywatch_table_name = esc_sql( $wpdb->prefix . 'expirywatch_' . $expirywatch_table ); // Fixed list above; escaped anyway.
	$wpdb->query( "DROP TABLE IF EXISTS `{$expirywatch_table_name}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
}
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'expirywatch\\_%' OR option_name LIKE '\\_transient\\_expirywatch\\_%' OR option_name LIKE '\\_transient\\_timeout\\_expirywatch\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
