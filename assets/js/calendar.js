// Kalender: Termine aus allen Postfächern (Einladungen) und eigene Termine mit Einladungen.
import { h, icon, api, post, mount, toast, errorToast, modal, confirmDialog, BASE, LOCALE, t, LANG } from './lib.js';

const UHR = LANG === 'en' ? '' : ' Uhr';
import { state, toggleDrawer, accountById } from './app.js';
import { recipientInput } from './compose.js';

const DAYS = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
const PARTSTAT = {
  ACCEPTED: ['Zugesagt', 'ok'], DECLINED: ['Abgesagt', 'danger'], TENTATIVE: ['Vielleicht', 'warn'],
  'NEEDS-ACTION': ['Offen', 'muted'], DELEGATED: ['Delegiert', 'muted'],
};
const REPEAT = [['', 'Keine'], ['daily', 'Täglich'], ['weekdays', 'Werktags (Mo–Fr)'], ['weekly', 'Wöchentlich'], ['biweekly', 'Alle 2 Wochen'], ['monthly', 'Monatlich'], ['yearly', 'Jährlich']];

const MODES = [['month', 'Monat'], ['week', 'Woche'], ['day', 'Tag'], ['list', 'Liste']];
const HOUR = 48; // Höhe einer Stunde im Zeitraster (px)
const narrow = () => window.matchMedia('(max-width: 760px)').matches;

const cal = {
  mode: MODES.some(([m]) => m === localStorage.getItem('mmc.cal.mode')) ? localStorage.getItem('mmc.cal.mode') : (window.innerWidth < 760 ? 'month' : 'week'),
  date: new Date(),
  selected: new Date(),
  showHidden: false,
  hiddenAccounts: [],
  hiddenSubs: [],
  subs: [],
  items: [],
  pane: null,
  scroll: null,
  lastKey: null,
};

const pad = (n) => String(n).padStart(2, '0');
const ymd = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
const hm = (d) => `${pad(d.getHours())}:${pad(d.getMinutes())}`;
const sameDay = (a, b) => ymd(a) === ymd(b);
const dayStart = (d) => new Date(d.getFullYear(), d.getMonth(), d.getDate());
const addDays = (d, n) => new Date(d.getFullYear(), d.getMonth(), d.getDate() + n);
const monday = (d) => addDays(d, -((d.getDay() + 6) % 7));
/** Kalenderwoche nach ISO 8601. */
function isoWeek(d) {
  const day = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()));
  day.setUTCDate(day.getUTCDate() + 3 - ((day.getUTCDay() + 6) % 7));
  const y = new Date(Date.UTC(day.getUTCFullYear(), 0, 4));
  return 1 + Math.round(((day - y) / 86400e3 - 3 + ((y.getUTCDay() + 6) % 7)) / 7);
}
/** Ganztägige Termine kommen als „JJJJ-MM-TT“ (ohne Zeitzone), alle anderen als UTC-Zeit. */
const parseStart = (e) => (e.all_day ? new Date(e.occ_start + 'T00:00:00') : new Date(e.occ_start));
const parseEnd = (e) => (e.all_day ? new Date(e.occ_end + 'T00:00:00') : new Date(e.occ_end));
/** Ganztägig oder 24 Stunden und länger: gehört im Zeitraster in die Ganztagszeile. */
const allDayLike = (e) => e.all_day || parseEnd(e) - parseStart(e) >= 86400e3;
const subById = (id) => cal.subs.find((x) => x.id === id);
/** Farbe eines Termins: die des Abos bzw. des Postfachs. */
const colorOf = (e) => (e.sub_id ? subById(e.sub_id)?.color : accountById(e.account_id)?.color) || 'var(--primary)';
const sourceName = (e) => (e.sub_id ? subById(e.sub_id)?.name : accountById(e.account_id)?.name) || '';

export const REMINDERS = [['default', 'Standard'], ['-1', 'Keine'], ['0', 'Zu Beginn'], ['5', '5 Minuten vorher'], ['10', '10 Minuten vorher'],
  ['15', '15 Minuten vorher'], ['30', '30 Minuten vorher'], ['60', '1 Stunde vorher'], ['120', '2 Stunden vorher'], ['1440', '1 Tag vorher'], ['2880', '2 Tage vorher'], ['10080', '1 Woche vorher']];
const reminderLabel = (v) => (REMINDERS.find(([k]) => k === String(v)) || [null, `${v} Minuten vorher`])[1];
function reminderSelect(value, { withDefault = true, defaultMin = null } = {}) {
  const cur = value === null || value === undefined ? 'default' : String(value);
  const opts = REMINDERS.filter(([k]) => withDefault || k !== 'default');
  if (!opts.some(([k]) => k === cur)) opts.push([cur, reminderLabel(cur)]);
  const sel = h('select', null, opts.map(([k, l]) => h('option', { value: k, selected: k === cur },
    k === 'default' && defaultMin !== null ? defaultText(defaultMin) : l)));
  if (withDefault && defaultMin === null && cal.reminderDefault === undefined) {
    // Kalender noch nicht geladen (z. B. Termin aus einer Mail): Standard nachladen
    api('/api/calendar/settings').then((r) => {
      cal.reminderDefault = r.reminders.default;
      const o = sel.querySelector('option[value="default"]');
      if (o) o.textContent = t(defaultText(cal.reminderDefault));
    }).catch(() => {});
  }
  return sel;
}
const defaultText = (m) => `Standard (${m < 0 ? 'keine' : reminderLabel(m).replace(' vorher', '')})`;

export function renderCalendar(pane, sub) {
  cal.pane = pane;
  if (sub && /^\d{4}-\d{2}-\d{2}$/.test(sub)) { cal.date = new Date(sub + 'T12:00:00'); cal.selected = new Date(cal.date); }
  cal.scroll = null;
  draw();
  load();
}

function range() {
  const d = cal.date;
  if (cal.mode === 'list') { const from = dayStart(d); return [from, addDays(from, 42)]; }
  if (cal.mode === 'day') { const from = dayStart(d); return [from, addDays(from, 1)]; }
  if (cal.mode === 'week') { const from = monday(d); return [from, addDays(from, 7)]; }
  const start = monday(new Date(d.getFullYear(), d.getMonth(), 1));
  return [start, addDays(start, 42)];
}

export async function load() {
  const [from, to] = range();
  try {
    const r = await api(`/api/calendar?from=${encodeURIComponent(from.toISOString())}&to=${encodeURIComponent(to.toISOString())}${cal.showHidden ? '&hidden=1' : ''}`);
    cal.items = r.items;
    cal.hiddenAccounts = r.hidden_accounts;
    cal.hiddenSubs = r.hidden_subs || [];
    cal.subs = r.subscriptions || [];
    cal.reminderDefault = r.reminder_default ?? 15;
    draw();
  } catch (e) { errorToast(e); }
}

function visible() {
  return cal.items.filter((e) => (e.sub_id ? !cal.hiddenSubs.includes(e.sub_id) : !cal.hiddenAccounts.includes(e.account_id)));
}

/** Zu einem Datum (und ggf. einer anderen Ansicht) wechseln. */
function go(date, mode = cal.mode) {
  if (mode !== cal.mode) { cal.mode = mode; localStorage.setItem('mmc.cal.mode', mode); cal.scroll = null; }
  cal.date = new Date(date);
  cal.selected = new Date(date);
  load();
}

function shift(dir) {
  const d = new Date(cal.date);
  if (cal.mode === 'list') d.setDate(d.getDate() + dir * 42);
  else if (cal.mode === 'week') d.setDate(d.getDate() + dir * 7);
  else if (cal.mode === 'day') d.setDate(d.getDate() + dir);
  else d.setMonth(d.getMonth() + dir, 1);
  cal.date = d;
  if (cal.mode === 'month') {
    const now = new Date();
    cal.selected = (now.getMonth() === d.getMonth() && now.getFullYear() === d.getFullYear()) ? now : new Date(d);
  } else cal.selected = new Date(d);
  load();
}

