// CSV export of a reader's shelves. Columns follow Goodreads' export where they overlap,
// so the file can be opened in a spreadsheet or imported elsewhere.

function csvCell(v) {
  let s = v === null || v === undefined ? '' : String(v);
  // Keep spreadsheet apps from running a review that starts with = + - @ as a formula.
  if (/^[=+\-@\t\r]/.test(s)) s = "'" + s;
  return /[",\r\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
}

function shelfCsv(entries) {
  const head = ['Title', 'Author', 'Year Published', 'Open Library ID', 'Shelf', 'My Rating',
    'My Review', 'Spoiler', 'Date Started', 'Date Read', 'Date Added'];
  const rows = entries.map((e) => [
    e.book.title,
    (e.book.authors || []).join(', '),
    e.book.year || '',
    e.book.work,
    SHELF_NAME[e.shelf] || e.shelf,
    e.rating ? e.rating / 2 : '',
    e.review || '',
    e.spoiler ? 'yes' : '',
    e.started_on || '',
    e.finished_on || '',
    (e.added || '').slice(0, 10),
  ]);
  return [head, ...rows].map((r) => r.map(csvCell).join(',')).join('\r\n') + '\r\n';
}

async function downloadCsv(btn) {
  btn.disabled = true;
  try {
    const { entries } = await api('GET', '/shelf');
    const blob = new Blob(['﻿' + shelfCsv(entries)], { type: 'text/csv;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const a = el('a', { href: url, download: `folio-shelves-${new Date().toISOString().slice(0, 10)}.csv` });
    document.body.append(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 10000);
    toast(`Exported ${entries.length} book${entries.length === 1 ? '' : 's'}.`);
  } catch (e) {
    toast(e.message, true);
  } finally {
    btn.disabled = false;
  }
}
