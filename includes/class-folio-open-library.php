<?php
/**
 * Open Library client. Book search and work lookups go through the server, so readers'
 * browsers never talk to Open Library directly (only cover images do). Results are cached.
 *
 * @package Folio
 */

defined( 'ABSPATH' ) || exit;

final class Folio_Open_Library {

	const BASE      = 'https://openlibrary.org';
	const FIELDS    = 'key,title,author_name,first_publish_year,cover_i,edition_count';
	const PAGE_SIZE = 20;

	/** Open Library work ids look like OL45804W. */
	public static function is_work_id( string $id ): bool {
		return (bool) preg_match( '/^OL[1-9][0-9]{0,11}W$/', $id );
	}

	/**
	 * Search works.
	 *
	 * @return array{total:int,results:array<int,array>}|WP_Error
	 */
	public static function search( string $query, int $page = 1 ) {
		$query = trim( preg_replace( '/\s+/', ' ', $query ) );
		$page  = max( 1, min( 50, $page ) );
		$key   = 'folio_s_' . md5( strtolower( $query ) . '|' . $page );

		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$data = self::get_json(
			'/search.json?' . http_build_query(
				array(
					'q'      => $query,
					'fields' => self::FIELDS,
					'limit'  => self::PAGE_SIZE,
					'page'   => $page,
				)
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$results = array();
		foreach ( (array) ( $data['docs'] ?? array() ) as $doc ) {
			$work = self::normalize_doc( (array) $doc );
			if ( $work ) {
				$results[] = $work;
			}
		}
		$out = array(
			'total'   => (int) ( $data['numFound'] ?? count( $results ) ),
			'results' => $results,
		);
		set_transient( $key, $out, HOUR_IN_SECONDS );
		return $out;
	}

	/**
	 * Look up one work by id, using the search index so title and author names come back in one request.
	 *
	 * @return array|WP_Error Normalized work, or WP_Error (folio_not_found when Open Library has no such work).
	 */
	public static function work( string $work_id ) {
		if ( ! self::is_work_id( $work_id ) ) {
			return new WP_Error( 'folio_bad_work', 'Not an Open Library work id.', array( 'status' => 400 ) );
		}
		$data = self::get_json(
			'/search.json?' . http_build_query(
				array(
					'q'      => 'key:/works/' . $work_id,
					'fields' => self::FIELDS,
					'limit'  => 1,
				)
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		foreach ( (array) ( $data['docs'] ?? array() ) as $doc ) {
			$work = self::normalize_doc( (array) $doc );
			if ( $work && $work['work'] === $work_id ) {
				return $work;
			}
		}
		return new WP_Error( 'folio_not_found', 'Open Library has no such book.', array( 'status' => 404 ) );
	}

	/** Map an Open Library search doc to Folio's shape, or null if it isn't a usable work. */
	public static function normalize_doc( array $doc ): ?array {
		$key = (string) ( $doc['key'] ?? '' );
		if ( ! preg_match( '#^/works/(OL[1-9][0-9]{0,11}W)$#', $key, $m ) ) {
			return null;
		}
		$title = trim( wp_strip_all_tags( (string) ( $doc['title'] ?? '' ) ) );
		if ( '' === $title ) {
			return null;
		}
		$authors = array();
		foreach ( array_slice( (array) ( $doc['author_name'] ?? array() ), 0, 5 ) as $a ) {
			$a = trim( wp_strip_all_tags( (string) $a ) );
			if ( '' !== $a ) {
				$authors[] = mb_substr( $a, 0, 100 );
			}
		}
		$year  = isset( $doc['first_publish_year'] ) ? (int) $doc['first_publish_year'] : null;
		$cover = isset( $doc['cover_i'] ) ? (int) $doc['cover_i'] : null;
		return array(
			'work'     => $m[1],
			'title'    => mb_substr( $title, 0, 500 ),
			'authors'  => $authors,
			'year'     => ( $year && $year > 0 && $year < 3000 ) ? $year : null,
			'cover'    => ( $cover && $cover > 0 ) ? $cover : null,
			'editions' => (int) ( $doc['edition_count'] ?? 0 ),
		);
	}

	/** @return array|WP_Error */
	private static function get_json( string $path ) {
		$res = wp_remote_get(
			self::BASE . $path,
			array(
				'timeout'    => 8,
				'user-agent' => 'Folio/' . FOLIO_VERSION . ' (+' . home_url( '/vibecoded/Folio/' ) . ')',
				'headers'    => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'folio_upstream', 'Open Library did not answer. Try again in a minute.', array( 'status' => 502 ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			return new WP_Error( 'folio_upstream', 'Open Library answered with an error. Try again in a minute.', array( 'status' => 502 ) );
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'folio_upstream', 'Open Library sent something unreadable.', array( 'status' => 502 ) );
		}
		return $data;
	}
}
