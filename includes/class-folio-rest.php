<?php
/**
 * REST API at /wp-json/folio/v1/.
 *
 * Signed-in routes use WordPress's cookie login. The Folio page gets its X-WP-Nonce from
 * WordPress's built-in admin-ajax "rest-nonce" action, which only answers signed-in users.
 *
 *   GET    /me                      who am I, handle, public flag, shelf counts
 *   POST   /me                      set handle / public
 *   GET    /search?q=&page=         Open Library search (signed in)
 *   GET    /shelf?shelf=            my entries
 *   GET    /shelf/{work}            my entry for one book
 *   POST   /shelf/{work}            add or update (shelf, rating, review, spoiler, dates)
 *   DELETE /shelf/{work}            remove from my shelves
 *   GET    /books/{work}            book, rating stats, public reviews (anyone)
 *   GET    /users/{handle}          public profile and shelves (anyone, if public)
 *
 * @package Folio
 */

defined( 'ABSPATH' ) || exit;

final class Folio_Rest {

	const NS   = 'folio/v1';
	const WORK = '(?P<work>OL[1-9][0-9]{0,11}W)';

	/** Per-user limits: [requests, seconds]. Keeps a stolen session or a buggy page from hammering Open Library. */
	const LIMITS = array(
		'search' => array( 60, 600 ),
		'write'  => array( 300, 3600 ),
		'lookup' => array( 120, 3600 ),
	);

	public static function register_routes(): void {
		$auth = array( __CLASS__, 'require_reader' );
		$open = '__return_true';

		register_rest_route(
			self::NS,
			'/me',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_me' ),
					'permission_callback' => $auth,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'update_me' ),
					'permission_callback' => $auth,
					'args'                => array(
						'handle' => array( 'type' => 'string' ),
						'public' => array( 'type' => 'boolean' ),
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/search',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'search' ),
				'permission_callback' => $auth,
				'args'                => array(
					'q'    => array(
						'type'      => 'string',
						'required'  => true,
						'minLength' => 2,
						'maxLength' => 200,
					),
					'page' => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
						'maximum' => 50,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/shelf',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'list_shelf' ),
				'permission_callback' => $auth,
				'args'                => array(
					'shelf' => array(
						'type' => 'string',
						'enum' => Folio_Shelf::SHELVES,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/shelf/' . self::WORK,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_entry' ),
					'permission_callback' => $auth,
				),
				array(
					'methods'             => 'POST, PUT, PATCH',
					'callback'            => array( __CLASS__, 'save_entry' ),
					'permission_callback' => $auth,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( __CLASS__, 'delete_entry' ),
					'permission_callback' => $auth,
				),
			)
		);

		register_rest_route(
			self::NS,
			'/books/' . self::WORK,
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_book' ),
				'permission_callback' => $open,
			)
		);

