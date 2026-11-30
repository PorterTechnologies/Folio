# Folio

Track what you want to read, what you're reading and what you thought of it. A small, private-by-default Goodreads alternative that runs on the PorterTech.llc WordPress site.

**Live (once deployed):** https://portertech.llc/vibecoded/Folio/

## What it does (v0.1)

- **Shelves:** want to read, reading, read, did not finish.
- **Ratings and reviews:** half-star ratings, reviews up to 2,000 characters with a spoiler tag, start and finish dates.
- **Search:** Open Library's catalog, fetched by the server and cached for an hour. Books are saved from Open Library's data, never from what a browser sends.
- **Book pages:** average rating across all readers, plus reviews from public profiles.
- **Profiles:** private by default. Pick a handle and switch it public to share your shelves and reviews. Public pages show the handle only, never your name, email, user id or reading dates.
- **Export:** your whole library as a CSV, any time.

## How it's built

Two pieces, deployed separately from one repo:

| Piece | Where it runs | What it is |
|---|---|---|
| `plugin/folio/` | `wp-content/plugins/folio` | WordPress plugin: two custom tables, REST API at `/wp-json/folio/v1/`, Open Library client |
| `app/` | `/vibecoded/Folio/` | Static page (vanilla JS, no framework, no build tools beyond Python) |

Accounts are WordPress accounts. The page is on the same domain as WordPress, so the browser's login cookie works; it gets the `X-WP-Nonce` it needs from WordPress's built-in `admin-ajax.php?action=rest-nonce`, which only answers signed-in users.

The page is static on purpose: WordPress pages on portertech.llc load the site-wide Meta pixel, and a static page doesn't. Its Content-Security-Policy allows only its own script and style (pinned by SHA-256), same-origin API calls, and cover images from Open Library (`covers.openlibrary.org`, which redirects to `archive.org`). The browser enforces this.

### REST API

| Method | Route | Who |
|---|---|---|
| GET / POST | `/me` (handle, public flag, shelf counts) | signed in |
| GET | `/search?q=&page=` | signed in |
| GET | `/shelf?shelf=` | signed in |
| GET / POST / DELETE | `/shelf/{OL…W}` | signed in |
| GET | `/books/{OL…W}` | anyone (only books someone has shelved) |
| GET | `/users/{handle}` | anyone, if the profile is public |

Per-user rate limits: 60 searches per 10 minutes, 300 writes per hour (filter `folio_rate_limit` to change).

### Data

`{prefix}folio_books` caches one row per Open Library work. `{prefix}folio_shelf` holds one row per reader per book. Ratings are stored as half-stars, 1 to 10. Deleting a WordPress user deletes their shelves, and Folio is wired into WordPress's Export / Erase Personal Data tools. Deleting the plugin from wp-admin drops both tables; deactivating keeps them.

## Build and test

```
python build.py          # dist/site/ (static page) and dist/plugin/ (plugin)
```

Tests run against a real WordPress (pinned 7.1.5) on SQLite, so no database server is needed. CI also runs the plugin tests on MySQL 8.4.

```
composer install
tests/php/setup-wp.sh                      # throwaway WordPress in .wp-test/
vendor/bin/phpunit -c tests/php/phpunit.xml

pip install -r requirements-dev.txt
python -m playwright install chromium
pytest -q                                  # browser tests
```

The browser tests serve WordPress and the built page from one origin with PHP's built-in server, sign in through `wp-login.php`, and walk the whole reader journey at phone and desktop sizes. Open Library is faked, so nothing leaves the machine. A test fails on any page error, console error, server error or off-origin request.

## How it deploys

Each push to `main` runs [publish.yml](.github/workflows/publish.yml): build, lint, test, then commit `dist/site/` to the `site` branch and `dist/plugin/` to the `plugin` branch. WordPress.com GitHub Deployments copies `site` to `/vibecoded/Folio` and `plugin` to `wp-content/plugins/folio`.

## Not in v0.1 yet

Follows and a niche feed, Goodreads CSV import, the author shield, content vs. delivery ratings, moderation tools, and sign-up. Folio uses existing PorterTech.llc accounts; opening registration is a site decision, not something the plugin does.

## License

Copyright (C) 2026 Porter Tech LLC.

Folio is free software: you can redistribute it and/or modify it under the terms of the GNU Affero General Public License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later version. See [LICENSE](LICENSE).

Book data and covers come from [Open Library](https://openlibrary.org/) (Internet Archive).
