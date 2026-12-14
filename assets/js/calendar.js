// Kalender: Termine aus allen Postfächern (Einladungen) und eigene Termine mit Einladungen.
import { h, icon, api, post, mount, toast, errorToast, modal, confirmDialog, BASE } from './lib.js';
import { state, toggleDrawer, accountById } from './app.js';
import { recipientInput } from './compose.js';

const DAYS = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
const PARTSTAT = {
  ACCEPTED: ['Zugesagt', 'ok'], DECLINED: ['Abgesagt', 'danger'], TENTATIVE: ['Vielleicht', 'warn'],
  'NEEDS-ACTION': ['Offen', 'muted'], DELEGATED: ['Delegiert', 'muted'],
};
const REPEAT = [['', 'Keine'], ['daily', 'Täglich'], ['weekdays', 'Werktags (Mo–Fr)'], ['weekly', 'Wöchentlich'], ['biweekly', 'Alle 2 Wochen'], ['monthly', 'Monatlich'], ['yearly', 'Jährlich']];

const cal = {
  mode: localStorage.getItem('mmc.cal.mode') || (window.innerWidth < 700 ? 'list' : 'month'),
  date: new Date(),
  showHidden: false,
  hiddenAccounts: [],
  items: [],
  pane: null,
};

const pad = (n) => String(n).padStart(2, '0');
const ymd = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
const hm = (d) => `${pad(d.getHours())}:${pad(d.getMinutes())}`;
const sameDay = (a, b) => ymd(a) === ymd(b);
/** Ganztägige Termine kommen als „JJJJ-MM-TT“ (ohne Zeitzone), alle anderen als UTC-Zeit. */
const parseStart = (e) => (e.all_day ? new Date(e.occ_start + 'T00:00:00') : new Date(e.occ_start));
const parseEnd = (e) => (e.all_day ? new Date(e.occ_end + 'T00:00:00') : new Date(e.occ_end));

export function renderCalendar(pane, sub) {
  cal.pane = pane;
  if (sub && /^\d{4}-\d{2}-\d{2}$/.test(sub)) cal.date = new Date(sub + 'T12:00:00');
  draw();
  load();
}

function range() {
  const d = cal.date;
  if (cal.mode === 'list') {
    const from = new Date(d.getFullYear(), d.getMonth(), d.getDate());
    return [from, new Date(from.getTime() + 42 * 86400e3)];
  }
  const first = new Date(d.getFullYear(), d.getMonth(), 1);
  const start = new Date(first);
  start.setDate(1 - ((first.getDay() + 6) % 7));
  const end = new Date(start);
  end.setDate(start.getDate() + 42);
  return [start, end];
}

export async function load() {
  const [from, to] = range();
  try {
    const r = await api(`/api/calendar?from=${encodeURIComponent(from.toISOString())}&to=${encodeURIComponent(to.toISOString())}${cal.showHidden ? '&hidden=1' : ''}`);
    cal.items = r.items;
    cal.hiddenAccounts = r.hidden_accounts;
    draw();
  } catch (e) { errorToast(e); }
}

function visible() {
  return cal.items.filter((e) => !cal.hiddenAccounts.includes(e.account_id));
}

function shift(dir) {
  const d = new Date(cal.date);
  if (cal.mode === 'list') d.setDate(d.getDate() + dir * 42);
  else d.setMonth(d.getMonth() + dir, 1);
  cal.date = d;
  load();
}

function title() {
  const d = cal.date;
  if (cal.mode === 'list') return 'Ab ' + d.toLocaleDateString('de-DE', { day: 'numeric', month: 'long', year: 'numeric' });
  return MONTHS[d.getMonth()] + ' ' + d.getFullYear();
}

