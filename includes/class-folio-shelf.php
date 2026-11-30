<?php
/**
 * Shelf entries: one per reader per book.
 *
 * Ratings are stored as half-stars, 1 to 10 (1 = half a star, 10 = five stars); null means unrated.
 *
 * @package Folio
 */

defined( 'ABSPATH' ) || exit;

final class Folio_Shelf {

	const SHELVES       = array( 'want', 'reading', 'read', 'dnf' );
	const REVIEW_MAX    = 2000;
	const PUBLIC_LIMIT  = 50;

	/**
	 * Validate and normalize an entry from request params. Missing keys keep $current's values.
	 *
	 * @return array|WP_Error
	 */
	public static function validate( array $in, ?array $current = null ) {
		$cur = $current ?? array(
			'shelf'       => null,
			'rating'      => null,
			'review'      => null,
			'spoiler'     => 0,
			'started_on'  => null,
			'finished_on' => null,
		);
		$out = array();

		$shelf = array_key_exists( 'shelf', $in ) ? $in['shelf'] : $cur['shelf'];
		if ( ! is_string( $shelf ) || ! in_array( $shelf, self::SHELVES, true ) ) {
			return self::invalid( 'shelf', 'Pick a shelf: want, reading, read or dnf.' );
		}
		$out['shelf'] = $shelf;

		$rating = array_key_exists( 'rating', $in ) ? $in['rating'] : $cur['rating'];
		if ( null === $rating || '' === $rating || 0 === $rating || '0' === $rating ) {
			$out['rating'] = null;
		} elseif ( is_numeric( $rating ) && (string) (int) $rating === (string) $rating && (int) $rating >= 1 && (int) $rating <= 10 ) {
			$out['rating'] = (int) $rating;
		} else {
			return self::invalid( 'rating', 'Rating is in half stars, 1 to 10, or empty.' );
		}

		$review = array_key_exists( 'review', $in ) ? $in['review'] : $cur['review'];
		if ( null === $review ) {
			$out['review'] = null;
		} elseif ( ! is_string( $review ) ) {
			return self::invalid( 'review', 'Review must be text.' );
		} else {
			$review = trim( sanitize_textarea_field( $review ) );
			if ( mb_strlen( $review ) > self::REVIEW_MAX ) {
				return self::invalid( 'review', 'Reviews are limited to ' . self::REVIEW_MAX . ' characters.' );
			}
			$out['review'] = '' === $review ? null : $review;
		}

		$spoiler        = array_key_exists( 'spoiler', $in ) ? $in['spoiler'] : $cur['spoiler'];
		$out['spoiler'] = rest_sanitize_boolean( $spoiler ) ? 1 : 0;

		foreach ( array( 'started_on', 'finished_on' ) as $field ) {
			$v = array_key_exists( $field, $in ) ? $in[ $field ] : $cur[ $field ];
			if ( null === $v || '' === $v ) {
				$out[ $field ] = null;
				continue;
			}
			$d = is_string( $v ) ? DateTimeImmutable::createFromFormat( '!Y-m-d', $v ) : false;
			if ( ! $d || $d->format( 'Y-m-d' ) !== $v || (int) $d->format( 'Y' ) < 1900 ) {
				return self::invalid( $field, 'Dates look like 2026-11-30.' );
			}
			$out[ $field ] = $v;
		}
		if ( $out['started_on'] && $out['finished_on'] && $out['finished_on'] < $out['started_on'] ) {
			return self::invalid( 'finished_on', 'The finish date is before the start date.' );
		}
		return $out;
	}

	public static function get( int $user_id, int $book_id ): ?array {
		global $wpdb;
		$t   = Folio_Schema::shelf_table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE user_id = %d AND book_id = %d", $user_id, $book_id ), ARRAY_A );
		return $row ?: null;
	}

	/** @return array|WP_Error The saved row. */
	public static function save( int $user_id, int $book_id, array $in ) {
		global $wpdb;
		$current = self::get( $user_id, $book_id );
		$data    = self::validate( $in, $current );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$now     = current_time( 'mysql', true );
		$formats = array( '%s', '%d', '%s', '%d', '%s', '%s', '%s' );
		$data['updated_at'] = $now;

		if ( $current ) {
			$ok = $wpdb->update( Folio_Schema::shelf_table(), $data, array( 'id' => (int) $current['id'] ), $formats, array( '%d' ) );
		} else {
			$data['user_id']    = $user_id;
			$data['book_id']    = $book_id;
			$data['created_at'] = $now;
			$ok                 = $wpdb->insert( Folio_Schema::shelf_table(), $data, array_merge( $formats, array( '%d', '%d', '%s' ) ) );
		}
		if ( false === $ok ) {
			return new WP_Error( 'folio_db', 'Could not save your shelf.', array( 'status' => 500 ) );
		}
		return self::get( $user_id, $book_id );
	}

