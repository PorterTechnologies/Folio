// Router and start-up. Routes live in the hash so the static page needs no server rewrites:
//   #/  #/shelf/<shelf>  #/search?q=&page=  #/book/<OL…W>  #/u/<handle>  #/settings

function parseRoute() {
  const h = location.hash.replace(/^#\/?/, '');
  const [path, query] = h.split('?');
  const qs = new URLSearchParams(query || '');
  const parts = path.split('/').filter(Boolean).map((p) => { try { return decodeURIComponent(p); } catch { return p; } });
  const [name = '', arg = ''] = parts;
  if (name === 'book' && /^OL[1-9]\d{0,11}W$/.test(arg)) return { name: 'book', arg };
  if (name === 'u' && /^[A-Za-z0-9_]{3,30}$/.test(arg)) return { name: 'profile', arg: arg.toLowerCase() };
  if (name === 'shelf') return { name: 'shelf', arg };
  if (name === 'search') return { name: 'search', arg: qs.get('q') || '', page: qs.get('page') };
  if (name === 'settings') return { name: 'settings' };
  return { name: 'home' };
}

function route() {
  const r = parseRoute();
  state.route = r;
  renderNav();
  // Public pages work signed out; everything else needs an account.
  if (r.name === 'book') return viewBook(r.arg);
  if (r.name === 'profile') return viewProfile(r.arg);
  if (!state.me) return viewLanding();
  if (r.name === 'search') return viewSearch(r.arg, r.page);
  if (r.name === 'settings') return viewSettings();
  if (r.name === 'shelf') return viewShelf(r.arg);
  return viewShelf(state.me.counts && state.me.counts.reading ? 'reading' : (state.me.counts && state.me.counts.want ? 'want' : 'reading'));
}

window.addEventListener('hashchange', () => {
  route();
  $main().focus({ preventScroll: true });
  window.scrollTo(0, 0);
});

(async function start() {
  if (await fetchNonce()) {
    try {
      state.me = await api('GET', '/me');
    } catch (e) {
      state.me = null;
      if (e.status !== 401) toast(e.message, true);
    }
  }
  route();
})();
