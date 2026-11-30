<?php
/**
 * Installs the browser-test site: fresh SQLite database, pretty permalinks, Folio active,
 * a fake Open Library, and the test readers. Run with FOLIO_DB_FILE and FOLIO_SITE_URL set.
 *
 *   php tests/e2e/install.php <wp-dir> <reader:password> [<reader:password> ...]
 *
 * Folio · Copyright (C) 2026 Porter Tech LLC · SPDX-License-Identifier: AGPL-3.0-or-later
 */

[ , $wp_dir ] = $argv + array( 1 => '' );
$readers      = array_slice( $argv, 2 );
foreach ( glob( $wp_dir . '/wp-content/database/' . getenv( 'FOLIO_DB_FILE' ) . '*' ) ?: array() as $f ) {
	unlink( $f );
}
$mu = $wp_dir . '/wp-content/mu-plugins';
if ( ! is_dir( $mu ) ) {
	mkdir( $mu );
}
copy( __DIR__ . '/fake-open-library.php', $mu . '/folio-fake-open-library.php' );

$host                   = parse_url( getenv( 'FOLIO_SITE_URL' ), PHP_URL_HOST );
$_SERVER['HTTP_HOST']   = $host;
$_SERVER['SERVER_NAME'] = $host;
$_SERVER['REQUEST_URI'] = '/';
define( 'WP_INSTALLING', true );
require $wp_dir . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

add_filter( 'pre_wp_mail', '__return_true' );
ob_start();
wp_install( 'Folio browser test', 'admin', 'admin@example.test', false, '', wp_generate_password() );
ob_end_clean();
update_option( 'permalink_structure', '/%postname%/' );
$r = activate_plugin( 'folio/folio.php' );
if ( is_wp_error( $r ) ) {
	fwrite( STDERR, $r->get_error_message() . "\n" );
	exit( 1 );
}
foreach ( $readers as $spec ) {
	[ $login, $pass ] = explode( ':', $spec, 2 );
	$id = wp_insert_user( array( 'user_login' => $login, 'user_pass' => $pass, 'user_email' => $login . '@example.test', 'role' => 'folio_reader', 'display_name' => ucfirst( $login ) ) );
	if ( is_wp_error( $id ) ) {
		fwrite( STDERR, $id->get_error_message() . "\n" );
		exit( 1 );
	}
}
echo "installed\n";
