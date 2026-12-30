// MultiMailClient – Serienmails: eine Nachricht mit Platzhaltern, einzeln und gedrosselt an viele Empfänger.
import { h, icon, api, post, mount, toast, errorToast, debounce, confirmDialog, formatListDate, t } from './lib.js';
import { state, toggleDrawer } from './app.js';

const st = { pane: null, timer: null };
const STATUS = { sending: 'Wird gesendet', paused: 'Angehalten', done: 'Fertig', cancelled: 'Abgebrochen' };

export function routeMailings(pane, sub) {
  st.pane = pane;
  clearInterval(st.timer);
  if (sub === 'new') return drawEditor();
  if (sub) return drawDetail(Number(sub));
  return drawList();
}

function head(title, ...extra) {
  return h('header', { class: 'pane-head cal-head' },
    h('button', { class: 'icon-btn only-narrow', title: 'Menü', onclick: () => toggleDrawer(true) }, icon('menu')),
    h('div', { class: 'pane-title' }, h('h1', null, title)), ...extra);
}

async function drawList() {
  const body = h('div', { class: 'mailing-page' }, h('div', { class: 'spinner' }));
  mount(st.pane, head('Serienmails', h('a', { class: 'btn btn-primary', href: '#/mailings/new' }, icon('plus', 16), h('span', { class: 'hide-narrow' }, 'Neue Serienmail'))), body);
  let items = [];
  try { items = (await api('/api/mailings')).items; } catch (e) { errorToast(e); }
  mount(body,
    h('p', { class: 'muted' }, 'Eine Nachricht an viele Empfänger – jede Mail geht einzeln raus, mit Platzhaltern wie {Vorname}. Damit Ihr Anbieter nicht blockiert, wird gleichmäßig über die Stunde verteilt gesendet.'),
    items.length ? h('ul', { class: 'mailing-list' }, items.map((m) => h('li', null,
      h('a', { href: '#/mailings/' + m.id },
        h('b', null, m.subject),
        h('span', { class: 'muted small' }, `${STATUS[m.status] || m.status} · ${m.sent} von ${m.total} gesendet`, m.failed ? h('span', { class: 'danger-text' }, ` · ${m.failed} fehlgeschlagen`) : null, ' · ', formatListDate(m.created_at)),
        progress(m))))) : h('p', { class: 'muted empty-note' }, 'Noch keine Serienmails.'));
}

function progress(m) {
  const pct = m.total ? Math.round(((m.sent + m.failed) / m.total) * 100) : 0;
  return h('div', { class: 'mailing-bar', role: 'progressbar', 'aria-valuenow': pct, 'aria-valuemin': 0, 'aria-valuemax': 100 }, h('span', { style: { width: pct + '%' } }));
}