function title() {
  const d = cal.date;
  const short = narrow();
  if (cal.mode === 'list') return 'Ab ' + d.toLocaleDateString(LOCALE, { day: 'numeric', month: 'long', year: 'numeric' });
  if (cal.mode === 'day') return d.toLocaleDateString(LOCALE, { weekday: short ? 'short' : 'long', day: 'numeric', month: short ? 'short' : 'long', year: 'numeric' });
  if (cal.mode === 'week') {
    const a = monday(d); const b = addDays(a, 6);
    const left = a.getMonth() === b.getMonth() ? `${a.getDate()}.`
      : a.toLocaleDateString(LOCALE, { day: 'numeric', month: short ? 'short' : 'long' }) + (a.getFullYear() !== b.getFullYear() ? ' ' + a.getFullYear() : '');
    return `${left} – ${b.toLocaleDateString(LOCALE, { day: 'numeric', month: short ? 'short' : 'long', year: 'numeric' })}`;
  }
  return MONTHS[d.getMonth()] + ' ' + d.getFullYear();
}

function draw() {
  const pane = cal.pane;
  if (!pane) return;
  // Scrollposition des Zeitrasters über das Neuzeichnen hinweg behalten.
  const oldBody = pane.querySelector('.cal-tg-body');
  if (oldBody && cal.lastKey) cal.scroll = { key: cal.lastKey, top: oldBody.scrollTop };
  const accounts = state.accounts.filter((a) => a.enabled);
  const chips = h('div', { class: 'cal-accounts' },
    accounts.map((a) => {
      const off = cal.hiddenAccounts.includes(a.id);
      return h('button', {
        class: 'cal-acc' + (off ? ' off' : ''), 'aria-pressed': off ? 'false' : 'true',
        title: off ? `Termine von ${a.email} einblenden` : `Termine von ${a.email} ausblenden`,
        onclick: async () => {
          const next = off ? cal.hiddenAccounts.filter((x) => x !== a.id) : [...cal.hiddenAccounts, a.id];
          cal.hiddenAccounts = next;
          draw();
          try { cal.hiddenAccounts = (await post('/api/calendar/accounts', { hidden: next })).hidden_accounts; } catch (e) { errorToast(e); }
        },
      }, h('span', { class: 'acc-dot', style: { background: off ? 'transparent' : a.color, borderColor: a.color } }), a.name);
    }),
    cal.subs.filter((x) => x.enabled).map((x) => {
      const off = cal.hiddenSubs.includes(x.id);
      return h('button', {
        class: 'cal-acc cal-sub' + (off ? ' off' : '') + (x.last_error ? ' has-error' : ''), 'aria-pressed': off ? 'false' : 'true',
        title: (off ? `Kalender „${x.name}“ einblenden` : `Kalender „${x.name}“ ausblenden`) + (x.last_error ? ' – Fehler beim Abruf: ' + x.last_error : ''),
        onclick: async () => {
          const next = off ? cal.hiddenSubs.filter((y) => y !== x.id) : [...cal.hiddenSubs, x.id];
          cal.hiddenSubs = next;
          draw();
          try { cal.hiddenSubs = (await post('/api/calendar/accounts', { hidden_subs: next })).hidden_subs; } catch (e) { errorToast(e); }
        },
      }, h('span', { class: 'acc-dot', style: { background: off ? 'transparent' : x.color, borderColor: x.color } }), x.name, x.last_error ? icon('alert', 12) : null);
    }),
    h('label', { class: 'cal-hidden-toggle' }, h('input', { type: 'checkbox', checked: cal.showHidden, onchange: (e) => { cal.showHidden = e.target.checked; load(); } }), narrow() ? 'Ausgeblendete zeigen' : 'Ausgeblendete Termine zeigen'));

  const [from] = range();
  const isGrid = cal.mode === 'week' || cal.mode === 'day';
  const head = h('header', { class: 'pane-head cal-head' },
    h('button', { class: 'icon-btn only-narrow', title: 'Menü', onclick: () => toggleDrawer(true) }, icon('menu')),
    h('div', { class: 'pane-title' }, h('h1', null, 'Kalender')),
    h('button', { class: 'icon-btn', title: 'Kalender-Einstellungen: Erinnerungen und Abos', onclick: () => calendarSettings() }, icon('settings', 18)),
    h('button', {
      class: 'btn btn-primary cal-new', title: 'Neuer Termin',
      onclick: () => editEvent(null, { date: cal.mode === 'month' ? cal.selected : cal.date }),
    }, icon('plus', 16), h('span', null, 'Termin')));
  const toolbar = h('div', { class: 'cal-toolbar' },
    h('div', { class: 'cal-nav' },
      h('button', { class: 'icon-btn', title: 'Zurück (←)', onclick: () => shift(-1) }, icon('chevron', 18, 'flip')),
      h('button', { class: 'icon-btn', title: 'Weiter (→)', onclick: () => shift(1) }, icon('chevron', 18)),
      h('button', { class: 'btn btn-small', title: 'Zu heute springen (H)', onclick: () => go(new Date()) }, 'Heute'),
      h('strong', { class: 'cal-title' }, title()),
      isGrid ? h('span', { class: 'cal-kw' }, 'KW ' + isoWeek(from)) : null),
    h('div', { class: 'seg cal-modes', role: 'tablist' },
      MODES.map(([m, label]) => h('button', {
        class: 'seg-btn' + (cal.mode === m ? ' active' : ''), role: 'tab', 'aria-selected': cal.mode === m ? 'true' : 'false',
        title: `${label} (${m === 'day' ? 'T' : label[0]})`,
        onclick: () => go(cal.mode === 'month' ? cal.selected : cal.date, m),
      }, label))));

  let view;
  if (cal.mode === 'list') view = listView();
  else if (cal.mode === 'week') view = timeGrid([...Array(7)].map((_, i) => addDays(from, i)));
  else if (cal.mode === 'day') view = timeGrid([from]);
  else view = narrow() ? compactMonth() : monthView();
  const wrap = h('div', { class: 'cal-view cal-view-' + cal.mode }, view);
  enableSwipeNav(wrap);
  const openBookings = state.unified?.bookings || 0;
  const bookingBanner = openBookings ? h('a', { class: 'banner banner-info cal-booking-banner', href: '#/settings/booking' }, icon('calendar', 16),
    h('span', null, openBookings === 1 ? 'Eine Terminanfrage wartet auf Ihre Bestätigung.' : `${openBookings} Terminanfragen warten auf Ihre Bestätigung.`), h('b', null, 'Ansehen')) : null;
  mount(pane, head, bookingBanner, toolbar, chips, wrap);
  if (isGrid) placeTimeGrid(pane);
  else cal.lastKey = null;
}

/** Wischen nach links/rechts blättert (Handy). */
function enableSwipeNav(el) {
  let g = null;
  el.addEventListener('touchstart', (e) => { g = e.touches.length === 1 ? { x: e.touches[0].clientX, y: e.touches[0].clientY, t: Date.now() } : null; }, { passive: true });
  el.addEventListener('touchend', (e) => {
    if (!g) return;
    const touch = e.changedTouches[0];
    const dx = touch.clientX - g.x; const dy = touch.clientY - g.y;
    const fast = Date.now() - g.t < 700;
    g = null;
    if (fast && Math.abs(dx) > 70 && Math.abs(dx) > Math.abs(dy) * 2) shift(dx < 0 ? 1 : -1);
  }, { passive: true });
}