function draw() {
  const pane = cal.pane;
  if (!pane) return;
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
    h('label', { class: 'cal-hidden-toggle' }, h('input', { type: 'checkbox', checked: cal.showHidden, onchange: (e) => { cal.showHidden = e.target.checked; load(); } }), 'Ausgeblendete Termine zeigen'));

  const head = h('header', { class: 'pane-head cal-head' },
    h('button', { class: 'icon-btn only-narrow', title: 'Menü', onclick: () => toggleDrawer(true) }, icon('menu')),
    h('div', { class: 'pane-title' }, h('h1', null, 'Kalender')),
    h('div', { class: 'cal-nav' },
      h('button', { class: 'icon-btn', title: 'Zurück', onclick: () => shift(-1) }, icon('chevron', 18, 'flip')),
      h('button', { class: 'btn btn-small', onclick: () => { cal.date = new Date(); load(); } }, 'Heute'),
      h('button', { class: 'icon-btn', title: 'Weiter', onclick: () => shift(1) }, icon('chevron', 18)),
      h('strong', { class: 'cal-title' }, title())),
    h('div', { class: 'seg' },
      [['month', 'Monat'], ['list', 'Liste']].map(([m, label]) => h('button', {
        class: 'seg-btn' + (cal.mode === m ? ' active' : ''),
        onclick: () => { cal.mode = m; localStorage.setItem('mmc.cal.mode', m); load(); },
      }, label))),
    h('button', { class: 'btn btn-primary', onclick: () => editEvent(null) }, icon('plus', 16), 'Termin'));

  mount(pane, head, chips, cal.mode === 'list' ? listView() : monthView());
}

function eventChip(e, day) {
  const acc = accountById(e.account_id);
  const s = parseStart(e);
  const cls = ['cal-ev'];
  if (e.status === 'CANCELLED') cls.push('cancelled');
  if (e.my_partstat === 'DECLINED') cls.push('declined');
  if (e.my_partstat === 'NEEDS-ACTION' || e.my_partstat === 'TENTATIVE') cls.push('pending');
  if (e.hidden) cls.push('is-hidden');
  if (e.all_day) cls.push('allday');
  const continues = !e.all_day && day && !sameDay(s, day);
  return h('button', {
    class: cls.join(' '), style: { '--acc': acc?.color || 'var(--primary)' },
    title: e.summary + (e.location ? ' – ' + e.location : ''),
    onclick: (ev) => { ev.stopPropagation(); showEvent(e); },
  },
  !e.all_day ? h('span', { class: 'cal-ev-time' }, continues ? '…' : hm(s)) : null,
  h('span', { class: 'cal-ev-title' }, e.summary),
  e.recurring ? icon('refresh', 11) : null);
}

/** Termine an einem Kalendertag (mehrtägige Termine an jedem berührten Tag). */
function eventsOn(day, list) {
  const start = new Date(day.getFullYear(), day.getMonth(), day.getDate());
  const end = new Date(start.getTime() + 86400e3);
  return list.filter((e) => {
    const s = parseStart(e);
    let en = parseEnd(e);
    if (en <= s) en = new Date(s.getTime() + 1);
    return s < end && en > start;
  }).sort((a, b) => (b.all_day - a.all_day) || (parseStart(a) - parseStart(b)));
}

function monthView() {
  const [start] = range();
  const list = visible();
  const today = new Date();
  const month = cal.date.getMonth();
  const cells = [];
  for (let i = 0; i < 42; i++) {
    const day = new Date(start.getFullYear(), start.getMonth(), start.getDate() + i);
    const evs = eventsOn(day, list);
    const max = 4;
    cells.push(h('div', {
      class: 'cal-day' + (day.getMonth() !== month ? ' other' : '') + (sameDay(day, today) ? ' today' : '') + ((i % 7) >= 5 ? ' weekend' : ''),
      onclick: () => editEvent(null, { date: day }),
      title: 'Neuer Termin am ' + day.toLocaleDateString('de-DE'),
    },
    h('div', { class: 'cal-day-head' }, h('span', { class: 'cal-day-num' }, String(day.getDate()))),
    h('div', { class: 'cal-day-evs' },
      evs.slice(0, evs.length > max ? max - 1 : max).map((e) => eventChip(e, day)),
      evs.length > max ? h('button', { class: 'cal-more', onclick: (ev) => { ev.stopPropagation(); dayList(day, evs); } }, `+${evs.length - max + 1} weitere`) : null)));
  }
  return h('div', { class: 'cal-month' },
    h('div', { class: 'cal-weekdays' }, DAYS.map((d) => h('div', null, d))),
    h('div', { class: 'cal-grid' }, cells));
}

