// MultiMailClient – Hauptmodul: Zustand, Routing, Layout, Abgleich.
import { LOGO } from './logo.js';
import { h, icon, api, post, mount, toast, actionToast, errorToast, setCsrf, BASE, popupMenu, promptDialog, pullToRefresh, modal, confirmDialog, LOCALE, t } from './lib.js';
import { renderList, loadList, openMessage, renderReaderEmpty, listKeyNav, currentMessageAction, openBriefing, draggedMessages, dropMessages } from './mail.js';
import { openCompose, renderDraftList } from './compose.js';
import { renderSettings } from './settings.js';
import { renderCalendar, load as reloadCalendar } from './calendar.js';
import { renderAttachments, load as reloadAttachments } from './attachments.js';
import { routeContacts } from './contacts.js';
import { renderCleanup, load as reloadCleanup } from './cleanup.js';
import { checkNewMail, notifyEnabled, showReminders, setBadge, pushSupported, enablePush, deviceLabel, needsHomeScreen } from './notify.js';
import { initOffline, clearOfflineData, outbox, flushOutbox, dropFromOutbox } from './offline.js';
import { POPOUT, onBroadcast, closeWindow } from './popout.js';
import { openPalette } from './palette.js';
import { routeMailings } from './mailings.js';

export const state = {
  user: null,
  settings: {},
  version: '',
  accounts: [],
  unified: { inbox_unread: 0, flagged: 0, pending: 0, drafts: 0 },
  route: { name: 'view', view: 'inbox', folderId: null, messageId: null, tab: null },
  query: '',
  queryScope: 'all',
  querySort: 'date',
  syncing: false,
  searches: [],
  tags: [],
  collapsed: JSON.parse(localStorage.getItem('mmc.collapsed') || '{}'),
};

export const ui = {};

// ---------------------------------------------------------------- Start
export async function boot() {
  try {
    const data = await api('/api/bootstrap');
    state.user = data.user;
    state.settings = data.settings;
    state.version = data.version;
    // Eingeklappte Bereiche: Stand vom Server (gilt auf allen Geräten), sonst der aus diesem Browser
    if (Array.isArray(data.settings.sidebar_collapsed) && (data.settings.sidebar_collapsed.length || localStorage.getItem('mmc.collapsed.synced'))) {
      state.collapsed = Object.fromEntries(data.settings.sidebar_collapsed.map((k) => [k, true]));
      localStorage.setItem('mmc.collapsed', JSON.stringify(state.collapsed));
    } else if (Object.keys(state.collapsed).length) {
      saveCollapsed(); // bisher nur in diesem Browser gespeichert → einmal auf den Server übernehmen
    }
    setCsrf(data.csrf);
    applyCounts(data);
    mailboxChanged(data);
    applyTheme();
  } catch (e) {
    mount(document.getElementById('app'), h('div', { class: 'boot' }, h('p', null, e.message)));
    return;
  }
  buildShell();
  window.addEventListener('hashchange', route);
  route();
  document.addEventListener('keydown', onKey);
  if (POPOUT) {
    initPopout();
    return;
  }
  // Änderungen aus einem eigenen Mail- oder Editorfenster übernehmen
  onBroadcast(() => {
    api('/api/counts').then(applyCounts).catch(() => {});
    if (state.route.name === 'view') loadList(false, true);
    else if (state.route.name === 'drafts' || state.route.name === 'approvals') route();
  });
  startSyncLoop();
  initOffline(applyCounts);
  setTimeout(() => offerMobilePush().catch(() => {}), 2500);
  window.addEventListener('mmc-outbox', () => renderSidebar());
}

export function applyTheme() {
  const themeName = state.settings.theme || 'auto';
  document.documentElement.dataset.theme = themeName;
  document.documentElement.dataset.density = state.settings.density === 'compact' ? 'compact' : 'comfortable';
  document.documentElement.classList.toggle('ui-modern', state.settings.ui_style !== 'classic');
  document.querySelectorAll('.density-btn').forEach(drawDensityBtn);
}

/** Knopf in der Listenkopfzeile: zeigt, wohin umgeschaltet wird. */
export function drawDensityBtn(btn) {
  const compact = state.settings.density === 'compact';
  const label = compact ? 'Normale Ansicht (d)' : 'Kompakte Ansicht (d)';
  btn.title = t(label);
  btn.setAttribute('aria-label', t(label));
  btn.setAttribute('aria-pressed', compact ? 'true' : 'false');
  btn.replaceChildren(icon(compact ? 'maximize' : 'minimize'));
}

/** Kompakte Ansicht ein-/ausschalten (Taste „d“) – wirkt sofort und wird gespeichert. */
export async function toggleDensity() {
  const next = state.settings.density === 'compact' ? 'comfortable' : 'compact';
  state.settings.density = next;
  applyTheme();
  toast(next === 'compact' ? 'Kompakte Ansicht' : 'Normale Ansicht', 'info', 1500);
  try { state.settings = (await post('/api/settings', { density: next })).settings; } catch (e) { errorToast(e); }
}

export function isDark() {
  const curTheme = document.documentElement.dataset.theme;
  return curTheme === 'dark' || (curTheme === 'auto' && window.matchMedia('(prefers-color-scheme: dark)').matches);
}

