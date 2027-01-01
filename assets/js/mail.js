// MultiMailClient – Nachrichtenliste und Lesebereich.
import {
  h, icon, api, post, mount, toast, actionToast, errorToast, BASE, modal, popupMenu, confirmDialog, promptDialog,
  formatListDate, formatFullDate, formatSize, addrText, addrShort, initials, colorFor, linkifyText, debounce,
  formatWhen, timePresets, pickDateTime, pullToRefresh, announce, t, LANG,
} from './lib.js';
import { state, ui, applyCounts, viewHref, viewTitle, toggleDrawer, syncNow, accountById, folderById, isDark, toggleDensity, drawDensityBtn } from './app.js';
import { openCompose, quickReply, textToHtml } from './compose.js';
import { openRuleEditor } from './settings-rules.js';
import { canPreview, openLightbox } from './lightbox.js';
import { showEvent, rsvpButtons, whenText, editEvent } from './calendar.js';
import { POPOUT, broadcast, openWindow, closeWindow } from './popout.js';

const list = { items: [], total: 0, offset: 0, loading: false, selected: new Set(), key: '', abort: null, allMatching: false };
let current = null;

// ---------------------------------------------------------------- Liste
export function renderList(pane) {
  const { title, sub } = viewTitle();
  const search = h('input', { type: 'search', placeholder: 'Suchen …  (von:, ist:ungelesen, hat:anhang, älter_als:30d)', value: state.query, 'aria-label': 'Suchen' });
  const sort = h('select', { class: 'scope sort', title: 'Sortierung der Treffer', hidden: !state.query, onchange: (e) => { state.querySort = e.target.value; if (state.query) loadList(true); } },
    h('option', { value: 'date', selected: state.querySort !== 'relevance' }, 'Neueste'),
    h('option', { value: 'relevance', selected: state.querySort === 'relevance' }, 'Relevanz'));
  const onSearch = debounce(() => { state.query = search.value.trim(); sort.hidden = !state.query; loadList(true); }, 350);
  search.addEventListener('input', onSearch);
  search.addEventListener('keydown', (e) => { if (e.key === 'Escape') { search.value = ''; state.query = ''; sort.hidden = true; loadList(true); search.blur(); } });

  const scope = h('select', { class: 'scope', title: 'Suchbereich', onchange: (e) => { state.queryScope = e.target.value; if (state.query) loadList(true); } },
    h('option', { value: 'all', selected: state.queryScope === 'all' }, 'Überall'),
    h('option', { value: 'here', selected: state.queryScope === 'here' }, 'Hier'));

  ui.bulkbar = h('div', { class: 'bulkbar', hidden: true });
  ui.msgList = h('div', { class: 'msg-list', role: 'list' });
  ui.msgList.addEventListener('scroll', () => {
    if (ui.msgList.scrollTop + ui.msgList.clientHeight > ui.msgList.scrollHeight - 300) loadMore();
  });
  enableSwipe(ui.msgList);
  // Nach unten ziehen: beim Server neu abrufen und die Liste neu laden
  pullToRefresh(ui.msgList, async () => {
    await syncNow(state.route.folderId ? { folder_id: state.route.folderId, force: true } : { force: true });
    await loadList(false, true);
  }, { host: pane });

  mount(pane,
    h('header', { class: 'pane-head' },
      h('button', { class: 'icon-btn only-narrow', title: 'Menü', onclick: () => toggleDrawer(true) }, icon('menu')),
      h('div', { class: 'pane-title' }, h('h1', null, title), sub ? h('small', null, sub) : null),
      (() => { const b = h('button', { class: 'icon-btn density-btn', onclick: () => toggleDensity() }); drawDensityBtn(b); return b; })(),
      h('button', { class: 'icon-btn sync-btn', title: 'Abrufen', onclick: () => syncNow(state.route.folderId ? { folder_id: state.route.folderId, force: true } : { force: true }) }, icon('refresh'))),
    h('div', { class: 'search' }, icon('search', 16), search, scope, sort,
      h('button', { class: 'icon-btn small', title: 'Suchfilter', onclick: () => searchHelp(search) }, icon('filter', 16)),
      h('button', { class: 'icon-btn small save-search', title: 'Suche speichern (erscheint in der Seitenleiste)', onclick: (e) => saveSearchMenu(e.currentTarget, search.value.trim()) }, icon('bookmark', 16))),
    ui.bulkbar,
    ui.msgList);
}

/** Gespeicherte Suchen und Schlagworte durchsuchen alle Ordner. */
const baseView = (v) => (/^(search|tag):/.test(v) ? 'all' : v);

async function saveSearchMenu(anchor, q) {
  const r = state.route;
  const saved = r.searchId ? state.searches.find((x) => x.id === r.searchId) : null;
  const save = async (id, body) => {
    try {
      const res = await post(id ? '/api/searches/' + id : '/api/searches', body);
      applyCounts({ searches: res.items });
      toast('Suche gespeichert.', 'success');
      if (!id) location.hash = '#/s/' + res.item.id;
    } catch (e) { errorToast(e); }
  };
  const create = async () => {
    if (!q) { toast('Bitte zuerst einen Suchbegriff eingeben.', 'info'); return; }
    const name = await promptDialog('Suche speichern', 'Name in der Seitenleiste', q.slice(0, 40));
    if (name) save(null, { name, query: q });
  };
  if (!saved) { create(); return; }
  popupMenu(anchor, [
    { note: `Gespeicherte Suche „${saved.name}“` },
    q && q !== saved.query ? { label: 'Mit aktueller Suche überschreiben', icon: 'check', onclick: () => save(saved.id, { name: saved.name, query: q }) } : null,
    { label: 'Umbenennen …', icon: 'pen', onclick: async () => { const name = await promptDialog('Umbenennen', 'Name', saved.name); if (name) save(saved.id, { name, query: saved.query }); } },
    { label: 'Als neue Suche speichern …', icon: 'plus', onclick: create },
    { label: 'Löschen', icon: 'trash', danger: true, onclick: async () => {
      try { applyCounts({ searches: (await post(`/api/searches/${saved.id}/delete`)).items }); location.hash = '#/v/inbox'; } catch (e) { errorToast(e); }
    } },
  ]);
}

export async function loadList(reset, silent = false) {
  const r = state.route;
  let view = baseView(r.view);
  if (state.query && state.queryScope === 'all') view = 'all';
  const key = view + '|' + state.query + '|' + (state.querySort || '');
  if (reset) {
    list.offset = 0;
    list.selected.clear();
    list.allMatching = false;
    if (!silent) mount(ui.msgList, h('div', { class: 'list-loading' }, h('div', { class: 'spinner' })));
  }
  list.abort?.abort();
  list.abort = new AbortController();
  list.loading = true;
  try {
    const limit = Number(state.settings.page_size || 50);
    const count = reset ? limit : Math.max(limit, list.items.length);
    const params = new URLSearchParams({ view, q: state.query, limit: String(count), offset: '0', sort: state.querySort || 'date' });
    const data = await api('/api/messages?' + params, { signal: list.abort.signal });
    list.items = data.items;
    list.total = data.total;
    list.offset = data.items.length;
    list.key = key;
    drawItems();
  } catch (e) {
    if (e.name !== 'AbortError') mount(ui.msgList, h('div', { class: 'empty' }, e.message));
  } finally {
    list.loading = false;
  }
}

const SEARCH_FILTERS = [
  ['von:anna', 'Absender (Name oder Adresse)'],
  ['an:team@', 'Empfänger, auch in Kopie'],
  ['betreff:rechnung', 'nur im Betreff'],
  ['ist:ungelesen', 'auch ist:markiert, ist:gelesen, ist:newsletter'],
  ['hat:anhang', 'mit Anhang'],
  ['tag:wichtig', 'mit Schlagwort'],
  ['älter_als:6m', 'älter als 6 Monate (d, w, m, y)'],
  ['neuer_als:2w', 'aus den letzten 2 Wochen'],
  ['vor:01.01.2026', 'vor einem Datum (auch 2026-01-01)'],
  ['nach:01.12.2026', 'ab einem Datum'],
  ['größer:5m', 'größer als 5 MB (auch 500k)'],
  ['kleiner:100k', 'kleiner als 100 KB'],
  ['"genauer Satz"', 'Wörter in Anführungszeichen gehören zusammen'],
];

function searchHelp(input) {
  const add = (f) => { dlg.close(); input.value = (input.value.trim() + ' ' + t(f)).trim() + ' '; input.focus(); input.dispatchEvent(new Event('input')); };
  const dlg = modal('Suchfilter', h('div', { class: 'search-help' },
    h('p', { class: 'muted' }, 'Wörter werden in Betreff, Absender, Empfängern und – sobald indexiert – im ganzen Nachrichtentext gesucht. Filter lassen sich kombinieren; ein Klick fügt sie ein.'),
    h('div', { class: 'filter-list' }, SEARCH_FILTERS.map(([f, d]) => h('button', { class: 'filter-item', onclick: () => add(f) }, h('code', null, f), h('span', null, d))))));
}

async function loadMore() {
  if (list.loading || list.offset >= list.total) return;
  list.loading = true;
  try {
    let view = baseView(state.route.view);
    if (state.query && state.queryScope === 'all') view = 'all';
    const params = new URLSearchParams({ view, q: state.query, limit: String(state.settings.page_size || 50), offset: String(list.offset), sort: state.querySort || 'date' });
    const data = await api('/api/messages?' + params);
    const known = new Set(list.items.map((m) => m.id));
    for (const m of data.items) if (!known.has(m.id)) { list.items.push(m); ui.msgList.querySelector('.load-more')?.before(itemEl(m)); }
    list.offset += data.items.length;
    list.total = data.total;
    if (list.offset >= list.total) ui.msgList.querySelector('.load-more')?.remove();
  } catch (e) { errorToast(e); } finally { list.loading = false; }
}

function drawItems() {
  if (!list.items.length) {
    const waiting = !state.query && state.route.view === 'waiting';
    const awaiting = !state.query && state.route.view === 'awaiting';
    const empty = state.query ? 'Keine Treffer.' : (!state.accounts.length ? 'Richten Sie zuerst ein Konto ein.'
      : waiting ? 'Niemand wartet auf eine Antwort von Ihnen.' : awaiting ? 'Sie warten auf keine Antwort.' : 'Keine Nachrichten.');
    mount(ui.msgList, h('div', { class: 'empty' }, icon('inbox', 40), h('p', null, empty),
      waiting ? h('p', { class: 'muted' }, 'Hier stehen Mails von Menschen aus den letzten 30 Tagen, auf die Sie noch nicht geantwortet haben – ohne Newsletter und automatische Mails.') : null,
      awaiting ? h('p', { class: 'muted' }, 'Hier stehen Ihre Mails der letzten 30 Tage, auf die seit mindestens einem Tag keine Antwort kam: neue Unterhaltungen, Antworten mit einer Frage und Mails mit „Erinnern, falls keine Antwort kommt“.') : null,
      !state.accounts.length ? h('a', { class: 'btn', href: '#/settings/accounts' }, 'Konto hinzufügen') : null));
    updateBulkbar();
    return;
  }
  mount(ui.msgList, list.items.map(itemEl), list.offset < list.total ? h('div', { class: 'load-more' }, h('div', { class: 'spinner' })) : null);
  updateBulkbar();
}