document.addEventListener('keydown', (e) => {
  if (!cal.pane?.isConnected || !cal.pane.offsetParent || e.ctrlKey || e.metaKey || e.altKey) return;
  if (e.target.closest?.('input, textarea, select, [contenteditable="true"]') || document.querySelector('.modal-backdrop, .compose')) return;
  const k = e.key;
  if (k === 'ArrowLeft' || k === 'ArrowRight') { e.preventDefault(); shift(k === 'ArrowLeft' ? -1 : 1); return; }
  if (k === 'h' || k === 'H') { e.preventDefault(); go(new Date()); return; }
  const m = { m: 'month', w: 'week', t: 'day', l: 'list' }[k.toLowerCase()];
  if (m) { e.preventDefault(); e.stopImmediatePropagation(); go(cal.mode === 'month' ? cal.selected : cal.date, m); }
}, true);

function eventChip(e, day, { dot = false } = {}) {
  const s = parseStart(e);
  const cls = ['cal-ev'];
  const wide = allDayLike(e);
  if (e.status === 'CANCELLED') cls.push('cancelled');
  if (e.my_partstat === 'DECLINED') cls.push('declined');
  if (e.my_partstat === 'NEEDS-ACTION' || e.my_partstat === 'TENTATIVE') cls.push('pending');
  if (e.hidden) cls.push('is-hidden');
  if (wide) cls.push('allday');
  else if (dot) cls.push('dot');
  const continues = day && !sameDay(s, day);
  return h('button', {
    class: cls.join(' '), style: { '--acc': colorOf(e) },
    title: e.summary + ' · ' + whenText(e) + (e.location ? ' · ' + e.location : ''),
    onclick: (ev) => { ev.stopPropagation(); showEvent(e); },
  },
  !wide ? h('span', { class: 'cal-ev-time' }, continues ? '…' : hm(s)) : null,
  h('span', { class: 'cal-ev-title' }, e.summary),
  e.recurring ? icon('refresh', 11) : null);
}

/** Termine an einem Kalendertag (mehrtägige Termine an jedem berührten Tag). */
function eventsOn(day, list) {
  const start = dayStart(day);
  const end = addDays(start, 1);
  return list.filter((e) => {
    const s = parseStart(e);
    let en = parseEnd(e);
    if (en <= s) en = new Date(s.getTime() + 1);
    return s < end && en > start;
  }).sort((a, b) => (allDayLike(b) - allDayLike(a)) || (parseStart(a) - parseStart(b)));
}

function monthView() {
  const [start] = range();
  const list = visible();
  const today = new Date();
  const month = cal.date.getMonth();
  const cells = [];
  for (let i = 0; i < 42; i++) {
    const day = addDays(start, i);
    const evs = eventsOn(day, list);
    const max = 4;
    cells.push(h('div', {
      class: 'cal-day' + (day.getMonth() !== month ? ' other' : '') + (sameDay(day, today) ? ' today' : '') + ((i % 7) >= 5 ? ' weekend' : '') + (day < dayStart(today) ? ' past' : ''),
      onclick: () => editEvent(null, { date: day }),
      title: 'Neuer Termin am ' + day.toLocaleDateString(LOCALE),
    },
    h('div', { class: 'cal-day-head' },
      i % 7 === 0 ? h('span', { class: 'cal-day-kw' }, 'KW ' + isoWeek(day)) : null,
      h('button', {
        class: 'cal-day-num', title: 'Tagesansicht öffnen',
        onclick: (ev) => { ev.stopPropagation(); go(day, 'day'); },
      }, day.getDate() === 1 ? day.toLocaleDateString(LOCALE, { day: 'numeric', month: 'short' }) : String(day.getDate()))),
    h('div', { class: 'cal-day-evs' },
      evs.slice(0, evs.length > max ? max - 1 : max).map((e) => eventChip(e, day, { dot: true })),
      evs.length > max ? h('button', { class: 'cal-more', onclick: (ev) => { ev.stopPropagation(); dayList(day, evs); } }, `+${evs.length - max + 1} weitere`) : null)));
  }
  return h('div', { class: 'cal-month' },
    h('div', { class: 'cal-weekdays' }, DAYS.map((d) => h('div', null, d))),
    h('div', { class: 'cal-grid' }, cells));
}

/** Handy: kompaktes Monatsraster mit Punkten, darunter die Termine des gewählten Tags. */
function compactMonth() {
  const [start] = range();
  const list = visible();
  const today = new Date();
  const month = cal.date.getMonth();
  const sel = cal.selected;
  const cells = [];
  for (let i = 0; i < 42; i++) {
    const day = addDays(start, i);
    const evs = eventsOn(day, list);
    const colors = [...new Set(evs.map(colorOf))].slice(0, 3);
    cells.push(h('button', {
      class: 'cal-cday' + (day.getMonth() !== month ? ' other' : '') + (sameDay(day, today) ? ' today' : '') + (sameDay(day, sel) ? ' selected' : '') + ((i % 7) >= 5 ? ' weekend' : ''),
      'aria-label': day.toLocaleDateString(LOCALE, { weekday: 'long', day: 'numeric', month: 'long' }) + (evs.length ? `, ${evs.length} Termin${evs.length > 1 ? 'e' : ''}` : ''),
      onclick: () => {
        cal.selected = day;
        if (day.getMonth() !== month) { cal.date = new Date(day); load(); } else draw();
      },
    },
    h('span', { class: 'cal-cday-num' }, String(day.getDate())),
    h('span', { class: 'cal-cday-dots' }, colors.map((c) => h('i', { style: { background: c } })))));
  }
  const evs = eventsOn(sel, list);
  return h('div', { class: 'cal-compact' },
    h('div', { class: 'cal-weekdays' }, DAYS.map((d) => h('div', null, d))),
    h('div', { class: 'cal-cgrid' }, cells),
    h('section', { class: 'cal-agenda' },
      h('h3', null, dayLabel(sel)),
      evs.length ? evs.map((e) => eventRow(e, sel)) : h('p', { class: 'hint cal-agenda-empty' }, 'Keine Termine an diesem Tag.'),
      h('button', { class: 'btn cal-agenda-add', onclick: () => editEvent(null, { date: sel }) }, icon('plus', 16), 'Termin an diesem Tag')));
}

function dayLabel(day) {
  const diff = Math.round((dayStart(day) - dayStart(new Date())) / 86400e3);
  const rel = { '-1': 'Gestern', 0: 'Heute', 1: 'Morgen' }[diff];
  const txt = day.toLocaleDateString(LOCALE, { weekday: 'long', day: 'numeric', month: 'long' });
  return rel ? `${rel} · ${txt}` : txt;
}

// ---------------------------------------------------------------- Zeitraster (Woche/Tag)

/** Überlappende Termine nebeneinander anordnen (Spalten je Überlappungsgruppe). */
function layoutDay(evs, day) {
  const ds = dayStart(day); const de = addDays(ds, 1);
  const items = evs.map((e) => {
    const s = new Date(Math.max(parseStart(e), ds));
    const en = new Date(Math.min(Math.max(parseEnd(e), parseStart(e)), de));
    const top = (s - ds) / 60000;
    const bottom = Math.min(24 * 60, Math.max((en - ds) / 60000, top + 25));
    return { e, top, bottom, s, en };
  }).sort((a, b) => a.top - b.top || b.bottom - a.bottom);
  let group = []; let groupEnd = -1;
  const flush = () => { const n = Math.max(...group.map((x) => x.col)) + 1; group.forEach((x) => { x.n = n; }); group = []; };
  for (const it of items) {
    if (group.length && it.top >= groupEnd) flush();
    const used = group.filter((x) => x.bottom > it.top).map((x) => x.col);
    let c = 0; while (used.includes(c)) c++;
    it.col = c;
    group.push(it);
    groupEnd = Math.max(groupEnd, it.bottom);
  }
  if (group.length) flush();
  return items;
}

const nowTop = () => { const d = new Date(); return ((d.getHours() * 60 + d.getMinutes()) / 60) * HOUR; };

