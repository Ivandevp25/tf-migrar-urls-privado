<?php
/**
 * Removes the plugin's backups, history and settings.
 * Download any backup you want to keep before deleting the plugin.
 *
 * @package TF_Migrar_URLs
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}tfmu_backup" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'tfmu\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