// ---------------------------------------------------------------- Avatare
// Freemail-Anbieter zeigen Initialen – das Logo des Anbieters sagt nichts über die Person (Liste wie auf dem Server)
const FREEMAIL = new Set(['gmail.com', 'googlemail.com', 'gmx.de', 'gmx.net', 'gmx.at', 'gmx.ch', 'gmx.com', 'web.de', 't-online.de', 'magenta.de',
  'outlook.com', 'outlook.de', 'hotmail.com', 'hotmail.de', 'live.com', 'live.de', 'msn.com', 'yahoo.com', 'yahoo.de', 'icloud.com', 'me.com',
  'mac.com', 'aol.com', 'aol.de', 'posteo.de', 'posteo.net', 'mailbox.org', 'freenet.de', 'arcor.de', 'online.de', 'mail.de', 'email.de',
  'vodafone.de', 'kabelmail.de', 'proton.me', 'protonmail.com', 'protonmail.ch', 'pm.me', 'tutanota.com', 'tutanota.de', 'tuta.io', 'tuta.com',
  'zoho.com', 'yandex.com', 'mail.ru', 'gmx.li', 'bluewin.ch', 'a1.net']);
const noIcon = new Set();
// Höchstens drei Logos gleichzeitig laden: ein unbekanntes Logo holt der Server erst ab (kann Sekunden dauern)
const iconQueue = [];
let iconActive = 0;
function queueIcon(img, src) {
  iconQueue.push([img, src]);
  pumpIcons();
}
function pumpIcons() {
  while (iconActive < 3 && iconQueue.length) {
    const [img, src] = iconQueue.shift();
    if (!img.isConnected) continue;
    iconActive++;
    const done = () => { iconActive--; pumpIcons(); };
    img.addEventListener('load', done, { once: true });
    img.addEventListener('error', done, { once: true });
    img.src = src;
  }
}

function iconDomain(email) {
  const d = String(email || '').toLowerCase().split('@')[1] || '';
  if (!state.settings.sender_icons || !/^[a-z0-9.-]+\.[a-z]{2,63}$/.test(d) || FREEMAIL.has(d) || noIcon.has(d)
    || /\.(local|localhost|internal|lan|home|test|example|invalid)$/.test(d)) return null; // wie Favicons::domain()
  return d;
}

/** Runder Avatar: Initialen, darüber – sobald geladen – das Logo der Absender-Domain. */
function avatarEl(email, name, colorKey, extra = '') {
  const el = h('div', { class: 'avatar' + (extra ? ' ' + extra : ''), 'aria-hidden': 'true', style: { background: colorFor(colorKey || email || name) } }, initials(name));
  const domain = iconDomain(email);
  if (domain) {
    const img = h('img', { alt: '', decoding: 'async', referrerpolicy: 'no-referrer' });
    img.addEventListener('load', () => { if (img.naturalWidth > 1) el.classList.add('has-logo'); else img.remove(); });
    img.addEventListener('error', () => { noIcon.add(domain); img.remove(); });
    el.append(img);
    // erst einreihen, wenn das Element im Dokument hängt
    queueMicrotask(() => queueIcon(img, `${BASE}/favicon/${domain}`));
  }
  return el;
}

function itemEl(m) {
  const unified = !state.route.folderId;
  const sentView = m.folder_role === 'sent' || state.route.view === 'sent' || state.route.view === 'awaiting';
  const who = sentView ? 'An: ' + (m.to.map(addrShort).join(', ') || '–') : (m.from_name || m.from_email || '(unbekannt)');
  const cb = h('input', { type: 'checkbox', checked: list.selected.has(m.id), 'aria-label': 'Auswählen', onclick: (e) => {
    e.stopPropagation();
    if (e.target.checked) list.selected.add(m.id); else list.selected.delete(m.id);
    e.target.closest('.msg-item').classList.toggle('selected', e.target.checked);
    updateBulkbar();
  } });
  const star = h('button', { class: 'star' + (m.flagged ? ' on' : ''), title: m.flagged ? 'Markierung entfernen' : 'Markieren', onclick: (e) => {
    e.preventDefault(); e.stopPropagation(); doAction([m.id], m.flagged ? 'unflag' : 'flag');
  } }, icon('star', 16));
  const el = h('a', {
    class: 'msg-item' + (m.seen ? '' : ' unread') + (state.route.messageId === m.id ? ' active' : '') + (list.selected.has(m.id) ? ' selected' : ''),
    href: viewHref(m.id), 'data-id': m.id, role: 'listitem',
    title: 'Doppelklick: in eigenem Fenster öffnen',
    ondblclick: (e) => { if (!isNarrow()) { e.preventDefault(); openWindow('#/m/' + m.id, 'mmc-mail-' + m.id); } },
  },
  unified && m.account_color ? h('span', { class: 'acc-bar', style: { background: m.account_color }, title: m.account_name }) : null,
  h('label', { class: 'sel', onclick: (e) => e.stopPropagation() }, cb),
  avatarEl(sentView ? (m.to[0]?.email || '') : m.from_email, who.replace(/^An: /, ''), m.from_email || who),
  h('div', { class: 'msg-main' },
    h('div', { class: 'row1' }, h('span', { class: 'from' }, who),
      m.thread_count > 1 ? h('span', { class: 'thread-count', title: `${m.thread_count} Nachrichten im Verlauf` }, String(m.thread_count)) : null,
      m.snoozed_until ? h('span', { class: 'date snoozed', title: 'Zurückgestellt bis ' + formatFullDate(m.snoozed_until) }, icon('clock', 13), ' ', formatWhen(m.snoozed_until))
        : h('span', { class: 'date', title: formatFullDate(m.date) }, formatListDate(m.received_at))),
    h('div', { class: 'row2' },
      m.resurfaced ? h('span', { class: 'resurfaced', title: sentView || m.folder_role === 'sent' ? 'Erinnerung: bisher keine Antwort' : 'Wieder vorgelegt' }, icon('bell', 12), sentView || m.folder_role === 'sent' ? 'Keine Antwort' : 'Wieder da') : null,
      m.answered ? h('span', { class: 'answered', title: 'Beantwortet' }, icon('reply', 14)) : null,
      tagPills(m.keywords),
      h('span', { class: 'subject' }, m.subject || '(kein Betreff)'),
      m.has_calendar ? h('span', { class: 'clip', title: 'Termin' }, icon('calendar', 14)) : null,
      m.crypto ? h('span', { class: 'clip', title: m.crypto === 2 ? 'Verschlüsselt' : 'Digital signiert', 'aria-label': m.crypto === 2 ? 'Verschlüsselt' : 'Digital signiert' }, icon(m.crypto === 2 ? 'lock' : 'shieldCheck', 14)) : null,
      m.has_attachments ? h('span', { class: 'clip', title: 'Anhang' }, icon('paperclip', 14)) : null,
      star),
    h('div', { class: 'row3' }, m.snippet || ' ')));
  if (!isNarrow()) {
    el.draggable = true;
    el.addEventListener('dragstart', (e) => startMessageDrag(e, m));
    el.addEventListener('dragend', endMessageDrag);
  }
  el.addEventListener('click', (e) => {
    if (e.shiftKey || e.ctrlKey || e.metaKey) {
      e.preventDefault();
      cb.checked = !cb.checked;
      if (cb.checked) list.selected.add(m.id); else list.selected.delete(m.id);
      el.classList.toggle('selected', cb.checked);
      updateBulkbar();
    }
  });
  return el;
}

// ---------------------------------------------------------------- Ziehen auf Ordner
let dragged = null;

/** Gezogene Nachrichten: { ids, accountId, folders } oder null. */
export function draggedMessages() {
  return dragged;
}

function startMessageDrag(e, m) {
  const ids = list.selected.has(m.id) ? [...list.selected] : [m.id];
  const items = ids.map((id) => list.items.find((x) => x.id === id)).filter(Boolean);
  const accs = new Set(items.map((x) => x.account_id));
  dragged = { ids, accountId: accs.size === 1 ? items[0].account_id : null, folders: new Set(items.map((x) => x.folder_id)) };
  e.dataTransfer.effectAllowed = 'move';
  e.dataTransfer.setData('text/plain', items.map((x) => x.subject || '(kein Betreff)').join('\n'));
  const ghost = h('div', { class: 'drag-ghost' }, icon('mail', 16), ids.length > 1 ? `${ids.length} Nachrichten` : (m.subject || '(kein Betreff)'));
  document.body.append(ghost);
  e.dataTransfer.setDragImage(ghost, 14, 14);
  setTimeout(() => ghost.remove(), 0);
  ids.forEach((id) => ui.msgList?.querySelector(`.msg-item[data-id="${id}"]`)?.classList.add('dragging'));
  document.body.classList.add('dragging-mail');
}

function endMessageDrag() {
  dragged = null;
  document.body.classList.remove('dragging-mail');
  document.querySelectorAll('.msg-item.dragging, .nav-item.drop-target').forEach((n) => n.classList.remove('dragging', 'drop-target'));
}

/** Auf einen Ordner fallen lassen: verschieben (mit Rückgängig wie bei anderen Massenaktionen). */
export function dropMessages(folderId) {
  const d = dragged;
  endMessageDrag();
  if (!d) return;
  doAction(d.ids, 'move', { folder_id: folderId });
}

function updateBulkbar() {
  const n = list.allMatching ? list.total : list.selected.size;
  ui.bulkbar.hidden = n === 0;
  document.getElementById('app').classList.toggle('selecting', n > 0);
  if (!n) return;
  const ids = [...list.selected];
  const allBox = h('input', { type: 'checkbox', checked: list.allMatching || n === list.items.length, title: 'Alle auswählen', onchange: (e) => {
    list.allMatching = false;
    if (e.target.checked) list.items.forEach((m) => list.selected.add(m.id)); else list.selected.clear();
    drawItems();
  } });
  const run = (action, extra = {}) => (list.allMatching ? bulkAll(action, extra) : doAction(ids, action, extra));
  // Aktionen: was nicht in die Leiste passt, wandert ins Menü „Weitere“
  const act = (ic, label, onclick) => ({ ic, label, onclick });
  const simple = (ic, label, action) => act(ic, label, () => run(action));
  const snoozed = state.route.view === 'snoozed';
  const actions = [
    simple('mailOpen', 'Als gelesen markieren', 'read'),
    simple('mail', 'Als ungelesen markieren', 'unread'),
    simple('star', 'Markieren', 'flag'),
    simple('archive', 'Archivieren', 'archive'),
    state.route.view === 'waiting' ? simple('check', 'Keine Antwort nötig', 'noreply') : null,
    state.route.view === 'awaiting' ? simple('check', 'Keine Antwort erwartet', 'noreply') : null,
    snoozed ? simple('inbox', 'Zurückstellen aufheben', 'unsnooze')
      : act('clock', 'Zurückstellen', (anchor) => snoozeMenu(anchor, (until, noReply) => run('snooze', { until, no_reply: noReply }))),
    list.allMatching ? null : act('folderMove', 'Verschieben', () => moveDialog(ids)),
    list.allMatching ? null : act('tag', 'Schlagwort', (anchor) => tagMenu(anchor, ids, commonKeywords(ids))),
    simple('trash', 'Löschen', 'delete'),
  ].filter(Boolean);
  const buttons = actions.map((a) => h('button', { class: 'icon-btn', title: a.label, 'aria-label': a.label, onclick: (e) => a.onclick(e.currentTarget) }, icon(a.ic)));
  const moreBtn = h('button', { class: 'icon-btn', title: 'Weitere Aktionen', 'aria-label': 'Weitere Aktionen', hidden: true, onclick: (e) => {
    const anchor = e.currentTarget;
    popupMenu(anchor, actions.filter((a, i) => buttons[i].hidden).map((a) => ({ label: a.label, icon: a.ic, onclick: () => a.onclick(anchor) })));
  } }, icon('more'));
  // Alle geladenen ausgewählt, aber es gibt mehr Treffer → „Alle … auswählen“ anbieten
  const offerAll = !list.allMatching && n === list.items.length && list.total > list.items.length;
  mount(ui.bulkbar,
    h('label', { class: 'sel' }, allBox),
    h('span', { class: 'count' }, list.allMatching ? `Alle ${n} ${state.query ? 'Treffer' : 'Nachrichten'} ausgewählt` : `${n} ausgewählt`),
    offerAll ? h('button', { class: 'link-btn small', onclick: () => { list.allMatching = true; updateBulkbar(); } }, `Alle ${list.total} auswählen`) : null,
    list.allMatching ? h('button', { class: 'link-btn small', onclick: () => { list.allMatching = false; updateBulkbar(); } }, 'Nur sichtbare') : null,
    h('div', { class: 'spacer' }),
    buttons,
    moreBtn,
    h('button', { class: 'icon-btn', title: 'Auswahl aufheben', 'aria-label': 'Auswahl aufheben', onclick: () => { list.selected.clear(); list.allMatching = false; drawItems(); } }, icon('close')));
  ui.fitBulkbar = () => {
    buttons.forEach((b) => { b.hidden = false; });
    moreBtn.hidden = true;
    const bar = ui.bulkbar;
    if (bar.hidden || bar.scrollWidth <= bar.clientWidth) return;
    moreBtn.hidden = false;
    for (let i = buttons.length - 1; i >= 0 && bar.scrollWidth > bar.clientWidth; i--) buttons[i].hidden = true;
  };
  ui.fitBulkbar();
  if (!ui.bulkObserver && window.ResizeObserver) {
    ui.bulkObserver = new ResizeObserver(() => ui.fitBulkbar?.());
    ui.bulkObserver.observe(ui.bulkbar);
  }
}

