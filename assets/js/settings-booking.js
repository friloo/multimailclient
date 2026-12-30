// MultiMailClient – Einstellungen: Terminbuchung.
import { h, icon, api, post, mount, toast, errorToast, confirmDialog, copyText, modal, LOCALE } from './lib.js';
import { state, applyCounts } from './app.js';
import { field, check, card } from './settings-common.js';

// ---------------------------------------------------------------- Terminbuchung
const WEEKDAYS = [['1', 'Mo'], ['2', 'Di'], ['3', 'Mi'], ['4', 'Do'], ['5', 'Fr'], ['6', 'Sa'], ['7', 'So']];
const bookingWhen = (b) => {
  const s = new Date(b.start), e = new Date(b.end);
  return s.toLocaleDateString(LOCALE, { weekday: 'short', day: '2-digit', month: '2-digit', year: 'numeric' }) + ', '
    + s.toLocaleTimeString(LOCALE, { hour: '2-digit', minute: '2-digit' }) + '–' + e.toLocaleTimeString(LOCALE, { hour: '2-digit', minute: '2-digit' });
};

export async function bookingTab(el) {
  const draw = (r) => {
    const open = r.bookings.filter((b) => b.status === 'requested');
    const upcoming = r.bookings.filter((b) => b.status === 'confirmed');
    const act = (b, what) => async () => {
      if (what === 'decline' && !(await confirmDialog('Anfrage ablehnen?', `Der vorläufige Termin mit ${b.name} wird entfernt. ${b.name} bekommt keine Nachricht – schreiben Sie bei Bedarf selbst.`, { okLabel: 'Ablehnen', danger: true }))) return;
      try {
        const res = await post(`/api/booking/${b.id}/${what}`);
        toast(what === 'confirm' ? (res.sent ? `Bestätigt – Einladung an ${b.email} gesendet.` : 'Bestätigt.') : 'Anfrage abgelehnt.', 'success');
        draw(res);
        api('/api/counts').then(applyCounts).catch(() => {});
      } catch (e) { errorToast(e); }
    };
    const row = (b) => h('li', { class: 'booking-item' },
      h('div', { class: 'booking-main' },
        h('div', null, h('b', null, bookingWhen(b)), b.page_title ? h('span', { class: 'muted' }, ' · ', b.page_title) : null),
        h('div', null, b.name, ' ', h('a', { href: '#/compose?to=' + encodeURIComponent(b.email), onclick: (e) => { e.preventDefault(); import('./compose.js').then((m) => m.openCompose({ to: b.email })); } }, '<' + b.email + '>')),
        b.note ? h('div', { class: 'muted small booking-note' }, b.note) : null),
      b.status === 'requested' ? h('div', { class: 'booking-actions' },
        h('button', { class: 'btn btn-small btn-primary', onclick: act(b, 'confirm') }, icon('check', 15), 'Bestätigen'),
        h('button', { class: 'btn btn-small', onclick: act(b, 'decline') }, 'Ablehnen')) : null);
    mount(el,
      card('Terminbuchung',
        h('p', { class: 'muted small' }, 'Über einen Link wählen andere selbst einen freien Termin in Ihrem Kalender. Eine Anfrage blockiert die Zeit sofort; die Einladung geht erst hinaus, wenn Sie bestätigen – außer Sie stellen eine Seite auf „sofort bestätigen“.'),
        r.pages.length ? h('ul', { class: 'booking-pages' }, r.pages.map((p) => {
          const url = r.base_url + p.token;
          return h('li', { class: 'booking-page' + (p.enabled ? '' : ' is-off') },
            h('div', { class: 'booking-main' },
              h('div', null, h('b', null, p.title), h('span', { class: 'muted' }, ` · ${p.duration_min} Minuten`, p.enabled ? '' : ' · ausgeschaltet', p.auto_confirm ? ' · sofort bestätigt' : '')),
              h('div', { class: 'booking-url' }, h('a', { href: url, target: '_blank', rel: 'noopener' }, url))),
            h('div', { class: 'booking-actions' },
              h('button', { class: 'btn btn-small', onclick: () => copyText(url) }, icon('external', 15), 'Link kopieren'),
              h('button', { class: 'btn btn-small', onclick: () => bookingPageDialog(p, draw) }, 'Bearbeiten')));
        })) : h('p', null, 'Noch keine Buchungsseite.'),
        h('button', { class: 'btn', onclick: () => bookingPageDialog(null, draw) }, icon('plus', 16), 'Buchungsseite anlegen')),
      card(open.length ? `Offene Anfragen (${open.length})` : 'Offene Anfragen',
        open.length ? h('ul', { class: 'booking-list' }, open.map(row)) : h('p', { class: 'muted' }, 'Keine offenen Anfragen.')),
      upcoming.length ? card('Anstehende Buchungen', h('ul', { class: 'booking-list' }, upcoming.map(row))) : null);
  };
  draw(await api('/api/booking'));
}