function timeGrid(days) {
  const list = visible();
  const today = new Date();
  const n = days.length;
  const cols = `var(--tg-gutter) repeat(${n}, minmax(0, 1fr))`;
  const dayHead = days.map((day) => h('button', {
    class: 'cal-tg-dayhead' + (sameDay(day, today) ? ' today' : '') + (day < dayStart(today) ? ' past' : ''),
    title: n > 1 ? 'Tagesansicht öffnen' : '',
    onclick: () => { if (n > 1) go(day, 'day'); },
  }, h('span', { class: 'cal-tg-wd' }, day.toLocaleDateString(LOCALE, { weekday: n > 1 ? 'short' : 'long' })), h('span', { class: 'cal-tg-dn' }, String(day.getDate()))));

  const allDay = days.map((day) => eventsOn(day, list).filter(allDayLike));
  const allRow = h('div', { class: 'cal-tg-allday', style: { gridTemplateColumns: cols } },
    h('div', { class: 'cal-tg-label', title: 'Ganztägige Termine' }, narrow() ? 'ganzt.' : 'ganztägig'),
    days.map((day, i) => h('div', {
      class: 'cal-tg-allcell', title: 'Ganztägigen Termin anlegen',
      onclick: () => editEvent(null, { date: day, allDay: true }),
    }, allDay[i].map((e) => eventChip(e, day)))));

  const gutter = h('div', { class: 'cal-tg-gutter' },
    [...Array(24)].map((_, hh) => (hh ? h('span', { style: { top: hh * HOUR + 'px' } }, pad(hh) + ':00') : null)));
  const columns = days.map((day) => {
    const evs = eventsOn(day, list).filter((e) => !allDayLike(e));
    const isToday = sameDay(day, today);
    const col = h('div', {
      class: 'cal-tg-col' + (isToday ? ' today' : '') + ((day.getDay() + 6) % 7 >= 5 ? ' weekend' : ''),
      title: 'Klicken, um hier einen Termin anzulegen',
      onclick: (ev) => {
        if (ev.target !== col) return;
        const min = Math.max(0, Math.min(23 * 60 + 30, Math.floor((ev.offsetY / HOUR) * 2) * 30));
        editEvent(null, { at: new Date(day.getFullYear(), day.getMonth(), day.getDate(), 0, min) });
      },
    }, layoutDay(evs, day).map((it) => timeBlock(it)));
    if (isToday) col.append(h('div', { class: 'cal-now', style: { top: nowTop() + 'px' } }));
    return col;
  });

  return h('div', { class: 'cal-tg' + (n === 1 ? ' single' : ''), style: { '--hour': HOUR + 'px' } },
    h('div', { class: 'cal-tg-head', style: { gridTemplateColumns: cols } }, h('div', { class: 'cal-tg-label' }), dayHead),
    allRow,
    h('div', { class: 'cal-tg-body' },
      h('div', { class: 'cal-tg-inner', style: { gridTemplateColumns: cols, height: 24 * HOUR + 'px' } }, gutter, columns)));
}

function timeBlock({ e, top, bottom, col, n, s, en }) {
  const height = ((bottom - top) / 60) * HOUR - 2;
  const cls = ['cal-tg-ev'];
  if (e.status === 'CANCELLED') cls.push('cancelled');
  if (e.my_partstat === 'DECLINED') cls.push('declined');
  if (e.my_partstat === 'NEEDS-ACTION' || e.my_partstat === 'TENTATIVE') cls.push('pending');
  if (e.hidden) cls.push('is-hidden');
  if (height < 36) cls.push('short');
  if (parseEnd(e) < new Date()) cls.push('past');
  const whole = sameDay(parseStart(e), s) && en.getTime() === parseEnd(e).getTime();
  const draggable = e.movable && whole && !narrow();
  if (draggable) cls.push('movable');
  const time = (sameDay(parseStart(e), s) ? hm(s) : '…') + '–' + (en.getTime() === parseEnd(e).getTime() ? hm(en) : '…');
  const el = h('button', {
    class: cls.join(' '),
    style: {
      '--acc': colorOf(e),
      top: (top / 60) * HOUR + 1 + 'px', height: height + 'px',
      // Überlappende Termine versetzt übereinander (spätere liegen oben), damit Titel lesbar bleiben.
      left: `calc(${col} * (100% - 6px) / ${n} + 2px)`,
      width: col === n - 1 ? `calc((100% - 6px) / ${n} - 2px)` : `calc(min(${1.7 / n}, ${(n - col) / n}) * (100% - 6px) - 2px)`,
      zIndex: 1 + col,
    },
    title: e.summary + ' · ' + whenText(e) + (e.location ? ' · ' + e.location : ''),
    onclick: (ev) => { ev.stopPropagation(); showEvent(e); },
  },
  h('span', { class: 'cal-tg-ev-title' }, e.summary),
  h('span', { class: 'cal-tg-ev-time' }, time),
  e.location && height > 64 ? h('span', { class: 'cal-tg-ev-loc' }, e.location) : null,
  draggable ? h('span', { class: 'cal-tg-resize', title: 'Ziehen, um die Dauer zu ändern', 'aria-hidden': 'true' }) : null);
  if (draggable) enableDrag(el, e);
  return el;
}

// ---------------------------------------------------------------- Ziehen (verschieben / Dauer ändern)

const SNAP = 15; // Minuten
/** Eigene, einmalige Termine im Zeitraster mit der Maus verschieben oder am unteren Rand in der Länge ändern. */
function enableDrag(el, e) {
  el.addEventListener('pointerdown', (pd) => {
    if (pd.button !== 0 || pd.pointerType === 'touch') return;
    const resize = pd.target.classList.contains('cal-tg-resize');
    const col0 = el.parentElement;
    const cols = [...col0.parentElement.querySelectorAll('.cal-tg-col')];
    const body = col0.closest('.cal-tg-body');
    const s0 = parseStart(e); const e0 = parseEnd(e);
    const dur = e0 - s0;
    const startY = pd.clientY; const startX = pd.clientX; const scroll0 = body.scrollTop;
    let moved = false; let ns = s0; let ne = e0;
    const ghostTime = h('span', { class: 'cal-drag-time' });
    const onMove = (pm) => {
      const dy = pm.clientY - startY + (body.scrollTop - scroll0);
      if (!moved && Math.abs(dy) < 4 && Math.abs(pm.clientX - startX) < 4) return;
      if (!moved) { moved = true; el.classList.add('dragging'); el.append(ghostTime); document.body.classList.add('cal-dragging'); }
      const dmin = Math.round((dy / HOUR) * 60 / SNAP) * SNAP;
      if (resize) {
        ne = new Date(Math.max(e0.getTime() + dmin * 60000, s0.getTime() + SNAP * 60000));
        el.style.height = Math.max(12, ((ne - s0) / 3600e3) * HOUR - 2) + 'px';
      } else {
        // Spalte unter dem Mauszeiger (Woche): Tag wechseln
        const target = cols.find((c) => { const r = c.getBoundingClientRect(); return pm.clientX >= r.left && pm.clientX < r.right; }) || el.parentElement;
        const dayShift = cols.indexOf(target) - cols.indexOf(col0);
        ns = new Date(s0.getTime() + dmin * 60000);
        ns.setDate(ns.getDate() + dayShift);
        const mins = ns.getHours() * 60 + ns.getMinutes();
        if (!sameDay(ns, addDays(s0, dayShift)) || mins + dur / 60000 > 24 * 60) return; // nicht über Mitternacht schieben
        ne = new Date(ns.getTime() + dur);
        if (target !== el.parentElement) target.append(el);
        el.style.top = (mins / 60) * HOUR + 1 + 'px';
        el.style.left = '2px'; el.style.width = 'calc(100% - 8px)'; el.style.zIndex = 20;
      }
      ghostTime.textContent = hm(resize ? s0 : ns) + '–' + hm(ne);
      // am Rand automatisch scrollen
      const r = body.getBoundingClientRect();
      if (pm.clientY > r.bottom - 30) body.scrollTop += 12; else if (pm.clientY < r.top + 30) body.scrollTop -= 12;
    };
    const onUp = async () => {
      el.removeEventListener('pointermove', onMove);
      el.removeEventListener('pointerup', onUp);
      el.removeEventListener('pointercancel', onUp);
      document.body.classList.remove('cal-dragging');
      if (!moved) return;
      // Der folgende Klick soll den Termin nicht öffnen.
      el.addEventListener('click', (c) => { c.stopPropagation(); c.preventDefault(); }, { capture: true, once: true });
      const start = resize ? s0 : ns;
      if (start.getTime() === s0.getTime() && ne.getTime() === e0.getTime()) { draw(); return; }
      await saveMove(e, start, ne);
    };
    el.setPointerCapture(pd.pointerId);
    el.addEventListener('pointermove', onMove);
    el.addEventListener('pointerup', onUp);
    el.addEventListener('pointercancel', onUp);
  });
}

