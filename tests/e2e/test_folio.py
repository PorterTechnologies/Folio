# Folio browser tests · Copyright (C) 2026 Porter Tech LLC · SPDX-License-Identifier: AGPL-3.0-or-later
"""End-to-end: a real WordPress (SQLite) running the Folio plugin, the built static page served
from /vibecoded/Folio/ on the same origin, and Chromium signing in through wp-login.php.

    tests/php/setup-wp.sh && python build.py
    pip install -r requirements-dev.txt && python -m playwright install chromium
    pytest -q tests/e2e            # CHROME_PATH=/path/to/chrome to use an installed Chrome

Open Library is faked inside WordPress and cover images are faked in the browser, so nothing
leaves the machine. Every test fails on page errors, console errors, CSP violations, and any
request to another origin.
"""
import base64
import csv
import io
import os
import socket
import subprocess
import time
import urllib.request
from pathlib import Path

import pytest
from playwright.sync_api import expect, sync_playwright

ROOT = Path(__file__).resolve().parents[2]
WP_DIR = Path(os.environ.get('FOLIO_WP_DIR', ROOT / '.wp-test'))
STATIC = ROOT / 'dist' / 'site'
VIEWPORTS = {'phone': (390, 844), 'desktop': (1280, 900)}
READERS = {'phone': 'reader_phone', 'desktop': 'reader_desktop', 'viewer': 'reader_viewer'}
PASSWORD = 'browser-test-only-7Qz'
PIXEL = base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=')
COVER_HOSTS = ('https://covers.openlibrary.org/', 'https://archive.org/')


def _free_port() -> int:
    with socket.socket() as s:
        s.bind(('127.0.0.1', 0))
        return s.getsockname()[1]


@pytest.fixture(scope='session')
def site():
    if not (WP_DIR / 'wp-config.php').is_file():
        pytest.exit('No test WordPress. Run tests/php/setup-wp.sh first.', returncode=2)
    if not (STATIC / 'index.html').is_file():
        pytest.exit('No build. Run python build.py first.', returncode=2)
    port = _free_port()
    base = f'http://127.0.0.1:{port}'
    env = {**os.environ, 'FOLIO_DB_FILE': 'e2e.sqlite', 'FOLIO_SITE_URL': base, 'FOLIO_STATIC_DIR': str(STATIC)}
    subprocess.run(['php', str(ROOT / 'tests/e2e/install.php'), str(WP_DIR),
                    *[f'{u}:{PASSWORD}' for u in READERS.values()]], env=env, check=True, capture_output=True)
    log = open(ROOT / '.wp-test-server.log', 'w')
    proc = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', '-t', str(WP_DIR), str(ROOT / 'tests/e2e/router.php')],
                            env={**env, 'PHP_CLI_SERVER_WORKERS': '4'}, stdout=log, stderr=subprocess.STDOUT)
    deadline = time.time() + 20
    while True:
        try:
            urllib.request.urlopen(f'{base}/vibecoded/Folio/', timeout=2)
            break
        except OSError:
            if time.time() > deadline:
                proc.kill()
                pytest.exit('test server did not start', returncode=2)
            time.sleep(0.2)
    yield base
    proc.terminate()
    proc.wait(5)
    log.close()


@pytest.fixture(scope='session')
def browser():
    with sync_playwright() as p:
        b = p.chromium.launch(executable_path=os.environ.get('CHROME_PATH') or None)
        yield b
        b.close()


@pytest.fixture(params=list(VIEWPORTS))
def viewport(request):
    return request.param


class Watch:
    """Collects everything that should fail a test."""

    def __init__(self, page, base):
        self.problems = []
        page.on('pageerror', lambda e: self.problems.append(f'page error: {e}'))
        # 401/404 answers are part of normal flows (signed out, unknown handle); Chromium logs
        # each as a console error, so those are skipped here and server errors are caught below.
        page.on('console', lambda m: m.type in ('error', 'warning') and not m.text.startswith('Failed to load resource')
                and self.problems.append(f'console {m.type}: {m.text}'))
        page.on('response', lambda r: r.status >= 500 and self.problems.append(f'server error {r.status}: {r.url}'))

        def on_request(req):
            url = req.url
            if not url.startswith(base) and not url.startswith(COVER_HOSTS) and not url.startswith(('data:', 'blob:')):
                self.problems.append(f'off-origin request: {url}')
        page.on('request', on_request)
        # Cover images are the one allowed outside request; answer them locally.
        page.route('https://covers.openlibrary.org/**', lambda r: r.fulfill(status=200, content_type='image/png', body=PIXEL))

    def check(self):
        assert not self.problems, '\n'.join(self.problems)


def new_page(browser, base, size):
    w, h = VIEWPORTS[size]
    ctx = browser.new_context(viewport={'width': w, 'height': h}, accept_downloads=True)
    page = ctx.new_page()
    return ctx, page, Watch(page, base)


