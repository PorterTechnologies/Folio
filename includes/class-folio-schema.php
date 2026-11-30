<?php
/**
 * Tables, role and upgrades.
 *
 * Folio keeps its data in two custom tables instead of posts, because shelves and
 * ratings grow per user per book and posts get slow at that volume.
 *   {prefix}folio_books  one row per Open Library work, cached title/authors/cover
 *   {prefix}folio_shelf  one row per user per book: shelf, rating, review, dates
 *
 * @package Folio
 */

defined( 'ABSPATH' ) || exit;

final class Folio_Schema {

	const ROLE = 'folio_reader';

	public static function books_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'folio_books';
	}

	public static function shelf_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'folio_shelf';
	}

	/** Activation: create tables and the reader role. Changes no site settings. */
	public static function activate(): void {
		self::install();
		if ( ! get_role( self::ROLE ) ) {
			// Readers can sign in and use Folio; nothing else (no posting, no store access).
			add_role( self::ROLE, 'Folio reader', array( 'read' => true ) );
		}
	}

	/** Runs on every load; cheap option check, installs only when the schema version moved. */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( 'folio_db_version', 0 ) < FOLIO_DB_VERSION ) {
			self::install();
		}
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$books   = self::books_table();
		$shelf   = self::shelf_table();

		// dbDelta is picky: two spaces after PRIMARY KEY, one column per line.
		dbDelta(
			"CREATE TABLE {$books} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
ol_work varchar(20) NOT NULL,
title varchar(500) NOT NULL,
authors varchar(500) NOT NULL DEFAULT '',
first_year smallint(6) DEFAULT NULL,
cover_id bigint(20) unsigned DEFAULT NULL,
fetched_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY ol_work (ol_work)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$shelf} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
user_id bigint(20) unsigned NOT NULL,
book_id bigint(20) unsigned NOT NULL,
shelf varchar(10) NOT NULL,
rating tinyint(3) unsigned DEFAULT NULL,
review text NULL,
spoiler tinyint(1) NOT NULL DEFAULT 0,
started_on date DEFAULT NULL,
finished_on date DEFAULT NULL,
created_at datetime NOT NULL,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY user_book (user_id,book_id),
KEY book_id (book_id),
KEY user_shelf (user_id,shelf)
) {$charset};"
		);

		update_option( 'folio_db_version', FOLIO_DB_VERSION, false );
	}
}