async function saveMove(e, start, end) {
  const doIt = async (notify) => {
    try {
      // Bei Serien wird nur dieses Vorkommen verschoben (wird zur Ausnahme)
      const occurrence = e.recurring && !e.is_exception ? e.occ_start : undefined;
      const r = await post(`/api/calendar/events/${e.id}/move`, { start: start.toISOString(), end: end.toISOString(), notify, occurrence });
      toast(r.sent ? `Termin verschoben, Änderung an ${r.sent} gesendet.` : 'Termin verschoben: ' + whenText({ ...e, occ_start: start.toISOString(), occ_end: end.toISOString(), all_day: false }), 'success');
    } catch (err) { errorToast(err); }
    load();
  };
  if (!e.attendee_count) {
    await doIt(false);
    if (e.recurring && !e.is_exception) toast('Nur dieser Termin der Serie wurde verschoben.', 'success', 3000);
    return;
  }
  const notify = h('input', { type: 'checkbox', checked: true });
  modal('Termin verschieben?', h('div', null,
    h('p', null, `„${e.summary}“ auf ${whenText({ ...e, occ_start: start.toISOString(), occ_end: end.toISOString(), all_day: false })}`
      + (e.recurring && !e.is_exception ? ' – nur dieser Termin der Serie.' : '')),
    h('label', { class: 'check' }, notify, h('span', null, `Änderung an ${e.attendee_count} Teilnehmende senden`))), {
    actions: [
      { label: 'Abbrechen', onclick: () => { draw(); } },
      { label: 'Verschieben', primary: true, onclick: () => { doIt(notify.checked); } },
    ],
    onClose: () => draw(),
  });
}

function fitTimeGrid() {
  const body = cal.pane?.querySelector('.cal-tg-body');
  if (!body || !body.isConnected) return;
  const top = body.getBoundingClientRect().top;
  body.style.height = Math.max(320, window.innerHeight - top - (narrow() ? 8 : 16)) + 'px';
  // Kopf- und Ganztagszeile um die Breite der Bildlaufleiste einrücken, damit die Spalten fluchten.
  const sb = body.offsetWidth - body.clientWidth;
  cal.pane.querySelectorAll('.cal-tg-head, .cal-tg-allday').forEach((el) => { el.style.paddingRight = sb + 'px'; });
}

/** Zeitraster auf die verfügbare Höhe bringen und an eine sinnvolle Uhrzeit scrollen. */
function placeTimeGrid(pane) {
  const body = pane.querySelector('.cal-tg-body');
  if (!body) return;
  const [from, to] = range();
  const key = cal.mode + ':' + ymd(from);
  cal.lastKey = key;
  fitTimeGrid();
  requestAnimationFrame(fitTimeGrid);
  if (cal.scroll && cal.scroll.key === key) { body.scrollTop = cal.scroll.top; return; }
  const starts = visible().filter((e) => !allDayLike(e)).map(parseStart).filter((d) => d >= from && d < to);
  let hour = 7;
  if (starts.length) hour = Math.min(hour, Math.min(...starts.map((d) => d.getHours())));
  const now = new Date();
  if (now >= from && now < to && now.getHours() > hour + 8) hour = now.getHours() - 3;
  body.scrollTop = Math.max(0, hour * HOUR - 8);
}

window.addEventListener('resize', fitTimeGrid);
setInterval(() => {
  const line = cal.pane?.isConnected && cal.pane.querySelector('.cal-now');
  if (line) line.style.top = nowTop() + 'px';
}, 60000);

function dayList(day, evs) {
  const dlg = modal(dayLabel(day),
    h('div', { class: 'cal-daylist' }, evs.map((e) => {
      const b = eventChip(e, day);
      b.addEventListener('click', () => dlg.close());
      return b;
    })));
}

function eventRow(e, day) {
  const s = parseStart(e);
  const en = parseEnd(e);
  return h('button', {
    class: 'cal-row' + (e.status === 'CANCELLED' ? ' cancelled' : '') + (e.my_partstat === 'DECLINED' ? ' declined' : '') + (en < new Date() ? ' past' : ''),
    style: { '--acc': colorOf(e) },
    onclick: () => showEvent(e),
  },
  h('span', { class: 'cal-row-time' }, allDayLike(e) ? h('span', null, 'ganztägig')
    : [h('span', null, sameDay(s, day) ? hm(s) : '…'), h('small', null, sameDay(en, day) ? hm(en) : '…')]),
  h('span', { class: 'cal-row-main' },
    h('strong', null, e.summary),
    h('small', null, [e.location, sourceName(e)].filter(Boolean).join(' · '))),
  e.recurring ? h('span', { class: 'cal-row-rec', title: 'Serientermin' }, icon('refresh', 14)) : null,
  statusBadge(e));
}

function listView() {
  const list = visible();
  if (!list.length) {
    return h('div', { class: 'empty cal-empty' }, icon('calendar', 36), h('p', null, 'Keine Termine in diesem Zeitraum.'),
      h('p', { class: 'hint' }, 'Einladungen aus Ihren Postfächern erscheinen hier automatisch.'));
  }
  const [from, to] = range();
  const groups = [];
  for (let d = new Date(from); d < to; d = addDays(d, 1)) {
    const evs = eventsOn(d, list);
    if (evs.length) groups.push([d, evs]);
  }
  const today = new Date();
  return h('div', { class: 'cal-list' }, groups.map(([day, evs]) => h('section', { class: 'cal-list-day' + (sameDay(day, today) ? ' today' : '') },
    h('div', { class: 'cal-list-date' },
      h('span', { class: 'cal-list-dn' }, String(day.getDate())),
      h('span', { class: 'cal-list-wd' }, day.toLocaleDateString(LOCALE, { weekday: 'short' }))),
    h('div', { class: 'cal-list-evs' },
      h('h3', null, dayLabel(day)),
      evs.map((e) => eventRow(e, day))))));
}

function statusBadge(e) {
  if (e.status === 'CANCELLED') return h('span', { class: 'pill danger' }, 'Abgesagt');
  if (e.is_organizer && e.attendee_count) return h('span', { class: 'pill muted' }, `${e.attendee_count} eingeladen`);
  if (e.source === 'invite' && e.my_partstat && PARTSTAT[e.my_partstat]) {
    const [label, cls] = PARTSTAT[e.my_partstat];
    return h('span', { class: 'pill ' + cls }, label);
  }
  return null;
}

