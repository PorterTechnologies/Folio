<?php
/**
 * Folio's REST API against a real WordPress install (SQLite).
 * Folio · Copyright (C) 2026 Porter Tech LLC · SPDX-License-Identifier: AGPL-3.0-or-later
 */

final class RestApiTest extends FolioTestCase {

	public function test_activation_created_tables_role_and_version(): void {
		global $wpdb;
		$this->assertSame( Folio_Schema::books_table(), $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Folio_Schema::books_table() ) ) );
		$this->assertSame( Folio_Schema::shelf_table(), $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Folio_Schema::shelf_table() ) ) );
		$this->assertNotNull( get_role( 'folio_reader' ) );
		$this->assertSame( array( 'read' => true ), get_role( 'folio_reader' )->capabilities );
		$this->assertSame( FOLIO_DB_VERSION, (int) get_option( 'folio_db_version' ) );
		// Activation must not open registration or change the default role.
		$this->assertSame( '0', (string) get_option( 'users_can_register' ) );
		$this->assertSame( 'subscriber', get_option( 'default_role' ) );
	}

	public function test_signed_out_requests_to_private_routes_get_401(): void {
		foreach ( array( array( 'GET', '/me' ), array( 'GET', '/shelf' ), array( 'GET', '/search', array( 'q' => 'dune' ) ), array( 'POST', '/shelf/OL893415W' ), array( 'DELETE', '/shelf/OL893415W' ) ) as $c ) {
			[ $status ] = $this->call( $c[0], $c[1], $c[2] ?? array() );
			$this->assertSame( 401, $status, $c[0] . ' ' . $c[1] );
		}
		$this->assertSame( array(), FakeOpenLibrary::$requests );
	}

	public function test_me_starts_private_with_empty_shelves(): void {
		$this->as( $this->reader( 'ana' ) );
		[ $status, $me ] = $this->call( 'GET', '/me' );
		$this->assertSame( 200, $status );
		$this->assertNull( $me['handle'] );
		$this->assertFalse( $me['public'] );
		$this->assertSame( array( 'want' => 0, 'reading' => 0, 'read' => 0, 'dnf' => 0 ), $me['counts'] );
	}

	public function test_search_normalizes_results_and_marks_my_shelf(): void {
		$this->as( $this->reader( 'ana' ) );
		$this->call( 'POST', '/shelf/OL893415W', array(), array( 'shelf' => 'reading' ) );

		[ $status, $data ] = $this->call( 'GET', '/search', array( 'q' => 'dune' ) );
		$this->assertSame( 200, $status );
		$this->assertCount( 1, $data['results'] );
		$this->assertSame(
			array( 'work' => 'OL893415W', 'title' => 'Dune', 'authors' => array( 'Frank Herbert' ), 'year' => 1965, 'cover' => 11481354, 'editions' => 120, 'my_shelf' => 'reading' ),
			$data['results'][0]
		);
		$this->assertStringContainsString( 'fields=key%2Ctitle', end( FakeOpenLibrary::$requests ) );
	}

	public function test_search_is_cached(): void {
		$this->as( $this->reader( 'ana' ) );
		$this->call( 'GET', '/search', array( 'q' => 'Lord' ) );
		$this->call( 'GET', '/search', array( 'q' => 'lord' ) );
		$this->assertCount( 1, FakeOpenLibrary::$requests );
	}

	public function test_search_drops_editions_and_untitled_docs(): void {
		$this->as( $this->reader( 'ana' ) );
		[ , $data ] = $this->call( 'GET', '/search', array( 'q' => 'junk' ) );
		$this->assertSame( array(), $data['results'] );
	}

	public function test_search_rejects_short_queries(): void {
		$this->as( $this->reader( 'ana' ) );
		[ $status ] = $this->call( 'GET', '/search', array( 'q' => 'a' ) );
		$this->assertSame( 400, $status );
	}

	public function test_open_library_outage_is_a_502_not_a_crash(): void {
		$this->as( $this->reader( 'ana' ) );
		FakeOpenLibrary::$down = true;
		[ $status, $data ] = $this->call( 'GET', '/search', array( 'q' => 'dune' ) );
		$this->assertSame( 502, $status );
		$this->assertSame( 'folio_upstream', $data['code'] );
		[ $status ] = $this->call( 'POST', '/shelf/OL893415W', array(), array( 'shelf' => 'want' ) );
		$this->assertSame( 502, $status );
	}

	public function test_add_rate_review_and_list(): void {
		$this->as( $this->reader( 'ana' ) );
		[ $status, $entry ] = $this->call( 'POST', '/shelf/OL893415W', array(), array( 'shelf' => 'want' ) );
		$this->assertSame( 200, $status );
		$this->assertSame( 'want', $entry['shelf'] );
		$this->assertSame( 'Dune', $entry['book']['title'] );
		$this->assertNull( $entry['rating'] );

		[ $status, $entry ] = $this->call(
			'POST',
			'/shelf/OL893415W',
			array(),
			array( 'shelf' => 'read', 'rating' => 9, 'review' => "Spice.\nWorms.", 'spoiler' => true, 'started_on' => '2026-11-01', 'finished_on' => '2026-11-20' )
		);
		$this->assertSame( 200, $status );
		$this->assertSame( 9, $entry['rating'] );
		$this->assertSame( "Spice.\nWorms.", $entry['review'] );
		$this->assertTrue( $entry['spoiler'] );
		$this->assertSame( '2026-11-20', $entry['finished_on'] );

		// A partial update keeps the other fields.
		[ , $entry ] = $this->call( 'POST', '/shelf/OL893415W', array(), array( 'rating' => 10 ) );
		$this->assertSame( 'read', $entry['shelf'] );
		$this->assertSame( "Spice.\nWorms.", $entry['review'] );
		$this->assertSame( 10, $entry['rating'] );

		$this->call( 'POST', '/shelf/OL45804W', array(), array( 'shelf' => 'dnf' ) );
		[ , $all ] = $this->call( 'GET', '/shelf' );
		$this->assertCount( 2, $all['entries'] );
		[ , $read ] = $this->call( 'GET', '/shelf', array( 'shelf' => 'read' ) );
		$this->assertSame( array( 'OL893415W' ), array_column( array_column( $read['entries'], 'book' ), 'work' ) );

		[ , $me ] = $this->call( 'GET', '/me' );
		$this->assertSame( array( 'want' => 0, 'reading' => 0, 'read' => 1, 'dnf' => 1 ), $me['counts'] );

		// The book was fetched once and is now cached.
		$this->assertCount( 2, FakeOpenLibrary::$requests );
	}

	public function test_rating_zero_or_null_clears_it(): void {
		$this->as( $this->reader( 'ana' ) );
		$this->call( 'POST', '/shelf/OL893415W', array(), array( 'shelf' => 'read', 'rating' => 7 ) );
		[ , $e ] = $this->call( 'POST', '/shelf/OL893415W', array(), array( 'rating' => 0 ) );
		$this->assertNull( $e['rating'] );
		$this->call( 'POST', '/shelf/OL893415W', array(), array( 'rating' => 7 ) );
		[ , $e ] = $this->call( 'POST', '/shelf/OL893415W', array(), array( 'rating' => null ) );
		$this->assertNull( $e['rating'] );
	}

	/** @return array<string,array{0:array,1:string}> */
	public static function bad_entries(): array {
		return array(
			'no shelf on first save' => array( array( 'rating' => 5 ), 'shelf' ),
			'unknown shelf'          => array( array( 'shelf' => 'owned' ), 'shelf' ),
			'rating too high'        => array( array( 'shelf' => 'read', 'rating' => 11 ), 'rating' ),
			'rating negative'        => array( array( 'shelf' => 'read', 'rating' => -1 ), 'rating' ),
			'fractional rating'      => array( array( 'shelf' => 'read', 'rating' => 4.5 ), 'rating' ),
			'review too long'        => array( array( 'shelf' => 'read', 'review' => str_repeat( 'a', 2001 ) ), 'review' ),
			'review not text'        => array( array( 'shelf' => 'read', 'review' => array( 'x' ) ), 'review' ),
			'bad date'               => array( array( 'shelf' => 'read', 'started_on' => '2026-02-30' ), 'started_on' ),
			'finish before start'    => array( array( 'shelf' => 'read', 'started_on' => '2026-05-02', 'finished_on' => '2026-05-01' ), 'finished_on' ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'bad_entries' )]
	public function test_invalid_entries_are_rejected( array $body, string $param ): void {
		$this->as( $this->reader( 'ana' ) );
		[ $status, $data ] = $this->call( 'POST', '/shelf/OL893415W', array(), $body );
		$this->assertSame( 400, $status );
		$this->assertArrayHasKey( $param, $data['data']['params'] );
		[ , $all ] = $this->call( 'GET', '/shelf' );
		$this->assertSame( array(), $all['entries'] );
	}

	public function test_review_markup_is_stripped_and_2000_chars_allowed(): void {
		$this->as( $this->reader( 'ana' ) );
		[ $status, $e ] = $this->call( 'POST', '/shelf/OL893415W', array(), array( 'shelf' => 'read', 'review' => '<script>x()</script>Great <b>book</b>' ) );
		$this->assertSame( 200, $status );
		$this->assertStringNotContainsString( '<', $e['review'] );
		[ $status ] = $this->call( 'POST', '/shelf/OL893415W', array(), array( 'review' => str_repeat( 'é', 2000 ) ) );
		$this->assertSame( 200, $status );
	}

	public function test_book_titles_come_from_open_library_with_tags_stripped(): void {
		$this->as( $this->reader( 'ana' ) );
		[ , $e ] = $this->call( 'POST', '/shelf/OL1W', array(), array( 'shelf' => 'want', 'title' => 'Client-sent title is ignored' ) );
		$this->assertSame( 'Evil Title', $e['book']['title'] );
		$this->assertSame( array( 'Bad Author' ), $e['book']['authors'] );
	}

	public function test_unknown_work_is_404_and_malformed_id_never_routes(): void {
		$this->as( $this->reader( 'ana' ) );
		[ $status ] = $this->call( 'POST', '/shelf/OL999W', array(), array( 'shelf' => 'want' ) );
		$this->assertSame( 404, $status );
		[ $status ] = $this->call( 'POST', '/shelf/OL893415M', array(), array( 'shelf' => 'want' ) );
		$this->assertSame( 404, $status );
		$this->assertSame( 'rest_no_route', $this->call( 'GET', '/books/../../etc' )[1]['code'] );
	}

	public function test_delete_and_get_entry(): void {
		$this->as( $this->reader( 'ana' ) );
		$this->call( 'POST', '/shelf/OL893415W', array(), array( 'shelf' => 'reading' ) );
		$this->assertSame( 200, $this->call( 'GET', '/shelf/OL893415W' )[0] );
		$this->assertSame( 200, $this->call( 'DELETE', '/shelf/OL893415W' )[0] );
		$this->assertSame( 404, $this->call( 'GET', '/shelf/OL893415W' )[0] );
		$this->assertSame( 404, $this->call( 'DELETE', '/shelf/OL893415W' )[0] );
	}

	public function test_readers_cannot_see_or_change_each_others_entries(): void {
		$ana = $this->reader( 'ana' );
		$ben = $this->reader( 'ben' );
		$this->as( $ana );
		$this->call( 'POST', '/shelf/OL893415W', array(), array( 'shelf' => 'read', 'rating' => 8, 'review' => 'Ana private review' ) );
		$this->as( $ben );
		$this->assertSame( array(), $this->call( 'GET', '/shelf' )[1]['entries'] );
		$this->assertSame( 404, $this->call( 'GET', '/shelf/OL893415W' )[0] );
		$this->assertSame( 404, $this->call( 'DELETE', '/shelf/OL893415W' )[0] );
		$this->as( $ana );
		$this->assertSame( 8, $this->call( 'GET', '/shelf/OL893415W' )[1]['rating'] );
	}

	public function test_handles_validate_and_are_unique(): void {
		$ana = $this->reader( 'ana' );
		$ben = $this->reader( 'ben' );
		$this->as( $ana );
		$this->assertSame( 400, $this->call( 'POST', '/me', array( 'public' => true ) )[0], 'public needs a handle' );
		$this->assertSame( 400, $this->call( 'POST', '/me', array( 'handle' => 'no spaces' ) )[0] );
		$this->assertSame( 400, $this->call( 'POST', '/me', array( 'handle' => 'ab' ) )[0] );
		$this->assertSame( 409, $this->call( 'POST', '/me', array( 'handle' => 'admin' ) )[0] );
		[ $status, $me ] = $this->call( 'POST', '/me', array( 'handle' => 'Ana_Reads', 'public' => true ) );
		$this->assertSame( 200, $status );
		$this->assertSame( 'ana_reads', $me['handle'] );
		$this->assertTrue( $me['public'] );
		$this->as( $ben );
		$this->assertSame( 409, $this->call( 'POST', '/me', array( 'handle' => 'ana_reads' ) )[0] );
		$this->as( $ana );
		[ , $me ] = $this->call( 'POST', '/me', array( 'handle' => '' ) );
		$this->assertNull( $me['handle'] );
		$this->assertFalse( $me['public'] );
	}

	public function test_profiles_are_private_until_turned_public(): void {
		$ana = $this->reader( 'ana' );
		$this->as( $ana );
		$this->call( 'POST', '/shelf/OL893415W', array(), array( 'shelf' => 'read', 'rating' => 8, 'review' => 'Loved it', 'started_on' => '2026-01-01' ) );
		$this->call( 'POST', '/me', array( 'handle' => 'ana_reads' ) );
		$this->assertSame( 200, $this->call( 'GET', '/users/ana_reads' )[0], 'owner sees own private profile' );

		$this->as( 0 );
		[ $private_status, $private ] = $this->call( 'GET', '/users/ana_reads' );
		[ $missing_status, $missing ] = $this->call( 'GET', '/users/nobody_here' );
		$this->assertSame( 404, $private_status );
		$this->assertSame( $missing, $private, 'private and missing profiles look identical' );
		$this->assertSame( 404, $missing_status );

		$this->as( $ana );
		$this->call( 'POST', '/me', array( 'public' => true ) );
		$this->as( 0 );
		[ $status, $p ] = $this->call( 'GET', '/users/ANA_reads' );
		$this->assertSame( 200, $status );
		$this->assertSame( 'ana_reads', $p['handle'] );
		$this->assertSame( 1, $p['counts']['read'] );
		$this->assertSame( 'Loved it', $p['entries'][0]['review'] );
		$this->assertArrayNotHasKey( 'started_on', $p['entries'][0], 'reading dates stay private' );
		$json = wp_json_encode( $p );
		$this->assertStringNotContainsString( 'ana@example.test', $json );
		$this->assertStringNotContainsString( '"user_id"', $json );
	}

	public function test_book_page_shows_stats_from_all_and_reviews_from_public_profiles_only(): void {
		$ana = $this->reader( 'ana' );
		$ben = $this->reader( 'ben' );
		$this->as( $ana );
		$this->call( 'POST', '/shelf/OL893415W', array(), array( 'shelf' => 'read', 'rating' => 10, 'review' => 'Ana public' ) );
		$this->call( 'POST', '/me', array( 'handle' => 'ana_reads', 'public' => true ) );
		$this->as( $ben );
		$this->call( 'POST', '/shelf/OL893415W', array(), array( 'shelf' => 'read', 'rating' => 7, 'review' => 'Ben private' ) );

		$this->as( 0 );
		[ $status, $b ] = $this->call( 'GET', '/books/OL893415W' );
		$this->assertSame( 200, $status );
		$this->assertSame( 'Dune', $b['book']['title'] );
		$this->assertSame( array( 'ratings' => 2, 'average' => 4.25, 'readers' => 2 ), $b['stats'] );
		$this->assertSame( array( 'Ana public' ), array_column( $b['reviews'], 'review' ) );
		$this->assertSame( 'ana_reads', $b['reviews'][0]['handle'] );
		$this->assertNull( $b['mine'] );

		$this->as( $ben );
		[ , $b ] = $this->call( 'GET', '/books/OL893415W' );
		$this->assertSame( 'Ben private', $b['mine']['review'] );
	}

	public function test_signed_out_book_lookup_never_calls_open_library(): void {
		[ $status ] = $this->call( 'GET', '/books/OL27448W' );
		$this->assertSame( 404, $status );
		$this->assertSame( array(), FakeOpenLibrary::$requests );
		$this->as( $this->reader( 'ana' ) );
		[ $status, $b ] = $this->call( 'GET', '/books/OL27448W' );
		$this->assertSame( 200, $status );
		$this->assertSame( 'The Lord of the Rings', $b['book']['title'] );
	}

	public function test_rate_limit_returns_429(): void {
		$this->as( $this->reader( 'ana' ) );
		add_filter( 'folio_rate_limit', fn( $max, $bucket ) => 'write' === $bucket ? 2 : $max, 10, 2 );
		delete_transient( 'folio_rl_write_' . get_current_user_id() );
		$this->assertSame( 200, $this->call( 'POST', '/shelf/OL893415W', array(), array( 'shelf' => 'want' ) )[0] );
		$this->assertSame( 200, $this->call( 'POST', '/shelf/OL893415W', array(), array( 'shelf' => 'reading' ) )[0] );
		$this->assertSame( 429, $this->call( 'POST', '/shelf/OL893415W', array(), array( 'shelf' => 'read' ) )[0] );
		delete_transient( 'folio_rl_write_' . get_current_user_id() );
	}

	public function test_responses_are_not_cached_by_proxies(): void {
		$this->as( $this->reader( 'ana' ) );
		$res = rest_do_request( new WP_REST_Request( 'GET', '/folio/v1/me' ) );
		$this->assertSame( 'no-store, private', $res->get_headers()['Cache-Control'] );
	}

	public function test_deleting_a_user_removes_their_shelves(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$cara = $this->reader( 'cara' );
		$this->as( $cara );
		$this->call( 'POST', '/shelf/OL893415W', array(), array( 'shelf' => 'read' ) );
		$this->as( 0 );
		wp_delete_user( $cara );
		global $wpdb;
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Folio_Schema::shelf_table() . ' WHERE user_id = %d', $cara ) ) );
	}

	public function test_privacy_export_and_erase(): void {
		$ana = $this->reader( 'ana' );
		$this->as( $ana );
		$this->call( 'POST', '/shelf/OL893415W', array(), array( 'shelf' => 'read', 'review' => 'Mine' ) );
		$this->call( 'POST', '/me', array( 'handle' => 'ana_reads', 'public' => true ) );

		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		$export    = call_user_func( $exporters['folio']['callback'], 'ana@example.test', 1 );
		$this->assertSame( 'Dune', $export['data'][0]['data'][0]['value'] );

		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );
		$erase   = call_user_func( $erasers['folio']['callback'], 'ana@example.test', 1 );
		$this->assertTrue( $erase['items_removed'] );
		$this->assertSame( array(), Folio_Shelf::list_for_user( $ana ) );
		$this->assertNull( Folio_Profiles::get( $ana )['handle'] );
	}
}
