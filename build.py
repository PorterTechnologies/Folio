#!/usr/bin/env python3
# Folio build · Copyright (C) 2026 Porter Tech LLC · SPDX-License-Identifier: AGPL-3.0-or-later
"""Assemble Folio's two deployables. Standard library only.

    python build.py                  # dist/site/ and dist/plugin/

dist/site/     the static page served at portertech.llc/vibecoded/Folio/ (the `site` branch)
    index.html   inline CSS + JS with a Content-Security-Policy that allows only its own
                 script and style (by SHA-256 hash), same-origin API calls, and cover images
                 from Open Library, so the browser enforces "no third-party scripts"
    LICENSE

dist/plugin/   the WordPress plugin, folder contents at the root (the `plugin` branch),
               ready for WordPress.com GitHub Deployments into wp-content/plugins/folio

Options set where the page finds WordPress; the defaults fit portertech.llc.
"""
import argparse
import base64
import hashlib
import html
import os
import re
import shutil
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent
APP = ROOT / 'app'
PLUGIN = ROOT / 'plugin' / 'folio'
PLACEHOLDER = re.compile(r'<!--@([A-Z]+)-->|/\*@([A-Z]+)\*/')

# Open Library cover URLs redirect to archive.org's storage hosts, and the CSP checks redirects too.
IMG_HOSTS = 'https://covers.openlibrary.org https://archive.org https://*.archive.org'


def sha256_b64(text: str) -> str:
    return base64.b64encode(hashlib.sha256(text.encode('utf-8')).digest()).decode()


def script() -> str:
    """All app/js files in name order, run once in strict mode inside their own scope."""
    parts = sorted((APP / 'js').glob('*.js'))
    if not parts:
        sys.exit('build: no files in app/js')
    body = ''.join(p.read_text(encoding='utf-8') for p in parts)
    return "(()=>{'use strict';\n" + body + "})();"


def build_id() -> str:
    sha = os.environ.get('GITHUB_SHA', '')
    if not sha:
        try:
            sha = subprocess.run(['git', 'rev-parse', 'HEAD'], cwd=ROOT, capture_output=True,
                                 text=True, check=True).stdout.strip()
        except (OSError, subprocess.CalledProcessError):
            sha = ''
    return sha[:12] or 'local'


def plugin_version() -> str:
    m = re.search(r'^\s*\*\s*Version:\s*(\S+)', (PLUGIN / 'folio.php').read_text(encoding='utf-8'), re.M)
    if not m:
        sys.exit('build: no Version header in plugin/folio/folio.php')
    return m.group(1)


def render(api: str, ajax: str, login: str) -> str:
    # Porter Tech theme kit first (app/pt-theme.css, a copy of PorterTechnologies/vibecoded theme/), then Folio's own styles.
    styles = (APP / 'pt-theme.css').read_text(encoding='utf-8') + (APP / 'styles.css').read_text(encoding='utf-8')
    js = script()
    if '</script' in js.lower():
        sys.exit('build: app/js contains "</script"; split it, e.g. "<\\/script"')
    if '</style' in styles.lower():
        sys.exit('build: styles.css contains "</style"')

    # The template wraps each block as "\n/*@X*/\n", so the element text the hash covers is "\n" + text + "\n".
    js_hash = sha256_b64('\n' + js + '\n')
    css_hash = sha256_b64('\n' + styles + '\n')
    csp = ("default-src 'none'; "
           f"script-src 'sha256-{js_hash}'; "
           f"style-src 'sha256-{css_hash}'; "
           f"img-src data: {IMG_HOSTS}; "
           "connect-src 'self'; "
           "base-uri 'none'; "
           "form-action 'none'")
    config = '\n'.join(f'<meta name="folio-{k}" content="{html.escape(v, quote=True)}">'
                       for k, v in (('api', api), ('ajax', ajax), ('login', login)))
    values = {
        'BUILD': f'<!-- build {build_id()} · plugin {plugin_version()} -->',
        'CSP': f'<meta http-equiv="Content-Security-Policy" content="{csp}">',
        'CONFIG': config,
        'STYLES': styles,
        'SCRIPT': js,
    }
    template = (APP / 'index.html').read_text(encoding='utf-8')
    found = [a or b for a, b in PLACEHOLDER.findall(template)]
    if sorted(found) != sorted(values):
        sys.exit(f'build: template placeholders {sorted(found)} != {sorted(values)}')
    page = PLACEHOLDER.sub(lambda m: values[m.group(1) or m.group(2)], template)

    # Prove each hash covers its block exactly as it landed in the page.
    scripts = re.findall(r'<script>(.*?)</script>', page, flags=re.S)
    style_blocks = re.findall(r'<style>(.*?)</style>', page, flags=re.S)
    if len(scripts) != 1 or len(style_blocks) != 1:
        sys.exit(f'build: expected 1 inline script and 1 style, found {len(scripts)} and {len(style_blocks)}')
    if sha256_b64(scripts[0]) != js_hash or sha256_b64(style_blocks[0]) != css_hash:
        sys.exit('build: CSP hash does not match the inline block')
    if re.search(r'\sstyle=', page):
        sys.exit('build: inline style attributes would be blocked by the CSP')
    return page


def build_plugin(out: Path) -> None:
    shutil.copytree(PLUGIN, out, ignore=shutil.ignore_patterns('.*', '*.bak'))
    shutil.copy2(ROOT / 'LICENSE', out / 'LICENSE')
    for p in out.rglob('*.php'):
        if not p.read_text(encoding='utf-8').lstrip().startswith('<?php'):
            sys.exit(f'build: {p} does not start with <?php')


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__.split('\n\n')[0])
    ap.add_argument('--out', type=Path, default=ROOT / 'dist', help='output directory (default dist/)')
    ap.add_argument('--api', default='/wp-json/folio/v1', help='REST root the page calls')
    ap.add_argument('--ajax', default='/wp-admin/admin-ajax.php', help='admin-ajax URL (for the REST nonce)')
    ap.add_argument('--login', default='/wp-login.php', help='WordPress login URL')
    args = ap.parse_args()

    out = args.out
    if out.exists():
        shutil.rmtree(out)
    site = out / 'site'
    site.mkdir(parents=True)
    page = render(args.api, args.ajax, args.login)
    (site / 'index.html').write_text(page, encoding='utf-8', newline='\n')
    shutil.copy2(ROOT / 'LICENSE', site / 'LICENSE')
    build_plugin(out / 'plugin')

    print(f'build: dist/site/index.html {len(page.encode()):,} bytes; '
          f'dist/plugin {sum(1 for p in (out / "plugin").rglob("*") if p.is_file())} files (v{plugin_version()})')


if __name__ == '__main__':
    main()
