// Postfach aufräumen: größte Absender, größte Nachrichten, ältere Nachrichten gesammelt archivieren oder löschen.
import { h, icon, api, post, mount, toast, errorToast, confirmDialog, formatSize, formatListDate, LOCALE, t } from './lib.js';
import { state, toggleDrawer, applyCounts } from './app.js';

const msgs = (n) => `${Number(n).toLocaleString(LOCALE)} ${n === 1 ? 'Nachricht' : 'Nachrichten'}`;

const st = { account: '', sort: 'size', pane: null, data: null };

export function renderCleanup(pane) {
  st.pane = pane;
  draw();
  load();
}

export async function load() {
  const params = new URLSearchParams({ account_id: st.account, sort: st.sort });
  try {
    st.data = await api('/api/cleanup?' + params);
    draw();
  } catch (e) { errorToast(e); }
}

const accName = (id) => state.accounts.find((a) => a.id === id)?.name || '';

/** Alle Treffer einer Suche in Blöcken von höchstens 5000 bearbeiten. */
async function bulk(view, q, action, label) {
  let total = 0;
  for (let round = 0; round < 20; round++) {
    const sel = { view, q };
    if (st.account) sel.account_id = Number(st.account);
    let r;
    try { r = await post('/api/messages/action', { select: sel, action }); } catch (e) {
      if (/Keine Nachrichten/.test(e.message)) break;
      errorToast(e); break;
    }
    applyCounts(r);
    total += r.count;
    if (r.count < 5000) break;
  }
  toast(total ? `${msgs(total)} ${label}.` : 'Nichts zu tun.', 'success', 5000);
  load();
}

function draw() {
  const d = st.data;
  const accounts = state.accounts.filter((a) => a.enabled);
  const accSel = accounts.length > 1 ? h('select', { 'aria-label': 'Konto', onchange: (e) => { st.account = e.target.value; load(); } },
    h('option', { value: '' }, 'Alle Konten'), accounts.map((a) => h('option', { value: a.id, selected: String(a.id) === st.account }, a.name))) : null;
  const head = h('header', { class: 'pane-head cal-head' },
    h('button', { class: 'icon-btn only-narrow', title: 'Menü', onclick: () => toggleDrawer(true) }, icon('menu')),
    h('div', { class: 'pane-title' }, h('h1', null, 'Aufräumen'),
      d ? h('small', null, `${msgs(d.total.count)} · ${formatSize(d.total.bytes)} (ohne Papierkorb und Spam)`) : null),
    accSel);
  if (!d) { mount(st.pane, head, h('div', { class: 'list-loading' }, h('div', { class: 'spinner' }))); return; }
  mount(st.pane, head, h('div', { class: 'cleanup-page' }, oldCard(d), sendersCard(d), largestCard(d)));
}

function oldCard(d) {
  const months = h('select', null, [[3, '3 Monate'], [6, '6 Monate'], [12, '1 Jahr'], [24, '2 Jahre'], [60, '5 Jahre']].map(([v, l]) => h('option', { value: v, selected: v === 12 }, l)));
  const scope = h('select', { 'aria-label': 'Ordner' }, h('option', { value: 'inbox' }, 'in den Posteingängen'), h('option', { value: 'all' }, 'in allen Ordnern'));
  const onlyRead = h('input', { type: 'checkbox', checked: true });
  const keepFlagged = h('input', { type: 'checkbox', checked: true });
  const info = h('div', { class: 'cleanup-preview muted' }, '…');
  const archiveBtn = h('button', { class: 'btn', disabled: true }, icon('archive', 16), 'Archivieren');
  const deleteBtn = h('button', { class: 'btn btn-danger-outline', disabled: true }, icon('trash', 16), 'In den Papierkorb');
  let prev = null;
  const preview = async () => {
    const p = new URLSearchParams({ months: months.value, scope: scope.value, only_read: onlyRead.checked ? '1' : '0', keep_flagged: keepFlagged.checked ? '1' : '0', account_id: st.account });
    mount(info, '…');
    try {
      prev = await api('/api/cleanup/old?' + p);
      mount(info, prev.count
        ? h('span', null, h('strong', null, `${prev.capped ? 'Mindestens ' : ''}${msgs(prev.count)}`), ` · ${formatSize(prev.bytes)}`)
        : 'Keine passenden Nachrichten.');
      archiveBtn.disabled = !prev.count || scope.value !== 'inbox';
      archiveBtn.title = scope.value !== 'inbox' ? t('Archivieren nur aus den Posteingängen') : '';
      deleteBtn.disabled = !prev.count;
    } catch (e) { mount(info, h('span', { class: 'error-text' }, e.message)); }
  };
  [months, scope, onlyRead, keepFlagged].forEach((x) => x.addEventListener('change', preview));
  const run = async (action) => {
    if (!prev?.count) return;
    const verb = action === 'archive' ? 'archivieren' : 'in den Papierkorb verschieben';
    if (!(await confirmDialog('Ältere Nachrichten aufräumen?', `${msgs(prev.count)} ${verb}? Das geschieht auf dem Mailserver und kann bei vielen Nachrichten etwas dauern.`, { okLabel: action === 'archive' ? 'Archivieren' : 'Verschieben', danger: action !== 'archive' }))) return;
    archiveBtn.disabled = deleteBtn.disabled = true;
    await bulk(prev.view, prev.q, action, action === 'archive' ? 'archiviert' : 'in den Papierkorb verschoben');
  };
  archiveBtn.onclick = () => run('archive');
  deleteBtn.onclick = () => run('delete');
  setTimeout(preview, 0);
  const ageText = d.age['1y'].count
    ? `${msgs(d.age['1y'].count)} (${formatSize(d.age['1y'].bytes)}) ${d.age['1y'].count === 1 ? 'ist' : 'sind'} älter als ein Jahr` + (d.age['2y'].count ? `, ${d.age['2y'].count.toLocaleString(LOCALE)} älter als zwei Jahre.` : '.')
    : 'Keine Nachricht ist älter als ein Jahr.';
  return h('section', { class: 'card' }, h('h3', null, 'Ältere Nachrichten'),
    h('p', { class: 'muted' }, ageText),
    h('div', { class: 'cleanup-form' },
      h('label', { class: 'inline-field' }, 'Älter als', months), scope,
      h('label', { class: 'check' }, onlyRead, h('span', null, 'nur gelesene')),
      h('label', { class: 'check' }, keepFlagged, h('span', null, 'markierte behalten'))),
    info,
    h('div', { class: 'btn-row' }, archiveBtn, deleteBtn));
}