// ---------------------------------------------------------------- Push auf dem Handy anbieten (einmal je Gerät)
const PUSH_PROMPT = 'mmc.pushPrompt';
async function offerMobilePush() {
  const mobile = window.matchMedia('(max-width: 820px), (pointer: coarse)').matches;
  if (!mobile || localStorage.getItem(PUSH_PROMPT)) return;
  const later = (note) => { localStorage.setItem(PUSH_PROMPT, String(Date.now())); note.close(); };
  if (needsHomeScreen()) {
    // iPhone im Browser: Push gibt es erst als App vom Home-Bildschirm
    const note = actionToast([icon('bell', 16), h('span', null, 'Push-Benachrichtigungen auf dem iPhone: unten auf „Teilen“ tippen, dann „Zum Home-Bildschirm“ – und MultiMailClient von dort öffnen.'),
      h('button', { class: 'btn btn-small', onclick: () => later(note) }, 'Verstanden')]);
    return;
  }
  if (!pushSupported() || Notification.permission === 'denied') return;
  // Nur nachsehen, nicht registrieren: Der Service Worker kommt erst, wenn Push wirklich eingeschaltet wird
  const reg = await navigator.serviceWorker.getRegistration(BASE + '/').catch(() => null);
  if (reg && (await reg.pushManager.getSubscription().catch(() => null))) return;
  // Schlüssel vorher holen: Die Berechtigungsabfrage muss direkt auf das Tippen folgen (Safari)
  const info = await api('/api/push');
  const note = actionToast([icon('bell', 16), h('span', null, 'Bei neuen Mails auf diesem Handy benachrichtigen – auch wenn MultiMailClient geschlossen ist?'),
    h('button', { class: 'btn btn-small btn-primary', onclick: async () => {
      later(note);
      try {
        await enablePush(info.public_key, deviceLabel());
        toast(info.background?.ok ? 'Push eingeschaltet.' : 'Push eingeschaltet. Damit Mails auch ohne geöffnete Seite ankommen, braucht der Server noch den Abruf im Hintergrund – siehe Einstellungen → Allgemein → Benachrichtigungen.', 'success', info.background?.ok ? 3000 : 9000);
      } catch (e) { errorToast(e); }
    } }, 'Einschalten'),
    h('button', { class: 'btn btn-small', onclick: () => later(note) }, 'Nicht jetzt')]);
}

export function applyCounts(data) {
  if (data.accounts) state.accounts = data.accounts;
  if (data.unified) state.unified = data.unified;
  if (data.searches) state.searches = data.searches;
  if (data.tags) state.tags = data.tags;
  if (ui.sidebar) renderSidebar();
  const n = state.unified.inbox_unread;
  if (!POPOUT) document.title = (n > 0 ? `(${n}) ` : '') + 'MultiMailClient';
  setBadge(n);
}

/**
 * Stand des Postfachs (Fingerabdruck vom Server: neueste Nachricht, Anzahl und Ungelesene je
 * Ordner, Entwürfe). Ändert er sich, wird die offene Liste neu geladen – auch wenn die neuen
 * Mails nicht dieses Fenster geholt hat, sondern der Abruf im Hintergrund oder ein anderes Gerät.
 */
let mailboxStamp = null;
function mailboxChanged(data) {
  if (!data?.stamp) return false;
  const changed = mailboxStamp !== null && data.stamp !== mailboxStamp;
  mailboxStamp = data.stamp;
  return changed;
}

/** Kurze Abfrage alle 15 Sekunden, solange das Fenster sichtbar ist. */
let stampBusy = false;
async function checkStamp() {
  if (stampBusy || state.syncing || document.hidden || !navigator.onLine) return;
  stampBusy = true;
  try {
    const { stamp } = await api('/api/stamp');
    if (mailboxStamp === null || stamp === mailboxStamp) { mailboxStamp ??= stamp; return; }
    const counts = await api('/api/counts');
    applyCounts(counts);
    mailboxChanged(counts);
    if (state.route.name === 'view') loadList(false, true);
    else if (state.route.name === 'drafts' || state.route.name === 'approvals') route();
  } catch { /* nächster Versuch in 15 Sekunden */ } finally { stampBusy = false; }
}

export function folderById(id) {
  for (const a of state.accounts) for (const f of a.folders) if (f.id === id) return f;
  return null;
}
export function accountById(id) { return state.accounts.find((a) => a.id === id) || null; }

/** Eigenes Fenster: nur Lesebereich bzw. Editor; schließt sich, wenn die Arbeit erledigt ist. */
function initPopout() {
  window.addEventListener('mmc-compose-closed', (e) => {
    if (state.route.name !== 'compose') return;
    if (e.detail?.sending) {
      mount(ui.reader, h('div', { class: 'reader-empty' }, icon('send', 40), h('p', null, 'Die Nachricht wird gesendet …')));
      return;
    }
    closeWindow();
  });
  window.addEventListener('mmc-send-done', (e) => {
    if (state.route.name === 'compose' && !document.querySelector('.compose')) setTimeout(closeWindow, e.detail?.ok === false ? 8000 : 1500);
  });
}