function dayList(day, evs) {
  const dlg = modal(day.toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long' }),
    h('div', { class: 'cal-daylist' }, evs.map((e) => {
      const b = eventChip(e, day);
      b.addEventListener('click', () => dlg.close());
      return b;
    })));
}

function listView() {
  const list = visible();
  if (!list.length) {
    return h('div', { class: 'empty cal-empty' }, icon('calendar', 36), h('p', null, 'Keine Termine in diesem Zeitraum.'),
      h('p', { class: 'hint' }, 'Einladungen aus Ihren Postfächern erscheinen hier automatisch.'));
  }
  const [from, to] = range();
  const groups = [];
  for (let d = new Date(from); d < to; d.setDate(d.getDate() + 1)) {
    const evs = eventsOn(d, list);
    if (evs.length) groups.push([new Date(d), evs]);
  }
  const today = new Date();
  return h('div', { class: 'cal-list' }, groups.map(([day, evs]) => h('section', { class: 'cal-list-day' + (sameDay(day, today) ? ' today' : '') },
    h('h3', null, day.toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long' })),
    evs.map((e) => {
      const acc = accountById(e.account_id);
      const s = parseStart(e);
      const en = parseEnd(e);
      return h('button', { class: 'cal-row' + (e.status === 'CANCELLED' ? ' cancelled' : '') + (e.my_partstat === 'DECLINED' ? ' declined' : ''), onclick: () => showEvent(e) },
        h('span', { class: 'cal-row-time' }, e.all_day ? 'ganztägig' : (sameDay(s, day) ? hm(s) : '…') + '–' + (sameDay(en, day) ? hm(en) : '…')),
        h('span', { class: 'acc-dot', style: { background: acc?.color || 'var(--primary)' } }),
        h('span', { class: 'cal-row-main' },
          h('strong', null, e.summary),
          e.location ? h('small', null, e.location) : null),
        statusBadge(e));
    }))));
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
    return s.toLocaleDateString('de-DE', dfmt) + (last > s ? ' – ' + last.toLocaleDateString('de-DE', dfmt) : '') + ' (ganztägig)';
  }
  if (sameDay(s, en)) return s.toLocaleDateString('de-DE', dfmt) + ', ' + hm(s) + '–' + hm(en) + ' Uhr';
  return s.toLocaleDateString('de-DE', dfmt) + ', ' + hm(s) + ' Uhr – ' + en.toLocaleDateString('de-DE', dfmt) + ', ' + hm(en) + ' Uhr';
}

// ---------------------------------------------------------------- Termin anzeigen