		register_rest_route(
			self::NS,
			'/users/(?P<handle>[A-Za-z0-9_]{3,30})',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_user' ),
				'permission_callback' => $open,
			)
		);
	}

	public static function require_reader() {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'rest_not_logged_in', 'Sign in to use your shelves.', array( 'status' => 401 ) );
		}
		return current_user_can( 'read' ) ? true : new WP_Error( 'rest_forbidden', 'This account cannot use Folio.', array( 'status' => 403 ) );
	}

	public static function get_me(): WP_REST_Response {
		$user = wp_get_current_user();
		return self::no_store(
			array_merge(
				array(
					'display_name' => $user->display_name,
					'counts'       => Folio_Shelf::counts_for_user( $user->ID ),
				),
				Folio_Profiles::get( $user->ID )
			)
		);
	}

	public static function update_me( WP_REST_Request $req ) {
		$in = array();
		foreach ( array( 'handle', 'public' ) as $k ) {
			if ( $req->has_param( $k ) ) {
				$in[ $k ] = $req->get_param( $k );
			}
		}
		$res = Folio_Profiles::update( get_current_user_id(), $in );
		return is_wp_error( $res ) ? $res : self::get_me();
	}

	public static function search( WP_REST_Request $req ) {
		$limited = self::throttle( 'search' );
		if ( $limited ) {
			return $limited;
		}
		$res = Folio_Open_Library::search( (string) $req['q'], (int) $req['page'] );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		// Mark which results are already on my shelves.
		$mine = array();
		foreach ( Folio_Shelf::list_for_user( get_current_user_id() ) as $row ) {
			$mine[ $row['ol_work'] ] = $row['shelf'];
		}
		foreach ( $res['results'] as &$r ) {
			$r['my_shelf'] = $mine[ $r['work'] ] ?? null;
		}
		unset( $r );
		return self::no_store( $res );
	}

	public static function list_shelf( WP_REST_Request $req ): WP_REST_Response {
		$rows = Folio_Shelf::list_for_user( get_current_user_id(), $req['shelf'] ? (string) $req['shelf'] : null );
		return self::no_store( array( 'entries' => array_map( array( 'Folio_Shelf', 'to_api' ), $rows ) ) );
	}

	public static function get_entry( WP_REST_Request $req ) {
		$book = Folio_Books::get_by_work( (string) $req['work'] );
		$row  = $book ? Folio_Shelf::get( get_current_user_id(), (int) $book['id'] ) : null;
		if ( ! $row ) {
			return new WP_Error( 'folio_not_shelved', 'That book is not on your shelves.', array( 'status' => 404 ) );
		}
		return self::no_store( Folio_Shelf::to_api( array_merge( $book, $row ) ) );
	}

	public static function save_entry( WP_REST_Request $req ) {
		$limited = self::throttle( 'write' );
		if ( $limited ) {
			return $limited;
		}
		$book = Folio_Books::ensure( (string) $req['work'] );
		if ( is_wp_error( $book ) ) {
			return $book;
		}
		$in = array();
		$body = $req->get_json_params() ?: $req->get_body_params();
		foreach ( array( 'shelf', 'rating', 'review', 'spoiler', 'started_on', 'finished_on' ) as $k ) {
			if ( is_array( $body ) && array_key_exists( $k, $body ) ) {
				$in[ $k ] = $body[ $k ];
			}
		}
		$row = Folio_Shelf::save( get_current_user_id(), (int) $book['id'], $in );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		return self::no_store( Folio_Shelf::to_api( array_merge( $book, $row ) ) );
	}

	public static function delete_entry( WP_REST_Request $req ) {
		$book = Folio_Books::get_by_work( (string) $req['work'] );
		if ( ! $book || ! Folio_Shelf::delete( get_current_user_id(), (int) $book['id'] ) ) {
			return new WP_Error( 'folio_not_shelved', 'That book is not on your shelves.', array( 'status' => 404 ) );
		}
		return self::no_store( array( 'deleted' => true ) );
	}

	public static function get_book( WP_REST_Request $req ) {
		$work = (string) $req['work'];
		$book = Folio_Books::get_by_work( $work );
		if ( ! $book ) {
			// Anonymous visitors only see books someone has shelved, so the API can't be used as an open proxy.
			if ( ! is_user_logged_in() ) {
				return new WP_Error( 'folio_not_found', 'No one on Folio has shelved this book yet.', array( 'status' => 404 ) );
			}
			$limited = self::throttle( 'lookup' );
			if ( $limited ) {
				return $limited;
			}
			$book = Folio_Books::ensure( $work );
			if ( is_wp_error( $book ) ) {
				return $book;
			}
		}
		$out = array(
			'book'    => Folio_Books::to_api( $book ),
			'stats'   => Folio_Shelf::book_stats( (int) $book['id'] ),
			'reviews' => Folio_Shelf::public_reviews( (int) $book['id'] ),
			'mine'    => null,
		);
		if ( is_user_logged_in() ) {
			$row = Folio_Shelf::get( get_current_user_id(), (int) $book['id'] );
			if ( $row ) {
				$out['mine'] = Folio_Shelf::to_api( array_merge( $book, $row ) );
			}
		}
		return self::no_store( $out );
	}

	public static function get_user( WP_REST_Request $req ) {
		$user_id = Folio_Profiles::user_by_handle( (string) $req['handle'] );
		$self    = $user_id && get_current_user_id() === $user_id;
		// Private and missing profiles answer the same way, so handles can't be probed.
		if ( ! $user_id || ( ! $self && ! Folio_Profiles::public_handle( $user_id ) ) ) {
			return new WP_Error( 'folio_no_profile', 'No public profile with that handle.', array( 'status' => 404 ) );
		}
		$profile = Folio_Profiles::get( $user_id );
		$entries = array();
		foreach ( Folio_Shelf::list_for_user( $user_id ) as $row ) {
			$entries[] = Folio_Shelf::to_api( $row, false ); // Reading dates stay private.
		}
		return self::no_store(
			array(
				'handle'  => $profile['handle'],
				'public'  => $profile['public'],
				'counts'  => Folio_Shelf::counts_for_user( $user_id ),
				'entries' => $entries,
			)
		);
	}

	/** Returns a 429 WP_Error when the current user is over the limit for $bucket, otherwise null. */
	public static function throttle( string $bucket ): ?WP_Error {
		[ $max, $window ] = self::LIMITS[ $bucket ];
		$max  = (int) apply_filters( 'folio_rate_limit', $max, $bucket );
		$key  = 'folio_rl_' . $bucket . '_' . get_current_user_id();
		$hits = get_transient( $key );
		if ( ! is_array( $hits ) || $hits['until'] < time() ) {
			$hits = array(
				'n'     => 0,
				'until' => time() + $window,
			);
		}
		if ( $hits['n'] >= $max ) {
			return new WP_Error( 'folio_slow_down', 'Too many requests. Wait a few minutes and try again.', array( 'status' => 429 ) );
		}
		++$hits['n'];
		set_transient( $key, $hits, $hits['until'] - time() );
		return null;
	}

	private static function no_store( array $data ): WP_REST_Response {
		$res = new WP_REST_Response( $data );
		$res->header( 'Cache-Control', 'no-store, private' );
		return $res;
	}
}
