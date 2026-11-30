=== Folio ===
Contributors: portertech
Tags: books, reading, reviews, goodreads
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.1.0
License: AGPL-3.0-or-later
License URI: https://www.gnu.org/licenses/agpl-3.0.html

Reading shelves, half-star ratings and short reviews, served as a REST API for the Folio page.

== Description ==

Folio is a small, private-by-default alternative to Goodreads. This plugin stores shelves and reviews in two custom tables and serves them at /wp-json/folio/v1/. The reader-facing page is a separate static page (deployed to /vibecoded/Folio/ on portertech.llc), so no theme, tracking or ad scripts load around it.

* Shelves: want to read, reading, read, did not finish
* Half-star ratings, short reviews with spoiler tags, start and finish dates
* Book search and data from Open Library, fetched by the server and cached
* Profiles are private until the reader picks a handle and makes it public
* Hooks into WordPress's Export and Erase Personal Data tools

Activating the plugin creates its tables and a "Folio reader" role (read access only). It does not change registration or any site setting. Deactivating keeps all data; deleting the plugin removes it.

== Changelog ==

= 0.1.0 =
* First version.