// ---------------------------------------------------------------- Layout
function buildShell() {
  const app = document.getElementById('app');
  app.className = 'shell' + (POPOUT ? ' popout' : '');
  ui.sidebar = h('aside', { class: 'sidebar', 'aria-label': 'Ordner' });
  ui.scrim = h('div', { class: 'scrim', onclick: () => toggleDrawer(false) });
  ui.listPane = h('section', { class: 'list-pane', 'aria-label': 'Nachrichtenliste' });
  ui.reader = h('section', { class: 'reader-pane', 'aria-label': 'Nachricht' });
  ui.page = h('section', { class: 'page-pane' });
  ui.fab = h('button', { class: 'fab', title: 'Neue E-Mail (c)', 'aria-label': 'Neue E-Mail', onclick: () => openCompose({}) }, icon('pen', 22));
  const main = h('main', { class: 'main', id: 'main' }, ui.listPane, ui.reader, ui.page);
  // Sprunglink für Tastatur und Bildschirmleser: direkt zur Liste bzw. zum Inhalt
  const skip = h('a', { class: 'skip-link', href: '#main', onclick: (e) => {
    e.preventDefault();
    const target = document.querySelector('.shell.mode-page .page-pane h1, .msg-item.active, .msg-item, .reader-pane h1') || main;
    if (!target.hasAttribute('tabindex') && !target.matches('a, button')) target.setAttribute('tabindex', '-1');
    target.focus();
  } }, 'Zum Inhalt springen');
  mount(app, skip, ui.sidebar, ui.scrim, main, ui.fab);
  // Kalender und Anhänge: nach unten ziehen lädt neu (Einstellungen nicht)
  pullToRefresh(ui.page, async () => {
    if (state.route.name === 'attachments') await reloadAttachments();
    else if (state.route.name === 'cleanup') await reloadCleanup();
    else if (state.route.name === 'calendar') { await syncNow({ quiet: true }); await tick(); await reloadCalendar(); }
  }, { host: main });
  renderSidebar();
}

export function toggleDrawer(open) {
  document.getElementById('app').classList.toggle('drawer-open', open ?? !document.getElementById('app').classList.contains('drawer-open'));
}

function navItem(label, iconName, href, count, opts = {}) {
  const active = location.hash === href || (href === '#/v/inbox' && (location.hash === '' || location.hash === '#/'))
    || (opts.prefix && location.hash.startsWith(opts.prefix));
  return h('a', {
    class: 'nav-item' + (active ? ' active' : '') + (opts.highlight && count ? ' highlight' : ''),
    href,
    onclick: () => toggleDrawer(false),
    style: opts.indent ? { paddingLeft: (12 + opts.indent * 14) + 'px' } : null,
  },
  opts.dot ? h('span', { class: 'acc-dot', style: { background: opts.dot } }) : icon(iconName, 18),
  h('span', { class: 'nav-label' }, label),
  count ? h('span', { class: 'badge' + (opts.muted ? ' muted' : '') }, count > 999 ? '999+' : String(count)) : null);
}

const ROLE_ICON = { inbox: 'inbox', sent: 'send', drafts: 'file', trash: 'trash', junk: 'alert', archive: 'archive' };

