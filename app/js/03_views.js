// Views. Each one renders into <main> and owns its own loading and error states.

function setTitle(t) {
  document.title = t ? `${t} · Folio` : 'Folio · your reading shelves';
}

function renderNav() {
  const nav = document.getElementById('nav');
  const cur = (state.route || {}).name;
  const link = (href, text, name) => el('a', { href, text, 'aria-current': cur === name ? 'page' : null });
  if (state.me) {
    nav.replaceChildren(
      link('#/shelf/reading', 'Shelves', 'shelf'),
      link('#/search', 'Search', 'search'),
      link('#/settings', 'Profile', 'settings'),
      el('a', { href: logoutUrl(), text: 'Sign out' }));
  } else {
    nav.replaceChildren(el('a', { href: loginUrl(), text: 'Sign in' }));
  }
}

// ---------- Landing (signed out) ----------
function viewLanding() {
  setTitle('');
  mount(el('section', { class: 'lead' },
    el('h1', { text: 'Your reading, on your shelves.' }),
    el('p', { text: 'Folio keeps track of what you want to read, what you’re reading and what you thought of it.' }),
    el('ul', {},
      el('li', { text: 'Shelves for want to read, reading, read and did not finish' }),
      el('li', { text: 'Half-star ratings and short reviews, with spoiler tags' }),
      el('li', { text: 'Private by default. Share a public profile only if you want to' }),
      el('li', { text: 'Export everything as a CSV whenever you like' })),
    el('p', {}, el('a', { class: 'btn primary', href: loginUrl(), text: 'Sign in to start' })),
    el('p', { class: 'meta', text: 'Folio uses your PorterTech.llc account. No ads, no tracking scripts.' })));
}

// ---------- Shelves ----------
async function viewShelf(shelf) {
  if (!SHELF_NAME[shelf]) shelf = 'reading';
  setTitle(SHELF_NAME[shelf]);
  const counts = (state.me && state.me.counts) || {};
  const tabs = el('ul', { class: 'tabs' }, SHELVES.map(([k, name]) => el('li', {},
    el('a', { href: `#/shelf/${k}`, 'aria-current': k === shelf ? 'page' : null }, name, el('b', { text: counts[k] || 0 })))));
  const exportBtn = el('button', { class: 'btn', type: 'button', text: 'Export CSV' });
  exportBtn.addEventListener('click', () => downloadCsv(exportBtn));
  const list = el('div', {}, el('p', { class: 'loading', text: 'Loading…' }));
  mount(el('div', { class: 'row' }, el('h1', { text: 'Your shelves' }), exportBtn), tabs, list);

  try {
    const { entries } = await api('GET', `/shelf?shelf=${shelf}`);
    if (!entries.length) {
      list.replaceChildren(el('p', { class: 'empty' }, 'Nothing here yet. ', el('a', { href: '#/search', text: 'Find a book' }), ' to add.'));
      return;
    }
    list.replaceChildren(el('ul', { class: 'list' }, entries.map((e) => el('li', {}, entryCard(e)))));
  } catch (e) {
    list.replaceChildren(errorView(e, () => viewShelf(shelf)));
  }
}

function entryCard(e, opts = {}) {
  const b = e.book;
  const review = e.review
    ? (e.spoiler && !opts.own ? spoilerText(e.review, 'snip') : el('p', { class: 'snip', text: e.review.length > 280 ? e.review.slice(0, 280) + '…' : e.review }))
    : null;
  return el('article', { class: 'card' },
    el('a', { href: bookLink(b), 'aria-hidden': 'true', tabindex: '-1' }, cover(b)),
    el('div', {},
      el('h3', {}, el('a', { href: bookLink(b), text: b.title })),
      el('p', { class: 'by', text: authors(b) + (b.year ? ` · ${b.year}` : '') }),
      el('div', { class: 'row' },
        opts.showShelf ? el('span', { class: 'pill', text: SHELF_NAME[e.shelf] }) : null,
        e.rating ? el('span', { class: 'stars', title: starsLabel(e.rating), 'aria-label': starsLabel(e.rating), text: stars(e.rating) }) : null,
        e.spoiler && e.review && opts.own ? el('span', { class: 'pill', text: 'Spoilers' }) : null),
      review));
}

function spoilerText(text, cls) {
  const p = el('p', { class: `${cls} spoiler`, text, 'aria-hidden': 'true' });
  const btn = el('button', { class: 'btn', type: 'button', text: 'Show spoiler review' });
  btn.addEventListener('click', () => { p.classList.remove('spoiler'); p.removeAttribute('aria-hidden'); btn.remove(); });
  return el('div', {}, btn, p);
}

// ---------- Search ----------
let lastSearch = { q: '', page: 1 };