function commonKeywords(ids) {
  const sel = list.items.filter((m) => ids.includes(m.id));
  if (!sel.length) return [];
  return (sel[0].keywords || []).filter((k) => sel.every((m) => (m.keywords || []).includes(k)));
}

/** Massenaktion über alle Treffer der Ansicht/Suche (auch nicht geladene). */
async function bulkAll(action, extra = {}) {
  const n = list.total;
  const verbs = { delete: 'in den Papierkorb legen', archive: 'archivieren', read: 'als gelesen markieren', unread: 'als ungelesen markieren', flag: 'markieren', snooze: 'zurückstellen', unsnooze: 'wieder in den Posteingang holen' };
  if (!(await confirmDialog(`Alle ${n} Nachrichten?`, `Wirklich alle ${n} ${state.query ? 'Treffer' : 'Nachrichten dieser Ansicht'} ${verbs[action] || 'bearbeiten'}?`, { okLabel: 'Ja, alle', danger: action === 'delete' }))) return;
  let view = baseView(state.route.view);
  if (state.query && state.queryScope === 'all') view = 'all';
  try {
    const res = await post('/api/messages/action', { select: { view, q: state.query }, action, ...extra });
    applyCounts(res);
    if (res.undo) undoToast(`${res.count} Nachricht(en) bearbeitet.`, res.undo);
    else toast(`${res.count} Nachricht(en) bearbeitet.`, 'success');
  } catch (e) { errorToast(e); }
  list.selected.clear();
  list.allMatching = false;
  loadList(true);
}

/** Menü „Zurückstellen“: Vorschläge + eigener Zeitpunkt. cb(untilIso, nurOhneAntwort) */
export function snoozeMenu(anchor, cb) {
  popupMenu(anchor, [
    { note: 'Verschwindet aus dem Posteingang und taucht zum gewählten Zeitpunkt wieder oben auf.' },
    ...timePresets('snooze').map((p) => ({ label: p.label, icon: 'clock', onclick: () => cb(p.date.toISOString(), false) })),
    '-',
    { label: 'Zeitpunkt wählen …', icon: 'clock', onclick: async () => {
      const noReply = h('input', { type: 'checkbox' });
      const d = await pickDateTime('Zurückstellen', { label: 'Wieder anzeigen am', extra: h('label', { class: 'check' }, noReply,
        h('span', null, 'Nur wieder anzeigen, wenn bis dahin keine Antwort kam', h('small', { class: 'hint block' }, 'Praktisch für eigene Anfragen: Antwortet jemand, bleibt die Nachricht weg.'))) });
      if (d) cb(d.toISOString(), noReply.checked);
    } },
  ]);
}

export function listKeyNav(dir) {
  if (!list.items.length) return;
  const idx = list.items.findIndex((m) => m.id === state.route.messageId);
  const next = list.items[Math.max(0, Math.min(list.items.length - 1, idx + dir))] || list.items[0];
  location.hash = viewHref(next.id);
  ui.msgList.querySelector(`.msg-item[data-id="${next.id}"]`)?.scrollIntoView({ block: 'nearest' });
}

function neighbourOf(id) {
  const idx = list.items.findIndex((m) => m.id === id);
  if (idx < 0) return null;
  return list.items[idx + 1] || list.items[idx - 1] || null;
}

// ---------------------------------------------------------------- Aktionen
const REMOVING = new Set(['move', 'archive', 'spam', 'notspam', 'delete', 'delete_forever', 'snooze', 'unsnooze']);

export async function doAction(ids, action, extra = {}) {
  if (action === 'delete_forever' && !(await confirmDialog('Endgültig löschen?', 'Die Nachricht(en) werden unwiderruflich gelöscht.', { okLabel: 'Löschen', danger: true }))) return;
  const openId = state.route.messageId;
  // Zurückstellen entfernt nur aus normalen Listen, Aufheben nur aus „Zurückgestellt“
  const removing = (REMOVING.has(action) && !(action === 'unsnooze' && state.route.view !== 'snoozed') && !(action === 'snooze' && (state.query || state.route.view === 'snoozed')))
    || (action === 'noreply' && ['waiting', 'awaiting'].includes(state.route.view) && !state.query);
  const next = openId && ids.includes(openId) && removing ? neighbourOf(openId) : null;
  // Optimistisch aktualisieren
  if (removing) {
    list.items = list.items.filter((m) => !ids.includes(m.id));
    list.total = Math.max(0, list.total - ids.length);
    ids.forEach((id) => { ui.msgList?.querySelector(`.msg-item[data-id="${id}"]`)?.remove(); list.selected.delete(id); });
    if (ui.msgList) {
      if (!list.items.length) drawItems();
      updateBulkbar();
    }
    if (openId && ids.includes(openId) && !POPOUT) location.hash = viewHref(next && !isNarrow() ? next.id : null);
  } else {
    const patch = { read: { seen: true }, unread: { seen: false }, flag: { flagged: true }, unflag: { flagged: false }, noreply: { reply_dismissed: true }, needreply: { reply_dismissed: false } }[action] || {};
    const kw = (arr) => (action === 'tag' ? [...new Set([...(arr || []), extra.tag])] : (arr || []).filter((k) => k !== extra.tag));
    for (const m of list.items) if (ids.includes(m.id)) { Object.assign(m, patch); if (action === 'tag' || action === 'untag') m.keywords = kw(m.keywords); }
    if ((action === 'tag' || action === 'untag') && current && ids.includes(current.id)) current.keywords = kw(current.keywords);
    ids.forEach((id) => {
      const el = ui.msgList?.querySelector(`.msg-item[data-id="${id}"]`);
      const m = list.items.find((x) => x.id === id);
      if (el && m) el.replaceWith(itemEl(m));
    });
    if (current && ids.includes(current.id)) { Object.assign(current, patch); renderReader(); }
  }
  try {
    const res = await post('/api/messages/action', { ids, action, ...extra });
    applyCounts(res);
    broadcast();
    // Eigenes Fenster: ist die Nachricht hier weg (archiviert, verschoben …), schließt es sich
    if (POPOUT && removing && openId && ids.includes(openId)) { setTimeout(closeWindow, 900); }
    if ((action === 'snooze' || action === 'unsnooze') && !removing) {
      if (current && ids.includes(current.id)) openMessage(current.id);
      loadList(false, true);
    }
    const labels = { archive: 'Archiviert', delete: 'In den Papierkorb gelegt', delete_forever: 'Endgültig gelöscht', spam: 'Als Spam verschoben', notspam: 'In den Posteingang verschoben', move: 'Verschoben', unsnooze: 'Wieder im Posteingang' };
    if (action === 'noreply') noReplyToast(ids, res.count);
    else if (action === 'needreply') toast(state.route.view === 'awaiting' ? 'Steht wieder unter „Wartet auf andere“.' : 'Steht wieder unter „Wartet auf mich“.', 'success', 2500);
    else if (action === 'snooze') toast(`Zurückgestellt bis ${formatWhen(extra.until)}${extra.no_reply ? ' (falls keine Antwort)' : ''}.`, 'success', 3000);
    else if (res.undo) undoToast(`${labels[action]} (${res.count}).`, res.undo);
    else if (labels[action]) toast(`${labels[action]} (${res.count}).`, 'success', 2500);
  } catch (e) {
    errorToast(e);
    loadList(false, true);
  }
}

/** Hinweis mit „Rückgängig“ nach Archivieren, Löschen, Verschieben */
function undoToast(text, token) {
  const note = actionToast([icon('check', 16), h('span', null, text),
    h('button', { class: 'btn btn-small', onclick: async (e) => {
      e.currentTarget.disabled = true;
      note.close();
      try {
        const res = await post('/api/messages/undo', { token });
        applyCounts(res);
        broadcast();
        toast(res.count ? `Zurückgeholt (${res.count}).` : 'Nichts mehr zum Zurückholen gefunden.', res.count ? 'success' : 'info', 2500);
        loadList(false, true);
      } catch (err) { errorToast(err); }
    } }, 'Rückgängig')], { timeout: 8000 });
}

/** „Keine Antwort nötig“ mit Rückgängig – die Mail bleibt, wo sie ist. */
function noReplyToast(ids, count) {
  const note = actionToast([icon('check', 16),
    state.route.view === 'awaiting'
      ? h('span', null, count === 1 ? 'Keine Antwort erwartet – nicht mehr unter „Wartet auf andere“.' : `${count} Mails: keine Antwort erwartet – nicht mehr unter „Wartet auf andere“.`)
      : h('span', null, count === 1 ? 'Keine Antwort nötig – nicht mehr unter „Wartet auf mich“.' : `${count} Mails: keine Antwort nötig – nicht mehr unter „Wartet auf mich“.`),
    h('button', { class: 'btn btn-small', onclick: async () => {
      note.close();
      await doAction(ids, 'needreply');
      if (['waiting', 'awaiting'].includes(state.route.view)) loadList(false, true);
    } }, 'Rückgängig')], { timeout: 6000 });
}

function isNarrow() { return window.matchMedia('(max-width: 760px)').matches; }

export function currentMessageAction(action, anchor = null) {
  if (!current) return;
  if (action === 'snooze') return snoozeMenu(anchor || ui.reader.querySelector('.snooze-btn') || ui.reader, (until, noReply) => doAction([current.id], 'snooze', { until, no_reply: noReply }));
  if (action === 'print') return printMessage(current.id);
  if (action === 'tag') return tagMenu(anchor || ui.reader.querySelector('.tag-btn') || ui.reader.querySelector('.reader-toolbar') || ui.reader, [current.id], current.keywords || []);
  if (action === 'toggleFlag') return doAction([current.id], current.flagged ? 'unflag' : 'flag');
  if (action === 'noreply' && current.reply_dismissed) return doAction([current.id], 'needreply');
  if (action === 'unread') {
    const p = doAction([current.id], 'unread');
    if (POPOUT) p.then(closeWindow); else location.hash = viewHref(null);
    return;
  }
  return doAction([current.id], action);
}

