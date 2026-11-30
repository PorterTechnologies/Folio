<?php
/**
 * Book cache. A book row is created the first time any reader shelves or opens it,
 * from Open Library's data (never from what a browser sends), and shared by everyone.
 *
 * @package Folio
 */

defined( 'ABSPATH' ) || exit;

final class Folio_Books {

	public static function get_by_work( string $work_id ): ?array {
		global $wpdb;
		$table = Folio_Schema::books_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE ol_work = %s", $work_id ), ARRAY_A );
		return $row ?: null;
	}

	/**
	 * The book's row, fetching it from Open Library if Folio hasn't seen it yet.
	 *
	 * @return array|WP_Error
	 */
	public static function ensure( string $work_id ) {
		if ( ! Folio_Open_Library::is_work_id( $work_id ) ) {
			return new WP_Error( 'folio_bad_work', 'Not an Open Library work id.', array( 'status' => 400 ) );
		}
		$row = self::get_by_work( $work_id );
		if ( $row ) {
			return $row;
		}
		$work = Folio_Open_Library::work( $work_id );
		if ( is_wp_error( $work ) ) {
			return $work;
		}

		global $wpdb;
		$wpdb->insert(
			Folio_Schema::books_table(),
			array(
				'ol_work'    => $work['work'],
				'title'      => $work['title'],
				'authors'    => mb_substr( implode( ', ', $work['authors'] ), 0, 500 ),
				'first_year' => $work['year'],
				'cover_id'   => $work['cover'],
				'fetched_at' => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%d', '%d', '%s' )
		);
		// A concurrent request may have inserted the same work; either way, read it back.
		$row = self::get_by_work( $work_id );
		return $row ?: new WP_Error( 'folio_db', 'Could not save the book.', array( 'status' => 500 ) );
	}

	/** Public shape of a book row. */
	public static function to_api( array $row ): array {
		return array(
			'work'    => $row['ol_work'],
			'title'   => $row['title'],
			'authors' => '' === $row['authors'] ? array() : array_map( 'trim', explode( ',', $row['authors'] ) ),
			'year'    => null === $row['first_year'] ? null : (int) $row['first_year'],
			'cover'   => empty( $row['cover_id'] ) ? null : (int) $row['cover_id'],
		);
	}
}
