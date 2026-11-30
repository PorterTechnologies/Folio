<?php
/**
 * Hooks Folio into WordPress's Export / Erase Personal Data tools (Tools menu).
 *
 * @package Folio
 */

defined( 'ABSPATH' ) || exit;

final class Folio_Privacy {

	public static function init(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	public static function register_exporter( array $exporters ): array {
		$exporters['folio'] = array(
			'exporter_friendly_name' => 'Folio shelves',
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	public static function register_eraser( array $erasers ): array {
		$erasers['folio'] = array(
			'eraser_friendly_name' => 'Folio shelves',
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	public static function export( string $email ): array {
		$user  = get_user_by( 'email', $email );
		$items = array();
		if ( $user ) {
			foreach ( Folio_Shelf::list_for_user( $user->ID ) as $row ) {
				$items[] = array(
					'group_id'    => 'folio',
					'group_label' => 'Folio shelves',
					'item_id'     => 'folio-' . $row['ol_work'],
					'data'        => array(
						array( 'name' => 'Book', 'value' => $row['title'] ),
						array( 'name' => 'Shelf', 'value' => $row['shelf'] ),
						array( 'name' => 'Rating (half stars)', 'value' => (string) $row['rating'] ),
						array( 'name' => 'Review', 'value' => (string) $row['review'] ),
						array( 'name' => 'Started', 'value' => (string) $row['started_on'] ),
						array( 'name' => 'Finished', 'value' => (string) $row['finished_on'] ),
					),
				);
			}
		}
		return array( 'data' => $items, 'done' => true );
	}

	public static function erase( string $email ): array {
		$user    = get_user_by( 'email', $email );
		$removed = false;
		if ( $user ) {
			$removed = (bool) count( Folio_Shelf::list_for_user( $user->ID ) );
			Folio_Shelf::delete_for_user( $user->ID );
			delete_user_meta( $user->ID, Folio_Profiles::META_HANDLE );
			delete_user_meta( $user->ID, Folio_Profiles::META_PUBLIC );
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}
}