/** Assistent: Absender, Empfänger, Text, Vorschau, Start */
function drawEditor() {
  const accounts = state.accounts.filter((a) => a.enabled);
  if (!accounts.length) { mount(st.pane, head('Neue Serienmail'), h('p', { class: 'muted' }, 'Bitte zuerst ein Mailkonto einrichten.')); return; }
  const from = h('select', { 'aria-label': 'Absender' }, accounts.flatMap((a) => [
    h('option', { value: `${a.id}|` }, `${a.display_name || a.name} <${a.email}>`),
    ...(a.aliases || []).map((al) => h('option', { value: `${a.id}|${al.email}` }, `${al.name || a.display_name || a.name} <${al.email}>`)),
  ]));
  const subject = h('input', { type: 'text', maxlength: 300, placeholder: 'z. B. Einladung zum Sommerfest' });
  const body = h('textarea', { rows: 12, class: 'mailing-body', placeholder: 'Hallo {Vorname|zusammen},\n\n…' });
  const perHour = h('input', { type: 'number', min: 10, max: 1000, step: 10, value: 100 });

  // Empfänger: aus dem Adressbuch und/oder als Liste
  const chosen = new Map();
  const count = h('span', { class: 'muted small' });
  const cardList = h('div', { class: 'mailing-cards' });
  const cardSearch = h('input', { type: 'search', placeholder: 'Kontakte filtern (Name, Firma, Adresse) …', 'aria-label': 'Kontakte filtern' });
  let shown = [];
  const drawCards = () => {
    mount(cardList, shown.length ? shown.map((c) => {
      const box = h('input', { type: 'checkbox', checked: chosen.has(c.id), onchange: () => { if (box.checked) chosen.set(c.id, c); else chosen.delete(c.id); updateCount(); } });
      return h('label', { class: 'check mailing-card' }, box, h('span', null, c.fn || c.email, c.org ? h('span', { class: 'muted' }, ' · ', c.org) : null, h('span', { class: 'muted small block' }, c.email)));
    }) : h('p', { class: 'muted small' }, 'Keine Kontakte mit E-Mail-Adresse gefunden.'));
  };
  const loadCards = async () => {
    try {
      const r = await api('/api/cards?limit=1000&q=' + encodeURIComponent(cardSearch.value.trim()));
      shown = (r.items || []).filter((c) => c.email);
      drawCards();
    } catch (e) { errorToast(e); }
  };
  cardSearch.addEventListener('input', debounce(loadCards, 250));
  const allShown = h('button', { class: 'link-btn small', onclick: () => { shown.forEach((c) => chosen.set(c.id, c)); drawCards(); updateCount(); } }, 'Alle angezeigten auswählen');
  const noneBtn = h('button', { class: 'link-btn small', onclick: () => { chosen.clear(); drawCards(); updateCount(); } }, 'Auswahl leeren');
  const listText = h('textarea', { rows: 6, class: 'mono', placeholder: 'E-Mail;Vorname;Nachname;Firma\nanna@example.org;Anna;Beispiel;Gartenbau GmbH\n\n– oder einfach eine Adresse je Zeile', oninput: () => updateCount() });
  const csvFile = h('input', { type: 'file', accept: '.csv,.txt,text/csv,text/plain', hidden: true, onchange: async (e) => {
    const f = e.target.files[0];
    if (!f) return;
    listText.value = await f.text();
    updateCount();
  } });
  const listLines = () => listText.value.split(/\r?\n/).filter((l) => l.includes('@')).length;
  const updateCount = () => { mount(count, `${chosen.size} aus dem Adressbuch, ${listLines()} aus der Liste`); };

  const payload = () => {
    const [accountId, fromEmail] = from.value.split('|');
    return { account_id: Number(accountId), from_email: fromEmail || null, subject: subject.value, body: body.value,
      cards: [...chosen.keys()], text: listText.value, per_hour: Number(perHour.value) || 100 };
  };
  const insert = (ph) => {
    const s = body.selectionStart ?? body.value.length;
    body.value = body.value.slice(0, s) + ph + body.value.slice(body.selectionEnd ?? s);
    body.focus();
    body.selectionStart = body.selectionEnd = s + ph.length;
  };
  const chips = h('div', { class: 'mailing-chips' }, h('span', { class: 'muted small' }, 'Einsetzen:'),
    ['{Vorname}', '{Nachname}', '{Name}', '{Firma}', '{E-Mail}', '{Vorname|zusammen}'].map((p) => h('button', { type: 'button', class: 'chip', onclick: () => insert(t(p)) }, p)));

  const previewBox = h('div', { class: 'mailing-preview' });
  const showPreview = async () => {
    try {
      const r = await post('/api/mailings/preview', payload());
      const notes = [];
      if (r.duplicates) notes.push(`${r.duplicates} doppelte Adresse(n) werden nur einmal angeschrieben.`);
      if (r.invalid.length) notes.push(`Ungültig und übersprungen: ${r.invalid.join(', ')}`);
      for (const [k, n] of Object.entries(r.missing || {})) notes.push(`Bei ${n} Empfänger(n) fehlt ein Wert für {${k}} – dort bleibt die Stelle leer. Tipp: {${k}|Ersatztext}.`);
      mount(previewBox,
        h('h3', null, `Vorschau – ${r.count} Empfänger`),
        notes.length ? h('ul', { class: 'mailing-notes' }, notes.map((n) => h('li', null, n))) : null,
        r.previews.map((p) => h('div', { class: 'mailing-sample' },
          h('div', { class: 'muted small' }, 'An: ', p.name ? `${p.name} <${p.to}>` : p.to),
          h('div', null, h('b', null, p.subject)),
          h('div', { class: 'mailing-sample-body', html: p.html }))));
      return r;
    } catch (e) { errorToast(e); return null; }
  };
  const start = async () => {
    const r = await showPreview();
    if (!r) return;
    if (!r.count) { toast('Keine gültigen Empfänger.', 'error'); return; }
    const hours = r.count / (Number(perHour.value) || 100);
    const dur = hours < 1 ? `etwa ${Math.max(1, Math.round(hours * 60))} Minuten` : `etwa ${Math.round(hours * 10) / 10} Stunden`;
    if (!(await confirmDialog(`An ${r.count} Empfänger senden?`, `Jede Mail geht einzeln raus – die Empfänger sehen einander nicht. Bei ${perHour.value} Mails pro Stunde dauert das ${dur}. Sie können jederzeit anhalten.`, { okLabel: 'Senden starten' }))) return;
    try {
      const res = await post('/api/mailings', payload());
      toast('Serienmail gestartet.', 'success');
      location.hash = '#/mailings/' + res.item.id;
    } catch (e) { errorToast(e); }
  };

  const field = (label, el, hint) => h('label', { class: 'field' }, h('span', null, label), el, hint ? h('small', { class: 'hint' }, hint) : null);
  mount(st.pane, head('Neue Serienmail', h('a', { class: 'btn', href: '#/mailings' }, 'Abbrechen')),
    h('div', { class: 'mailing-page mailing-editor' },
      h('section', { class: 'card' }, h('h2', null, '1. Empfänger'),
        h('div', { class: 'att-search search' }, icon('search', 16), cardSearch),
        h('div', { class: 'mailing-card-tools' }, allShown, noneBtn), cardList,
        h('details', { class: 'mailing-paste' }, h('summary', null, 'Liste einfügen oder CSV-Datei laden'),
          h('p', { class: 'muted small' }, 'Erste Zeile mit Spaltennamen (z. B. E-Mail;Vorname;Firma) – jede Spalte wird zum Platzhalter. Ohne Spaltennamen: eine Adresse je Zeile.'),
          listText, h('label', { class: 'btn btn-small' }, icon('upload', 14), 'CSV-Datei laden', csvFile)),
        count),
      h('section', { class: 'card' }, h('h2', null, '2. Nachricht'),
        field('Absender', from),
        field('Betreff', subject, 'Platzhalter gehen auch hier, z. B. „Ihr Angebot, {Firma}“.'),
        h('div', { class: 'field' }, h('span', null, 'Text'), chips, body, h('small', { class: 'hint' }, '{Vorname|zusammen} setzt „zusammen“ ein, wenn kein Vorname bekannt ist. Ihre Signatur wird angefügt.'))),
      h('section', { class: 'card' }, h('h2', null, '3. Versand'),
        field('Höchstens Mails pro Stunde', perHour, 'Viele Anbieter begrenzen den Versand (oft 100–500 pro Stunde). Im Zweifel niedrig lassen.'),
        h('div', { class: 'row-actions' },
          h('button', { class: 'btn', onclick: showPreview }, icon('eye', 16), 'Vorschau'),
          h('button', { class: 'btn btn-primary', onclick: start }, icon('send', 16), 'Senden starten')),
        previewBox)));
  loadCards();
  updateCount();
}

