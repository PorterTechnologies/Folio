<?php
/**
 * Answers Folio's Open Library requests from a fixed catalog, so tests never touch the network.
 */
final class FakeOpenLibrary {

	public const BOOKS = array(
		'OL45804W'  => array( 'title' => 'Fantastic Mr Fox', 'author_name' => array( 'Roald Dahl' ), 'first_publish_year' => 1970, 'cover_i' => 6498519, 'edition_count' => 89 ),
		'OL893415W' => array( 'title' => 'Dune', 'author_name' => array( 'Frank Herbert' ), 'first_publish_year' => 1965, 'cover_i' => 11481354, 'edition_count' => 120 ),
		'OL27448W'  => array( 'title' => 'The Lord of the Rings', 'author_name' => array( 'J.R.R. Tolkien' ), 'first_publish_year' => 1954, 'cover_i' => 14625765, 'edition_count' => 300 ),
		'OL1W'      => array( 'title' => '<script>alert(1)</script>Evil Title', 'author_name' => array( '<b>Bad</b> Author' ), 'first_publish_year' => 2001 ),
	);

	/** @var string[] URLs requested, newest last. */
	public static array $requests = array();
	public static bool $down     = false;

	public static function install(): void {
		self::$requests = array();
		self::$down     = false;
		add_filter( 'pre_http_request', array( __CLASS__, 'answer' ), 10, 3 );
	}

	public static function uninstall(): void {
		remove_filter( 'pre_http_request', array( __CLASS__, 'answer' ), 10 );
	}

	public static function answer( $pre, $args, $url ) {
		if ( 0 !== strpos( $url, 'https://openlibrary.org/' ) ) {
			return $pre;
		}
		self::$requests[] = $url;
		if ( self::$down ) {
			return new WP_Error( 'http_request_failed', 'down' );
		}
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
		$query = (string) ( $q['q'] ?? '' );
		$docs  = array();
		foreach ( self::BOOKS as $id => $book ) {
			$doc = array( 'key' => '/works/' . $id ) + $book;
			if ( 'key:/works/' . $id === $query || ( 0 !== strpos( $query, 'key:' ) && false !== stripos( $book['title'], $query ) ) ) {
				$docs[] = $doc;
			}
		}
		// Junk Open Library sometimes returns: editions instead of works, missing titles.
		if ( 'junk' === $query ) {
			$docs = array( array( 'key' => '/books/OL1M', 'title' => 'An edition' ), array( 'key' => '/works/OL2W' ) );
		}
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( array( 'numFound' => count( $docs ), 'docs' => $docs ) ),
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