def sign_in(page, base, login):
    page.goto(f'{base}/vibecoded/Folio/')
    page.get_by_role('link', name='Sign in to start').click()
    page.wait_for_url('**/wp-login.php**')
    page.fill('#user_login', login)
    page.fill('#user_pass', PASSWORD)
    page.click('#wp-submit')
    page.wait_for_url('**/vibecoded/Folio/**')
    expect(page.get_by_role('link', name='Sign out')).to_be_visible()


def test_signed_out_landing(browser, site, viewport):
    ctx, page, watch = new_page(browser, site, viewport)
    page.goto(f'{site}/vibecoded/Folio/')
    expect(page.get_by_role('heading', name='Your reading, on your shelves.')).to_be_visible()
    href = page.get_by_role('link', name='Sign in to start').get_attribute('href')
    assert href.startswith('/wp-login.php?redirect_to=') and 'vibecoded%2FFolio' in href
    # Private pages fall back to the landing page; an unshelved book says so.
    page.goto(f'{site}/vibecoded/Folio/#/settings')
    expect(page.get_by_role('heading', name='Your reading, on your shelves.')).to_be_visible()
    page.goto(f'{site}/vibecoded/Folio/#/book/OL27448W')
    expect(page.get_by_text('No one on Folio has shelved this book yet.')).to_be_visible()
    page.goto(f'{site}/vibecoded/Folio/#/u/nobody_here')
    expect(page.get_by_text('There’s no public profile with that handle.')).to_be_visible()
    watch.check()
    ctx.close()


def test_reader_journey(browser, site, viewport):
    login = READERS[viewport]
    handle = f'{viewport}_reads'
    ctx, page, watch = new_page(browser, site, viewport)
    sign_in(page, site, login)
    expect(page.get_by_text('Nothing here yet.')).to_be_visible()

    # Search and add from the results.
    page.get_by_role('link', name='Search').click()
    page.get_by_role('searchbox', name='Search books').fill('dune')
    page.get_by_role('button', name='Search').click()
    expect(page.get_by_text('2 results')).to_be_visible()
    page.get_by_label('Shelf for Dune', exact=True).select_option('want')
    expect(page.locator('#toast')).to_have_text('Added to Want to read.')

    # Markup in book data shows as text, never as HTML.
    page.goto(f'{site}/vibecoded/Folio/#/search?q=tricky')
    expect(page.get_by_role('link', name='Tricky "Title"')).to_be_visible()
    assert page.locator('main img[src="x"]').count() == 0

    page.get_by_role('link', name='Shelves').click()
    page.get_by_role('link', name='Want to read').click()
    expect(page.get_by_role('heading', name='Dune', exact=True)).to_be_visible()

    # Book page: move to Read, rate 4.5 stars, review with spoilers, dates.
    page.get_by_role('link', name='Dune', exact=True).click()
    expect(page.get_by_role('heading', name='On your shelves')).to_be_visible()
    page.locator('.shelfpick label:has(input[value=read])').click()
    page.locator('#f-rating').fill('9')
    expect(page.locator('#f-rating-out')).to_have_text('★★★★½ 4.5')
    page.fill('#f-review', 'Paul goes to Arrakis.\nThe spice must flow.')
    page.check('#f-spoiler')
    page.fill('#f-started', '2026-11-01')
    page.fill('#f-finished', '2026-11-20')
    page.get_by_role('button', name='Save changes').click()
    expect(page.locator('#toast')).to_have_text('Saved.')
    expect(page.get_by_text('4.50 from 1 rating')).to_be_visible()

    page.reload()
    expect(page.locator('#f-review')).to_have_value('Paul goes to Arrakis.\nThe spice must flow.')
    expect(page.locator('input[name=shelf][value=read]')).to_be_checked()
    expect(page.locator('#f-finished')).to_have_value('2026-11-20')

    # Validation errors come back in plain words.
    page.fill('#f-started', '2026-11-25')
    page.get_by_role('button', name='Save changes').click()
    expect(page.get_by_role('alert')).to_have_text('The finish date is before the start date.')
    page.fill('#f-started', '2026-11-01')

    # CSV export.
    page.get_by_role('link', name='Profile').click()
    with page.expect_download() as dl:
        page.get_by_role('button', name='Export CSV').click()
    rows = list(csv.DictReader(io.StringIO(Path(dl.value.path()).read_text(encoding='utf-8-sig'))))
    assert [(r['Title'], r['Shelf'], r['My Rating'], r['Date Read']) for r in rows] == [('Dune', 'Read', '4.5', '2026-11-20')]
    assert rows[0]['My Review'] == 'Paul goes to Arrakis.\nThe spice must flow.'

    # Public profile.
    page.fill('#f-handle', handle)
    page.check('#f-public')
    page.get_by_role('button', name='Save').click()
    expect(page.locator('#toast')).to_have_text('Profile saved.')
    expect(page.get_by_role('link', name='View your public profile')).to_be_visible()
    watch.check()

    # A signed-out visitor sees the profile and the review, with the spoiler hidden until asked.
    ctx2, anon, watch2 = new_page(browser, site, viewport)
    anon.goto(f'{site}/vibecoded/Folio/#/u/{handle}')
    expect(anon.get_by_role('heading', name=f'@{handle}')).to_be_visible()
    expect(anon.get_by_role('heading', name='Read (1)')).to_be_visible()
    spoiler = anon.locator('.spoiler')
    expect(spoiler).to_have_attribute('aria-hidden', 'true')
    anon.get_by_role('button', name='Show spoiler review').click()
    expect(anon.get_by_text('The spice must flow.')).to_be_visible()
    assert 'reader_' not in anon.content() and '@example.test' not in anon.content()
    anon.goto(f'{site}/vibecoded/Folio/#/book/OL893415W')
    expect(anon.get_by_role('link', name=f'@{handle}')).to_be_visible()
    watch2.check()
    ctx2.close()

    # Removing the book empties the shelf.
    page.goto(f'{site}/vibecoded/Folio/#/book/OL893415W')
    page.get_by_role('button', name='Remove from shelves').click()
    expect(page.get_by_role('heading', name='Add to your shelves')).to_be_visible()
    page.goto(f'{site}/vibecoded/Folio/#/shelf/read')
    expect(page.get_by_text('Nothing here yet.')).to_be_visible()
    watch.check()
    ctx.close()