function moveDialog(ids) {
  const items = ids.map((id) => list.items.find((m) => m.id === id) || (current && current.id === id ? current : null)).filter(Boolean);
  const accIds = [...new Set(items.map((m) => m.account_id))];
  if (accIds.length !== 1) { toast('Bitte nur Nachrichten eines Kontos gemeinsam verschieben.', 'error'); return; }
  const acc = accountById(accIds[0]);
  const currentFolders = new Set(items.map((m) => m.folder_id));
  const filter = h('input', { type: 'search', placeholder: 'Ordner suchen …' });
  const box = h('div', { class: 'folder-pick' });
  let dlg;
  const draw = () => {
    const q = filter.value.toLowerCase();
    mount(box, acc.folders.filter((f) => f.selectable && !currentFolders.has(f.id) && f.name.toLowerCase().includes(q)).map((f) =>
      h('button', { class: 'folder-choice', style: { paddingLeft: (10 + f.depth * 14) + 'px' }, onclick: () => { dlg.close(); doAction(ids, 'move', { folder_id: f.id }); } },
        icon(f.role === 'inbox' ? 'inbox' : f.role === 'trash' ? 'trash' : f.role === 'archive' ? 'archive' : 'folder', 16), f.label)));
  };
  filter.addEventListener('input', draw);
  draw();
  dlg = modal('Verschieben nach …', h('div', null, filter, box));
}

// ---------------------------------------------------------------- Lesebereich
export function renderReaderEmpty(pane, text) {
  current = null;
  mount(pane, h('div', { class: 'reader-empty' }, icon('mailOpen', 56), h('p', null, text || 'Wählen Sie eine Nachricht aus.'),
    h('p', { class: 'muted small' }, 'Tipp: Mit „?“ sehen Sie alle Tastenkürzel.')));
}

let openToken = 0;
export async function openMessage(id) {
  const my = ++openToken;
  if (!current || current.id !== id) {
    mount(ui.reader, h('div', { class: 'reader-loading' }, h('div', { class: 'spinner' })));
  }
  try {
    const d = await api(`/api/messages/${id}`);
    if (my !== openToken) return;
    current = d;
    renderReader();
    if (POPOUT) { document.title = (d.subject || t('(kein Betreff)')) + ' – MultiMailClient'; broadcast(); }
    announce(`${d.subject || 'Kein Betreff'}, von ${d.from.name || d.from.email}`);
    const m = list.items.find((x) => x.id === id);
    if (m && !m.seen && d.seen) {
      m.seen = true;
      ui.msgList?.querySelector(`.msg-item[data-id="${id}"]`)?.classList.remove('unread');
      api('/api/counts').then(applyCounts).catch(() => {});
    }
  } catch (e) {
    if (my !== openToken) return;
    mount(ui.reader, h('div', { class: 'reader-empty' }, icon('alert', 40), h('p', null, e.message),
      h('a', { class: 'btn', href: viewHref(null) }, 'Zurück')));
    if (e.status === 422 || e.status === 404) loadList(false, true);
  }
}

