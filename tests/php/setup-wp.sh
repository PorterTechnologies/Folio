#!/usr/bin/env bash
# Folio test site · Copyright (C) 2026 Porter Tech LLC · SPDX-License-Identifier: AGPL-3.0-or-later
#
# Builds a throwaway WordPress install that runs on SQLite (no MySQL server), with the
# Folio plugin symlinked in. Used by tests/php/ and CI.
#
#   tests/php/setup-wp.sh [target-dir]        default target: .wp-test/
#   FOLIO_DB=mysql tests/php/setup-wp.sh      use a MySQL/MariaDB server instead of SQLite
#                                             (FOLIO_MYSQL_HOST/_USER/_PASSWORD/_NAME, defaults
#                                             127.0.0.1, folio, folio, folio_test)
#
# Downloads pinned WordPress and SQLite Database Integration releases from GitHub on the
# first run and reuses them after that. The database file and site URL come from
# FOLIO_DB_FILE and FOLIO_SITE_URL at run time, so PHPUnit and the browser tests can share one install.
set -euo pipefail

WP_TAG="${WP_TAG:-7.1.5}"
SQLITE_TAG="${SQLITE_TAG:-v3.1.3}"
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
TARGET="${1:-$ROOT/.wp-test}"
CACHE="$ROOT/.wp-test-cache"

mkdir -p "$CACHE"
if [ ! -f "$CACHE/wordpress-$WP_TAG/wp-load.php" ]; then
  rm -rf "$CACHE/wordpress-$WP_TAG"
  git -c advice.detachedHead=false clone -q --depth 1 --branch "$WP_TAG" https://github.com/WordPress/WordPress "$CACHE/wordpress-$WP_TAG"
  rm -rf "$CACHE/wordpress-$WP_TAG/.git"
fi
if [ ! -d "$CACHE/sqlite-$SQLITE_TAG/packages" ]; then
  rm -rf "$CACHE/sqlite-$SQLITE_TAG"
  git -c advice.detachedHead=false clone -q --depth 1 --branch "$SQLITE_TAG" https://github.com/WordPress/sqlite-database-integration "$CACHE/sqlite-$SQLITE_TAG"
fi

rm -rf "$TARGET"
cp -a "$CACHE/wordpress-$WP_TAG" "$TARGET"

DB="${FOLIO_DB:-sqlite}"
if [ "$DB" = "sqlite" ]; then
# Assemble the SQLite plugin the way its own wp-setup.sh does: plugin package + driver sources.
SQLITE_DST="$TARGET/wp-content/plugins/sqlite-database-integration"
cp -a "$CACHE/sqlite-$SQLITE_TAG/packages/plugin-sqlite-database-integration" "$SQLITE_DST"
rm -rf "$SQLITE_DST/wp-includes/database"
cp -a "$CACHE/sqlite-$SQLITE_TAG/packages/mysql-on-sqlite/src" "$SQLITE_DST/wp-includes/database"
sed -e "s#'{SQLITE_IMPLEMENTATION_FOLDER_PATH}'#__DIR__.'/plugins/sqlite-database-integration'#g" \
    -e "s#{SQLITE_PLUGIN}#sqlite-database-integration/load.php#g" \
    "$SQLITE_DST/db.copy" > "$TARGET/wp-content/db.php"
fi

ln -s "$ROOT/plugin/folio" "$TARGET/wp-content/plugins/folio"

if [ "$DB" = "mysql" ]; then
  DB_LINES="define( 'DB_NAME', '${FOLIO_MYSQL_NAME:-folio_test}' );
define( 'DB_USER', '${FOLIO_MYSQL_USER:-folio}' );
define( 'DB_PASSWORD', '${FOLIO_MYSQL_PASSWORD:-folio}' );
define( 'DB_HOST', '${FOLIO_MYSQL_HOST:-127.0.0.1}' );"
else
  DB_LINES="define( 'DB_NAME', 'folio_test' );
define( 'DB_USER', '' );
define( 'DB_PASSWORD', '' );
define( 'DB_HOST', '' );"
fi

{
echo '<?php'
echo "$DB_LINES"
cat <<'PHP'
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'DB_DIR', __DIR__ . '/wp-content/database/' );
define( 'DB_FILE', getenv( 'FOLIO_DB_FILE' ) ?: 'folio.sqlite' );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_DISPLAY', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true ); // Tests fake Open Library; nothing leaves the machine.
define( 'AUTOMATIC_UPDATER_DISABLED', true );
define( 'DISABLE_WP_CRON', true );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'WP_HOME', getenv( 'FOLIO_SITE_URL' ) ?: 'http://example.test' );
define( 'WP_SITEURL', getenv( 'FOLIO_SITE_URL' ) ?: 'http://example.test' );
$table_prefix = 'wp_';
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
PHP
} > "$TARGET/wp-config.php"
echo "WordPress $WP_TAG on $DB ready at $TARGET"