function viewSearch(q, page) {
  setTitle('Search');
  q = (q || '').trim();
  page = Math.max(1, parseInt(page, 10) || 1);
  const input = el('input', { type: 'search', name: 'q', placeholder: 'Title, author or ISBN', 'aria-label': 'Search books', autocomplete: 'off', enterkeyhint: 'search', minlength: '2', maxlength: '200' });
  input.value = q;
  const form = el('form', { class: 'searchbar', role: 'search', on: { submit(ev) {
    ev.preventDefault();
    const v = input.value.trim();
    if (v.length < 2) { toast('Type at least two letters.', true); return; }
    location.hash = `#/search?q=${encodeURIComponent(v)}`;
  } } }, input, el('button', { class: 'btn primary', type: 'submit', text: 'Search' }));
  const out = el('div', {});
  mount(el('h1', { text: 'Find a book' }), form, out);
  if (!q) { input.focus(); out.append(el('p', { class: 'empty', text: 'Search Open Library’s catalog of millions of books.' })); return; }
  runSearch(q, page, out);
}

async function runSearch(q, page, out) {
  lastSearch = { q, page };
  out.replaceChildren(el('p', { class: 'loading', text: 'Searching…' }));
  try {
    const data = await api('GET', `/search?q=${encodeURIComponent(q)}&page=${page}`);
    if (lastSearch.q !== q || lastSearch.page !== page) return; // A newer search replaced this one.
    if (!data.results.length) { out.replaceChildren(el('p', { class: 'empty', text: `No books found for “${q}”.` })); return; }
    const shown = (page - 1) * 20 + data.results.length;
    out.replaceChildren(
      el('p', { class: 'meta', text: `${data.total.toLocaleString()} result${data.total === 1 ? '' : 's'}` }),
      el('ul', { class: 'list' }, data.results.map((b) => el('li', {}, resultCard(b)))),
      el('div', { class: 'row more' },
        page > 1 ? el('a', { class: 'btn', href: `#/search?q=${encodeURIComponent(q)}&page=${page - 1}`, text: 'Previous' }) : null,
        data.total > shown && page < 50 ? el('a', { class: 'btn', href: `#/search?q=${encodeURIComponent(q)}&page=${page + 1}`, text: 'Next' }) : null));
  } catch (e) {
    out.replaceChildren(errorView(e, () => runSearch(q, page, out)));
  }
}

function resultCard(b) {
  const pick = el('select', { 'aria-label': `Shelf for ${b.title}` },
    el('option', { value: '', text: b.my_shelf ? 'Remove from shelves' : 'Add to shelf…', selected: !b.my_shelf }),
    SHELVES.map(([k, name]) => el('option', { value: k, text: name, selected: b.my_shelf === k })));
  pick.addEventListener('change', async () => {
    const v = pick.value;
    pick.disabled = true;
    try {
      if (v) {
        await api('POST', `/shelf/${b.work}`, { shelf: v });
        toast(`Added to ${SHELF_NAME[v]}.`);
      } else if (b.my_shelf) {
        await api('DELETE', `/shelf/${b.work}`);
        toast('Removed from your shelves.');
      }
      b.my_shelf = v || null;
      pick.options[0].textContent = b.my_shelf ? 'Remove from shelves' : 'Add to shelf…';
      refreshCounts();
    } catch (e) {
      toast(e.message, true);
      pick.value = b.my_shelf || '';
    } finally {
      pick.disabled = false;
    }
  });
  return el('article', { class: 'card' },
    el('a', { href: bookLink(b), 'aria-hidden': 'true', tabindex: '-1' }, cover(b)),
    el('div', {},
      el('h3', {}, el('a', { href: bookLink(b), text: b.title })),
      el('p', { class: 'by', text: authors(b) + (b.year ? ` · ${b.year}` : '') }),
      el('div', { class: 'row' }, pick)));
}

async function refreshCounts() {
  try { state.me = await api('GET', '/me'); } catch { /* keep old counts */ }
}