export function renderSidebar() {
  const u = state.unified;
  const accounts = state.accounts.filter((a) => a.enabled);
  const nodes = [
    h('div', { class: 'side-head' },
      h('a', { class: 'brand-link', href: '#/v/inbox', html: LOGO }),
      h('button', { class: 'icon-btn only-mobile', title: 'Schließen', onclick: () => toggleDrawer(false) }, icon('close'))),
    h('button', { class: 'btn btn-primary btn-compose', onclick: () => { toggleDrawer(false); openCompose({}); } }, icon('pen', 18), 'Neue E-Mail'),
    h('div', { class: 'offline-note' }, icon('cloud', 16), h('span', null, 'Offline – Sie sehen gespeicherte Daten.')),
    outbox().length ? h('button', { class: 'nav-item outbox-item', onclick: () => outboxDialog() }, icon('send', 18), h('span', { class: 'nav-label' }, 'Ausgang'), h('span', { class: 'badge' }, String(outbox().length))) : null,
    h('nav', { class: 'nav' },
      navItem('Alle Posteingänge', 'layers', '#/v/inbox', u.inbox_unread),
      navItem('Ungelesen', 'mail', '#/v/unread', 0),
      navItem('Markiert', 'star', '#/v/flagged', u.flagged, { muted: true }),
      navItem('Wartet auf mich', 'reply', '#/v/waiting', u.waiting || 0, { muted: true }),
      navItem('Wartet auf andere', 'forward', '#/v/awaiting', u.awaiting || 0, { muted: true }),
      navItem('Zurückgestellt', 'clock', '#/v/snoozed', u.snoozed, { muted: true }),
      navItem('Newsletter', 'newspaper', '#/v/newsletters', 0),
      navItem('Gesendet', 'send', '#/v/sent', 0),
      navItem('Kalender', 'calendar', '#/calendar', (u.invites || 0) + (u.bookings || 0), { prefix: '#/calendar', highlight: true }),
      navItem('Kontakte', 'users', '#/contacts', 0, { prefix: '#/contacts' }),
      navItem('Anhänge', 'paperclip', '#/attachments', 0),
      navItem('Aufräumen', 'archive', '#/cleanup', 0, { muted: true }),
      navItem(u.scheduled ? `Entwürfe · ${u.scheduled} geplant` : 'Entwürfe', 'file', '#/drafts', u.drafts + (u.scheduled || 0), { muted: true }),
      navItem('KI-Freigaben', 'bot', '#/approvals', u.pending, { highlight: true }),
      state.settings.ai_rewrite_configured ? h('button', { class: 'nav-item', onclick: () => { toggleDrawer(false); openBriefing(); } }, icon('sun', 18), h('span', { class: 'nav-label' }, 'Tagesüberblick')) : null),
  ];

  if (state.searches.length || state.tags.length) {
    const key = 'searches';
    const collapsed = !!state.collapsed[key];
    nodes.push(h('div', { class: 'side-section' },
      h('button', { class: 'side-section-head', onclick: () => toggleCollapsed(key) },
        h('span', { class: 'acc-toggle' + (collapsed ? ' collapsed' : '') }, icon('chevron', 14)), 'Suchen & Schlagworte'),
      collapsed ? null : h('div', null,
        state.searches.map((s) => navItem(s.name, 'bookmark', '#/s/' + s.id, s.unread || 0)),
        state.tags.map((tagItem) => navItem(tagItem.label, 'tag', '#/t/' + encodeURIComponent(tagItem.keyword), 0, { dot: tagItem.color })))));
  }

  if (!state.accounts.length) {
    nodes.push(h('div', { class: 'side-empty' }, h('p', null, 'Noch kein Konto eingerichtet.'),
      h('a', { class: 'btn btn-small', href: '#/settings/accounts' }, icon('plus', 16), 'Konto hinzufügen')));
  }

  const toggleCollapsed = (key) => {
    if (state.collapsed[key]) delete state.collapsed[key];
    else state.collapsed[key] = true;
    localStorage.setItem('mmc.collapsed', JSON.stringify(state.collapsed));
    saveCollapsed();
    renderSidebar();
  };
  const accountNode = (a, sameDomainAsPrev) => {
    const collapsed = !!state.collapsed[a.id];
    const inbox = a.folders.find((f) => f.role === 'inbox');
    const head = h('div', { class: 'acc-head' },
      h('button', { class: 'acc-toggle' + (collapsed ? ' collapsed' : ''), title: collapsed ? 'Ausklappen' : 'Einklappen', onclick: () => {
        toggleCollapsed(a.id);
      } }, icon('chevron', 14)),
      h('span', { class: 'acc-dot', style: { background: a.color } }),
      inbox
        ? h('a', { class: 'acc-name' + (collapsed && ownFolder(a) ? ' active' : ''), href: '#/f/' + inbox.id, title: a.email + ' – ' + t('Posteingang öffnen'), onclick: () => toggleDrawer(false) }, a.name)
        : h('span', { class: 'acc-name', title: a.email }, a.name),
      a.last_error ? h('span', { class: 'acc-error', title: a.last_error }, icon('alert', 14)) : null,
      !a.last_error && a.quota_total && a.quota_used / a.quota_total >= 0.9 ? h('a', { class: 'acc-error', href: '#/settings/accounts', title: `Postfach zu ${Math.round((a.quota_used / a.quota_total) * 100)} % voll` }, icon('database', 14)) : null,
      inbox && inbox.unread ? h('span', { class: 'badge' }, String(inbox.unread)) : null,
      h('button', { class: 'icon-btn small acc-menu', title: 'Kontomenü', onclick: (e) => accountMenu(e.currentTarget, a) }, icon('more', 16)));
    const list = h('div', { class: 'acc-folders', hidden: collapsed },
      a.folders.filter((f) => f.selectable || f.role).map((f) => folderDrop(navItem(f.label, ROLE_ICON[f.role] || 'folder', '#/f/' + f.id,
        f.role === 'sent' || f.role === 'drafts' || f.role === 'trash' ? 0 : f.unread,
        { indent: f.depth, muted: f.role === 'junk' }), a, f)));
    const node = h('div', { class: 'acc' + (sameDomainAsPrev ? ' same-domain' : ''), 'data-id': a.id }, head, list);
    accountDrag(node, head, a);
    // Nachrichten über ein eingeklapptes Konto ziehen: kurz warten, dann aufklappen
    let openTimer = null;
    head.addEventListener('dragenter', () => {
      if (collapsed && draggedMessages()?.accountId === a.id && !openTimer) openTimer = setTimeout(() => { toggleCollapsed(a.id); }, 600);
    });
    head.addEventListener('dragleave', (e) => { if (!head.contains(e.relatedTarget)) { clearTimeout(openTimer); openTimer = null; } });
    return node;
  };

  // Konten in der eigenen Reihenfolge, immer sichtbar. Folgen mehrere Konten derselben Domain aufeinander,
  // steht darüber nur eine kleine Beschriftung.
  const domainOf = (a) => (a.email.split('@')[1] || '').toLowerCase();
  accounts.forEach((a, i) => {
    const d = domainOf(a);
    const prev = accounts[i - 1], next = accounts[i + 1];
    if (d && (!prev || domainOf(prev) !== d) && next && domainOf(next) === d) {
      nodes.push(h('div', { class: 'acc-domain', 'aria-hidden': 'true' }, d));
    }
    nodes.push(accountNode(a, prev && domainOf(prev) === d));
  });

  nodes.push(h('div', { class: 'side-foot' },
    navItem('Einstellungen', 'settings', '#/settings/accounts', 0, { prefix: '#/settings' }),
    h('button', { class: 'nav-item', onclick: logout }, icon('logout', 18), h('span', { class: 'nav-label' }, 'Abmelden')),
    h('div', { class: 'side-version' }, 'Version ' + state.version)));
  mount(ui.sidebar, ...nodes);
}