function renderReader() {
  const d = current;
  if (!d) return;
  const isJunk = d.folder_role === 'junk';
  const isTrash = d.folder_role === 'trash';
  const tb = (ic, label, fn, cls = '') => h('button', { class: 'icon-btn ' + cls, title: label, 'aria-label': label, onclick: fn }, icon(ic));

  const toolbar = h('header', { class: 'reader-toolbar' },
    h('a', { class: 'icon-btn only-narrow', href: viewHref(null), title: 'Zurück' }, icon('back')),
    tb('reply', 'Antworten (r)', () => openCompose({ mode: 'reply', refId: d.id })),
    tb('replyAll', 'Allen antworten (a)', () => openCompose({ mode: 'reply_all', refId: d.id })),
    tb('forward', 'Weiterleiten (f)', () => openCompose({ mode: 'forward', refId: d.id })),
    h('span', { class: 'tb-sep' }),
    tb('archive', 'Archivieren (e)', () => doAction([d.id], 'archive')),
    tb('trash', isTrash ? 'Endgültig löschen' : 'Löschen (#)', () => doAction([d.id], isTrash ? 'delete_forever' : 'delete')),
    tb('folderMove', 'Verschieben', () => moveDialog([d.id]), 'hide-xs'),
    POPOUT ? null : tb('external', 'In eigenem Fenster öffnen', () => openWindow('#/m/' + d.id, 'mmc-mail-' + d.id), 'hide-narrow'),
    d.snoozed_until ? tb('inbox', 'Zurückstellen aufheben', () => doAction([d.id], 'unsnooze'), 'snooze-btn')
      : h('button', { class: 'icon-btn snooze-btn', title: 'Zurückstellen (b)', 'aria-label': 'Zurückstellen', onclick: (e) => currentMessageAction('snooze', e.currentTarget) }, icon('clock')),
    state.route.view === 'waiting' && !d.reply_dismissed ? tb('check', 'Keine Antwort nötig (x)', () => doAction([d.id], 'noreply')) : null,
    state.route.view === 'awaiting' && !d.reply_dismissed ? tb('check', 'Keine Antwort erwartet (x)', () => doAction([d.id], 'noreply')) : null,
    d.folder_role === 'sent' && d.to.length ? h('button', { class: 'icon-btn', title: 'Nachfassen', 'aria-label': 'Nachfassen', onclick: (e) => followupMenu(e.currentTarget, d) }, icon('bell')) : null,
    tb('star', d.flagged ? 'Markierung entfernen (s)' : 'Markieren (s)', () => doAction([d.id], d.flagged ? 'unflag' : 'flag'), d.flagged ? 'on star-btn' : 'star-btn'),
    h('button', { class: 'icon-btn tag-btn hide-xs', title: 'Schlagwort (t)', 'aria-label': 'Schlagwort', onclick: (e) => tagMenu(e.currentTarget, [d.id], d.keywords || []) }, icon('tag')),
    h('div', { class: 'spacer' }),
    h('button', { class: 'icon-btn', title: 'Weitere Aktionen', onclick: (e) => popupMenu(e.currentTarget, [
      { label: 'Als ungelesen markieren', icon: 'mail', onclick: () => currentMessageAction('unread') },
      { label: 'Verschieben …', icon: 'folderMove', onclick: () => moveDialog([d.id]) },
      d.folder_role === 'inbox' && !d.answered ? (d.reply_dismissed
        ? { label: 'Wieder unter „Wartet auf mich“ zeigen', icon: 'reply', onclick: () => doAction([d.id], 'needreply') }
        : { label: 'Keine Antwort nötig', icon: 'check', onclick: () => doAction([d.id], 'noreply') }) : null,
      d.folder_role === 'sent' && d.to.length ? { label: 'Nachfassen …', icon: 'bell', onclick: () => followupMenu(document.querySelector('.reader-toolbar .spacer'), d) } : null,
      d.folder_role === 'sent' ? (d.reply_dismissed
        ? { label: 'Wieder unter „Wartet auf andere“ zeigen', icon: 'reply', onclick: () => doAction([d.id], 'needreply') }
        : { label: 'Keine Antwort erwartet', icon: 'check', onclick: () => doAction([d.id], 'noreply') }) : null,
      d.from.email ? { label: 'Immer so behandeln …', icon: 'filter', onclick: () => ruleFromMail(d) } : null,
      { label: 'Termin aus Mail anlegen …', icon: 'calendar', onclick: () => aiEvent(d, document.querySelector('.ai-box') || h('div')) },
      isJunk ? { label: 'Kein Spam', icon: 'inbox', onclick: () => doAction([d.id], 'notspam') } : { label: 'Als Spam verschieben', icon: 'alert', onclick: () => doAction([d.id], 'spam') },
      d.from.email && !isJunk ? { label: 'Absender blockieren …', icon: 'ban', onclick: () => blockSender(d) } : null,
      { label: 'Schlagwort …', icon: 'tag', onclick: () => tagMenu(document.querySelector('.reader-toolbar .tag-btn') || document.querySelector('.reader-toolbar .spacer'), [d.id], d.keywords || []) },
      '-',
      { label: 'Drucken / als PDF speichern', icon: 'printer', onclick: () => printMessage(d.id) },
      { label: 'Quelltext anzeigen', icon: 'code', onclick: () => window.open(`${BASE}/message/${d.id}/source?view=1`, '_blank', 'noopener') },
      { label: 'Als .eml herunterladen', icon: 'download', onclick: () => { location.href = `${BASE}/message/${d.id}/source`; } },
      { label: 'Endgültig löschen', icon: 'trash', danger: true, onclick: () => doAction([d.id], 'delete_forever') },
    ]) }, icon('more')));

  const showDetails = h('button', { class: 'link-btn small' }, 'Details');
  const details = h('div', { class: 'meta-details', hidden: true },
    d.to.length ? h('div', null, h('span', { class: 'lbl' }, 'An: '), d.to.map(addrText).join(', ')) : null,
    d.cc.length ? h('div', null, h('span', { class: 'lbl' }, 'Cc: '), d.cc.map(addrText).join(', ')) : null,
    d.reply_to.length ? h('div', null, h('span', { class: 'lbl' }, 'Antwort an: '), d.reply_to.map(addrText).join(', ')) : null,
    h('div', null, h('span', { class: 'lbl' }, 'Datum: '), formatFullDate(d.date)),
    h('div', null, h('span', { class: 'lbl' }, 'Konto: '), `${d.account_name} · ${d.folder_name}`));
  showDetails.addEventListener('click', () => { details.hidden = !details.hidden; });

  const aiBox = h('div', { class: 'ai-box' });
  const aiTools = h('div', { class: 'ai-tools' },
    h('button', { class: 'btn btn-ghost btn-small', title: 'Mit KI zusammenfassen', onclick: () => aiSummarize(d, aiBox) }, icon('sparkles', 15), 'Zusammenfassen'),
    h('button', { class: 'btn btn-ghost btn-small', title: 'Antwortvorschläge der KI (berücksichtigt den Verlauf)', onclick: () => aiSuggest(d, aiBox) }, icon('reply', 15), 'Antwort vorschlagen'),
    h('button', { class: 'btn btn-ghost btn-small', title: LANG === 'en' ? 'Translate into English with AI' : 'Mit KI ins Deutsche übersetzen', onclick: () => aiTranslate(d, aiBox) }, icon('translate', 15), 'Übersetzen'),
    h('button', { class: 'btn btn-ghost btn-small', title: 'Termin aus dieser Mail anlegen – die KI schlägt Datum, Uhrzeit und Ort vor, Sie prüfen und speichern', onclick: () => aiEvent(d, aiBox) }, icon('calendar', 15), 'Termin'),
    !['trash', 'junk', 'drafts'].includes(d.folder_role) ? h('button', { class: 'btn btn-ghost btn-small', title: 'Wohin damit? Ordnervorschlag aus bisherigen Ablagen bzw. von der KI – verschoben wird erst nach Ihrem Klick', onclick: () => aiFolder(d, aiBox) }, icon('folderMove', 15), 'Ablegen') : null);
  const cached = aiCache.get(d.id);
  if (cached?.summary) aiBox.append(summaryCard(d, cached.summary, aiBox));
  if (cached?.replies) aiBox.append(suggestCard(d, cached.replies, aiBox, cached.hint));
  if (cached?.translation) aiBox.append(translationCard(d, cached.translation, aiBox));

  const banners = [];
  if (d.warnings?.length) {
    const danger = d.warnings.some((w) => w.level === 'danger');
    banners.push(h('div', { class: 'banner banner-column phish ' + (danger ? 'banner-error' : 'banner-news') }, icon('shield', 18),
      h('div', { class: 'phish-body' },
        h('strong', null, danger ? 'Vorsicht – möglicherweise Betrug (Phishing)' : 'Bitte genau prüfen'),
        h('ul', null, d.warnings.map((w) => h('li', null, h('b', null, w.title + ': '), w.text)))),
      !isJunk ? h('div', { class: 'banner-actions' },
        h('button', { class: 'btn btn-small', onclick: () => doAction([d.id], 'spam') }, 'Als Spam verschieben'),
        h('button', { class: 'btn btn-small', onclick: () => blockSender(d) }, 'Absender blockieren')) : null));
  }
  if (d.crypto) {
    const c = d.crypto;
    const cls = c.encrypted ? 'banner-info' : c.status === 'valid' ? 'banner-ok' : c.status === 'invalid' || c.from_match === false ? 'banner-error' : 'banner-news';
    banners.push(h('div', { class: 'banner crypto-banner ' + cls, role: 'note' }, icon(c.encrypted ? 'lock' : c.status === 'valid' ? 'shieldCheck' : 'shield', 18),
      h('span', null, h('strong', null, c.title), ' – ', c.text)));
  }
  if (d.snoozed_until) {
    banners.push(h('div', { class: 'banner' }, icon('clock', 18),
      h('span', null, `Zurückgestellt bis ${formatWhen(d.snoozed_until)}${d.snooze_no_reply ? ' – nur falls bis dahin keine Antwort kommt' : ''}.`),
      h('div', { class: 'spacer' }),
      h('button', { class: 'btn btn-small', onclick: () => doAction([d.id], 'unsnooze') }, 'Aufheben')));
  }
  if (d.unsubscribe) banners.push(unsubscribeBanner(d));
  if (d.has_html && d.has_remote_content && !d.images_allowed) banners.push(imagesBanner(d));

  const body = h('div', { class: 'mail-body' });
  if (d.has_html) body.append(mailFrame(d));
  else body.append(linkifyText(d.text || '', (to) => openCompose({ to })));

  const partUrl = (a) => `${BASE}/message/${d.id}/part/${a.part}`;
  const previews = d.attachments.filter((a) => canPreview(a.mime));
  const atts = d.attachments.length ? h('div', { class: 'attachments' },
    h('div', { class: 'att-head' }, icon('paperclip', 16), `${d.attachments.length} Anhang/Anhänge`),
    h('div', { class: 'att-list' }, d.attachments.map((a) => {
      const viewable = canPreview(a.mime);
      const pdfTab = !viewable && a.mime === 'application/pdf';
      return h('a', {
        class: 'att', href: partUrl(a) + (viewable || pdfTab ? '?inline=1' : ''), target: pdfTab ? '_blank' : null, rel: 'noopener',
        title: viewable ? `${a.filename} – Vorschau öffnen` : a.filename,
        onclick: viewable ? (e) => {
          if (e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return; // Strg-/Mittelklick: neuer Tab wie gewohnt
          e.preventDefault();
          openLightbox(previews.map((p) => ({ name: p.filename, mime: p.mime, size: p.size, url: partUrl(p) + '?inline=1' })), previews.indexOf(a));
        } : null,
      }, icon(a.mime.startsWith('image/') ? 'image' : 'file', 20), h('span', { class: 'att-name' }, a.filename), h('small', null, formatSize(a.size)));
    }))) : null;

  mount(ui.reader,
    toolbar,
    h('div', { class: 'reader-scroll' },
      h('h1', { class: 'subject' }, d.subject || '(kein Betreff)', tagPills(d.keywords, (kw) => doAction([d.id], 'untag', { tag: kw }))),
      h('div', { class: 'meta' },
        avatarEl(d.from.email, d.from.name || d.from.email, d.from.email, 'big'),
        h('div', { class: 'meta-main' },
          h('div', { class: 'from-line' },
            h('strong', null, d.from.name || d.from.email),
            d.from.name ? h('span', { class: 'muted' }, ' <' + d.from.email + '>') : null),
          h('div', { class: 'muted small' },
            h('span', { class: 'acc-chip', style: { '--c': d.account_color } }, d.account_name),
            ' an ', d.to.slice(0, 2).map(addrShort).join(', ') + (d.to.length > 2 ? ` +${d.to.length - 2}` : ''), ' · ', showDetails),
          details),
        h('div', { class: 'meta-date muted small', title: formatFullDate(d.date) }, formatListDate(d.date))),
      d.thread?.length ? threadBox(d) : null,
      aiTools,
      aiBox,
      banners,
      d.calendar?.events?.length ? inviteCards(d) : null,
      body,
      atts,
      d.folder_role === 'drafts' ? null : quickReplyBox(d),
      h('div', { class: 'reader-actions' },
        h('button', { class: 'btn', onclick: () => openCompose({ mode: 'reply', refId: d.id }) }, icon('reply', 16), 'Antworten'),
        h('button', { class: 'btn', onclick: () => openCompose({ mode: 'reply_all', refId: d.id }) }, icon('replyAll', 16), 'Allen antworten'),
        h('button', { class: 'btn', onclick: () => openCompose({ mode: 'forward', refId: d.id }) }, icon('forward', 16), 'Weiterleiten'))));
}

// ---------------------------------------------------------------- Schnellantwort
const quickTexts = new Map(); // Nachricht → angefangener Text (bleibt beim Blättern erhalten)

function quickReplyBox(d) {
  const many = d.to.length + d.cc.length > 1;
  let mode = quickTexts.get(d.id)?.mode || 'reply';
  const recipient = (d.reply_to?.[0]?.name || d.reply_to?.[0]?.email) || d.from.name || d.from.email;
  const area = h('textarea', { class: 'quick-text', rows: 1, placeholder: `Antwort an ${recipient} …`, 'aria-label': 'Schnellantwort' });
  area.value = quickTexts.get(d.id)?.text || '';
  const sendBtn = h('button', { class: 'btn btn-primary btn-small', title: 'Senden (Strg+Enter)', onclick: () => send() }, icon('send', 15), 'Senden');
  const modeBtns = many ? h('div', { class: 'seg', role: 'group', 'aria-label': 'Empfänger' },
    ['reply', 'reply_all'].map((m) => h('button', { type: 'button', class: 'seg-btn' + (mode === m ? ' active' : ''), 'aria-pressed': String(mode === m), onclick: (e) => {
      mode = m;
      e.currentTarget.parentNode.querySelectorAll('.seg-btn').forEach((b) => { const on = b === e.currentTarget; b.classList.toggle('active', on); b.setAttribute('aria-pressed', String(on)); });
      remember();
    } }, m === 'reply' ? 'Antworten' : 'Allen antworten'))) : null;
  const box = h('div', { class: 'quick-reply' + (area.value ? ' open' : '') },
    h('div', { class: 'quick-row' }, icon('reply', 16), area),
    h('div', { class: 'quick-foot' },
      modeBtns,
      h('span', { class: 'quick-spacer' }),
      h('button', { class: 'btn btn-small', title: 'Mit Formatierung, Anhängen und Zitat weiterschreiben', onclick: () => {
        const text = area.value;
        quickTexts.delete(d.id);
        openCompose({ mode, refId: d.id, bodyHtml: text.trim() ? textToHtml(text) : undefined });
      } }, icon('maximize', 15), 'Im Editor öffnen'),
      sendBtn));
  const grow = () => { area.style.height = 'auto'; area.style.height = Math.min(area.scrollHeight, 320) + 'px'; };
  const remember = () => { if (area.value.trim()) quickTexts.set(d.id, { text: area.value, mode }); else quickTexts.delete(d.id); };
  area.addEventListener('focus', () => box.classList.add('open'));
  area.addEventListener('blur', () => { if (!area.value.trim()) setTimeout(() => { if (!box.contains(document.activeElement)) box.classList.remove('open'); }, 150); });
  area.addEventListener('input', () => { grow(); remember(); });
  area.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); send(); }
    if (e.key === 'Escape') { e.stopPropagation(); area.blur(); }
  });
  if (area.value) requestAnimationFrame(grow);
  async function send() {
    const text = area.value;
    if (!text.trim()) { area.focus(); return; }
    sendBtn.disabled = true;
    try {
      if (await quickReply({ mode, refId: d.id, text })) {
        quickTexts.delete(d.id);
        area.value = '';
        grow();
        box.classList.remove('open');
        if (current?.id === d.id) { current.answered = true; }
      } else quickTexts.delete(d.id);
    } catch (e) { errorToast(e); } finally { sendBtn.disabled = false; }
  }
  return box;
}

/** Einladung, Absage oder Antwort aus der Mail – mit Zusagen/Absagen direkt im Lesebereich. */
function inviteCards(d) {
  const m = d.calendar.method;
  const label = { REQUEST: 'Einladung', CANCEL: 'Termin abgesagt', REPLY: 'Antwort auf Ihre Einladung', PUBLISH: 'Termin', COUNTER: 'Gegenvorschlag' }[m] || 'Termin';
  const replyText = (e) => {
    const a = (e.attendees || []).find((x) => x.email === (d.from.email || '').toLowerCase());
    const st = { ACCEPTED: 'hat zugesagt', DECLINED: 'hat abgesagt', TENTATIVE: 'hat mit Vorbehalt zugesagt' }[a?.partstat];
    return st ? `${d.from.name || d.from.email} ${st}.` : null;
  };
  const occ = (e) => ({ ...e, occ_start: e.start, occ_end: e.end });
  return d.calendar.events.map((e) => {
    const cancelled = e.status === 'CANCELLED';
    const day = e.all_day ? e.start : (() => { const x = new Date(e.start); return `${x.getFullYear()}-${String(x.getMonth() + 1).padStart(2, '0')}-${String(x.getDate()).padStart(2, '0')}`; })();
    const card = h('div', { class: 'invite-card' + (cancelled ? ' cancelled' : '') },
      h('div', { class: 'invite-head' }, icon('calendar', 18), h('span', { class: 'muted small' }, label),
        h('span', { class: 'invite-title' }, e.summary)),
      h('div', { class: 'invite-meta' },
        h('span', null, whenText(occ(e)) + (e.rrule_text ? ' · ' + e.rrule_text : '')),
        e.location ? h('span', null, e.location) : null,
        m === 'REPLY' && replyText(e) ? h('strong', null, replyText(e)) : null,
        cancelled && m !== 'CANCEL' ? h('strong', { style: { color: 'var(--danger)' } }, 'Dieser Termin wurde inzwischen abgesagt.') : null),
      e.can_rsvp && m !== 'CANCEL' ? rsvpButtons(e, () => openMessage(d.id)) : null,
      h('div', { class: 'invite-actions' },
        h('a', { class: 'btn btn-small', href: '#/calendar/' + day }, icon('calendar', 15), 'Im Kalender zeigen'),
        h('button', { class: 'btn btn-small', onclick: () => showEvent(occ(e), { onChange: () => openMessage(d.id) }) }, 'Details')));
    return card;
  });
}