function sendersCard(d) {
  const max = Math.max(1, ...d.senders.map((s) => (st.sort === 'count' ? s.count : s.bytes)));
  const sortSel = h('div', { class: 'seg' }, [['size', 'nach Größe'], ['count', 'nach Anzahl']].map(([k, l]) =>
    h('button', { class: 'seg-btn' + (st.sort === k ? ' active' : ''), onclick: () => { st.sort = k; load(); } }, l)));
  const rows = d.senders.map((s) => {
    const q = 'sender:' + s.email;
    return h('div', { class: 'cleanup-row' },
      h('div', { class: 'grow' },
        h('div', null, h('strong', null, s.name || s.email), s.name ? h('span', { class: 'muted small' }, ' ' + s.email) : null,
          s.newsletter ? h('span', { class: 'pill muted' }, 'Newsletter') : null),
        h('div', { class: 'quota-track' }, h('div', { class: 'quota-fill', style: { width: Math.round(((st.sort === 'count' ? s.count : s.bytes) / max) * 100) + '%' } })),
        h('div', { class: 'muted small' }, `${msgs(s.count)} · ${formatSize(s.bytes)}` + (s.unread ? ` · ${s.unread} ungelesen` : '') + (s.last ? ' · zuletzt ' + formatListDate(s.last) : ''))),
      h('div', { class: 'rule-btns' },
        h('a', { class: 'btn btn-small', href: '#/q/' + encodeURIComponent(q) }, 'Anzeigen'),
        h('button', { class: 'icon-btn small', title: 'Alle aus den Posteingängen archivieren', onclick: async () => {
          if (!(await confirmDialog('Archivieren?', `Alle Nachrichten von ${s.email} aus den Posteingängen archivieren?`, { okLabel: 'Archivieren' }))) return;
          bulk('inbox', q, 'archive', 'archiviert');
        } }, icon('archive', 16)),
        h('button', { class: 'icon-btn small', title: 'Alle in den Papierkorb', onclick: async () => {
          if (!(await confirmDialog('In den Papierkorb?', `${s.count === 1 ? 'Die Nachricht' : `Alle ${s.count} Nachrichten`} von ${s.email} in den Papierkorb verschieben?`, { okLabel: 'Verschieben', danger: true }))) return;
          bulk('all', q, 'delete', 'in den Papierkorb verschoben');
        } }, icon('trash', 16))));
  });
  return h('section', { class: 'card' }, h('div', { class: 'card-head-row' }, h('h3', null, 'Größte Absender'), sortSel),
    rows.length ? h('div', { class: 'cleanup-list' }, rows) : h('p', { class: 'muted' }, 'Noch keine Nachrichten.'));
}

function largestCard(d) {
  const rows = d.largest.map((m) => h('a', { class: 'cleanup-row', href: '#/v/all/' + m.id },
    h('span', { class: 'att-icon' }, icon(m.has_attachments ? 'paperclip' : 'mail', 18)),
    h('div', { class: 'grow' },
      h('div', null, h('strong', null, m.subject || '(ohne Betreff)')),
      h('div', { class: 'muted small' }, `${m.from.name || m.from.email} · ${formatListDate(m.date)} · ${m.folder}` + (state.accounts.length > 1 ? ' · ' + accName(m.account_id) : ''))),
    h('span', { class: 'cleanup-size' }, formatSize(m.size))));
  return h('section', { class: 'card' }, h('h3', null, 'Größte Nachrichten'),
    h('p', { class: 'muted small' }, 'Große Anhänge lassen sich vorher in der Anhänge-Übersicht herunterladen.'),
    rows.length ? h('div', { class: 'cleanup-list' }, rows) : h('p', { class: 'muted' }, 'Noch keine Nachrichten.'));
}