/** Details eines Termins; occ (Vorkommen) bestimmt bei Serien das angezeigte Datum. */
export async function showEvent(occ, { onChange } = {}) {
  let e;
  try { e = (await api('/api/calendar/events/' + occ.id)).item; } catch (err) { errorToast(err); return; }
  const view = { ...e, occ_start: occ.occ_start || e.start, occ_end: occ.occ_end || e.end };
  const acc = accountById(e.account_id);
  const refresh = () => { onChange?.(); if (cal.pane?.isConnected) load(); };

  const rows = [
    ['Wann', whenText(view) + (e.rrule_text ? ' · ' + e.rrule_text : '')],
    e.location ? ['Wo', e.location] : null,
    acc ? ['Postfach', acc.name + ' (' + acc.email + ')'] : null,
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
  if (e.source === 'own') {
    actions.push({ label: 'Löschen', danger: true, onclick: () => { deleteEvent(e, refresh); } });
    actions.push({ label: 'Bearbeiten', primary: true, onclick: () => { editEvent(e, { onSaved: refresh }); } });
  } else {
    actions.push({ label: e.hidden ? 'Wieder einblenden' : 'Ausblenden', onclick: async () => {
      try { await post(`/api/calendar/events/${e.id}/hide`, { hidden: !e.hidden }); toast(e.hidden ? 'Termin wird wieder angezeigt.' : 'Termin ausgeblendet.', 'success'); refresh(); } catch (err) { errorToast(err); return false; }
    } });
  }

  const dlg = modal(e.summary, h('div', { class: 'cal-detail' },
    e.status === 'CANCELLED' ? h('div', { class: 'banner banner-error' }, icon('alert', 16), 'Dieser Termin wurde abgesagt.') : null,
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
  modal('Termin löschen?', h('div', null,
    h('p', null, `„${e.summary}“${e.rrule ? ' (die ganze Serie)' : ''} wird gelöscht.`),
    hasAtt ? h('label', { class: 'check' }, notify, h('span', null, `Absage an ${e.attendees.length} Teilnehmende senden`)) : null), {
    actions: [
      { label: 'Abbrechen' },
      { label: 'Löschen', danger: true, onclick: async () => {
        try {
          const r = await post(`/api/calendar/events/${e.id}/delete`, { notify: hasAtt && notify.checked });
          toast(r.sent ? `Termin gelöscht, Absage an ${r.sent} gesendet.` : 'Termin gelöscht.', 'success');
          refresh();
        } catch (err) { errorToast(err); return false; }
      } },
    ],
  });
}

// ---------------------------------------------------------------- Termin bearbeiten

/** Eigenen Termin anlegen (e = null) oder bearbeiten. */
export function editEvent(e, { date = null, onSaved = null, prefill = null } = {}) {
  const accounts = state.accounts.filter((a) => a.enabled);
  if (!accounts.length) { toast('Bitte zuerst ein Konto einrichten.', 'error'); return; }
  const p = prefill || {};
  const now = new Date();
  let s; let en;
  if (e) {
    s = e.all_day ? new Date(e.start + 'T00:00:00') : new Date(e.start);
    en = e.all_day ? new Date(new Date(e.end + 'T00:00:00').getTime() - 86400e3) : new Date(e.end);
  } else {
    s = date ? new Date(date) : new Date(now);
    if (date) s.setHours(now.getHours() + 1, 0, 0, 0); else s.setHours(s.getHours() + 1, 0, 0, 0);
    en = new Date(s.getTime() + 3600e3);
  }
  const lastAcc = Number(localStorage.getItem('mmc.cal.account')) || accounts[0].id;
  const account = h('select', { disabled: !!e }, accounts.map((a) => h('option', { value: a.id, selected: (e ? e.account_id : (p.account_id || lastAcc)) === a.id }, `${a.name} – ${a.email}`)));
  const summary = h('input', { type: 'text', value: e?.summary ?? p.summary ?? '', maxlength: 500, placeholder: 'z. B. Abstimmung Angebot' });
  const allDay = h('input', { type: 'checkbox', checked: !!e?.all_day });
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
    fld('Titel', summary),
    h('div', { class: 'cal-form-times' },
      fld('Beginn', h('div', { class: 'cal-dt' }, sDate, sTime)),
      fld('Ende', h('div', { class: 'cal-dt' }, eDate, eTime)),
      h('label', { class: 'check cal-allday' }, allDay, h('span', null, 'Ganztägig'))),
    h('div', { class: 'grid2' }, fld('Wiederholung', repeat), untilWrap),
    fld('Ort', location_),
    fld('Teilnehmende', attendees.el),
    notifyWrap,
    fld('Beschreibung', desc),
    fld('Postfach', account));
  syncTimes();

  modal(e ? 'Termin bearbeiten' : 'Neuer Termin', body, {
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
          repeat: repeat.value, repeat_until: until.value || null,
          attendees: list, notify: !!send,
        };
        ev.currentTarget.disabled = true;
        try {
          const r = await post(e ? '/api/calendar/events/' + e.id : '/api/calendar/events', payload);
          localStorage.setItem('mmc.cal.account', String(payload.account_id));
          toast(r.sent ? `Termin gespeichert, Einladung an ${r.sent} gesendet.` : 'Termin gespeichert.', 'success');
          onSaved?.(r.event);
          if (cal.pane?.isConnected) { cal.date = new Date(start); load(); }
        } catch (err) { errorToast(err); ev.currentTarget.disabled = false; return false; }
      } },
    ],
  });
}