// Ist gerade ein Ordner dieses Kontos geöffnet? (für die Markierung am eingeklappten Konto)
function ownFolder(a) {
  const m = location.hash.match(/^#\/f\/(\d+)/);
  return !!m && a.folders.some((f) => f.id === Number(m[1]));
}

// Eingeklappte Bereiche kurz gesammelt auf dem Server speichern – so bleiben sie auch nach dem Leeren des Browsers und auf anderen Geräten
let collapsedTimer = 0;
function saveCollapsed() {
  clearTimeout(collapsedTimer);
  collapsedTimer = setTimeout(() => {
    const keys = Object.keys(state.collapsed).filter((k) => state.collapsed[k]);
    post('/api/settings', { sidebar_collapsed: keys })
      .then((r) => { state.settings = r.settings; localStorage.setItem('mmc.collapsed.synced', '1'); })
      .catch(() => {});
  }, 600);
}

// Nachrichten aus der Liste auf einen Ordner ziehen (nur Ordner desselben Kontos)
function folderDrop(el, a, f) {
  const accepts = () => {
    const d = draggedMessages();
    return d && f.selectable && d.accountId === a.id && !(d.folders.size === 1 && d.folders.has(f.id));
  };
  el.addEventListener('dragover', (e) => {
    if (!accepts()) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = 'move';
    el.classList.add('drop-target');
  });
  el.addEventListener('dragleave', (e) => { if (!el.contains(e.relatedTarget)) el.classList.remove('drop-target'); });
  el.addEventListener('drop', (e) => {
    if (!accepts()) return;
    e.preventDefault();
    dropMessages(f.id);
  });
  return el;
}

// Reihenfolge der Konten: Kopfzeile ziehen und vor/hinter einem anderen Konto ablegen
let dragAccount = null;
function accountDrag(node, head, a) {
  head.draggable = true;
  head.addEventListener('dragstart', (e) => {
    dragAccount = a.id;
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', 'acc:' + a.id);
    node.classList.add('dragging');
  });
  head.addEventListener('dragend', () => {
    dragAccount = null;
    document.querySelectorAll('.acc.dragging, .acc.drop-before, .acc.drop-after').forEach((n) => n.classList.remove('dragging', 'drop-before', 'drop-after'));
  });
  node.addEventListener('dragover', (e) => {
    if (dragAccount === null || dragAccount === a.id) return;
    e.preventDefault();
    const r = node.getBoundingClientRect();
    const after = e.clientY > r.top + r.height / 2;
    node.classList.toggle('drop-after', after);
    node.classList.toggle('drop-before', !after);
  });
  node.addEventListener('dragleave', (e) => {
    if (!node.contains(e.relatedTarget)) node.classList.remove('drop-before', 'drop-after');
  });
  node.addEventListener('drop', (e) => {
    if (dragAccount === null || dragAccount === a.id) return;
    e.preventDefault();
    const after = node.classList.contains('drop-after');
    const moving = dragAccount;
    dragAccount = null;
    const ids = state.accounts.map((x) => x.id).filter((id) => id !== moving);
    ids.splice(ids.indexOf(a.id) + (after ? 1 : 0), 0, moving);
    saveAccountOrder(ids);
  });
}

async function saveAccountOrder(ids) {
  // sofort anzeigen, dann speichern
  const byId = new Map(state.accounts.map((x) => [x.id, x]));
  state.accounts = ids.map((id) => byId.get(id)).filter(Boolean);
  renderSidebar();
  try { applyCounts(await post('/api/accounts/order', { ids })); } catch (e) { errorToast(e); }
}

function moveAccount(a, step) {
  const ids = state.accounts.map((x) => x.id);
  const i = ids.indexOf(a.id);
  // nur über sichtbare (aktive) Konten hinweg verschieben
  let j = i + step;
  while (j >= 0 && j < ids.length && !state.accounts[j].enabled) j += step;
  if (j < 0 || j >= ids.length) return;
  ids.splice(i, 1);
  ids.splice(j, 0, a.id);
  saveAccountOrder(ids).then(() => document.querySelector(`.acc[data-id="${a.id}"] .acc-menu`)?.focus());
}

function accountMenu(anchor, a) {
  const visible = state.accounts.filter((x) => x.enabled);
  const pos = visible.findIndex((x) => x.id === a.id);
  popupMenu(anchor, [
    { label: 'Jetzt abrufen', icon: 'refresh', onclick: () => syncNow({ account_id: a.id, force: true }) },
    { label: 'Neuer Ordner …', icon: 'plus', onclick: async () => {
      const name = await promptDialog('Neuer Ordner', 'Name des Ordners');
      if (!name) return;
      try { applyCounts(await post('/api/folders', { account_id: a.id, name })); toast('Ordner angelegt.', 'success'); } catch (e) { errorToast(e); }
    } },
    { label: 'Konto bearbeiten', icon: 'settings', onclick: () => { location.hash = '#/settings/accounts/' + a.id; } },
    visible.length > 1 ? '-' : null,
    pos > 0 ? { label: 'Nach oben', icon: 'up', onclick: () => moveAccount(a, -1) } : null,
    pos >= 0 && pos < visible.length - 1 ? { label: 'Nach unten', icon: 'down', onclick: () => moveAccount(a, 1) } : null,
  ]);
}

function outboxDialog() {
  const list = outbox();
  const dlg = modal('Ausgang', h('div', null,
    h('p', { class: 'muted' }, 'Diese Nachrichten wurden ohne Verbindung gesendet und gehen automatisch hinaus, sobald der Server wieder erreichbar ist.'),
    h('div', { class: 'outbox-list' }, list.map((x) => h('div', { class: 'cleanup-row' },
      h('div', { class: 'grow' }, h('strong', null, x.data.subject || '(ohne Betreff)'),
        h('div', { class: 'muted small' }, 'An ' + [...(x.data.to || []), ...(x.data.cc || [])].map((a) => a.email).join(', ') + ' · ' + new Date(x.queuedAt).toLocaleString(LOCALE))),
      h('button', { class: 'btn btn-small', onclick: async () => {
        if (!(await confirmDialog('Aus dem Ausgang nehmen?', 'Die Nachricht wird nicht gesendet' + (x.draftId ? ' und bleibt unter „Entwürfe“.' : ' und verworfen.'), { okLabel: 'Nicht senden', danger: !x.draftId }))) return;
        dropFromOutbox(x.key); dlg.close(); if (outbox().length) outboxDialog();
      } }, 'Nicht senden'))))), {
    actions: [
      { label: 'Schließen' },
      { label: 'Jetzt senden', primary: true, onclick: async () => {
        if (!navigator.onLine) { toast('Noch keine Verbindung.', 'error'); return false; }
        await flushOutbox(applyCounts);
      } },
    ],
  });
}

async function logout() {
  if (outbox().length && !(await confirmDialog('Ausgang nicht leer', `${outbox().length} Nachricht(en) im Ausgang wurden noch nicht gesendet und gehen beim Abmelden verloren.`, { okLabel: 'Trotzdem abmelden', danger: true }))) return;
  await clearOfflineData();
  try { await post('/logout'); } catch { /* egal */ }
  location.href = BASE + '/login';
}

// ---------------------------------------------------------------- Routing
export function route() {
  const hash = location.hash.replace(/^#\/?/, '');
  const parts = hash.split('/').filter(Boolean);
  const app = document.getElementById('app');
  const r = { name: 'view', view: 'inbox', folderId: null, messageId: null, tab: null, sub: null };
  if (parts[0] === 'v' && parts[1]) { r.view = parts[1]; r.messageId = parts[2] ? Number(parts[2]) : null; }
  else if (parts[0] === 'f' && parts[1]) { r.view = 'folder:' + Number(parts[1]); r.folderId = Number(parts[1]); r.messageId = parts[2] ? Number(parts[2]) : null; }
  else if (parts[0] === 'drafts' || parts[0] === 'approvals') { r.name = parts[0]; }
  else if (parts[0] === 'settings') { r.name = 'settings'; r.tab = parts[1] || 'accounts'; r.sub = parts[2] || null; }
  else if (parts[0] === 's' && parts[1]) { r.view = 'search:' + Number(parts[1]); r.searchId = Number(parts[1]); r.messageId = parts[2] ? Number(parts[2]) : null; }
  else if (parts[0] === 't' && parts[1]) { r.view = 'tag:' + decodeURIComponent(parts[1]); r.tag = decodeURIComponent(parts[1]); r.messageId = parts[2] ? Number(parts[2]) : null; }
  else if (parts[0] === 'calendar') { r.name = 'calendar'; r.sub = parts[1] || null; }
  else if (parts[0] === 'attachments') { r.name = 'attachments'; }
  else if (parts[0] === 'mailings') { r.name = 'mailings'; r.sub = parts[1] || null; }
  else if (parts[0] === 'contacts') { r.name = 'contacts'; r.sub = parts[1] || null; }
  else if (parts[0] === 'cleanup') { r.name = 'cleanup'; }
  else if (POPOUT && parts[0] === 'm') { r.name = 'message'; r.messageId = parts[1] ? Number(parts[1]) : null; }
  else if (POPOUT && parts[0] === 'compose') { r.name = 'compose'; r.sub = parts[1] || null; r.refId = parts[2] ? Number(parts[2]) : null; }
  else if (parts[0] === 'q' && parts[1]) { r.view = 'all'; r.q = decodeURIComponent(parts[1]); r.messageId = parts[2] ? Number(parts[2]) : null; }

  const prev = state.route;
  state.route = r;
  if (POPOUT) {
    routePopout(r, prev);
    return;
  }
  renderSidebar();
  app.classList.toggle('mode-page', r.name === 'settings' || r.name === 'calendar' || r.name === 'attachments' || r.name === 'cleanup' || r.name === 'contacts' || r.name === 'mailings');
  app.classList.toggle('show-reader', !!r.messageId);

  if (r.name === 'settings') {
    renderSettings(ui.page, r.tab, r.sub);
    return;
  }
  if (r.name === 'attachments') {
    if (prev.name !== 'attachments') renderAttachments(ui.page);
    return;
  }
  if (r.name === 'contacts') {
    routeContacts(ui.page, r.sub, prev.name);
    return;
  }
  if (r.name === 'mailings') {
    routeMailings(ui.page, r.sub);
    return;
  }
  if (r.name === 'cleanup') {
    if (prev.name !== 'cleanup') renderCleanup(ui.page);
    return;
  }
  if (r.name === 'calendar') {
    if (prev.name !== 'calendar' || r.sub) renderCalendar(ui.page, r.sub);
    return;
  }
  if (r.name === 'drafts' || r.name === 'approvals') {
    renderDraftList(ui.listPane, r.name);
    renderReaderEmpty(ui.reader, r.name === 'approvals' ? 'Von der KI vorbereitete E-Mails erscheinen hier und werden erst nach Ihrer Freigabe gesendet.' : 'Wählen Sie einen Entwurf aus.');
    return;
  }

  const listChanged = prev.view !== r.view || prev.name !== r.name || prev.q !== r.q || !ui.listPane.querySelector('.msg-list');
  if (listChanged) {
    state.query = '';
    if (r.searchId) {
      const s = state.searches.find((x) => x.id === r.searchId);
      state.query = s ? s.query : '';
      state.queryScope = 'all';
    } else if (r.tag) {
      state.query = 'tag:' + r.tag;
      state.queryScope = 'all';
    } else if (r.q) {
      state.query = r.q;
      state.queryScope = 'all';
    }
    renderList(ui.listPane);
    loadList(true);
    if (r.folderId) syncNow({ folder_id: r.folderId, quiet: true });
  } else {
    ui.listPane.querySelectorAll('.msg-item.active').forEach((el) => el.classList.remove('active'));
    if (r.messageId) ui.listPane.querySelector(`.msg-item[data-id="${r.messageId}"]`)?.classList.add('active');
  }
  if (r.messageId) openMessage(r.messageId);
  else renderReaderEmpty(ui.reader);
}

/** Eigenes Fenster: Nachricht (#/m/ID) oder Editor (#/compose/ENTWURF bzw. #/compose/reply|reply_all|forward/ID). Alles andere öffnet die normale Ansicht. */
function routePopout(r, prev) {
  const app = document.getElementById('app');
  app.classList.add('show-reader');
  if (r.name === 'message') {
    if (r.messageId) openMessage(r.messageId);
    else mount(ui.reader, h('div', { class: 'reader-empty' }, icon('check', 40), h('p', null, 'Erledigt – dieses Fenster kann geschlossen werden.')));
    return;
  }
  if (r.name === 'compose') {
    if (prev.name === 'compose') return;
    mount(ui.reader, h('div', { class: 'reader-empty' }));
    const mode = ['reply', 'reply_all', 'forward'].includes(r.sub) ? r.sub : null;
    openCompose(mode ? { mode, refId: r.refId } : (/^\d+$/.test(r.sub || '') ? { draftId: Number(r.sub) } : {}));
    return;
  }
  // z. B. „Im Kalender zeigen“: dieses Fenster wird zur normalen Anwendung
  location.href = `${BASE}/${location.hash}`;
}

export function viewHref(messageId) {
  if (POPOUT) return '#/m/' + (messageId || '');
  const r = state.route;
  const base = r.folderId ? '#/f/' + r.folderId : r.searchId ? '#/s/' + r.searchId : r.tag ? '#/t/' + encodeURIComponent(r.tag) : r.q ? '#/q/' + encodeURIComponent(r.q) : '#/v/' + r.view;
  return messageId ? base + '/' + messageId : base;
}

export function viewTitle() {
  const r = state.route;
  if (r.folderId) {
    const f = folderById(r.folderId);
    const a = f ? accountById(f.account_id) : null;
    return { title: f ? f.label : 'Ordner', sub: a ? a.name : '' };
  }
  if (r.searchId) return { title: state.searches.find((x) => x.id === r.searchId)?.name || 'Gespeicherte Suche', sub: 'Gespeicherte Suche' };
  if (r.tag) return { title: state.tags.find((x) => x.keyword === r.tag)?.label || r.tag, sub: 'Schlagwort' };
  const titles = { inbox: 'Alle Posteingänge', unread: 'Ungelesen', flagged: 'Markiert', snoozed: 'Zurückgestellt', waiting: 'Wartet auf mich', awaiting: 'Wartet auf andere', newsletters: 'Newsletter', sent: 'Gesendet', all: 'Alle Nachrichten' };
  return { title: titles[r.view] || 'Nachrichten', sub: '' };
}

// ---------------------------------------------------------------- Abgleich
let syncTimer = null;
export async function syncNow({ account_id, folder_id, force = false, quiet = false } = {}) {
  if (state.syncing && !folder_id) return;
  state.syncing = true;
  document.getElementById('app').classList.add('is-syncing');
  try {
    const body = {};
    if (account_id) body.account_id = account_id;
    if (folder_id) body.folder_id = folder_id;
    if (force) body.force = true;
    const res = await post('/api/sync', body);
    applyCounts(res);
    checkNewMail((id) => { location.hash = '#/v/inbox/' + id; });
    const newCount = (res.results || []).reduce((s, r) => s + (r.new || 0), 0);
    const errors = (res.results || []).filter((r) => r.error);
    if ((mailboxChanged(res) || newCount > 0) && state.route.name === 'view') loadList(false, true);
    if (!quiet && errors.length) toast('Abruf teilweise fehlgeschlagen: ' + errors[0].error, 'error', 7000);
    else if (!quiet && force) toast(newCount ? `${newCount} neue Nachricht(en).` : 'Keine neuen Nachrichten.', 'success');
    if ((res.results || []).some((r) => !r.complete && !r.error && !r.skipped)) {
      setTimeout(() => syncNow({ account_id, folder_id, quiet: true }), 1500);
    }
  } catch (e) {
    if (!quiet) errorToast(e);
  } finally {
    state.syncing = false;
    document.getElementById('app').classList.remove('is-syncing');
  }
}

/** Hintergrundaufgaben auf dem Server anstoßen: geplante Nachrichten senden, Zurückgestelltes wieder vorlegen. */
let ticking = false;
export async function tick() {
  if (ticking) return;
  ticking = true;
  try {
    const r = await post('/api/tick');
    applyCounts(r.counts);
    const ok = r.sent.filter((x) => x.ok).length;
    const failed = r.sent.filter((x) => !x.ok);
    if (ok) toast(ok === 1 ? 'Geplante Nachricht gesendet.' : `${ok} geplante Nachrichten gesendet.`, 'success');
    if (failed.length) toast('Geplante Nachricht nicht gesendet: ' + (failed[0].error || 'Fehler') + ' – sie liegt unter „Entwürfe“.', 'error', 9000);
    if ((mailboxChanged(r.counts) || r.woken) && state.route.name === 'view') loadList(false, true);
    if (r.reminders?.length) showReminders(r.reminders, toast);
  } catch { /* still – nächster Versuch beim nächsten Takt */ } finally { ticking = false; }
}

function startSyncLoop() {
  syncNow({ quiet: true });
  tick();
  setInterval(() => { if (!document.hidden || notifyEnabled()) tick(); }, 60000);
  const interval = Math.max(30, Number(state.settings.sync_interval || 120)) * 1000;
  clearInterval(syncTimer);
  // Im Hintergrund nur abrufen, wenn Benachrichtigungen eingeschaltet sind
  syncTimer = setInterval(() => { if (!document.hidden || notifyEnabled()) syncNow({ quiet: true }); }, interval);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) syncNow({ quiet: true }); });
  window.addEventListener('mmc:refresh', () => { loadList(false, true); syncNow({ quiet: true }); });
  setInterval(checkStamp, 15000);
}

