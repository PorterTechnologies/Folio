<?php
/**
 * Boots a fresh WordPress (SQLite) from tests/php/setup-wp.sh, installs it, and activates Folio.
 * Folio · Copyright (C) 2026 Porter Tech LLC · SPDX-License-Identifier: AGPL-3.0-or-later
 */

$wp_dir = getenv( 'FOLIO_WP_DIR' ) ?: dirname( __DIR__, 2 ) . '/.wp-test';
if ( ! is_file( $wp_dir . '/wp-config.php' ) ) {
	fwrite( STDERR, "No test WordPress at {$wp_dir}. Run tests/php/setup-wp.sh first.\n" );
	exit( 1 );
}

// Fresh database every run.
foreach ( glob( $wp_dir . '/wp-content/database/folio.sqlite*' ) ?: array() as $f ) {
	unlink( $f );
}

$_SERVER['HTTP_HOST']   = 'example.test';
$_SERVER['SERVER_NAME'] = 'example.test';
$_SERVER['REQUEST_URI'] = '/';
define( 'WP_INSTALLING', true );

require $wp_dir . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

// Fresh database every run on MySQL too: drop whatever an earlier run left.
global $wpdb;
foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ) as $table ) {
	$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
}
wp_cache_flush();

add_filter( 'pre_wp_mail', '__return_true' ); // No mail server in tests.
ob_start();
wp_install( 'Folio test', 'admin', 'admin@example.test', false, '', 'not-a-real-password' );
ob_end_clean();

$result = activate_plugin( 'folio/folio.php' );
if ( is_wp_error( $result ) ) {
	fwrite( STDERR, 'Could not activate Folio: ' . $result->get_error_message() . "\n" );
	exit( 1 );
}

// Routes register on rest_api_init; make sure the server exists for rest_do_request().
rest_get_server();

require __DIR__ . '/FakeOpenLibrary.php';
require __DIR__ . '/FolioTestCase.php';