export function whenText(e) {
  const s = parseStart(e);
  const en = parseEnd(e);
  const dfmt = { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric' };
  if (e.all_day) {
    const last = new Date(en.getTime() - 86400e3);
    return s.toLocaleDateString(LOCALE, dfmt) + (last > s ? ' – ' + last.toLocaleDateString(LOCALE, dfmt) : '') + t(' (ganztägig)');
  }
  if (sameDay(s, en)) return s.toLocaleDateString(LOCALE, dfmt) + ', ' + hm(s) + '–' + hm(en) + UHR;
  return s.toLocaleDateString(LOCALE, dfmt) + ', ' + hm(s) + UHR + ' – ' + en.toLocaleDateString(LOCALE, dfmt) + ', ' + hm(en) + UHR;
}

// ---------------------------------------------------------------- Termin anzeigen

/** Details eines Termins; occ (Vorkommen) bestimmt bei Serien das angezeigte Datum. */
export async function showEvent(occ, { onChange } = {}) {
  let e;
  try { e = (await api('/api/calendar/events/' + occ.id)).item; } catch (err) { errorToast(err); return; }
  const view = { ...e, occ_start: occ.occ_start || e.start, occ_end: occ.occ_end || e.end };
  const acc = e.sub_id ? null : accountById(e.account_id);
  const sub = e.sub_id ? (subById(e.sub_id) || { name: 'Kalender-Abo' }) : null;
  const refresh = () => { onChange?.(); if (cal.pane?.isConnected) load(); };
  const rem = reminderSelect(e.reminder_min, { defaultMin: e.sub_id || e.all_day ? -1 : (cal.reminderDefault ?? null) });
  rem.classList.add('cal-rem-select');
  rem.addEventListener('change', async () => {
    try {
      await post(`/api/calendar/events/${e.id}/reminder`, { minutes: rem.value });
      toast('Erinnerung gespeichert.', 'success', 2000);
      refresh();
    } catch (err) { errorToast(err); }
  });

  const rows = [
    ['Wann', whenText(view) + (e.rrule_text ? ' · ' + e.rrule_text : '')],
    e.location ? ['Wo', e.location] : null,
    acc ? ['Postfach', acc.name + ' (' + acc.email + ')'] : null,
    sub ? ['Kalender', sub.name + ' (Abo, nur lesen)'] : null,
    ['Erinnerung', rem],
    e.organizer?.email ? ['Organisiert von', e.is_organizer ? 'Ihnen' : (e.organizer.name ? `${e.organizer.name} <${e.organizer.email}>` : e.organizer.email)] : null,
  ].filter(Boolean);
  const attendees = e.attendees?.length ? h('div', { class: 'cal-attendees' }, h('h4', null, `Teilnehmende (${e.attendees.length})`),
    h('ul', null, e.attendees.map((a) => {
      const [label, cls] = PARTSTAT[a.partstat] || PARTSTAT['NEEDS-ACTION'];
      return h('li', null, h('span', null, a.name || a.email, a.name ? h('small', { class: 'muted' }, ' ' + a.email) : null, a.role === 'OPT-PARTICIPANT' ? h('small', { class: 'muted' }, ' (optional)') : null),
        h('span', { class: 'pill ' + cls }, label));
    }))) : null;

  const rsvp = e.can_rsvp ? rsvpButtons(e, (item) => { dlg.close(); refresh(); showEvent({ ...occ, ...{ id: item.id } }, { onChange }); }) : null;

  const actions = [];
  if (e.message_id) actions.push({ label: 'Zur E-Mail', onclick: () => { location.hash = '#/v/all/' + e.message_id; } });
  actions.push({ label: '.ics', onclick: () => { window.location.href = BASE + '/calendar/events/' + e.id + '/ics'; return false; } });
  if (e.source === 'sub') {
    // Abo-Termine kommen aus einer fremden Quelle und lassen sich nur ausblenden.
    actions.push({ label: e.hidden ? 'Wieder einblenden' : 'Ausblenden', onclick: async () => {
      try { await post(`/api/calendar/events/${e.id}/hide`, { hidden: !e.hidden }); refresh(); } catch (err) { errorToast(err); return false; }
    } });
  } else if (e.source === 'own') {
    actions.push({ label: 'Löschen', danger: true, onclick: () => { deleteEvent(view, refresh); } });
    if (e.rrule && !e.is_exception) {
      actions.push({ label: 'Serie bearbeiten', onclick: () => { editEvent(e, { onSaved: refresh }); } });
      actions.push({ label: 'Nur diesen Termin', primary: true, onclick: () => { editEvent(view, { onSaved: refresh, occurrence: view.occ_start }); } });
    } else {
      actions.push({ label: 'Bearbeiten', primary: true, onclick: () => { editEvent(e, { onSaved: refresh }); } });
    }
  } else {
    actions.push({ label: e.hidden ? 'Wieder einblenden' : 'Ausblenden', onclick: async () => {
      try { await post(`/api/calendar/events/${e.id}/hide`, { hidden: !e.hidden }); toast(e.hidden ? 'Termin wird wieder angezeigt.' : 'Termin ausgeblendet.', 'success'); refresh(); } catch (err) { errorToast(err); return false; }
    } });
  }

  const dlg = modal(e.summary, h('div', { class: 'cal-detail' },
    e.status === 'CANCELLED' ? h('div', { class: 'banner banner-error' }, icon('alert', 16), 'Dieser Termin wurde abgesagt.') : null,
    e.is_exception && e.source === 'own' ? h('div', { class: 'banner banner-info' }, icon('calendar', 16), 'Einzeln geänderter Termin einer Serie.') : null,
    h('dl', { class: 'cal-dl' }, rows.map(([k, v]) => [h('dt', null, k), h('dd', null, v)])),
    rsvp,
    attendees,
    e.description ? h('div', { class: 'cal-desc' }, e.description) : null), { actions, wide: true });
}

/** Zusagen / Vielleicht / Absagen – mit optionaler Nachricht an den Organisator. */
export function rsvpButtons(e, onDone) {
  const comment = h('input', { type: 'text', placeholder: 'Nachricht an den Organisator (optional)', maxlength: 500 });
  const send = async (partstat, btn) => {
    btn.disabled = true;
    try {
      const r = await post(`/api/calendar/events/${e.id}/rsvp`, { partstat, comment: comment.value });
      toast({ ACCEPTED: 'Zusage gesendet.', DECLINED: 'Absage gesendet.', TENTATIVE: 'Antwort „Vielleicht“ gesendet.' }[partstat], 'success');
      onDone?.(r.item);
    } catch (err) { errorToast(err); btn.disabled = false; }
  };
  const btn = (ps, label, ic) => {
    const b = h('button', { class: 'btn btn-small' + (e.my_partstat === ps ? ' btn-selected' : ''), onclick: () => send(ps, b) }, icon(ic, 15), label);
    return b;
  };
  return h('div', { class: 'cal-rsvp' },
    h('div', { class: 'cal-rsvp-row' },
      h('span', { class: 'muted' }, e.my_partstat && PARTSTAT[e.my_partstat] && e.my_partstat !== 'NEEDS-ACTION' ? 'Ihre Antwort: ' + PARTSTAT[e.my_partstat][0] : 'Nehmen Sie teil?'),
      btn('ACCEPTED', 'Zusagen', 'check'), btn('TENTATIVE', 'Vielleicht', 'dot'), btn('DECLINED', 'Absagen', 'close')),
    comment);
}

async function deleteEvent(e, refresh) {
  const notify = h('input', { type: 'checkbox', checked: true });
  const hasAtt = e.attendees?.length > 0;
  const series = !!e.rrule && !e.is_exception;
  const onlyThis = h('input', { type: 'radio', name: 'del-scope', checked: true });
  const whole = h('input', { type: 'radio', name: 'del-scope' });
  modal('Termin löschen?', h('div', null,
    series
      ? h('div', { class: 'radio-list' },
        h('label', { class: 'check' }, onlyThis, h('span', null, 'Nur diesen Termin – ' + whenText(e))),
        h('label', { class: 'check' }, whole, h('span', null, 'Die ganze Serie')))
      : h('p', null, `„${e.summary}“${e.is_exception ? ' (nur dieser Termin der Serie)' : ''} wird gelöscht.`),
    hasAtt ? h('label', { class: 'check' }, notify, h('span', null, `Absage an ${e.attendees.length} Teilnehmende senden`)) : null), {
    actions: [
      { label: 'Abbrechen' },
      { label: 'Löschen', danger: true, onclick: async () => {
        try {
          const r = await post(`/api/calendar/events/${e.id}/delete`, { notify: hasAtt && notify.checked, occurrence: series && onlyThis.checked ? e.occ_start : undefined });
          toast(r.sent ? `Termin gelöscht, Absage an ${r.sent} gesendet.` : 'Termin gelöscht.', 'success');
          refresh();
        } catch (err) { errorToast(err); return false; }
      } },
    ],
  });
}

// ---------------------------------------------------------------- Einstellungen: Erinnerungen und Abos

const SUB_COLORS = ['#64748b', '#0ea5e9', '#22c55e', '#f59e0b', '#ef4444', '#a855f7', '#ec4899', '#14b8a6'];

export async function calendarSettings() {
  let data;
  try { data = await api('/api/calendar/settings'); } catch (e) { errorToast(e); return; }
  const def = reminderSelect(data.reminders.default, { withDefault: false });
  const mail = h('input', { type: 'checkbox', checked: data.reminders.mail });
  const saveRem = async () => {
    try {
      const r = await post('/api/calendar/settings', { default: Number(def.value), mail: mail.checked });
      cal.reminderDefault = r.reminders.default;
      toast('Erinnerungen gespeichert.', 'success', 2000);
    } catch (e) { errorToast(e); }
  };
  def.addEventListener('change', saveRem);
  mail.addEventListener('change', saveRem);

  const list = h('div', { class: 'cal-subs' });
  const changed = () => { if (cal.pane?.isConnected) load(); };
  const drawSubs = () => {
    mount(list, data.subscriptions.length ? data.subscriptions.map((x) => {
      const en = h('input', { type: 'checkbox', checked: x.enabled, title: 'Abo aktiv' });
      en.addEventListener('change', async () => {
        try { Object.assign(x, (await post('/api/calendar/subscriptions/' + x.id, { enabled: en.checked })).item); changed(); } catch (e) { errorToast(e); en.checked = !en.checked; }
      });
      const color = h('input', { type: 'color', value: x.color, title: 'Farbe' });
      color.addEventListener('change', async () => {
        try { Object.assign(x, (await post('/api/calendar/subscriptions/' + x.id, { color: color.value })).item); changed(); } catch (e) { errorToast(e); }
      });
      const status = x.last_error ? h('small', { class: 'danger-text' }, icon('alert', 12), ' ', x.last_error)
        : h('small', { class: 'muted' }, `${x.event_count} Termine` + (x.last_ok_at ? ' · abgerufen ' + new Date(x.last_ok_at).toLocaleString(LOCALE, { dateStyle: 'short', timeStyle: 'short' }) : ''));
      return h('div', { class: 'cal-sub-row' },
        en, color,
        h('div', { class: 'cal-sub-main' }, h('strong', null, x.name), h('small', { class: 'muted cal-sub-url' }, x.url), status),
        h('button', { class: 'icon-btn', title: 'Jetzt abrufen', onclick: async (ev) => {
          const b = ev.currentTarget; b.disabled = true;
          try { Object.assign(x, (await post(`/api/calendar/subscriptions/${x.id}/refresh`)).item); drawSubs(); changed(); toast(x.last_error ? 'Abruf fehlgeschlagen.' : 'Kalender aktualisiert.', x.last_error ? 'error' : 'success'); } catch (e) { errorToast(e); } finally { b.disabled = false; }
        } }, icon('refresh', 16)),
        h('button', { class: 'icon-btn', title: 'Abo entfernen', onclick: async () => {
          if (!await confirmDialog('Abo entfernen?', `„${x.name}“ und seine Termine verschwinden aus dem Kalender.`, { danger: true, okLabel: 'Entfernen' })) return;
          try { await post(`/api/calendar/subscriptions/${x.id}/delete`); data.subscriptions = data.subscriptions.filter((y) => y.id !== x.id); drawSubs(); changed(); } catch (e) { errorToast(e); }
        } }, icon('trash', 16)));
    }) : h('p', { class: 'hint' }, 'Noch keine Kalender abonniert.'));
  };
  drawSubs();

  const url = h('input', { type: 'url', placeholder: 'https://… oder webcal://… (.ics)', autocomplete: 'off' });
  const name = h('input', { type: 'text', placeholder: 'z. B. Feiertage NRW', maxlength: 100 });
  const add = h('button', { class: 'btn', onclick: async () => {
    if (!url.value.trim()) { url.focus(); return; }
    add.disabled = true; add.textContent = t('Wird abgerufen …');
    try {
      const r = await post('/api/calendar/subscriptions', { url: url.value.trim(), name: name.value.trim(), color: SUB_COLORS[data.subscriptions.length % SUB_COLORS.length] });
      data.subscriptions.push(r.item);
      url.value = ''; name.value = '';
      drawSubs(); changed();
      toast(r.item.last_error ? 'Abo angelegt, aber der Abruf schlug fehl: ' + r.item.last_error : `Abo angelegt: ${r.item.event_count} Termine.`, r.item.last_error ? 'error' : 'success', 6000);
    } catch (e) { errorToast(e); } finally { add.disabled = false; add.textContent = t('Abonnieren'); }
  } }, 'Abonnieren');

  modal('Kalender-Einstellungen', h('div', { class: 'form cal-settings' },
    h('h3', null, 'Erinnerungen'),
    h('label', { class: 'field' }, h('span', { class: 'field-label' }, 'Standard für eigene Termine und Einladungen'), def),
    h('label', { class: 'check' }, mail, h('span', null, 'Erinnerung zusätzlich per E-Mail an mich',
      h('small', { class: 'hint block' }, 'Geht an das Postfach des Termins. Ohne diese Option erscheint die Erinnerung im geöffneten Programm und – wenn eingerichtet – als Push-Benachrichtigung.'))),
    h('p', { class: 'hint' }, 'Push-Benachrichtigungen bei geschlossenem Browser richten Sie unter ', h('a', { href: '#/settings/general', onclick: () => document.querySelector('.modal-backdrop')?.remove() }, 'Einstellungen → Allgemein → Benachrichtigungen'), ' ein.'),
    h('h3', null, 'Abonnierte Kalender'),
    h('p', { class: 'hint' }, 'Feiertage, Schulferien, Vereins- oder Teamkalender: Die Adresse einer .ics-Datei eintragen. Abos werden regelmäßig im Hintergrund aktualisiert und sind nur lesbar.'),
    list,
    h('div', { class: 'cal-sub-add' }, url, name, add)), { wide: true, actions: [{ label: 'Fertig', primary: true }] });
}

// ---------------------------------------------------------------- Termin bearbeiten

/** Eigenen Termin anlegen (e = null) oder bearbeiten. */
export function editEvent(e, { date = null, at = null, allDay: allDayInit = false, onSaved = null, prefill = null, occurrence = null } = {}) {
  const accounts = state.accounts.filter((a) => a.enabled);
  if (!accounts.length) { toast('Bitte zuerst ein Konto einrichten.', 'error'); return; }
  const p = prefill || {};
  const now = new Date();
  let s; let en;
  if (e) {
    // Einzelnes Vorkommen einer Serie: dessen Zeiten statt der des ersten Termins
    const st = occurrence ? e.occ_start : e.start;
    const nd = occurrence ? e.occ_end : e.end;
    s = e.all_day ? new Date(st + 'T00:00:00') : new Date(st);
    en = e.all_day ? new Date(new Date(nd + 'T00:00:00').getTime() - 86400e3) : new Date(nd);
  } else if (p.start) {
    // Vorschlag (z. B. von Claude aus einer Mail): lokale Zeit „JJJJ-MM-TTTHH:MM“ bzw. „JJJJ-MM-TT“
    allDayInit = !!p.all_day;
    s = new Date(p.all_day ? p.start + 'T00:00:00' : p.start);
    en = new Date(p.all_day ? (p.end || p.start) + 'T00:00:00' : (p.end || p.start));
    if (isNaN(s)) { s = new Date(now); s.setHours(s.getHours() + 1, 0, 0, 0); }
    if (isNaN(en) || en < s) en = new Date(s.getTime() + (p.all_day ? 0 : 3600e3));
  } else {
    s = at ? new Date(at) : date ? new Date(date) : new Date(now);
    if (!at) { if (date) s.setHours(now.getHours() + 1, 0, 0, 0); else s.setHours(s.getHours() + 1, 0, 0, 0); }
    en = new Date(s.getTime() + 3600e3);
  }
  const lastAcc = Number(localStorage.getItem('mmc.cal.account')) || accounts[0].id;
  const account = h('select', { disabled: !!e }, accounts.map((a) => h('option', { value: a.id, selected: (e ? e.account_id : (p.account_id || lastAcc)) === a.id }, `${a.name} – ${a.email}`)));
  const summary = h('input', { type: 'text', value: e?.summary ?? p.summary ?? '', maxlength: 500, placeholder: 'z. B. Abstimmung Angebot' });
  const allDay = h('input', { type: 'checkbox', checked: e ? !!e.all_day : allDayInit });
  const sDate = h('input', { type: 'date', value: ymd(s) });
  const sTime = h('input', { type: 'time', value: hm(s), step: 300 });
  const eDate = h('input', { type: 'date', value: ymd(en) });
  const eTime = h('input', { type: 'time', value: hm(en), step: 300 });
  const repeat = h('select', null, REPEAT.map(([v, l]) => h('option', { value: v, selected: (e?.repeat || '') === v }, l)),
    e?.repeat === 'custom' ? h('option', { value: 'custom', selected: true }, e.rrule_text || 'Eigene Regel') : null);
  const until = h('input', { type: 'date' });
  const untilWrap = h('label', { class: 'field' }, h('span', { class: 'field-label' }, 'Endet am (optional)'), until);
  const location_ = h('input', { type: 'text', value: e?.location ?? p.location ?? '', maxlength: 500, placeholder: 'Ort oder Link zur Videokonferenz' });
  const desc = h('textarea', { rows: 4, maxlength: 20000 }, e?.description ?? p.description ?? '');
  const attendees = recipientInput((e?.attendees || p.attendees || []).map((a) => ({ name: a.name || '', email: a.email })), 'Teilnehmende einladen …');
  const reminder = reminderSelect(e ? e.reminder_min : (p.reminder_min ?? null), { defaultMin: cal.reminderDefault ?? null });
  const notify = h('input', { type: 'checkbox', checked: true });
  const notifyWrap = h('label', { class: 'check' }, notify, h('span', null, e ? 'Änderung an Teilnehmende senden' : 'Einladungen per E-Mail senden',
    h('small', { class: 'hint block' }, 'Die Einladung kommt vom gewählten Postfach; Antworten (Zusagen/Absagen) werden hier automatisch eingetragen.')));

  const syncTimes = () => {
    sTime.hidden = eTime.hidden = allDay.checked;
    untilWrap.hidden = !repeat.value || repeat.value === 'custom';
    notifyWrap.hidden = !attendees.value.length && !(e?.attendees?.length);
  };
  allDay.addEventListener('change', syncTimes);
  repeat.addEventListener('change', syncTimes);
  attendees.onChange(syncTimes);
  // Beginn verschoben: Ende mitziehen
  let dur = en - s;
  const readStart = () => new Date(`${sDate.value}T${allDay.checked ? '00:00' : sTime.value || '00:00'}`);
  const readEnd = () => new Date(`${eDate.value}T${allDay.checked ? '00:00' : eTime.value || '00:00'}`);
  const onStart = () => {
    const ns = readStart();
    if (isNaN(ns)) return;
    const ne = new Date(ns.getTime() + Math.max(0, dur));
    eDate.value = ymd(ne);
    if (!allDay.checked) eTime.value = hm(ne);
  };
  const onEnd = () => { const d = readEnd() - readStart(); if (!isNaN(d) && d >= 0) dur = d; };
  sDate.addEventListener('change', onStart); sTime.addEventListener('change', onStart);
  eDate.addEventListener('change', onEnd); eTime.addEventListener('change', onEnd);

  const fld = (label, ...input) => h('label', { class: 'field' }, h('span', { class: 'field-label' }, label), ...input);
  const body = h('div', { class: 'form cal-form' },
    p.note ? h('div', { class: 'banner banner-info' }, icon('sparkles', 16), h('span', null, p.note)) : null,
    fld('Titel', summary),
    h('div', { class: 'cal-form-times' },
      fld('Beginn', h('div', { class: 'cal-dt' }, sDate, sTime)),
      fld('Ende', h('div', { class: 'cal-dt' }, eDate, eTime)),
      h('label', { class: 'check cal-allday' }, allDay, h('span', null, 'Ganztägig'))),
    occurrence ? h('div', { class: 'banner banner-info' }, icon('calendar', 16), 'Sie ändern nur diesen einen Termin der Serie – die übrigen bleiben unverändert.') : null,
    occurrence || e?.is_exception ? null : h('div', { class: 'grid2' }, fld('Wiederholung', repeat), untilWrap),
    h('div', { class: 'grid2' }, fld('Erinnerung', reminder), h('div')),
    fld('Ort', location_),
    fld('Teilnehmende', attendees.el),
    notifyWrap,
    fld('Beschreibung', desc),
    fld('Postfach', account));
  syncTimes();

  modal(occurrence ? 'Diesen Termin bearbeiten' : e ? 'Termin bearbeiten' : 'Neuer Termin', body, {
    wide: true,
    actions: [
      { label: 'Abbrechen' },
      { label: e ? 'Speichern' : 'Anlegen', primary: true, onclick: async (ev) => {
        const list = attendees.final();
        const start = readStart();
        const end = readEnd();
        if (!summary.value.trim()) { toast('Bitte einen Titel angeben.', 'error'); summary.focus(); return false; }
        if (isNaN(start) || isNaN(end)) { toast('Bitte Beginn und Ende angeben.', 'error'); return false; }
        if (end < start) { toast('Das Ende liegt vor dem Beginn.', 'error'); return false; }
        const send = (list.length || e?.attendees?.length) && notify.checked;
        const payload = {
          account_id: Number(account.value), summary: summary.value.trim(), location: location_.value.trim(), description: desc.value,
          all_day: allDay.checked,
          start: allDay.checked ? sDate.value : start.toISOString(),
          end: allDay.checked ? eDate.value : end.toISOString(),
          tz: Intl.DateTimeFormat().resolvedOptions().timeZone,
          repeat: occurrence || e?.is_exception ? '' : repeat.value, repeat_until: until.value || null,
          occurrence: occurrence || undefined,
          attendees: list, notify: !!send,
          reminder_min: reminder.value,
        };
        ev.currentTarget.disabled = true;
        try {
          const r = await post(e ? '/api/calendar/events/' + e.id : '/api/calendar/events', payload);
          localStorage.setItem('mmc.cal.account', String(payload.account_id));
          toast(r.sent ? `Termin gespeichert, Einladung an ${r.sent} gesendet.` : 'Termin gespeichert.', 'success');
          onSaved?.(r.event);
          if (cal.pane?.isConnected) { cal.date = new Date(start); cal.selected = new Date(start); load(); }
        } catch (err) { errorToast(err); ev.currentTarget.disabled = false; return false; }
      } },
    ],
  });
}