// ---------------------------------------------------------------- Tastenkürzel
let gPrefix = 0;
function onKey(e) {
  // Strg+K / ⌘K: Befehlspalette – auch aus Eingabefeldern heraus, nur nicht beim Schreiben einer Mail
  if ((e.ctrlKey || e.metaKey) && !e.altKey && !e.shiftKey && e.key.toLowerCase() === 'k' && !e.target.closest?.('.compose')) {
    e.preventDefault();
    openPalette({ shortcuts: showShortcuts, logout });
    return;
  }
  if (e.ctrlKey || e.metaKey || e.altKey) return;
  if (document.body.classList.contains('lb-open')) return;
  const targetEl = e.target;
  if (targetEl.closest && (targetEl.closest('input, textarea, select, [contenteditable="true"], .ql-editor, .modal, .compose'))) return;
  const r = state.route;
  // Zweitasten-Kürzel: g k = Kalender, g i = Posteingang
  if (gPrefix && Date.now() - gPrefix < 1000) {
    gPrefix = 0;
    if (e.key === 'k') { e.preventDefault(); location.hash = '#/calendar'; return; }
    if (e.key === 'i') { e.preventDefault(); location.hash = '#/v/inbox'; return; }
  }
  if (e.key === 'g') { gPrefix = Date.now(); return; }
  switch (e.key) {
    case 'c': e.preventDefault(); openCompose({}); break;
    case '/': e.preventDefault(); ui.listPane.querySelector('.search input')?.focus(); break;
    case 'j': case 'ArrowDown': if (r.name === 'view') { e.preventDefault(); listKeyNav(1); } break;
    case 'k': case 'ArrowUp': if (r.name === 'view') { e.preventDefault(); listKeyNav(-1); } break;
    case 'r': if (r.messageId) { e.preventDefault(); openCompose({ mode: 'reply', refId: r.messageId }); } break;
    case 'a': if (r.messageId) { e.preventDefault(); openCompose({ mode: 'reply_all', refId: r.messageId }); } break;
    case 'f': if (r.messageId) { e.preventDefault(); openCompose({ mode: 'forward', refId: r.messageId }); } break;
    case 'e': if (r.messageId) { e.preventDefault(); currentMessageAction('archive'); } break;
    case '#': case 'Delete': if (r.messageId) { e.preventDefault(); currentMessageAction('delete'); } break;
    case 's': if (r.messageId) { e.preventDefault(); currentMessageAction('toggleFlag'); } break;
    case 'u': if (r.messageId) { e.preventDefault(); currentMessageAction('unread'); } break;
    case 'b': if (r.messageId) { e.preventDefault(); currentMessageAction('snooze'); } break;
    case 'p': if (r.messageId) { e.preventDefault(); currentMessageAction('print'); } break;
    case 't': if (r.messageId) { e.preventDefault(); currentMessageAction('tag'); } break;
    case 'x': if (r.messageId) { e.preventDefault(); currentMessageAction('noreply'); } break;
    case 'Escape': if (document.querySelector('.compose, .modal-backdrop')) break; if (POPOUT) closeWindow(); else if (r.messageId) { location.hash = viewHref(null); } break;
    case 'd': e.preventDefault(); toggleDensity(); break;
    case '?': e.preventDefault(); showShortcuts(); break;
    default:
  }
}