// ---------- Book page ----------
async function viewBook(work) {
  setTitle('Book');
  mount(el('p', { class: 'loading', text: 'Loading the book…' }));
  let data;
  try {
    data = await api('GET', `/books/${work}`);
  } catch (e) {
    if (e.status === 404 && !state.me) {
      mount(el('p', { class: 'empty' }, 'No one on Folio has shelved this book yet. ', el('a', { href: loginUrl(), text: 'Sign in' }), ' to add it.'));
    } else {
      mount(errorView(e, () => viewBook(work)));
    }
    return;
  }
  const b = data.book;
  setTitle(b.title);
  const s = data.stats;
  const head = el('section', { class: 'book' },
    cover(b, true),
    el('div', {},
      el('h1', { text: b.title }),
      el('p', { class: 'by', text: authors(b) + (b.year ? ` · first published ${b.year}` : '') }),
      el('p', { class: 'stats' },
        s.ratings ? el('span', { class: 'stars', 'aria-label': `Average ${s.average} out of 5`, text: stars(Math.round(s.average * 2)) }) : null,
        s.ratings ? ` ${s.average.toFixed(2)} from ${s.ratings} rating${s.ratings === 1 ? '' : 's'} · ` : 'No ratings yet · ',
        `${s.readers} reader${s.readers === 1 ? '' : 's'} on Folio`),
      el('p', {}, el('a', { href: `https://openlibrary.org/works/${b.work}`, target: '_blank', rel: 'noopener noreferrer', text: 'See on Open Library' }))));

  const editor = state.me
    ? entryEditor(b, data.mine)
    : el('div', { class: 'panel' }, el('a', { class: 'btn primary', href: loginUrl(), text: 'Sign in to shelve this book' }));

  const reviews = el('section', {}, el('h2', { text: 'Reviews' }),
    data.reviews.length
      ? data.reviews.map((r) => el('article', { class: 'review' },
        el('div', { class: 'row' },
          el('a', { href: `#/u/${r.handle}`, text: `@${r.handle}` }),
          r.rating ? el('span', { class: 'stars', 'aria-label': starsLabel(r.rating), text: stars(r.rating) }) : null,
          el('span', { class: 'meta', text: SHELF_NAME[r.shelf] })),
        r.spoiler ? spoilerText(r.review, '') : el('p', { text: r.review })))
      : el('p', { class: 'empty', text: 'No public reviews yet.' }));
  mount(head, editor, reviews);
}

function entryEditor(book, mine) {
  const cur = mine || { shelf: '', rating: null, review: '', spoiler: false, started_on: null, finished_on: null };
  const radios = SHELVES.map(([k, name]) => {
    const input = el('input', { type: 'radio', name: 'shelf', value: k, checked: cur.shelf === k });
    return el('label', {}, input, el('span', { text: name }));
  });
  const shelfSet = el('fieldset', { class: 'shelfpick' }, el('legend', { text: 'Shelf' }), radios);

  const rating = el('input', { type: 'range', min: '0', max: '10', step: '1', id: 'f-rating', 'aria-describedby': 'f-rating-out' });
  rating.value = String(cur.rating || 0);
  const out = el('output', { id: 'f-rating-out', for: 'f-rating' });
  const showRating = () => {
    const v = +rating.value;
    out.textContent = v ? `${stars(v)} ${v / 2}` : 'Not rated';
    rating.setAttribute('aria-valuetext', starsLabel(v));
  };
  rating.addEventListener('input', showRating);
  showRating();

  const review = el('textarea', { id: 'f-review', maxlength: String(REVIEW_MAX), placeholder: 'What did you think? (optional)' });
  review.value = cur.review || '';
  const counter = el('span', { class: 'counter' });
  const count = () => {
    const n = review.value.length;
    counter.textContent = `${n} / ${REVIEW_MAX}`;
    counter.classList.toggle('over', n > REVIEW_MAX);
  };
  review.addEventListener('input', count);
  count();

  const spoiler = el('input', { type: 'checkbox', id: 'f-spoiler', checked: !!cur.spoiler });
  const started = el('input', { type: 'date', id: 'f-started' });
  started.value = cur.started_on || '';
  const finished = el('input', { type: 'date', id: 'f-finished' });
  finished.value = cur.finished_on || '';

  const save = el('button', { class: 'btn primary', type: 'submit', text: mine ? 'Save changes' : 'Add to shelf' });
  const remove = mine ? el('button', { class: 'btn danger', type: 'button', text: 'Remove from shelves' }) : null;
  const msg = el('p', { class: 'err', role: 'alert' });

  const form = el('form', { class: 'panel', 'aria-label': 'Your shelf entry' },
    el('h2', { text: mine ? 'On your shelves' : 'Add to your shelves' }),
    shelfSet,
    el('div', { class: 'field' }, el('label', { for: 'f-rating', text: 'Your rating (half stars)' }), el('div', { class: 'rate' }, rating, out)),
    el('div', { class: 'field' }, el('label', { for: 'f-review' }, 'Short review ', counter), review),
    el('div', { class: 'field' }, el('label', { class: 'check' }, spoiler, 'Contains spoilers')),
    el('div', { class: 'field dates' },
      el('div', {}, el('label', { for: 'f-started', text: 'Started' }), started),
      el('div', {}, el('label', { for: 'f-finished', text: 'Finished' }), finished)),
    msg,
    el('div', { class: 'row' }, save, remove));

  form.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const picked = form.querySelector('input[name=shelf]:checked');
    if (!picked) { msg.textContent = 'Pick a shelf first.'; return; }
    msg.textContent = '';
    save.disabled = true;
    try {
      await api('POST', `/shelf/${book.work}`, {
        shelf: picked.value,
        rating: +rating.value || null,
        review: review.value.trim() || null,
        spoiler: spoiler.checked,
        started_on: started.value || null,
        finished_on: finished.value || null,
      });
      toast('Saved.');
      await refreshCounts();
      viewBook(book.work);
    } catch (e) {
      msg.textContent = e.message;
      save.disabled = false;
    }
  });
  if (remove) {
    remove.addEventListener('click', async () => {
      remove.disabled = true;
      try {
        await api('DELETE', `/shelf/${book.work}`);
        toast('Removed from your shelves.');
        await refreshCounts();
        viewBook(book.work);
      } catch (e) {
        msg.textContent = e.message;
        remove.disabled = false;
      }
    });
  }
  return form;
}

