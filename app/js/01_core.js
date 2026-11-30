// Folio · Copyright (C) 2026 Porter Tech LLC · SPDX-License-Identifier: AGPL-3.0-or-later
// Core: config, DOM helpers, API client, formatting. Every piece of user or book text goes
// into the page through textContent, never innerHTML.

const meta = (name) => (document.querySelector(`meta[name="${name}"]`) || {}).content || '';
const CFG = {
  api: meta('folio-api') || '/wp-json/folio/v1',
  ajax: meta('folio-ajax') || '/wp-admin/admin-ajax.php',
  login: meta('folio-login') || '/wp-login.php',
};
const SHELVES = [
  ['want', 'Want to read'],
  ['reading', 'Reading'],
  ['read', 'Read'],
  ['dnf', 'Did not finish'],
];
const SHELF_NAME = Object.fromEntries(SHELVES);
const REVIEW_MAX = 2000;

const state = { me: null, nonce: '', route: null };

/** el('a', {class:'x', href:'#', on:{click(){}}}, 'text', child) */
function el(tag, props, ...kids) {
  const n = document.createElement(tag);
  for (const [k, v] of Object.entries(props || {})) {
    if (v === null || v === undefined || v === false) continue;
    if (k === 'class') n.className = v;
    else if (k === 'text') n.textContent = v;
    else if (k === 'on') for (const [ev, fn] of Object.entries(v)) n.addEventListener(ev, fn);
    else if (k in n && typeof v !== 'string') n[k] = v;
    else n.setAttribute(k, v === true ? '' : String(v));
  }
  for (const kid of kids.flat()) {
    if (kid === null || kid === undefined || kid === false) continue;
    n.append(kid instanceof Node ? kid : document.createTextNode(String(kid)));
  }
  return n;
}

const $main = () => document.getElementById('main');
function mount(...nodes) {
  const m = $main();
  m.replaceChildren(...nodes.flat().filter(Boolean));
}

let toastTimer = 0;
function toast(msg, isErr) {
  const t = document.getElementById('toast');
  t.textContent = msg;
  t.className = 'toast on' + (isErr ? ' err' : '');
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { t.className = 'toast'; }, isErr ? 6000 : 2600);
}

class ApiError extends Error {
  constructor(status, code, message, params) {
    super(message || 'Something went wrong.');
    this.status = status;
    this.code = code || '';
    this.params = params || {};
  }
}

/** Ask WordPress for a REST nonce. Answers only for a signed-in browser. */
async function fetchNonce() {
  try {
    const r = await fetch(`${CFG.ajax}?action=rest-nonce`, { credentials: 'same-origin', cache: 'no-store' });
    const t = (await r.text()).trim();
    state.nonce = r.ok && /^[a-f0-9]{10}$/.test(t) ? t : '';
  } catch {
    state.nonce = '';
  }
  return state.nonce;
}

async function api(method, path, body, retried) {
  const headers = { Accept: 'application/json' };
  if (state.nonce) headers['X-WP-Nonce'] = state.nonce;
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  let r;
  try {
    r = await fetch(CFG.api + path, {
      method,
      headers,
      credentials: 'same-origin',
      cache: 'no-store',
      body: body === undefined ? undefined : JSON.stringify(body),
    });
  } catch {
    throw new ApiError(0, 'network', 'Could not reach PorterTech.llc. Check your connection.');
  }
  let data = null;
  try { data = await r.json(); } catch { /* empty or non-JSON body */ }
  // Nonces expire after a day; get a fresh one once and retry.
  if (r.status === 403 && data && data.code === 'rest_cookie_invalid_nonce' && !retried) {
    await fetchNonce();
    return api(method, path, body, true);
  }
  if (!r.ok) {
    const d = data || {};
    const params = (d.data && d.data.params) || {};
    const first = Object.values(params)[0];
    throw new ApiError(r.status, d.code, (typeof first === 'string' && first) || d.message, params);
  }
  return data;
}

function loginUrl() {
  return `${CFG.login}?redirect_to=${encodeURIComponent(location.href)}`;
}
function logoutUrl() {
  return `${CFG.login}?action=logout&redirect_to=${encodeURIComponent(location.pathname)}`;
}

/** 1..10 half-stars to "★★★½☆". */
function stars(r) {
  if (!r) return '';
  const full = Math.floor(r / 2);
  return '★'.repeat(full) + (r % 2 ? '½' : '') + '☆'.repeat(5 - full - (r % 2));
}
function starsLabel(r) {
  return r ? `${r / 2} out of 5 stars` : 'Not rated';
}

function cover(book, big) {
  const cls = 'cover' + (big ? ' big' : '');
  if (book.cover) {
    return el('img', {
      class: cls,
      src: `https://covers.openlibrary.org/b/id/${encodeURIComponent(book.cover)}-${big ? 'L' : 'M'}.jpg`,
      alt: '',
      loading: 'lazy',
      decoding: 'async',
      referrerPolicy: 'no-referrer',
      width: big ? 140 : 64,
      height: big ? 210 : 96,
    });
  }
  const initials = (book.title || '?').split(/\s+/).slice(0, 2).map((w) => w[0] || '').join('').toUpperCase();
  return el('div', { class: cls, 'aria-hidden': 'true', text: initials });
}

function authors(book) {
  return (book.authors || []).join(', ') || 'Unknown author';
}

function bookLink(book) {
  return `#/book/${book.work}`;
}

function errorView(err, retry) {
  return el('div', { class: 'panel' },
    el('p', { class: 'err', text: err.message }),
    retry ? el('button', { class: 'btn', type: 'button', text: 'Try again', on: { click: retry } }) : null);
}
