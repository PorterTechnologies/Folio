<?php
/**
 * Router for PHP's built-in server: /vibecoded/Folio/ serves the built static page
 * (like WordPress.com serves the deployed folder), everything else goes to WordPress.
 */
$uri  = rawurldecode( (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) );
$site = getenv( 'FOLIO_STATIC_DIR' );

if ( 0 === strpos( $uri, '/vibecoded/Folio' ) ) {
	if ( '/vibecoded/Folio' === $uri ) {
		header( 'Location: /vibecoded/Folio/', true, 301 );
		return true;
	}
	$rel  = substr( $uri, strlen( '/vibecoded/Folio/' ) );
	$rel  = '' === $rel ? 'index.html' : $rel;
	$path = realpath( $site . '/' . $rel );
	if ( ! $path || 0 !== strpos( $path, realpath( $site ) ) || ! is_file( $path ) ) {
		http_response_code( 404 );
		return true;
	}
	header( 'Content-Type: ' . ( str_ends_with( $path, '.html' ) ? 'text/html; charset=utf-8' : 'text/plain' ) );
	readfile( $path );
	return true;
}

$file = $_SERVER['DOCUMENT_ROOT'] . $uri;
if ( '/' !== $uri && file_exists( $file ) && ! is_dir( $file ) ) {
	return false; // Let the built-in server run the PHP file or send the static file.
}
if ( is_dir( $file ) && is_file( rtrim( $file, '/' ) . '/index.php' ) && '/' !== $uri ) {
	$_SERVER['SCRIPT_NAME'] = rtrim( $uri, '/' ) . '/index.php';
	require rtrim( $file, '/' ) . '/index.php';
	return true;
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
require $_SERVER['DOCUMENT_ROOT'] . '/index.php';
