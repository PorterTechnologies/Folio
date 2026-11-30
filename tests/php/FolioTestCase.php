<?php

use PHPUnit\Framework\TestCase;

abstract class FolioTestCase extends TestCase {

	protected function setUp(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Folio_Schema::shelf_table() );
		$wpdb->query( 'DELETE FROM ' . Folio_Schema::books_table() );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%transient%folio%'" );
		wp_cache_flush();
		FakeOpenLibrary::install();
		wp_set_current_user( 0 );
	}

	protected function tearDown(): void {
		FakeOpenLibrary::uninstall();
		remove_all_filters( 'folio_rate_limit' );
		wp_set_current_user( 0 );
	}

	protected function reader( string $login ): int {
		$existing = get_user_by( 'login', $login );
		if ( $existing ) {
			delete_user_meta( $existing->ID, 'folio_handle' );
			delete_user_meta( $existing->ID, 'folio_public' );
			return $existing->ID;
		}
		$id = wp_insert_user(
			array(
				'user_login' => $login,
				'user_pass'  => wp_generate_password(),
				'user_email' => $login . '@example.test',
				'role'       => Folio_Schema::ROLE,
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}

	protected function as( int $user_id ): void {
		wp_set_current_user( $user_id );
	}

	/** @return array{0:int,1:mixed} status and data */
	protected function call( string $method, string $route, array $params = array(), ?array $json = null ): array {
		$req = new WP_REST_Request( $method, '/folio/v1' . $route );
		foreach ( $params as $k => $v ) {
			$req->set_param( $k, $v );
		}
		if ( null !== $json ) {
			$req->set_header( 'Content-Type', 'application/json' );
			$req->set_body( wp_json_encode( $json ) );
		}
		$res = rest_do_request( $req );
		return array( $res->get_status(), rest_get_server()->response_to_data( $res, false ) );
	}
}