function bookingPageDialog(p, onSaved) {
  const v = p || { title: 'Gespräch', duration_min: 30, days_ahead: 14, day_start: 9, day_end: 17, weekdays: '12345', auto_confirm: false, enabled: true, description: '', location: '',
    buffer_min: 15, notice_hours: 1, max_per_day: 0, lang: 'auto' };
  const accounts = state.accounts.filter((a) => a.enabled);
  const title = h('input', { value: v.title, maxlength: 200 });
  const desc = h('textarea', { rows: 3, maxlength: 2000 }, v.description || '');
  const location = h('input', { value: v.location || '', maxlength: 500, placeholder: 'z. B. Telefon, Videokonferenz oder Adresse' });
  const duration = h('select', null, [15, 20, 30, 45, 60, 90, 120].map((m) => h('option', { value: m, selected: m === v.duration_min }, `${m} Minuten`)));
  const days = h('select', null, [7, 14, 21, 30, 60].map((d) => h('option', { value: d, selected: d === v.days_ahead }, d === 7 ? '1 Woche' : d === 14 ? '2 Wochen' : d === 21 ? '3 Wochen' : d === 30 ? '1 Monat' : '2 Monate')));
  const hours = (sel) => h('select', null, Array.from({ length: 25 }, (_, i) => h('option', { value: i, selected: i === sel }, String(i).padStart(2, '0') + ':00')));
  const from = hours(v.day_start), to = hours(v.day_end);
  const wd = WEEKDAYS.map(([n, l]) => h('label', { class: 'check inline' }, h('input', { type: 'checkbox', value: n, checked: v.weekdays.includes(n) }), h('span', null, l)));
  const account = h('select', null, accounts.map((a) => h('option', { value: a.id, selected: a.id === v.account_id }, `${a.name} <${a.email}>`)));
  const auto = h('input', { type: 'checkbox', checked: v.auto_confirm });
  const enabled = h('input', { type: 'checkbox', checked: v.enabled });
  const opt = (vals, cur, label) => h('select', null, vals.map((x) => h('option', { value: x, selected: x === cur }, label(x))));
  const buffer = opt([0, 5, 10, 15, 30, 45, 60], v.buffer_min ?? 15, (m) => m === 0 ? 'keiner' : `${m} Minuten`);
  const notice = opt([0, 1, 2, 4, 12, 24, 48, 72, 168], v.notice_hours ?? 1, (n) => n === 0 ? 'keiner' : n === 1 ? '1 Stunde' : n < 24 ? `${n} Stunden` : n === 24 ? '1 Tag' : n === 168 ? '1 Woche' : `${n / 24} Tage`);
  const perDay = opt([0, 1, 2, 3, 4, 5, 6, 8, 10], v.max_per_day ?? 0, (n) => n === 0 ? 'unbegrenzt' : n === 1 ? '1 Termin' : `${n} Termine`);
  const lang = h('select', null, [['auto', 'nach Browser des Gastes'], ['de', 'Deutsch'], ['en', 'Englisch']].map(([k, l]) => h('option', { value: k, selected: k === (v.lang || 'auto') }, l)));
  const save = async (path) => {
    try {
      const r = await post(path, {
        title: title.value.trim(), description: desc.value, location: location.value.trim(), duration_min: +duration.value, days_ahead: +days.value,
        day_start: +from.value, day_end: +to.value, weekdays: wd.map((x) => x.querySelector('input')).filter((x) => x.checked).map((x) => x.value).join(''),
        account_id: +account.value, auto_confirm: auto.checked, enabled: enabled.checked,
        buffer_min: +buffer.value, notice_hours: +notice.value, max_per_day: +perDay.value, lang: lang.value,
      });
      toast('Buchungsseite gespeichert.', 'success');
      onSaved(r);
      return true;
    } catch (e) { errorToast(e); return false; }
  };
  const extra = p ? [
    { label: 'Löschen', danger: true, onclick: async () => {
      if (!(await confirmDialog('Buchungsseite löschen?', 'Der Link funktioniert danach nicht mehr. Bereits gebuchte Termine bleiben im Kalender.', { okLabel: 'Löschen', danger: true }))) return false;
      try { onSaved(await post(`/api/booking/pages/${p.id}/delete`)); toast('Buchungsseite gelöscht.', 'success'); return true; } catch (e) { errorToast(e); return false; }
    } },
    { label: 'Neuer Link', onclick: async () => {
      if (!(await confirmDialog('Neuen Link erzeugen?', 'Der bisherige Link funktioniert danach nicht mehr.', { okLabel: 'Neuer Link' }))) return false;
      try { onSaved(await post(`/api/booking/pages/${p.id}/renew`)); toast('Neuer Link erzeugt.', 'success'); return true; } catch (e) { errorToast(e); return false; }
    } },
  ] : [];
  modal(p ? 'Buchungsseite bearbeiten' : 'Neue Buchungsseite', h('div', { class: 'booking-editor' },
    field('Titel', title, 'Steht oben auf der Seite und im Termin, z. B. „Erstgespräch“.'),
    field('Beschreibung', desc, 'Freiwillig – erscheint unter dem Titel.'),
    field('Ort', location),
    h('div', { class: 'row-fields' }, field('Dauer', duration), field('Buchbar für', days)),
    h('div', { class: 'row-fields' }, field('Ab', from), field('Bis', to)),
    h('div', { class: 'field' }, h('span', { class: 'field-label' }, 'Wochentage'), h('div', { class: 'weekday-checks' }, wd)),
    h('div', { class: 'row-fields' }, field('Puffer zwischen Terminen', buffer), field('Mindestvorlauf', notice)),
    h('div', { class: 'row-fields' }, field('Höchstens pro Tag', perDay), field('Sprache der Seite', lang)),
    accounts.length > 1 ? field('Einladung verschicken von', account) : account,
    check('Sofort bestätigen', auto, 'Die Einladung geht ohne Ihre Prüfung direkt an die buchende Person.'),
    check('Seite eingeschaltet', enabled)), {
    wide: true,
    actions: [...extra, { label: 'Abbrechen' }, { label: 'Speichern', primary: true, onclick: () => save(p ? `/api/booking/pages/${p.id}` : '/api/booking/pages') }],
  });
  if (accounts.length <= 1) account.hidden = true;
}