async function drawDetail(id) {
  const body = h('div', { class: 'mailing-page' }, h('div', { class: 'spinner' }));
  mount(st.pane, head('Serienmail', h('a', { class: 'btn', href: '#/mailings' }, 'Alle Serienmails')), body);
  let m;
  const render = () => {
    const actions = [];
    if (m.status === 'sending') actions.push(h('button', { class: 'btn', onclick: () => act('pause') }, 'Anhalten'));
    if (m.status === 'paused') actions.push(h('button', { class: 'btn btn-primary', onclick: () => act('resume') }, 'Fortsetzen'));
    if (m.status === 'sending' || m.status === 'paused') actions.push(h('button', { class: 'btn btn-danger-outline', onclick: async () => {
      if (await confirmDialog('Serienmail abbrechen?', 'Bereits gesendete Mails bleiben gesendet, die übrigen gehen nicht mehr raus.', { okLabel: 'Serienmail abbrechen', danger: true })) act('cancel');
    } }, 'Abbrechen'));
    mount(body,
      h('section', { class: 'card' },
        h('h2', null, m.subject),
        h('p', null, h('b', null, STATUS[m.status] || m.status), ` · ${m.sent} von ${m.total} gesendet`, m.failed ? h('span', { class: 'danger-text' }, ` · ${m.failed} fehlgeschlagen`) : null, ` · höchstens ${m.per_hour} pro Stunde`),
        progress(m),
        m.last_error && m.status !== 'done' ? h('p', { class: 'alert alert-error' }, m.last_error) : null,
        m.status === 'sending' ? h('p', { class: 'muted small' }, 'Der Versand läuft auch weiter, wenn Sie diese Seite schließen (über den Cronjob) – bei geöffneter Seite geht es zügiger.') : null,
        actions.length ? h('div', { class: 'row-actions' }, actions) : null),
      h('section', { class: 'card' }, h('h3', null, 'Empfänger'),
        h('table', { class: 'table mailing-rcpts' }, h('tbody', null, (m.recipients || []).map((r) => h('tr', null,
          h('td', null, r.name ? `${r.name} <${r.email}>` : r.email),
          h('td', { class: 'nowrap' }, { pending: 'wartet', sending: 'wird gesendet', sent: 'gesendet', failed: 'fehlgeschlagen' }[r.status] || r.status),
          h('td', { class: 'muted small' }, r.error || (r.sent_at ? formatListDate(r.sent_at) : ''))))))));
  };
  const act = async (action) => {
    try { m = { ...m, ...(await post(`/api/mailings/${id}/${action}`)).item }; render(); loop(); } catch (e) { errorToast(e); }
  };
  const refresh = async () => {
    try { m = (await api('/api/mailings/' + id)).item; render(); } catch (e) { errorToast(e); clearInterval(st.timer); }
  };
  const loop = () => {
    clearInterval(st.timer);
    if (m.status !== 'sending') return;
    st.timer = setInterval(async () => {
      if (!st.pane.isConnected || !location.hash.startsWith('#/mailings/' + id)) { clearInterval(st.timer); return; }
      try { await post(`/api/mailings/${id}/tick`); } catch { /* nächster Versuch */ }
      await refresh();
      if (m.status !== 'sending') clearInterval(st.timer);
    }, 10000);
  };
  await refresh();
  if (m) {
    if (m.status === 'sending') { try { await post(`/api/mailings/${id}/tick`); await refresh(); } catch { /* egal */ } }
    loop();
  }
}
