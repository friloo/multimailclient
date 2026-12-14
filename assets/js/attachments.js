// Anhänge-Übersicht: alle Dateien aus allen Postfächern, durchsuchbar und nach Art gefiltert.
import { h, icon, api, mount, errorToast, debounce, formatSize, formatListDate, addrShort, BASE } from './lib.js';
import { state, toggleDrawer } from './app.js';

const TYPES = [['', 'Alle'], ['pdf', 'PDF'], ['image', 'Bilder'], ['office', 'Office'], ['archive', 'Archive']];
const PAGE = 50;
const st = { q: '', type: '', account: '', items: [], total: 0, pending: 0, pane: null, seq: 0 };

export function renderAttachments(pane) {
  st.pane = pane;
  draw();
  load();
}

function fileIcon(mime) {
  if (mime === 'application/pdf') return 'file';
  if (mime.startsWith('image/')) return 'image';
  return 'paperclip';
}

export async function load(append = false) {
  const seq = ++st.seq;
  const params = new URLSearchParams({ q: st.q, type: st.type, account_id: st.account, limit: PAGE, offset: append ? st.items.length : 0 });
  try {
    const r = await api('/api/attachments?' + params);
    if (seq !== st.seq) return;
    st.items = append ? st.items.concat(r.items) : r.items;
    st.total = r.total;
    st.pending = r.pending;
    drawList();
  } catch (e) { errorToast(e); }
}

let listBox = null;
function draw() {
  const search = h('input', { type: 'search', placeholder: 'Dateiname, Betreff oder Absender …', value: st.q });
  const reload = debounce(() => { st.q = search.value.trim(); load(); }, 300);
  search.addEventListener('input', reload);
  const accounts = state.accounts.filter((a) => a.enabled);
  const accSel = accounts.length > 1 ? h('select', { 'aria-label': 'Konto', onchange: (e) => { st.account = e.target.value; load(); } },
    h('option', { value: '' }, 'Alle Konten'), accounts.map((a) => h('option', { value: a.id, selected: String(a.id) === st.account }, a.name))) : null;
  const head = h('header', { class: 'pane-head cal-head att-page-head' },
    h('button', { class: 'icon-btn only-narrow', title: 'Menü', onclick: () => toggleDrawer(true) }, icon('menu')),
    h('div', { class: 'pane-title' }, h('h1', null, 'Anhänge')),
    h('div', { class: 'seg' }, TYPES.map(([t, label]) => h('button', {
      class: 'seg-btn' + (st.type === t ? ' active' : ''),
      onclick: () => { st.type = t; draw(); load(); },
    }, label))),
    accSel);
  listBox = h('div', { class: 'att-list' });
  mount(st.pane, head, h('div', { class: 'att-search search' }, icon('search', 16), search), listBox);
  drawList();
}

function drawList() {
  if (!listBox) return;
  const acc = (id) => state.accounts.find((a) => a.id === id);
  const rows = st.items.map((a) => h('div', { class: 'att-row' },
    h('span', { class: 'att-icon' }, icon(fileIcon(a.mime), 20)),
    h('div', { class: 'att-main' },
      h('a', { class: 'att-name', href: `${BASE}/message/${a.message_id}/part/${a.part}`, title: 'Herunterladen' }, a.filename),
      h('div', { class: 'muted small att-meta' },
        h('span', { class: 'acc-dot', style: { background: acc(a.account_id)?.color || 'var(--muted)' } }),
        addrShort(a.from), ' · ',
        h('a', { href: `#/f/${a.folder_id}/${a.message_id}` }, a.subject || '(kein Betreff)'))),
    h('span', { class: 'muted small att-size' }, formatSize(a.size)),
    h('span', { class: 'muted small att-date' }, formatListDate(a.date)),
    ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'application/pdf'].includes(a.mime)
      ? h('a', { class: 'icon-btn', href: `${BASE}/message/${a.message_id}/part/${a.part}?inline=1`, target: '_blank', rel: 'noopener', title: 'Ansehen' }, icon('eye', 16)) : h('span', { class: 'att-spacer' }),
    h('a', { class: 'icon-btn', href: `${BASE}/message/${a.message_id}/part/${a.part}`, title: 'Herunterladen' }, icon('download', 16))));
  mount(listBox,
    st.pending ? h('p', { class: 'muted small att-note' }, `Ältere Nachrichten werden noch durchgesehen (${st.pending} offen) – die Liste wird nach und nach vollständig.`) : null,
    rows.length ? rows : h('p', { class: 'muted empty-note' }, st.q || st.type ? 'Keine passenden Anhänge.' : 'Noch keine Anhänge gefunden.'),
    st.items.length < st.total ? h('button', { class: 'btn att-more', onclick: () => load(true) }, `Weitere laden (${st.total - st.items.length})`) : null);
}