// ---------- Public profile ----------
async function viewProfile(handle) {
  setTitle(`@${handle}`);
  mount(el('p', { class: 'loading', text: 'Loading…' }));
  try {
    const p = await api('GET', `/users/${encodeURIComponent(handle)}`);
    const own = state.me && state.me.handle === p.handle;
    const groups = SHELVES.map(([k, name]) => {
      const items = p.entries.filter((e) => e.shelf === k);
      return items.length ? el('section', {}, el('h2', { text: `${name} (${items.length})` }),
        el('ul', { class: 'list' }, items.map((e) => el('li', {}, entryCard(e))))) : null;
    });
    mount(
      el('h1', { text: `@${p.handle}` }),
      own && !p.public ? el('p', { class: 'panel' }, 'Only you can see this page. ', el('a', { href: '#/settings', text: 'Make it public' }), ' to share it.') : null,
      el('p', { class: 'meta', text: SHELVES.map(([k, name]) => `${p.counts[k]} ${name.toLowerCase()}`).join(' · ') }),
      p.entries.length ? groups : el('p', { class: 'empty', text: 'No books shelved yet.' }));
  } catch (e) {
    mount(e.status === 404 ? el('p', { class: 'empty', text: 'There’s no public profile with that handle.' }) : errorView(e, () => viewProfile(handle)));
  }
}

// ---------- Settings ----------
function viewSettings() {
  setTitle('Profile');
  const me = state.me;
  const handle = el('input', { type: 'text', id: 'f-handle', autocomplete: 'off', autocapitalize: 'none', spellcheck: 'false', maxlength: '30', pattern: '[A-Za-z0-9_]{3,30}', placeholder: 'e.g. connor_reads' });
  handle.value = me.handle || '';
  const pub = el('input', { type: 'checkbox', id: 'f-public', checked: !!me.public });
  const msg = el('p', { class: 'err', role: 'alert' });
  const save = el('button', { class: 'btn primary', type: 'submit', text: 'Save' });
  const link = el('p', {});
  const showLink = () => link.replaceChildren(state.me.handle
    ? el('a', { href: `#/u/${state.me.handle}`, text: state.me.public ? 'View your public profile' : 'Preview your profile' })
    : '');
  showLink();

  const form = el('form', { class: 'panel' },
    el('h1', { text: 'Your profile' }),
    el('p', { class: 'meta', text: `Signed in as ${me.display_name}. Your name and email are never shown on Folio.` }),
    el('div', { class: 'field' }, el('label', { for: 'f-handle', text: 'Handle (3 to 30 letters, numbers or underscores)' }), handle),
    el('div', { class: 'field' }, el('label', { class: 'check' }, pub, 'Public profile: anyone can see your shelves, ratings and reviews (not your reading dates)')),
    el('p', { class: 'meta', text: 'Private profiles still count toward a book’s average rating, without your name.' }),
    msg,
    el('div', { class: 'row' }, save),
    link,
    el('h2', { text: 'Your data' }),
    el('p', { class: 'meta', text: 'Download every book on your shelves, with ratings, reviews and dates.' }));
  const exportBtn = el('button', { class: 'btn', type: 'button', text: 'Export CSV' });
  exportBtn.addEventListener('click', () => downloadCsv(exportBtn));
  form.append(exportBtn);

  form.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    msg.textContent = '';
    save.disabled = true;
    try {
      const body = { handle: handle.value.trim() };
      if (body.handle || !pub.checked) body.public = pub.checked;
      state.me = await api('POST', '/me', body);
      handle.value = state.me.handle || '';
      pub.checked = state.me.public;
      showLink();
      toast('Profile saved.');
    } catch (e) {
      msg.textContent = e.message;
    } finally {
      save.disabled = false;
    }
  });
  mount(form);
}