/** Farbige Schlagworte (nur die in den Einstellungen angelegten). */
function tagPills(keywords, onRemove = null) {
  if (!keywords?.length || !state.tags?.length) return null;
  const tags = state.tags.filter((tag) => keywords.includes(tag.keyword));
  if (!tags.length) return null;
  return h('span', { class: 'tag-pills' }, tags.map((tagItem) => h('span', { class: 'tag-pill', style: { '--tag': tagItem.color }, title: tagItem.label },
    tagItem.label, onRemove ? h('button', { title: 'Schlagwort entfernen', onclick: (e) => { e.stopPropagation(); onRemove(tagItem.keyword); } }, '×') : null)));
}

/** Schlagworte setzen/entfernen – mit „Neues Schlagwort …“. */
export function tagMenu(anchor, ids, active = []) {
  const items = (state.tags || []).map((tagItem) => {
    const on = active.includes(tagItem.keyword);
    return { label: (on ? '✓ ' : '') + tagItem.label, icon: 'tag', color: tagItem.color, onclick: () => doAction(ids, on ? 'untag' : 'tag', { tag: tagItem.keyword }) };
  });
  if (!items.length) items.push({ note: 'Noch keine Schlagworte.' });
  items.push('-', { label: 'Neues Schlagwort …', icon: 'plus', onclick: async () => {
    const label = await promptDialog('Neues Schlagwort', 'Name (z. B. „Rechnung“, „Wichtig“, „Projekt X“)');
    if (!label) return;
    try {
      const r = await post('/api/tags', { label });
      applyCounts({ tags: r.items });
      await doAction(ids, 'tag', { tag: r.item.keyword });
    } catch (e) { errorToast(e); }
  } });
  popupMenu(anchor, items);
}

/** Absender oder ganze Domain blockieren: künftig in den Spam-Ordner, vorhandene Post gleich mit. */
function blockSender(d) {
  const email = d.from.email.toLowerCase();
  const domain = email.split('@')[1];
  const scope = h('select', null,
    h('option', { value: 'address' }, 'Nur diese Adresse: ' + email),
    h('option', { value: 'domain' }, 'Alle Adressen von @' + domain));
  modal('Absender blockieren', h('div', { class: 'form' },
    h('p', null, 'Nachrichten dieses Absenders landen künftig automatisch im Spam-Ordner (als gelesen). Vorhandene Nachrichten in den Posteingängen werden gleich mit verschoben.'),
    h('label', { class: 'field' }, h('span', { class: 'field-label' }, 'Blockieren'), scope),
    h('p', { class: 'hint' }, 'Rückgängig machen: Einstellungen → Regeln, Regel „Blockiert: …“ löschen.')), {
    actions: [
      { label: 'Abbrechen' },
      { label: 'Blockieren', danger: true, onclick: async () => {
        try {
          const r = await post('/api/senders/block', { email, scope: scope.value });
          applyCounts(r);
          toast(r.moved ? `Blockiert – ${r.moved} Nachricht(en) in den Spam verschoben.` : 'Absender blockiert.', 'success');
          loadList(false, true);
          if (r.moved && state.route.messageId === d.id) location.hash = viewHref(null);
        } catch (e) { errorToast(e); return false; }
      } },
    ],
  });
}

function printMessage(id) {
  const w = window.open(`${BASE}/message/${id}/print`, '_blank');
  if (!w) toast('Das Druckfenster wurde blockiert – bitte Pop-ups für diese Seite erlauben.', 'error', 6000);
}

/** Verlauf: alle Nachrichten derselben Unterhaltung (über Konten und Ordner hinweg, inkl. Gesendet). */
const threadOpen = new Set();
function threadBox(d) {
  const key = d.thread[0]?.id;
  const expanded = threadOpen.has(key);
  const box = h('div', { class: 'thread-box' + (expanded ? ' open' : '') });
  const toggle = h('button', { class: 'thread-toggle', 'aria-expanded': expanded ? 'true' : 'false', onclick: () => {
    if (threadOpen.has(key)) threadOpen.delete(key); else threadOpen.add(key);
    box.replaceWith(threadBox(d));
  } }, icon('thread', 16), h('span', null, `Verlauf (${d.thread.length})`), h('span', { class: 'acc-toggle' + (expanded ? '' : ' collapsed') }, icon('chevron', 14)));
  box.append(toggle);
  if (expanded) {
    box.append(h('ol', { class: 'thread-list' }, d.thread.map((msg) => {
      const mine = msg.folder_role === 'sent';
      const cur = msg.id === d.id;
      return h('li', { class: (cur ? 'current' : '') + (msg.seen ? '' : ' unread') },
        h('a', { href: viewHref(msg.id), 'aria-current': cur ? 'true' : null },
          h('span', { class: 'thread-who' }, mine ? icon('send', 13) : null, mine ? 'Sie' : (msg.from_name || msg.from_email)),
          h('span', { class: 'thread-date muted small' }, formatListDate(msg.date)),
          msg.has_attachments ? icon('paperclip', 12) : null,
          h('span', { class: 'thread-snip muted small' }, msg.snippet || '')));
    })));
  }
  return box;
}

// ---------------------------------------------------------------- KI: Zusammenfassen und Antwortvorschläge
const aiCache = new Map();
let aiBusy = false;

function aiReady() {
  if (state.settings.ai_rewrite_configured) return true;
  confirmDialog('Die KI ist noch nicht eingerichtet', 'Für Zusammenfassungen und Antwortvorschläge muss zuerst eine KI eingerichtet werden (Claude, ChatGPT, Mistral, Gemini oder ein eigenes Modell). Jetzt in den Einstellungen einrichten?', { okLabel: 'Zu den Einstellungen' })
    .then((ok) => { if (ok) location.hash = '#/settings/ai'; });
  return false;
}

function aiCardShell(kind, title, box, onClose) {
  box.querySelector(`.ai-card[data-kind="${kind}"]`)?.remove();
  const card = h('section', { class: 'ai-card', 'data-kind': kind },
    h('header', null, icon('sparkles', 16), h('strong', null, title), h('div', { class: 'spacer' }),
      h('button', { class: 'icon-btn small', title: 'Schließen', 'aria-label': 'Schließen', onclick: () => { card.remove(); onClose?.(); } }, icon('close', 16))));
  if (kind === 'summary') box.prepend(card); else box.append(card);
  return card;
}

async function aiCall(d, box, kind, title, url, payload) {
  if (aiBusy || !aiReady()) return null;
  aiBusy = true;
  const card = aiCardShell(kind, title, box);
  card.append(h('div', { class: 'ai-loading' }, h('div', { class: 'spinner tiny' }), 'Die KI liest die Nachricht …'));
  try {
    return await post(url, { message_id: d.id, ...payload });
  } catch (e) {
    card.remove();
    if (e.data?.not_configured) { state.settings.ai_rewrite_configured = false; aiReady(); } else errorToast(e);
    return null;
  } finally {
    aiBusy = false;
  }
}

/** Nachfassen: Erinnerung an eine eigene Mail ohne Antwort – als Entwurf an die ursprünglichen Empfänger. */
function followupMenu(anchor, d) {
  const escapeHtml = (x) => x.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const first = (d.to[0]?.name || '').trim().split(/\s+/)[0] || '';
  const formal = !/\b(du|dir|dich|dein|hallo|hi|hey|lg)\b/i.test(d.text || '');
  const standard = LANG === 'en'
    ? `<p>Hello${first ? ' ' + escapeHtml(first) : ''},</p><p>I just wanted to follow up on my message below. Have you had a chance to look at it yet? A short reply would be much appreciated.</p><p>Best regards</p>`
    : formal
      ? `<p>Hallo${first ? ' ' + escapeHtml(first) : ''},</p><p>ich wollte kurz an meine Nachricht unten erinnern. Hatten Sie schon Gelegenheit, sie sich anzusehen? Über eine kurze Rückmeldung würde ich mich freuen.</p><p>Viele Grüße</p>`
      : `<p>Hallo${first ? ' ' + escapeHtml(first) : ''},</p><p>ich wollte kurz an meine Nachricht unten erinnern. Hattest du schon Gelegenheit, sie dir anzusehen? Über eine kurze Rückmeldung würde ich mich freuen.</p><p>Viele Grüße</p>`;
  const open = (bodyHtml) => openCompose({ mode: 'followup', refId: d.id, bodyHtml });
  popupMenu(anchor, [
    { note: 'Legt eine Erinnerung an die Empfänger als Entwurf an – mit Ihrer Mail als Zitat. Gesendet wird erst, wenn Sie auf „Senden“ klicken.' },
    { label: 'Erinnerung schreiben', icon: 'reply', onclick: () => open(standard) },
    state.settings.ai_rewrite_configured ? { label: 'Von der KI formulieren lassen', icon: 'sparkles', onclick: async () => {
      const note = actionToast([h('div', { class: 'spinner tiny' }), h('span', null, 'Die KI formuliert eine Erinnerung …')]);
      try {
        const r = await post('/api/ai/followup', { message_id: d.id });
        open(r.html);
      } catch (e) { errorToast(e); } finally { note.close(); }
    } } : null,
  ].filter(Boolean));
}

async function aiSummarize(d, box) {
  const r = await aiCall(d, box, 'summary', 'Zusammenfassung', '/api/ai/summarize', {});
  if (!r) return;
  const c = { ...(aiCache.get(d.id) || {}), summary: r };
  aiCache.set(d.id, c);
  if (current?.id === d.id) box.querySelector('.ai-card[data-kind="summary"]')?.replaceWith(summaryCard(d, r, box));
}

async function aiSuggest(d, box, hint = '') {
  const r = await aiCall(d, box, 'replies', 'Antwortvorschläge', '/api/ai/suggest', { hint });
  if (!r) return;
  aiCache.set(d.id, { ...(aiCache.get(d.id) || {}), replies: r.replies, hint });
  if (current?.id === d.id) box.querySelector('.ai-card[data-kind="replies"]')?.replaceWith(suggestCard(d, r.replies, box, hint));
}

/** Termin aus der Mail: die KI schlägt vor, gespeichert wird erst im Termin-Dialog. Ohne KI nur mit dem Betreff. */
async function aiEvent(d, box) {
  const base = {
    account_id: d.account_id,
    summary: (d.subject || '').replace(/^\s*((re|aw|wg|fw|fwd)\s*:\s*)+/i, '').slice(0, 200),
    description: `Aus der E-Mail von ${d.from.name || d.from.email} vom ${formatFullDate(d.date)}`,
  };
  if (!state.settings.ai_rewrite_configured) {
    editEvent(null, { prefill: { ...base, note: 'Datum und Uhrzeit bitte selbst eintragen. Mit eingerichteter KI (Einstellungen → KI-Schnittstelle) werden sie aus der Mail vorgeschlagen.' } });
    return;
  }
  const r = await aiCall(d, box, 'event', 'Termin', '/api/ai/event', {});
  box.querySelector('.ai-card[data-kind="event"]')?.remove();
  if (!r) return;
  if (!r.found) {
    toast('Die KI hat in dieser Mail keinen Termin gefunden.' + (r.note ? ' ' + r.note : ''), 'info', 6000);
    editEvent(null, { prefill: { ...base, note: 'Kein Termin erkannt – bitte Datum und Uhrzeit eintragen.' } });
    return;
  }
  editEvent(null, { prefill: {
    account_id: d.account_id,
    summary: r.summary || base.summary,
    start: r.start, end: r.end, all_day: r.all_day,
    location: r.location,
    description: [r.description, base.description].filter(Boolean).join('\n\n'),
    note: 'Von der KI aus der Mail vorgeschlagen – bitte prüfen.' + (r.note ? ' ' + r.note : ''),
  } });
}