def test_csp_blocks_injected_script(browser, site):
    ctx, page, _ = new_page(browser, site, 'desktop')
    violations = []
    page.on('console', lambda m: 'Content Security Policy' in m.text and violations.append(m.text))
    page.goto(f'{site}/vibecoded/Folio/')
    page.evaluate("""() => { const s = document.createElement('script'); s.textContent = 'window.__pwned = 1'; document.body.append(s); }""")
    assert page.evaluate('window.__pwned') is None
    assert violations
    ctx.close()


# ---------- Porter Tech theme: light/dark toggle in the black-and-gold brand bar ----------

THEME_BG = {'dark': 'rgb(11, 13, 11)', 'light': 'rgb(245, 243, 236)'}   # --pt-bg in each theme
TOGGLE = '[data-pt-toggle]'


def _page_bg(page):
    return page.evaluate('getComputedStyle(document.documentElement).backgroundColor')


def _theme_page(browser, base, size, scheme):
    w, h = VIEWPORTS[size]
    ctx = browser.new_context(viewport={'width': w, 'height': h}, color_scheme=scheme)
    page = ctx.new_page()
    watch = Watch(page, base)
    page.goto(f'{base}/vibecoded/Folio/')
    expect(page.get_by_role('heading', name='Your reading, on your shelves.')).to_be_visible()
    return ctx, page, watch


def _shot(page, name):
    d = os.environ.get('SHOTS_DIR')
    if d:
        Path(d).mkdir(parents=True, exist_ok=True)
        page.screenshot(path=str(Path(d) / f'folio-{name}.png'))


def test_theme_follows_the_system_until_toggled_and_remembers(browser, site, viewport):
    ctx, page, watch = _theme_page(browser, site, viewport, 'light')
    assert _page_bg(page) == THEME_BG['light']
    assert page.get_attribute(TOGGLE, 'aria-label') == 'Switch to dark theme'
    _shot(page, f'light-{viewport}')
    page.click(TOGGLE)
    page.wait_for_timeout(350)
    assert _page_bg(page) == THEME_BG['dark']
    assert page.evaluate("localStorage.getItem('pt-theme')") == 'dark'
    _shot(page, f'dark-{viewport}')
    page.reload()
    expect(page.get_by_role('heading', name='Your reading, on your shelves.')).to_be_visible()
    assert _page_bg(page) == THEME_BG['dark'], 'the saved choice must beat the system setting after a reload'
    page.focus(TOGGLE)
    page.keyboard.press('Enter')
    page.wait_for_timeout(350)
    assert _page_bg(page) == THEME_BG['light']
    watch.check()
    ctx.close()


def test_brand_bar_stays_black_and_links_to_the_app_directory(browser, site, viewport):
    ctx, page, watch = _theme_page(browser, site, viewport, 'light')
    bar = page.evaluate("getComputedStyle(document.querySelector('.pt-bar')).backgroundColor")
    assert bar == 'rgb(14, 14, 14)'
    assert page.get_attribute('.pt-bar .pt-home', 'href') == '/vibecoded/'
    box = page.locator(TOGGLE).bounding_box()
    assert box['width'] >= 44 and box['height'] >= 44
    assert page.evaluate('document.documentElement.scrollWidth <= document.documentElement.clientWidth')
    watch.check()
    ctx.close()