function showShortcuts() {
  // modal ist oben schon importiert – kein zweiter, dynamischer Import nötig
  Promise.resolve().then(() => {
    const groups = [
      ['Allgemein', [['Strg + K', 'Befehlspalette: springen, suchen, Befehle'], ['c', 'Neue E-Mail'], ['/', 'Suchen'], ['g k', 'Kalender'], ['g i', 'Posteingang'], ['d', 'Kompakte Ansicht umschalten'], ['?', 'Diese Hilfe']]],
      ['Liste und Lesen', [['j / k', 'Nächste / vorherige Nachricht'], ['r', 'Antworten'], ['a', 'Allen antworten'], ['f', 'Weiterleiten'],
        ['e', 'Archivieren'], ['# / Entf', 'Löschen'], ['s', 'Markieren'], ['u', 'Als ungelesen markieren'], ['b', 'Zurückstellen'], ['x', 'Keine Antwort nötig'], ['t', 'Schlagwort'], ['p', 'Drucken / PDF'], ['Esc', 'Nachricht schließen'],
        ['Umschalt + Klick', 'Mehrere auswählen']]],
      ['Im Kalender', [['← / →', 'Zurück / weiter blättern'], ['h', 'Heute'], ['m / w / t / l', 'Monat / Woche / Tag / Liste']]],
      ['Beim Schreiben', [['Strg + Enter', 'Senden'], ['#kürzel + Tab', 'Textbaustein einfügen'], ['Esc', 'Schließen (Entwurf bleibt)']]],
    ];
    modal('Tastenkürzel', h('div', { class: 'shortcut-help' }, groups.map(([title, rows]) => h('section', null, h('h3', null, title),
      h('table', { class: 'table' }, h('tbody', null, rows.map(([k, l]) => h('tr', null, h('td', null, h('kbd', null, k)), h('td', null, l)))))))), { wide: true });
  });
}

// „Wie System“: wechselt das Betriebssystem zwischen hell und dunkel, die geöffnete Mail passend neu darstellen
window.matchMedia?.('(prefers-color-scheme: dark)').addEventListener?.('change', () => {
  if ((state.settings?.theme || 'auto') === 'auto' && state.route?.messageId) openMessage(state.route.messageId);
});
