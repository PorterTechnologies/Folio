<?php
/**
 * Reader profiles. Private by default: a profile shows publicly only after the reader
 * picks a handle and turns it public. Public pages show the handle, never the
 * WordPress name, email or user id.
 *
 * @package Folio
 */

defined( 'ABSPATH' ) || exit;

final class Folio_Profiles {

	const META_HANDLE = 'folio_handle';
	const META_PUBLIC = 'folio_public';
	const RESERVED    = array( 'admin', 'administrator', 'folio', 'portertech', 'porter_tech', 'support', 'root', 'me', 'settings', 'staff', 'moderator' );

	public static function get( int $user_id ): array {
		$handle = (string) get_user_meta( $user_id, self::META_HANDLE, true );
		return array(
			'handle' => '' === $handle ? null : $handle,
			'public' => '' !== $handle && '1' === (string) get_user_meta( $user_id, self::META_PUBLIC, true ),
		);
	}

	/** @var array<int,?string> Per-request cache for public_handle(). */
	private static array $handles = array();

	public static function public_handle( int $user_id ): ?string {
		if ( ! array_key_exists( $user_id, self::$handles ) ) {
			$p                         = self::get( $user_id );
			self::$handles[ $user_id ] = $p['public'] ? $p['handle'] : null;
		}
		return self::$handles[ $user_id ];
	}

	public static function user_by_handle( string $handle ): ?int {
		$handle = strtolower( $handle );
		if ( ! preg_match( '/^[a-z0-9_]{3,30}$/', $handle ) ) {
			return null;
		}
		$ids = get_users(
			array(
				'meta_key'   => self::META_HANDLE,
				'meta_value' => $handle,
				'fields'     => 'ID',
				'number'     => 1,
			)
		);
		return $ids ? (int) $ids[0] : null;
	}

	/**
	 * Update handle and/or visibility.
	 *
	 * @return array|WP_Error The profile after the change.
	 */
	public static function update( int $user_id, array $in ) {
		unset( self::$handles[ $user_id ] );
		if ( array_key_exists( 'handle', $in ) ) {
			$handle = is_string( $in['handle'] ) ? strtolower( trim( $in['handle'] ) ) : '';
			if ( '' === $handle ) {
				delete_user_meta( $user_id, self::META_HANDLE );
				delete_user_meta( $user_id, self::META_PUBLIC );
			} else {
				if ( ! preg_match( '/^[a-z0-9_]{3,30}$/', $handle ) ) {
					return new WP_Error( 'rest_invalid_param', 'Handles are 3 to 30 lowercase letters, numbers or underscores.', array( 'status' => 400, 'params' => array( 'handle' => 'invalid' ) ) );
				}
				if ( in_array( $handle, self::RESERVED, true ) ) {
					return new WP_Error( 'folio_handle_taken', 'That handle is reserved.', array( 'status' => 409 ) );
				}
				$owner = self::user_by_handle( $handle );
				if ( $owner && $owner !== $user_id ) {
					return new WP_Error( 'folio_handle_taken', 'Someone already has that handle.', array( 'status' => 409 ) );
				}
				update_user_meta( $user_id, self::META_HANDLE, $handle );
			}
		}
		if ( array_key_exists( 'public', $in ) ) {
			$public = rest_sanitize_boolean( $in['public'] );
			if ( $public && ! self::get( $user_id )['handle'] ) {
				return new WP_Error( 'rest_invalid_param', 'Pick a handle before making your profile public.', array( 'status' => 400, 'params' => array( 'public' => 'needs handle' ) ) );
			}
			update_user_meta( $user_id, self::META_PUBLIC, $public ? '1' : '0' );
		}
		return self::get( $user_id );
	}
}
