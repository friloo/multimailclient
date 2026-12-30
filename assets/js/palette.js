// MultiMailClient – Befehlspalette (Strg+K / ⌘K): springen, suchen und Befehle ausführen.
import { h, icon, api, mount, debounce, formatListDate, LOCALE, t } from './lib.js';
import { state, syncNow, toggleDensity } from './app.js';
import { openCompose } from './compose.js';
import { editEvent, showEvent } from './calendar.js';

let open = null;
const norm = (s) => String(s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');

/** Feste Einträge: Ansichten, Ordner, Einstellungen, Befehle */
function staticItems(extra) {
  const go = (hash) => () => { location.hash = hash; };
  const views = [
    ['Alle Posteingänge', 'inbox', '#/v/inbox'], ['Ungelesen', 'mail', '#/v/unread'], ['Markiert', 'star', '#/v/flagged'],
    ['Wartet auf mich', 'reply', '#/v/waiting'], ['Wartet auf andere', 'forward', '#/v/awaiting'], ['Zurückgestellt', 'clock', '#/v/snoozed'],
    ['Newsletter', 'newspaper', '#/v/newsletters'], ['Gesendet', 'send', '#/v/sent'], ['Entwürfe', 'pen', '#/drafts'],
    ['Kalender', 'calendar', '#/calendar'], ['Kontakte', 'users', '#/contacts'], ['Serienmails', 'send', '#/mailings'], ['Anhänge', 'paperclip', '#/attachments'],
  ].map(([label, ic, hash]) => ({ group: 'Gehe zu', label, icon: ic, run: go(hash) }));
  const folders = state.accounts.flatMap((a) => (a.folders || []).filter((f) => f.selectable || f.role).map((f) => ({
    group: 'Ordner', label: f.label, hint: a.name, icon: 'folder', run: go('#/f/' + f.id),
  })));
  const settings = [
    ['Konten', 'accounts'], ['Allgemein', 'general'], ['Regeln', 'rules'], ['Geräte & Abgleich', 'devices'], ['Terminbuchung', 'booking'],
    ['Textbausteine', 'snippets'], ['Schlagworte & Suchen', 'tags'], ['KI-Schnittstelle', 'ai'], ['Sicherheit', 'security'], ['Abmeldungen', 'unsubscribes'],
    ...(state.user?.is_admin ? [['Aktualisierung', 'update'], ['Sicherung', 'backup'], ['Systemzustand', 'health'], ['Protokoll', 'audit']] : []),
  ].map(([label, tab]) => ({ group: 'Einstellungen', label, hint: 'Einstellungen', icon: 'settings', run: go('#/settings/' + tab) }));
  const commands = [
    { label: 'Neue E-Mail', icon: 'pen', keys: 'c', run: () => openCompose({}) },
    { label: 'Neuer Termin', icon: 'calendar', run: () => editEvent(null) },
    { label: 'Neue Serienmail', icon: 'users', run: () => { location.hash = '#/mailings/new'; } },
    { label: 'Jetzt abrufen', icon: 'refresh', run: () => syncNow({ force: true }) },
    { label: 'Kompakte Ansicht umschalten', icon: 'list', keys: 'd', run: () => toggleDensity() },
    { label: 'Tastenkürzel anzeigen', icon: 'keyboard', keys: '?', run: () => extra.shortcuts?.() },
    { label: 'Abmelden', icon: 'logout', run: () => extra.logout?.() },
  ].map((c) => ({ group: 'Befehle', ...c }));
  return [...commands, ...views, ...folders, ...settings];
}

/** 0 = passt nicht; sonst höher, je besser: Wortanfang im Namen vor Teilwort vor Zusatztext */
function score(item, words) {
  // In der englischen Oberfläche nach dem angezeigten (übersetzten) Text suchen – der deutsche zählt mit
  const label = norm(t(item.label));
  const hay = label + ' ' + norm(item.label + ' ' + (item.hint || '') + ' ' + t(item.group) + ' ' + item.group);
  let sc = 1;
  for (const w of words) {
    if (!hay.includes(w)) return 0;
    if (label.startsWith(w)) sc += 4;
    else if (new RegExp('(^|[\\s/(„-])' + w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).test(label)) sc += 3;
    else if (label.includes(w)) sc += 1;
  }
  return sc;
}

/** Nach Güte ordnen, Gruppen zusammenhalten (beste Gruppe zuerst) */
function rank(list, words) {
  const scored = list.map((it, i) => ({ it, i, s: score(it, words) })).filter((x) => x.s > 0);
  const best = {};
  for (const x of scored) best[x.it.group] = Math.max(best[x.it.group] || 0, x.s);
  return scored.sort((a, b) => (best[b.it.group] - best[a.it.group]) || (a.it.group === b.it.group ? (b.s - a.s) || (a.i - b.i) : a.i - b.i)).map((x) => x.it);
}

/** Öffnet die Palette. extra: { shortcuts, logout } aus app.js */
export function openPalette(extra = {}) {
  if (open) { open.input.focus(); return; }
  const base = staticItems(extra);
  const input = h('input', { type: 'search', class: 'palette-input', placeholder: t('Suchen oder Befehl eingeben …'), 'aria-label': 'Befehlspalette', autocomplete: 'off', spellcheck: 'false' });
  const list = h('ul', { class: 'palette-list', role: 'listbox' });
  const box = h('div', { class: 'palette', role: 'dialog', 'aria-modal': 'true', 'aria-label': 'Befehlspalette' },
    h('div', { class: 'palette-head' }, icon('search', 18), input, h('kbd', null, 'Esc')), list,
    h('div', { class: 'palette-foot muted' }, h('span', null, h('kbd', null, '↑'), h('kbd', null, '↓'), ' auswählen'), h('span', null, h('kbd', null, '↵'), ' öffnen')));
  const backdrop = h('div', { class: 'palette-backdrop', onclick: (e) => { if (e.target === backdrop) close(); } }, box);
  let items = [];
  let sel = 0;
  let remote = { q: '', mails: [], contacts: [], events: [] };
  const lastFocus = document.activeElement;

  const close = () => {
    if (!open) return;
    backdrop.remove();
    document.removeEventListener('keydown', onKey, true);
    open = null;
    lastFocus?.focus?.();
  };
  const choose = (it) => { close(); it?.run(); };

  const draw = () => {
    const q = input.value.trim();
    const words = norm(q).split(/\s+/).filter(Boolean);
    let local = words.length ? rank(base, words) : base.filter((it) => it.group === 'Befehle' || it.group === 'Gehe zu');
    local = local.slice(0, words.length ? 12 : 20);
    const rem = remote.q === q ? remote : { mails: [], contacts: [], events: [] };
    const fromRemote = [
      ...rem.contacts.flatMap((c) => [
        { group: 'Kontakte', label: c.name || c.email, hint: c.name ? c.email : '', icon: 'user', run: () => openCompose({ to: [{ name: c.name, email: c.email }] }), action: 'Mail schreiben' },
      ]),
      ...rem.mails.map((m) => ({ group: 'Mails', label: m.subject || '(kein Betreff)', hint: `${m.from} · ${formatListDate(m.date)}`, icon: 'mail', run: () => { location.hash = '#/q/' + encodeURIComponent(q) + '/' + m.id; } })),
      ...rem.events.map((e) => ({ group: 'Termine', label: e.summary || '(ohne Titel)', hint: new Date(e.start).toLocaleString(LOCALE, e.all_day ? { day: '2-digit', month: '2-digit', year: 'numeric' } : { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) + (e.location ? ' · ' + e.location : ''), icon: 'calendar', run: () => { location.hash = '#/calendar'; showEvent({ id: e.id }); } })),
    ];
    items = [...local, ...fromRemote];
    if (q.length >= 2) items.push({ group: 'Suche', label: `Alle Mails nach „${q}“ durchsuchen`, icon: 'search', run: () => { location.hash = '#/q/' + encodeURIComponent(q); } });
    sel = Math.min(sel, Math.max(0, items.length - 1));
    let lastGroup = '';
    const rows = [];
    items.forEach((it, i) => {
      if (it.group !== lastGroup) { rows.push(h('li', { class: 'palette-group', role: 'presentation' }, it.group)); lastGroup = it.group; }
      rows.push(h('li', { class: 'palette-item' + (i === sel ? ' sel' : ''), role: 'option', 'aria-selected': i === sel ? 'true' : 'false', id: 'pal-' + i,
        onmousemove: () => { if (sel !== i) { sel = i; mark(); } }, onclick: () => choose(it) },
      icon(it.icon || 'forward', 16),
      h('span', { class: 'palette-label' }, it.label),
      it.hint ? h('span', { class: 'palette-hint' }, it.hint) : null,
      it.action ? h('span', { class: 'palette-hint' }, it.action) : null,
      it.keys ? h('kbd', null, it.keys) : null));
    });
    if (!items.length) rows.push(h('li', { class: 'palette-empty muted' }, 'Nichts gefunden.'));
    mount(list, rows);
    mark();
  };
  const mark = () => {
    list.querySelectorAll('.palette-item').forEach((el) => {
      const on = el.id === 'pal-' + sel;
      el.classList.toggle('sel', on);
      el.setAttribute('aria-selected', on ? 'true' : 'false');
      if (on) el.scrollIntoView({ block: 'nearest' });
    });
    input.setAttribute('aria-activedescendant', 'pal-' + sel);
  };
  const fetchRemote = debounce(async () => {
    const q = input.value.trim();
    if (q.length < 2) return;
    try {
      const r = await api('/api/palette?q=' + encodeURIComponent(q));
      if (input.value.trim() === q) { remote = { q, ...r }; draw(); }
    } catch { /* offline: nur feste Einträge */ }
  }, 200);
  const onKey = (e) => {
    if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); }
    else if (e.key === 'ArrowDown') { e.preventDefault(); sel = (sel + 1) % Math.max(1, items.length); mark(); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); sel = (sel - 1 + items.length) % Math.max(1, items.length); mark(); }
    else if (e.key === 'Enter') { e.preventDefault(); choose(items[sel]); }
  };
  input.addEventListener('input', () => { sel = 0; draw(); fetchRemote(); });
  document.addEventListener('keydown', onKey, true);
  document.body.append(backdrop);
  open = { input, close };
  draw();
  input.focus();
}

export function closePalette() { open?.close(); }