/** „Immer so behandeln …“: aus einer Mail mit wenigen Klicks eine Filterregel machen. */
function ruleFromMail(d) {
  const email = (d.from.email || '').toLowerCase();
  const domain = email.split('@')[1] || '';
  const subject = (d.subject || '').replace(/^\s*((re|aw|wg|fw|fwd)\s*:\s*)+/i, '').replace(/\b(\d[\d./-]{3,}|#\s*\d+)\b.*$/, '').trim().slice(0, 80);
  const options = [
    ['from', `von ${email}`, { field: 'from', op: 'equals', value: email }],
    domain && !FREEMAIL.has(domain) ? ['domain', `von allen Adressen @${domain}`, { field: 'from', op: 'ends_with', value: '@' + domain }] : null,
    d.list_id ? ['list', `über den Verteiler ${d.list_id}`, { field: 'list', op: 'contains', value: d.list_id }] : null,
    subject.length >= 4 ? ['subject', `mit „${subject}“ im Betreff`, { field: 'subject', op: 'contains', value: subject }] : null,
  ].filter(Boolean);
  const name = 'rule-cond-' + d.id;
  const radios = options.map(([k, label], i) => h('label', { class: 'check' }, h('input', { type: 'radio', name, value: k, checked: i === 0 }), h('span', null, label)));
  const acc = accountById(d.account_id);
  const inOther = d.folder_role !== 'inbox';
  const moveSel = h('select', null,
    h('option', { value: '' }, 'im Posteingang lassen'),
    h('option', { value: 'role:archive' }, 'ins Archiv'),
    h('option', { value: 'role:trash' }, 'in den Papierkorb'),
    h('option', { value: 'role:junk' }, 'in den Spam-Ordner'),
    acc ? h('optgroup', { label: acc.name }, acc.folders.filter((f) => f.selectable && f.role !== 'inbox').map((f) =>
      h('option', { value: 'folder:' + f.id, selected: inOther && f.id === d.folder_id && !['archive', 'trash', 'junk'].includes(f.role) }, '\u00a0'.repeat(f.depth * 2) + f.label))) : null);
  if (inOther && ['archive', 'trash', 'junk'].includes(d.folder_role)) moveSel.value = 'role:' + d.folder_role;
  const markRead = h('input', { type: 'checkbox' });
  const flag = h('input', { type: 'checkbox' });
  const applyNow = h('input', { type: 'checkbox', checked: true });
  const build = () => {
    const k = radios.map((r) => r.querySelector('input')).find((x) => x.checked)?.value;
    const cond = options.find(([key]) => key === k)[2];
    return {
      account_id: moveSel.value.startsWith('folder:') ? d.account_id : null,
      match_all: true, enabled: true,
      conditions: [cond],
      actions: { move: moveSel.value || null, mark_read: markRead.checked, flag: flag.checked },
    };
  };
  modal('Immer so behandeln …', h('div', { class: 'form rule-quick' },
    h('p', { class: 'muted' }, 'Neue Nachrichten …'),
    h('div', { class: 'rule-quick-conds' }, radios),
    h('p', { class: 'muted' }, '… sollen künftig'),
    h('label', { class: 'field' }, h('span', { class: 'field-label' }, 'Verschieben'), moveSel),
    h('label', { class: 'check' }, markRead, h('span', null, 'als gelesen markiert werden')),
    h('label', { class: 'check' }, flag, h('span', null, 'mit Stern markiert werden')),
    h('label', { class: 'check' }, applyNow, h('span', null, 'Regeln gleich auf die Posteingänge anwenden', h('small', { class: 'hint block' }, 'Sonst gilt die Regel nur für neu eingehende Nachrichten.')))), {
    actions: [
      { label: 'Abbrechen' },
      { label: 'Im Regel-Editor öffnen …', onclick: () => { openRuleEditor(build(), () => toast('Regel gespeichert.', 'success')); } },
      { label: 'Regel anlegen', primary: true, onclick: async () => {
        const body = build();
        if (!body.actions.move && !body.actions.mark_read && !body.actions.flag) { toast('Bitte mindestens eine Aktion wählen.', 'error'); return false; }
        try {
          await post('/api/rules', body);
          if (applyNow.checked) {
            const r = await post('/api/rules/apply');
            applyCounts(r);
            toast(`Regel angelegt. ${r.matched || 0} vorhandene Nachricht(en) betroffen, ${r.moved || 0} verschoben.`, 'success', 6000);
            if (state.route.name === 'view') loadList(false, true);
          } else toast('Regel angelegt. Sie gilt ab jetzt für neue Nachrichten.', 'success');
        } catch (e) { errorToast(e); return false; }
      } },
    ],
  });
}

/** Tagesüberblick mit der KI: was ist wichtig, was ist zu tun? */
export async function openBriefing() {
  const body = h('div', { class: 'briefing' }, h('div', { class: 'ai-loading' }, h('div', { class: 'spinner tiny' }), 'Die KI liest Ihre ungelesene Post und die Termine der nächsten Tage …'));
  const dlg = modal('Tagesüberblick', body, { wide: true });
  try {
    const r = await post('/api/ai/briefing');
    if (!dlg.el.isConnected) return;
    mount(body,
      h('p', { class: 'briefing-overview' }, r.overview),
      r.important.length ? h('section', null, h('h3', null, 'Wichtig'),
        h('div', { class: 'briefing-list' }, r.important.map((i) => h('a', { class: 'briefing-item', href: '#/v/unread/' + i.id, onclick: () => dlg.close() },
          h('span', { class: 'acc-dot', style: { background: i.account_color || 'var(--primary)' } }),
          h('span', { class: 'briefing-main' }, h('strong', null, i.subject || '(kein Betreff)'), h('small', null, i.from + ' – ' + i.why)))))) : null,
      r.todos.length ? h('section', null, h('h3', null, 'Zu tun'), h('ul', { class: 'ai-points ai-todos' }, r.todos.map((todo) => h('li', null, todo)))) : null,
      r.events.length ? h('section', null, h('h3', null, 'Termine'), h('ul', { class: 'ai-points' }, r.events.map((e) => h('li', null, `${e.when}: ${e.summary}${e.location ? ' (' + e.location + ')' : ''}${e.status ? ' – ' + e.status : ''}`))),
        h('a', { class: 'link-btn small', href: '#/calendar', onclick: () => dlg.close() }, 'Zum Kalender')) : null,
      h('p', { class: 'ai-note muted small' }, `Grundlage: ${r.unread} ungelesene Nachricht(en) (nur Absender, Betreff und Vorschau) und Ihre Termine. Von der KI erstellt – bitte im Zweifel prüfen.`));
  } catch (e) {
    if (e.data?.not_configured) mount(body, h('p', null, 'Für den Tagesüberblick braucht es eine eingerichtete KI. ', h('a', { href: '#/settings/ai', onclick: () => dlg.close() }, 'Jetzt einrichten')));
    else mount(body, h('p', { class: 'error' }, e.message));
  }
}

/** „Wohin damit?“ – Ordnervorschlag. Funktioniert auch ohne KI (aus bisherigen Ablagen). */
let folderBusy = false;
async function aiFolder(d, box) {
  if (folderBusy) return;
  folderBusy = true;
  const card = aiCardShell('folder', 'Wohin damit?', box);
  card.append(h('div', { class: 'ai-loading', role: 'status' }, h('div', { class: 'spinner tiny' }), 'Suche passenden Ordner …'));
  let r;
  try {
    r = await post('/api/ai/folder', { message_id: d.id });
  } catch (e) {
    card.remove();
    errorToast(e);
    return;
  } finally {
    folderBusy = false;
  }
  if (current?.id !== d.id) return;
  const fresh = aiCardShell('folder', 'Wohin damit?', box);
  const move = async (folderId) => {
    if (folderId === d.folder_id) { toast('Die Nachricht liegt bereits dort.', 'info'); return; }
    fresh.remove();
    await doAction([d.id], 'move', { folder_id: folderId });
  };
  const btn = (f, primary) => h('button', { class: 'btn btn-small' + (primary ? ' btn-primary' : ''), onclick: () => move(f.id) }, icon('folderMove', 15), primary ? `Nach „${f.path}“ verschieben` : f.path);
  if (r.folder) {
    fresh.append(h('p', { class: 'ai-folder-main' }, 'Vorschlag: ', h('strong', null, r.folder.path)));
    if (r.reason) fresh.append(h('p', { class: 'muted small' }, r.reason));
  } else if (!r.new_folder) {
    fresh.append(h('p', null, r.source === 'ai' ? 'Die KI hat keinen passenden Ordner gefunden.' : 'Noch kein passender Ordner bekannt – legen Sie ähnliche Mails ein paarmal ab, dann lernt der Vorschlag mit.'));
    if (r.reason) fresh.append(h('p', { class: 'muted small' }, r.reason));
  }
  const actions = h('div', { class: 'ai-sugg-actions' });
  if (r.folder) actions.append(btn(r.folder, true));
  (r.alternatives || []).forEach((f) => actions.append(btn(f, false)));
  if (r.new_folder) {
    if (!r.folder && r.reason) fresh.append(h('p', { class: 'muted small' }, r.reason));
    actions.append(h('button', { class: 'btn btn-small' + (r.folder ? '' : ' btn-primary'), onclick: async () => {
      try {
        const res = await post('/api/folders', { account_id: r.account_id, name: r.new_folder });
        applyCounts(res);
        await move(res.folder.id);
      } catch (e) { errorToast(e); }
    } }, icon('plus', 15), `Ordner „${r.new_folder}“ anlegen und verschieben`));
  }
  actions.append(h('button', { class: 'btn btn-small btn-ghost', onclick: () => { fresh.remove(); moveDialog([d.id]); } }, 'Anderer Ordner …'));
  fresh.append(actions);
  const note = [r.source === 'ai' ? 'Von der KI vorgeschlagen.' : (r.folder ? 'Aus Ihren bisherigen Ablagen.' : ''), r.note].filter(Boolean).join(' ');
  if (note) fresh.append(h('p', { class: 'ai-note muted small' }, note));
}

async function aiTranslate(d, box) {
  const r = await aiCall(d, box, 'translation', 'Übersetzung', '/api/ai/translate', { target: LANG === 'en' ? 'Englisch' : 'Deutsch' });
  if (!r) return;
  aiCache.set(d.id, { ...(aiCache.get(d.id) || {}), translation: r });
  if (current?.id === d.id) box.querySelector('.ai-card[data-kind="translation"]')?.replaceWith(translationCard(d, r, box));
}

function translationCard(d, r, box) {
  const card = aiCardShell('translation', r.language ? `Übersetzung aus dem ${r.language.replace(/^(\w+)$/, '$1en')}` : 'Übersetzung', box, () => { const c = aiCache.get(d.id); if (c) delete c.translation; });
  card.append(h('div', { class: 'ai-translation' }, r.text));
  card.append(h('p', { class: 'ai-note muted small' }, 'Von der KI übersetzt – maßgeblich ist das Original.'));
  return card;
}

function summaryCard(d, r, box) {
  const card = aiCardShell('summary', 'Zusammenfassung', box, () => { const c = aiCache.get(d.id); if (c) delete c.summary; });
  card.append(h('p', { class: 'ai-summary' }, r.summary));
  if (r.points?.length) card.append(h('ul', { class: 'ai-points' }, r.points.map((p) => h('li', null, p))));
  if (r.todos?.length) {
    card.append(h('div', { class: 'ai-sub' }, icon('check', 14), 'Zu tun'),
      h('ul', { class: 'ai-points ai-todos' }, r.todos.map((p) => h('li', null, p))));
  }
  card.append(h('p', { class: 'ai-note muted small' }, 'Von der KI erstellt – wichtige Angaben bitte in der Nachricht prüfen.'));
  return card;
}

function suggestCard(d, replies, box, hint = '') {
  const card = aiCardShell('replies', 'Antwortvorschläge', box, () => { const c = aiCache.get(d.id); if (c) delete c.replies; });
  if (hint) card.append(h('p', { class: 'muted small ai-hint' }, `Wunsch: „${hint}“`));
  card.append(h('div', { class: 'ai-suggestions' }, replies.map((s) => h('article', { class: 'ai-suggestion' },
    h('div', { class: 'ai-sugg-label' }, s.label),
    h('div', { class: 'ai-sugg-text' }, s.text.replace(/\n{2,}/g, '\n')),
    h('div', { class: 'ai-sugg-actions' },
      h('button', { class: 'btn btn-small btn-primary', onclick: () => openCompose({ mode: 'reply', refId: d.id, bodyHtml: s.html }) }, icon('reply', 15), 'Übernehmen'),
      d.to.length + d.cc.length > 1 ? h('button', { class: 'btn btn-small', title: 'Als Antwort an alle übernehmen', onclick: () => openCompose({ mode: 'reply_all', refId: d.id, bodyHtml: s.html }) }, 'an alle') : null)))));
  card.append(h('div', { class: 'ai-foot' },
    h('button', { class: 'link-btn small', onclick: async () => {
      const wish = await promptDialog('Andere Antwort', 'Was soll die Antwort ausdrücken? (z. B. „zusagen, aber erst nächste Woche“)', hint);
      if (wish && wish.trim()) aiSuggest(d, box, wish.trim());
    } }, 'Andere Richtung …'),
    h('span', { class: 'muted small' }, 'Vor dem Senden prüfen und anpassen.')));
  return card;
}

/** HTML-Mail im abgeschotteten iframe (ohne Skripte). */
function mailFrame(d, images = false) {
  const frame = h('iframe', {
    class: 'mail-frame',
    title: 'Inhalt der Nachricht',
    sandbox: 'allow-same-origin allow-popups allow-popups-to-escape-sandbox',
    referrerpolicy: 'no-referrer',
    loading: 'eager',
    src: `${BASE}/message/${d.id}/html?images=${images || d.images_allowed ? 1 : 0}&dark=${isDark() ? 1 : 0}`,
  });
  const resize = () => {
    try {
      const doc = frame.contentDocument;
      if (!doc?.body) return;
      // Höhe am Inhalt messen, nicht am Dokument: scrollHeight ist nie kleiner als das iframe
      // selbst und wüchse bei Angaben wie 100 % immer weiter.
      const box = doc.getElementById('mmc-mail');
      const pad = parseFloat(doc.defaultView.getComputedStyle(doc.body).paddingBottom) || 0;
      const hgt = box ? box.getBoundingClientRect().bottom + doc.defaultView.scrollY + pad : doc.documentElement.scrollHeight;
      frame.style.height = Math.max(120, Math.ceil(hgt) + 2) + 'px';
    } catch { /* ignorieren */ }
  };
  frame.addEventListener('load', () => {
    resize();
    try {
      const doc = frame.contentDocument;
      doc.querySelectorAll('img').forEach((img) => img.addEventListener('load', resize));
      if (window.ResizeObserver) new ResizeObserver(resize).observe(doc.getElementById('mmc-mail') || doc.body);
      // mailto-Links im eigenen Editor öffnen
      doc.addEventListener('click', (e) => {
        const a = e.target.closest?.('a[href^="mailto:"]');
        if (a) { e.preventDefault(); openCompose({ to: decodeURIComponent(a.getAttribute('href').slice(7).split('?')[0]) }); }
      });
    } catch { /* ignorieren */ }
    setTimeout(resize, 300);
    setTimeout(resize, 1500);
  });
  return frame;
}

function imagesBanner(d) {
  const el = h('div', { class: 'banner banner-info' }, icon('image', 18),
    h('span', null, 'Externe Bilder wurden zum Schutz Ihrer Privatsphäre blockiert.'),
    h('div', { class: 'banner-actions' },
      h('button', { class: 'btn btn-small', onclick: () => {
        d.images_allowed = true; el.remove();
        ui.reader.querySelector('.mail-body').replaceChildren(mailFrame(d, true));
      } }, 'Bilder laden'),
      d.from.email ? h('button', { class: 'btn btn-small', onclick: async () => {
        try { await post('/api/senders/allow-images', { email: d.from.email }); } catch (e) { errorToast(e); return; }
        d.images_allowed = true; el.remove();
        ui.reader.querySelector('.mail-body').replaceChildren(mailFrame(d, true));
        toast('Bilder dieses Absenders werden künftig geladen.', 'success');
      } }, 'Immer von diesem Absender') : null));
  return el;
}

function unsubscribeBanner(d) {
  const u = d.unsubscribe;
  const el = h('div', { class: 'banner banner-news' }, icon('newspaper', 18),
    h('span', null, 'Dies ist ein Newsletter oder eine Massenmail.'),
    h('div', { class: 'banner-actions' },
      u.automatic ? h('button', { class: 'btn btn-small', onclick: async (e) => {
        if (!(await confirmDialog('Abbestellen?', `Vom Verteiler von ${d.from.name || d.from.email} abmelden?`, { okLabel: 'Abbestellen' }))) return;
        e.target.disabled = true;
        try {
          const r = await post(`/api/messages/${d.id}/unsubscribe`);
          if (r.status === 'manual' && r.url) {
            mount(el.querySelector('.banner-actions'), h('a', { class: 'btn btn-small', href: r.url, target: '_blank', rel: 'noopener noreferrer' }, 'Abmeldeseite öffnen'));
          } else {
            mount(el.querySelector('.banner-actions'), h('span', { class: 'ok' }, icon('check', 16), r.message));
          }
          toast(r.message, r.status === 'done' ? 'success' : 'info', 6000);
        } catch (err) { e.target.disabled = false; errorToast(err); }
      } }, 'Abbestellen') : null,
      !u.automatic && u.url ? h('a', { class: 'btn btn-small', href: u.url, target: '_blank', rel: 'noopener noreferrer' }, 'Abmeldeseite öffnen') : null));
  return el;
}

// ---------------------------------------------------------------- Wischgesten (Smartphone)
// Nach links: löschen (im Papierkorb endgültig, mit Rückfrage). Nach rechts: markieren bzw. Markierung entfernen.
// Die Richtung wird nach den ersten Pixeln festgelegt – wer scrollt, löst nichts aus.
function enableSwipe(container) {
  let g = null; // laufende Geste
  const reset = (animate = true) => {
    if (!g) return;
    const { item, under } = g;
    item.style.transition = animate ? 'transform .2s ease' : '';
    item.style.transform = '';
    item.classList.remove('swiping');
    setTimeout(() => { under?.remove(); item.style.transition = ''; }, animate ? 220 : 0);
    g = null;
  };
  container.addEventListener('touchstart', (e) => {
    if (g) reset(false);
    const item = e.target.closest('.msg-item');
    if (!item || e.touches.length !== 1 || e.target.closest('.sel, button, input')) return;
    const touch = e.touches[0];
    // Rand links freilassen – dort liegt die „Zurück“-Geste des Systems
    if (touch.clientX < 18) return;
    g = { item, under: null, x0: touch.clientX, y0: touch.clientY, dx: 0, dir: null, t0: e.timeStamp, lastX: touch.clientX, lastT: e.timeStamp, v: 0, armed: false, width: item.offsetWidth };
  }, { passive: true });

  container.addEventListener('touchmove', (e) => {
    if (!g) return;
    if (e.touches.length !== 1) { reset(); return; }
    const touch = e.touches[0];
    const dx = touch.clientX - g.x0;
    const dy = touch.clientY - g.y0;
    if (!g.dir) {
      if (Math.abs(dx) < 8 && Math.abs(dy) < 8) return;
      g.dir = Math.abs(dx) > Math.abs(dy) * 1.2 ? 'h' : 'v';
      if (g.dir === 'v') { g = null; return; }
      g.x0 = touch.clientX; // ohne Sprung beginnen
      const m = list.items.find((x) => x.id === Number(g.item.dataset.id));
      const isTrash = folderById(m?.folder_id)?.role === 'trash';
      g.trash = isTrash;
      g.flagged = !!m?.flagged;
      g.under = h('div', { class: 'swipe-under' },
        h('span', { class: 'swipe-flag' }, icon('star', 20), g.flagged ? 'Markierung entfernen' : 'Markieren'),
        h('span', { class: 'swipe-del' }, isTrash ? 'Endgültig löschen' : 'Löschen', icon('trash', 20)));
      g.under.style.top = g.item.offsetTop + 'px';
      g.under.style.height = g.item.offsetHeight + 'px';
      container.appendChild(g.under);
      g.item.classList.add('swiping');
      g.item.style.transition = 'none';
    }
    e.preventDefault(); // waagerecht: kein Scrollen nebenbei
    const d = touch.clientX - g.x0;
    // Über die Schwelle hinaus gedämpft
    const max = g.width * 0.85;
    g.dx = Math.max(-max, Math.min(max, d));
    const dt = e.timeStamp - g.lastT;
    if (dt > 0) g.v = (touch.clientX - g.lastX) / dt;
    g.lastX = touch.clientX; g.lastT = e.timeStamp;
    g.item.style.transform = `translateX(${g.dx}px)`;
    const threshold = Math.min(120, g.width * 0.3);
    const armed = Math.abs(g.dx) >= threshold;
    if (armed !== g.armed) { g.armed = armed; if (armed) navigator.vibrate?.(8); }
    g.under.className = 'swipe-under ' + (g.dx < 0 ? 'left' : 'right') + (armed ? ' armed' : '');
  }, { passive: false });

  const end = (cancelled) => {
    if (!g) return;
    if (!g.dir || cancelled) { reset(); return; }
    const { item, dx, v, under } = g;
    const id = Number(item.dataset.id);
    const threshold = Math.min(120, g.width * 0.3);
    // Auch ein kurzer, schneller Wisch in eine Richtung zählt
    const fling = Math.abs(dx) > 40 && Math.abs(v) > 0.6 && Math.sign(v) === Math.sign(dx);
    const go = Math.abs(dx) >= threshold || fling;
    // Den Klick, den der Browser nach dem Loslassen schickt, schlucken – aber nur kurz, sonst ginge der nächste Tipp verloren
    const swallow = (ev) => { ev.preventDefault(); ev.stopPropagation(); };
    item.addEventListener('click', swallow, { once: true, capture: true });
    setTimeout(() => item.removeEventListener('click', swallow, { capture: true }), 350);
    if (go && dx < 0 && !g.trash) {
      g = null;
      item.style.transition = 'transform .18s ease-in';
      item.style.transform = `translateX(-${item.offsetWidth + 20}px)`;
      setTimeout(() => { under.remove(); doAction([id], 'delete'); }, 170);
      return;
    }
    const flagged = g.flagged; const trash = g.trash;
    reset();
    if (!go) return;
    if (dx < 0 && trash) doAction([id], 'delete_forever');
    else if (dx > 0) doAction([id], flagged ? 'unflag' : 'flag');
  };
  container.addEventListener('touchend', () => end(false));
  container.addEventListener('touchcancel', () => end(true));
}
