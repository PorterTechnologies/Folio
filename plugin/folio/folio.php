<?php
/**
 * Plugin Name:       Folio
 * Plugin URI:        https://github.com/PorterTechnologies/Folio
 * Description:       Reading shelves, half-star ratings and short reviews. Serves the REST API behind the Folio page at /vibecoded/Folio/.
 * Version:           0.1.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            Porter Tech LLC
 * License:           AGPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/agpl-3.0.html
 * Text Domain:       folio
 *
 * Folio · Copyright (C) 2026 Porter Tech LLC · SPDX-License-Identifier: AGPL-3.0-or-later
 */

defined( 'ABSPATH' ) || exit;

define( 'FOLIO_VERSION', '0.1.0' );
define( 'FOLIO_DB_VERSION', 1 );
define( 'FOLIO_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-folio-schema.php';
require_once __DIR__ . '/includes/class-folio-open-library.php';
require_once __DIR__ . '/includes/class-folio-books.php';
require_once __DIR__ . '/includes/class-folio-shelf.php';
require_once __DIR__ . '/includes/class-folio-profiles.php';
require_once __DIR__ . '/includes/class-folio-rest.php';
require_once __DIR__ . '/includes/class-folio-privacy.php';

register_activation_hook( __FILE__, array( 'Folio_Schema', 'activate' ) );
add_action( 'plugins_loaded', array( 'Folio_Schema', 'maybe_upgrade' ) );
add_action( 'rest_api_init', array( 'Folio_Rest', 'register_routes' ) );
add_action( 'deleted_user', array( 'Folio_Shelf', 'delete_for_user' ) );
Folio_Privacy::init();