	public static function delete( int $user_id, int $book_id ): bool {
		global $wpdb;
		return (bool) $wpdb->delete( Folio_Schema::shelf_table(), array( 'user_id' => $user_id, 'book_id' => $book_id ), array( '%d', '%d' ) );
	}

	/** Remove everything a deleted WordPress user had shelved. */
	public static function delete_for_user( $user_id ): void {
		global $wpdb;
		$wpdb->delete( Folio_Schema::shelf_table(), array( 'user_id' => (int) $user_id ), array( '%d' ) );
	}

	/** A reader's entries joined with their books, newest first. */
	public static function list_for_user( int $user_id, ?string $shelf = null ): array {
		global $wpdb;
		$s     = Folio_Schema::shelf_table();
		$b     = Folio_Schema::books_table();
		$sql   = "SELECT e.*, b.ol_work, b.title, b.authors, b.first_year, b.cover_id FROM {$s} e JOIN {$b} b ON b.id = e.book_id WHERE e.user_id = %d";
		$args  = array( $user_id );
		if ( $shelf ) {
			$sql   .= ' AND e.shelf = %s';
			$args[] = $shelf;
		}
		$sql .= ' ORDER BY e.updated_at DESC, e.id DESC';
		return $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public static function counts_for_user( int $user_id ): array {
		global $wpdb;
		$t    = Folio_Schema::shelf_table();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT shelf, COUNT(*) AS n FROM {$t} WHERE user_id = %d GROUP BY shelf", $user_id ), ARRAY_A );
		$out  = array_fill_keys( self::SHELVES, 0 );
		foreach ( (array) $rows as $r ) {
			if ( isset( $out[ $r['shelf'] ] ) ) {
				$out[ $r['shelf'] ] = (int) $r['n'];
			}
		}
		return $out;
	}

	/** Rating count and average (in stars) across every reader, public or not; no names attached. */
	public static function book_stats( int $book_id ): array {
		global $wpdb;
		$t   = Folio_Schema::shelf_table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(rating) AS n, AVG(rating) AS avg FROM {$t} WHERE book_id = %d AND rating IS NOT NULL", $book_id ), ARRAY_A );
		$n   = (int) ( $row['n'] ?? 0 );
		return array(
			'ratings' => $n,
			'average' => $n ? round( ( (float) $row['avg'] ) / 2, 2 ) : null,
			'readers' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE book_id = %d", $book_id ) ),
		);
	}

	/** Reviews on a book from readers whose profile is public. */
	public static function public_reviews( int $book_id ): array {
		global $wpdb;
		$t    = Folio_Schema::shelf_table();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, shelf, rating, review, spoiler, updated_at FROM {$t} WHERE book_id = %d AND review IS NOT NULL ORDER BY updated_at DESC LIMIT %d",
				$book_id,
				self::PUBLIC_LIMIT * 4
			),
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $r ) {
			$handle = Folio_Profiles::public_handle( (int) $r['user_id'] );
			if ( ! $handle ) {
				continue;
			}
			$out[] = array(
				'handle'  => $handle,
				'shelf'   => $r['shelf'],
				'rating'  => null === $r['rating'] ? null : (int) $r['rating'],
				'review'  => $r['review'],
				'spoiler' => (bool) $r['spoiler'],
				'updated' => mysql_to_rfc3339( $r['updated_at'] ),
			);
			if ( count( $out ) >= self::PUBLIC_LIMIT ) {
				break;
			}
		}
		return $out;
	}

	/** API shape of an entry row (joined with its book). */
	public static function to_api( array $row, bool $with_dates = true ): array {
		$entry = array(
			'book'    => Folio_Books::to_api( $row ),
			'shelf'   => $row['shelf'],
			'rating'  => null === $row['rating'] ? null : (int) $row['rating'],
			'review'  => $row['review'],
			'spoiler' => (bool) $row['spoiler'],
			'updated' => mysql_to_rfc3339( $row['updated_at'] ),
		);
		if ( $with_dates ) {
			$entry['started_on']  = $row['started_on'];
			$entry['finished_on'] = $row['finished_on'];
			$entry['added']       = mysql_to_rfc3339( $row['created_at'] );
		}
		return $entry;
	}

	private static function invalid( string $param, string $message ): WP_Error {
		return new WP_Error( 'rest_invalid_param', $message, array( 'status' => 400, 'params' => array( $param => $message ) ) );
	}
}
