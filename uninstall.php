<?php
/**
 * Deleting the plugin from wp-admin removes Folio's tables, settings, profile fields and role.
 * Deactivating does not touch any data.
 *
 * @package Folio
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}folio_shelf" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}folio_books" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
delete_option( 'folio_db_version' );
delete_metadata( 'user', 0, 'folio_handle', '', true );
delete_metadata( 'user', 0, 'folio_public', '', true );
remove_role( 'folio_reader' );
