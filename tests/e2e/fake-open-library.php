<?php
/**
 * Plugin Name: Folio test: fake Open Library
 * Description: Browser tests only. Answers Open Library requests from a tiny catalog. Never deploy.
 */
add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) {
		if ( 0 !== strpos( $url, 'https://openlibrary.org/' ) ) {
			return $pre;
		}
		$books = array(
			'OL893415W'  => array( 'title' => 'Dune', 'author_name' => array( 'Frank Herbert' ), 'first_publish_year' => 1965, 'cover_i' => 11481354, 'edition_count' => 120 ),
			'OL893416W'  => array( 'title' => 'Dune Messiah', 'author_name' => array( 'Frank Herbert' ), 'first_publish_year' => 1969, 'edition_count' => 60 ),
			'OL27448W'   => array( 'title' => 'The Lord of the Rings', 'author_name' => array( 'J.R.R. Tolkien' ), 'first_publish_year' => 1954, 'cover_i' => 14625765, 'edition_count' => 300 ),
			'OL5555W'    => array( 'title' => '<img src=x onerror=alert(1)> Tricky "Title"', 'author_name' => array( 'Q & A' ), 'first_publish_year' => 2020 ),
		);
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
		$query = (string) ( $q['q'] ?? '' );
		$docs  = array();
		foreach ( $books as $id => $b ) {
			if ( 'key:/works/' . $id === $query || ( 0 !== strpos( $query, 'key:' ) && ( false !== stripos( $b['title'], $query ) || 'tricky' === strtolower( $query ) && 'OL5555W' === $id ) ) ) {
				$docs[] = array( 'key' => '/works/' . $id ) + $b;
			}
		}
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( array( 'numFound' => count( $docs ), 'docs' => $docs ) ),
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);
