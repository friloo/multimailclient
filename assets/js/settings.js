// MultiMailClient – Einstellungen: Rahmen mit Reitern, Konten, Allgemein, KI-Schnittstelle, Geräte, Textbausteine, Schlagworte.
// Weitere Bereiche liegen in settings-*.js und werden erst beim Öffnen geladen.
import { signatureEditor } from './sigeditor.js';
import { field, check, card } from './settings-common.js';
import { h, icon, api, post, mount, toast, errorToast, BASE, confirmDialog, copyText, modal, formatFullDate, formatSize, LOCALE, t } from './lib.js';
import { offlineSupported, offlineEnabled, setOffline, offlineUsage } from './offline.js';
import { registerQuillFormats, resetComposeCaches, labelQuill } from './compose.js';
import { state, applyCounts, applyTheme, toggleDrawer, route, accountById } from './app.js';
import { notifyState, setNotify, pushSupported, pushSubscription, enablePush, disablePush, deviceLabel, needsHomeScreen, pushDiagnosis } from './notify.js';

const TABS = [
  ['accounts', 'Konten', 'mail'],
  ['general', 'Allgemein', 'settings'],
  ['rules', 'Regeln', 'filter'],
  ['devices', 'Geräte & Abgleich', 'refresh'],
  ['booking', 'Terminbuchung', 'calendar'],
  ['snippets', 'Textbausteine', 'snippet'],
  ['tags', 'Schlagworte & Suchen', 'tag'],
  ['ai', 'KI-Schnittstelle', 'bot'],
  ['security', 'Sicherheit', 'shield'],
  ['update', 'Aktualisierung', 'cloud'],
  ['unsubscribes', 'Abmeldungen', 'unsubscribe'],
  ['backup', 'Sicherung', 'download'],
  ['health', 'Systemzustand', 'activity'],
  ['audit', 'Protokoll', 'list'],
];

export function renderSettings(pane, tab, sub) {
  // Das Adressbuch ist jetzt eine eigene Seite
  if (tab === 'contacts') { location.replace('#/contacts/suggestions'); return; }
  const content = h('div', { class: 'settings-content' });
  const tabs = TABS.filter(([id]) => !['update', 'audit', 'backup', 'health'].includes(id) || state.user.is_admin);
  // Auf dem Handy: Bereich per Auswahlliste statt einer langen, seitlich scrollenden Reiterleiste
  const picker = h('label', { class: 'settings-picker' }, icon((tabs.find(([id]) => id === tab) || tabs[0])[2], 18),
    h('select', { 'aria-label': 'Bereich', onchange: (e) => { location.hash = '#/settings/' + e.target.value; } },
      tabs.map(([id, label]) => h('option', { value: id, selected: id === tab }, label))));
  // Tabellen auf schmalen Bildschirmen als Karten: Spaltenname vor jeden Wert schreiben
  new MutationObserver(() => {
    for (const tbl of content.querySelectorAll('table.table:not([data-labelled])')) {
      tbl.dataset.labelled = '1';
      const heads = [...tbl.querySelectorAll('thead th')].map((th) => th.textContent.trim());
      if (!heads.length) continue;
      for (const tr of tbl.querySelectorAll('tbody tr')) [...tr.children].forEach((td, i) => { if (heads[i]) td.dataset.label = heads[i]; });
    }
  }).observe(content, { childList: true, subtree: true });
  mount(pane,
    h('header', { class: 'pane-head' },
      h('button', { class: 'icon-btn only-narrow', title: 'Menü', onclick: () => toggleDrawer(true) }, icon('menu')),
      h('div', { class: 'pane-title' }, h('h1', null, 'Einstellungen'))),
    h('div', { class: 'settings' },
      picker,
      h('nav', { class: 'settings-tabs' }, tabs.map(([id, label, ic]) =>
        h('a', { href: '#/settings/' + id, class: 'tab' + (id === tab ? ' active' : '') }, icon(ic, 16), label))),
      content));
  // Seltener genutzte Bereiche werden erst beim Öffnen geladen
  const lazy = {
    rules: () => import('./settings-rules.js').then((m) => m.rulesTab),
    security: () => import('./settings-security.js').then((m) => m.securityTab),
    update: () => import('./settings-update.js').then((m) => m.updateTab),
    booking: () => import('./settings-booking.js').then((m) => m.bookingTab),
    unsubscribes: () => import('./settings-admin.js').then((m) => m.unsubscribesTab),
    audit: () => import('./settings-admin.js').then((m) => m.auditTab),
    health: () => import('./settings-admin.js').then((m) => m.healthTab),
    backup: () => import('./settings-admin.js').then((m) => m.backupTab),
  };
  const local = { accounts: accountsTab, general: generalTab, ai: aiTab, devices: devicesTab, snippets: snippetsTab, tags: tagsTab };
  const get = lazy[tab] ? lazy[tab]() : Promise.resolve(local[tab] || accountsTab);
  get.then((fn) => fn(content, sub)).catch(errorToast);
}


// ---------------------------------------------------------------- Konten
const PRESETS = {
  '': ['Eigene Angaben', null],
  gmx: ['GMX', ['imap.gmx.net', 993, 'ssl', 'mail.gmx.net', 465, 'ssl'], ['gmx.de', 'gmx.net', 'gmx.at', 'gmx.ch']],
  webde: ['WEB.DE', ['imap.web.de', 993, 'ssl', 'smtp.web.de', 587, 'starttls'], ['web.de']],
  tonline: ['Telekom (t-online.de)', ['secureimap.t-online.de', 993, 'ssl', 'securesmtp.t-online.de', 465, 'ssl'], ['t-online.de', 'magenta.de']],
  gmail: ['Gmail (App-Passwort nötig)', ['imap.gmail.com', 993, 'ssl', 'smtp.gmail.com', 465, 'ssl'], ['gmail.com', 'googlemail.com']],
  icloud: ['iCloud (App-Passwort nötig)', ['imap.mail.me.com', 993, 'ssl', 'smtp.mail.me.com', 587, 'starttls'], ['icloud.com', 'me.com', 'mac.com']],
  posteo: ['Posteo', ['posteo.de', 993, 'ssl', 'posteo.de', 465, 'ssl'], ['posteo.de', 'posteo.net']],
  mailboxorg: ['mailbox.org', ['imap.mailbox.org', 993, 'ssl', 'smtp.mailbox.org', 465, 'ssl'], ['mailbox.org']],
  ionos: ['IONOS', ['imap.ionos.de', 993, 'ssl', 'smtp.ionos.de', 465, 'ssl'], ['online.de']],
  strato: ['STRATO', ['imap.strato.de', 993, 'ssl', 'smtp.strato.de', 465, 'ssl'], []],
  freenet: ['freenet', ['mx.freenet.de', 993, 'ssl', 'mx.freenet.de', 587, 'starttls'], ['freenet.de']],
  yahoo: ['Yahoo (App-Passwort nötig)', ['imap.mail.yahoo.com', 993, 'ssl', 'smtp.mail.yahoo.com', 465, 'ssl'], ['yahoo.com', 'yahoo.de']],
};

async function accountsTab(el, sub) {
  const accounts = state.accounts;
  if (sub === 'new' || (sub && accounts.find((a) => a.id === Number(sub)))) {
    return accountForm(el, sub === 'new' ? null : accounts.find((a) => a.id === Number(sub)));
  }
  let dragId = null;
  mount(el,
    card('Mailkonten',
      h('p', { class: 'muted' }, 'Jedes Konto erscheint als eigener Bereich mit seinen Ordnern. „Alle Posteingänge“ fasst die Posteingänge aller Konten zusammen. Reihenfolge per Ziehen ändern.'),
      accounts.length ? h('div', { class: 'acc-list' }, accounts.map((a) => h('div', {
        class: 'acc-row', draggable: 'true', 'data-id': a.id,
        ondragstart: () => { dragId = a.id; },
        ondragover: (e) => e.preventDefault(),
        ondrop: async (e) => {
          e.preventDefault();
          if (!dragId || dragId === a.id) return;
          const ids = accounts.map((x) => x.id).filter((id) => id !== dragId);
          ids.splice(ids.indexOf(a.id), 0, dragId);
          try { applyCounts(await post('/api/accounts/order', { ids })); accountsTab(el); } catch (err) { errorToast(err); }
        },
      },
      h('span', { class: 'acc-dot big', style: { background: a.color } }),
      h('div', { class: 'grow' }, h('strong', null, a.name), h('div', { class: 'muted small' }, a.email + (a.enabled ? '' : ' · deaktiviert')),
        a.last_error ? h('div', { class: 'error-text small' }, icon('alert', 14), ' ', a.last_error) : h('div', { class: 'muted small' }, a.last_sync_at ? 'Zuletzt abgerufen: ' + formatFullDate(a.last_sync_at.replace(' ', 'T') + 'Z') : 'Noch nicht abgerufen'),
        quotaBar(a)),
      h('a', { class: 'btn btn-small', href: '#/settings/accounts/' + a.id }, 'Bearbeiten')))) : h('p', null, 'Noch keine Konten eingerichtet.'),
      h('a', { class: 'btn btn-primary', href: '#/settings/accounts/new' }, icon('plus', 16), 'Konto hinzufügen')),
    accounts.length > 1 ? moveCard() : null);
}

// ---------------------------------------------------------------- Postfach-Umzug
const MOVE_STATUS = { pending: ['wartet auf den nächsten Lauf', 'muted'], running: ['läuft', 'warn'], done: ['fertig', 'ok'], failed: ['abgebrochen (Fehler)', 'danger'], cancelled: ['angehalten', 'muted'] };

function moveCard() {
  const box = h('div');
  let timer = null;
  const fmtBytes = (n) => (n > 1e9 ? (n / 1e9).toFixed(1) + ' GB' : n > 1e6 ? (n / 1e6).toFixed(1) + ' MB' : Math.round(n / 1e3) + ' KB');
  const load = async () => {
    clearTimeout(timer);
    if (!box.isConnected && timer !== null) return;
    let r;
    try { r = await api('/api/mailbox-moves'); } catch (e) { mount(box, h('p', { class: 'error-text' }, e.message)); return; }
    draw(r.items);
    if (r.items.some((m) => m.status === 'running' || m.status === 'pending')) timer = setTimeout(load, 5000);
  };
  const act = async (m, action) => {
    try { await post(`/api/mailbox-moves/${m.id}/${action}`); load(); } catch (e) { errorToast(e); }
  };
  const draw = (items) => {
    const opts = (sel) => state.accounts.map((a) => h('option', { value: a.id, selected: a.id === sel }, `${a.name} – ${a.email}`));
    const src = h('select', null, opts(state.accounts[0]?.id));
    const dst = h('select', null, opts(state.accounts[1]?.id));
    const start = h('button', { class: 'btn', onclick: async () => {
      if (src.value === dst.value) { toast('Quelle und Ziel müssen verschiedene Konten sein.', 'error'); return; }
      const a = accountById(Number(src.value)); const b = accountById(Number(dst.value));
      if (!(await confirmDialog('Umzug starten?', `Alle Ordner und Nachrichten von ${a.email} werden nach ${b.email} kopiert. Das alte Postfach bleibt unverändert. Der Umzug läuft im Hintergrund über den Cronjob und kann bei großen Postfächern Stunden dauern.`, { okLabel: 'Umzug starten' }))) return;
      try { await post('/api/mailbox-moves', { source: Number(src.value), target: Number(dst.value) }); toast('Umzug gestartet.', 'success'); load(); } catch (e) { errorToast(e); }
    } }, 'Umzug starten');
    mount(box,
      h('p', { class: 'muted' }, 'Kopiert ein altes Postfach vollständig in ein neues – mit Ordnern, Gelesen-Status, Markierungen und ursprünglichem Datum. Das alte Postfach wird nur gelesen. Ein unterbrochener Umzug setzt dort fort, wo er aufgehört hat.'),
      h('div', { class: 'move-form' },
        field('Von (altes Postfach)', src), field('Nach (neues Postfach)', dst), h('div', { class: 'move-start' }, start)),
      items.length ? h('div', { class: 'move-list' }, items.map((m) => {
        const [label, cls] = MOVE_STATUS[m.status] || [m.status, 'muted'];
        const done = m.copied + m.skipped + m.failed;
        const pct = m.total ? Math.min(100, Math.round((done / m.total) * 100)) : (m.status === 'done' ? 100 : 0);
        return h('div', { class: 'move-row' },
          h('div', { class: 'move-head' },
            h('strong', null, `${m.source.email} → ${m.target.email}`),
            h('span', { class: 'pill ' + cls }, label)),
          h('div', { class: 'quota-track' }, h('div', { class: 'quota-fill', style: { width: pct + '%' } })),
          h('div', { class: 'muted small' },
            `${m.copied} kopiert` + (m.total ? ` von ${m.total}` : '') + ` · ${fmtBytes(m.bytes)}`
            + (m.skipped ? ` · ${m.skipped} übersprungen (gelöscht markiert oder über 40 MB)` : '')
            + (m.failed ? ` · ${m.failed} fehlgeschlagen` : '')
            + (m.current_folder && m.status === 'running' ? ` · gerade: ${m.current_folder}` : '')
            + (m.finished_at ? ' · beendet ' + formatFullDate(m.finished_at.replace(' ', 'T') + 'Z') : '')),
          m.last_error ? h('div', { class: 'error-text small' }, icon('alert', 14), ' ', m.last_error) : null,
          m.folders.length ? h('details', { class: 'move-folders' }, h('summary', null, `${m.folders.length} Ordner`),
            h('ul', null, m.folders.map((f) => h('li', { class: f.error ? 'error-text' : '' }, `${f.source} → ${f.target}: ${f.copied}${f.total ? ' / ' + f.total : ''}`, f.error ? ' – übersprungen: ' + f.error : (f.done ? ' ✓' : ''))))) : null,
          h('div', { class: 'btn-row' },
            ['pending', 'running'].includes(m.status) ? h('button', { class: 'btn btn-small', onclick: () => act(m, 'cancel') }, 'Anhalten') : null,
            ['failed', 'cancelled'].includes(m.status) ? h('button', { class: 'btn btn-small', onclick: () => act(m, 'resume') }, 'Fortsetzen') : null,
            !['pending', 'running'].includes(m.status) ? h('button', { class: 'btn btn-small btn-ghost', onclick: () => act(m, 'remove') }, 'Aus der Liste entfernen') : null));
      })) : null);
  };
  timer = null;
  load();
  return card('Postfach-Umzug', box);
}

async function accountForm(el, a) {
  const isNew = !a;
  const v = a || { name: '', email: '', display_name: '', color: ['#2563eb', '#16a34a', '#db2777', '#ea580c', '#7c3aed', '#0891b2'][state.accounts.length % 6],
    imap_host: '', imap_port: 993, imap_security: 'ssl', imap_user: '', smtp_host: '', smtp_port: 465, smtp_security: 'ssl', smtp_user: '',
    verify_cert: true, save_sent: true, signature_html: '', enabled: true };
  const inp = (name, attrs = {}) => h('input', { name, value: v[name] ?? '', ...attrs });
  const sec = (name) => h('select', { name }, [['ssl', 'SSL/TLS'], ['starttls', 'STARTTLS'], ['none', 'Keine (unsicher)']].map(([val, l]) => h('option', { value: val, selected: v[name] === val }, l)));
  const f = {
    name: inp('name', { placeholder: 'z. B. Privat' }),
    email: inp('email', { type: 'email', required: true, placeholder: 'name@example.de' }),
    display_name: inp('display_name', { placeholder: 'Max Mustermann' }),
    color: inp('color', { type: 'color' }),
    imap_host: inp('imap_host', { placeholder: 'imap.example.de' }),
    imap_port: inp('imap_port', { type: 'number' }),
    imap_security: sec('imap_security'),
    imap_user: inp('imap_user', { placeholder: 'meist die E-Mail-Adresse', autocomplete: 'off' }),
    imap_pass: h('input', { name: 'imap_pass', type: 'password', autocomplete: 'new-password', placeholder: isNew ? '' : 'unverändert lassen' }),
    smtp_host: inp('smtp_host', { placeholder: 'smtp.example.de' }),
    smtp_port: inp('smtp_port', { type: 'number' }),
    smtp_security: sec('smtp_security'),
    smtp_user: inp('smtp_user', { placeholder: 'wie IMAP', autocomplete: 'off' }),
    smtp_pass: h('input', { name: 'smtp_pass', type: 'password', autocomplete: 'new-password', placeholder: isNew ? 'wie IMAP' : 'unverändert lassen' }),
    verify_cert: h('input', { type: 'checkbox', checked: !!v.verify_cert }),
    save_sent: h('input', { type: 'checkbox', checked: !!v.save_sent }),
    enabled: h('input', { type: 'checkbox', checked: !!v.enabled }),
  };
  const preset = h('select', null, Object.entries(PRESETS).map(([k, [label]]) => h('option', { value: k }, label)));
  const applyPreset = (key) => {
    const p = PRESETS[key]?.[1];
    if (!p) return;
    [f.imap_host.value, f.imap_port.value, f.imap_security.value, f.smtp_host.value, f.smtp_port.value, f.smtp_security.value] = p;
  };
  preset.addEventListener('change', () => { applyPreset(preset.value); mount(found); });
  // Automatisch ermitteln: Autoconfig des Anbieters, Thunderbird-Verzeichnis, DNS, Verbindungsprobe
  const found = h('div', { class: 'discover-result small' });
  let autoFilled = false;
  let discoverRun = 0;
  const discover = async (manual = false) => {
    const email = f.email.value.trim();
    if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) { if (manual) { toast('Bitte zuerst die E-Mail-Adresse eingeben.', 'error'); f.email.focus(); } return; }
    const run = ++discoverRun;
    mount(found, h('span', { class: 'spinner tiny' }), ' ', h('span', null, 'Serverdaten werden gesucht …'));
    try {
      const r = await post('/api/accounts/discover', { email });
      if (run !== discoverRun) return;
      if (!r.found) {
        mount(found, h('span', { class: 'muted' }, icon('alert', 14), ' ', 'Keine Serverdaten gefunden. Bitte die Angaben Ihres Anbieters eintragen.'));
        return;
      }
      if (!manual && f.imap_host.value && !autoFilled) return; // inzwischen von Hand ausgefüllt
      preset.value = '';
      [f.imap_host.value, f.imap_port.value, f.imap_security.value] = [r.imap.host, r.imap.port, r.imap.security];
      [f.smtp_host.value, f.smtp_port.value, f.smtp_security.value] = [r.smtp.host, r.smtp.port, r.smtp.security];
      if (r.username && !f.imap_user.value) f.imap_user.value = r.username;
      autoFilled = true;
      mount(found, h('span', { class: 'ok-text' }, icon('check', 14), ' ', h('span', null, r.imap.host === r.smtp.host ? `Serverdaten gefunden (${r.source}): ${r.imap.host}.` : `Serverdaten gefunden (${r.source}): ${r.imap.host} und ${r.smtp.host}.`)));
    } catch (e) {
      if (run === discoverRun) mount(found, h('span', { class: 'error-text' }, e.message));
    }
  };
  const discoverBtn = h('button', { type: 'button', class: 'btn btn-small', title: 'Fragt den Anbieter der Domain und das Thunderbird-Verzeichnis. Übermittelt wird nur die Domain.', onclick: () => discover(true) }, icon('search', 15), 'Automatisch ermitteln');
  f.email.addEventListener('change', () => {
    const domain = f.email.value.split('@')[1]?.toLowerCase();
    if (!domain) return;
    f.name.placeholder = f.email.value;
    if (!isNew || (f.imap_host.value && !autoFilled)) return;
    const hit = Object.entries(PRESETS).find(([, p]) => (p[2] || []).includes(domain));
    if (hit) { preset.value = hit[0]; applyPreset(hit[0]); autoFilled = true; mount(found); }
    else discover();
  });
  for (const k of ['imap_host', 'imap_port', 'smtp_host', 'smtp_port']) f[k].addEventListener('input', () => { autoFilled = false; });

  const aliases = h('textarea', { rows: 3, spellcheck: 'false', placeholder: 'Rechnungen <rechnung@beispiel.de>\ninfo@beispiel.de' },
    (v.aliases || []).map((x) => (x.name ? `${x.name} <${x.email}>` : x.email)).join('\n'));
  let sigData = { items: [], sig_new_id: null, sig_reply_id: null };
  if (a) {
    try { sigData = await api(`/api/accounts/${a.id}/signatures`); } catch (e) { errorToast(e); }
  }
  const sigs = signatureManager(sigData);
  const result = h('div', { class: 'test-result' });

  const collect = () => {
    const d = {};
    for (const [k, input] of Object.entries(f)) d[k] = input.type === 'checkbox' ? input.checked : input.value;
    d.aliases = aliases.value;
    Object.assign(d, sigs.collect());
    if (a) d.id = a.id;
    return d;
  };
  const test = async (btn) => {
    btn.disabled = true;
    mount(result, h('div', { class: 'spinner tiny' }), ' Verbindung wird geprüft …');
    try {
      const r = await post('/api/accounts/test', collect());
      mount(result,
        h('div', { class: r.imap?.startsWith('Fehler') ? 'error-text' : 'ok-text' }, h('strong', null, 'IMAP: '), r.imap),
        h('div', { class: r.smtp?.startsWith('Fehler') ? 'error-text' : 'ok-text' }, h('strong', null, 'SMTP: '), r.smtp));
    } catch (e) { mount(result, h('div', { class: 'error-text' }, e.message)); }
    btn.disabled = false;
  };
  const save = async (btn) => {
    btn.disabled = true;
    try {
      const d = collect();
      const r = isNew ? await post('/api/accounts', d) : await post('/api/accounts/' + a.id, d);
      applyCounts(r);
      resetComposeCaches();
      toast(isNew ? 'Konto angelegt – Nachrichten werden abgerufen.' : 'Gespeichert.', 'success');
      if (isNew) {
        import('./app.js').then((m) => m.syncNow({ account_id: r.id, quiet: true }));
        location.hash = '#/settings/accounts';
      }
    } catch (e) { errorToast(e); }
    btn.disabled = false;
  };
  const del = async () => {
    if (!(await confirmDialog('Konto entfernen?', `„${a.name}“ wird aus MultiMailClient entfernt. Die Nachrichten auf dem Mailserver bleiben erhalten.`, { okLabel: 'Entfernen', danger: true }))) return;
    try { applyCounts(await post(`/api/accounts/${a.id}/delete`)); toast('Konto entfernt.', 'success'); location.hash = '#/settings/accounts'; } catch (e) { errorToast(e); }
  };

  mount(el,
    h('a', { class: 'link-btn', href: '#/settings/accounts' }, icon('back', 16), ' Alle Konten'),
    card(isNew ? 'Konto hinzufügen' : 'Konto bearbeiten',
      h('div', { class: 'grid2' },
        field('E-Mail-Adresse', f.email),
        field('Bezeichnung', f.name),
        field('Absendername', f.display_name, 'So erscheinen Sie bei den Empfängern.'),
        field('Farbe', f.color)),
      isNew ? h('div', { class: 'field' },
        h('span', { class: 'field-label' }, 'Anbieter'),
        h('div', { class: 'row-inline' }, preset, discoverBtn),
        found,
        h('small', { class: 'hint' }, 'Bekannte Anbieter füllen die Serverdaten sofort aus. Bei eigener Domain sucht das Programm die Daten nach Eingabe der Adresse selbst – klappt das nicht, die Angaben des Hosters verwenden.')) : null,
      h('h3', null, 'Posteingang (IMAP)'),
      h('div', { class: 'grid3' }, field('Server', f.imap_host), field('Port', f.imap_port), field('Verschlüsselung', f.imap_security)),
      h('div', { class: 'grid2' }, field('Benutzer', f.imap_user), field('Passwort', f.imap_pass)),
      h('h3', null, 'Postausgang (SMTP)'),
      h('div', { class: 'grid3' }, field('Server', f.smtp_host), field('Port', f.smtp_port), field('Verschlüsselung', f.smtp_security)),
      h('div', { class: 'grid2' }, field('Benutzer', f.smtp_user), field('Passwort', f.smtp_pass)),
      h('h3', null, 'Optionen'),
      check('Zertifikat des Servers prüfen', f.verify_cert, 'Nur bei selbst signierten Zertifikaten abschalten.'),
      check('Gesendete Nachrichten im Ordner „Gesendet“ ablegen', f.save_sent, 'Bei Gmail abschalten – Gmail legt sie selbst ab.'),
      check('Konto aktiv', f.enabled),
      h('h3', null, 'Weitere Absenderadressen'),
      field('Aliase (eine Adresse pro Zeile)', aliases, 'Adressen, die über dasselbe Postfach laufen – z. B. info@ oder rechnung@. Beim Schreiben wählbar; Antworten gehen automatisch von der Adresse aus, an die die Nachricht ging. Der Mailserver muss das Senden mit diesen Adressen erlauben.'),
      h('h3', null, 'Signaturen'),
      h('p', { class: 'muted small' }, 'Mehrere Signaturen möglich – z. B. ausführlich für neue Nachrichten, kurz für Antworten. Beim Schreiben lässt sich jede auswählen. Ein hochgeladenes Logo wird in die Mail eingebettet – Empfänger sehen es ohne „Bilder nachladen“.'),
      sigs.el,
      result,
      h('div', { class: 'actions' },
        h('button', { class: 'btn', onclick: (e) => test(e.currentTarget) }, 'Verbindung testen'),
        h('button', { class: 'btn btn-primary', onclick: (e) => save(e.currentTarget) }, isNew ? 'Konto anlegen' : 'Speichern'),
        h('div', { class: 'spacer' }),
        !isNew ? h('button', { class: 'btn btn-danger-outline', onclick: del }, 'Konto entfernen') : null)),
    ...(isNew ? [] : (() => { const both = replyConflict(); return [autoReplyCard(a, both), vacationCard(a, both)]; })()),
    !isNew ? folderSettings(a) : null);
}

// ---------------------------------------------------------------- Signaturen eines Kontos
function signatureManager({ items, sig_new_id: newId, sig_reply_id: replyId }) {
  let seq = 0;
  const entries = [];
  const tabs = h('div', { class: 'sig-tabs', role: 'tablist' });
  const body = h('div', { class: 'sig-body' });
  const newSel = h('select');
  const replySel = h('select');
  let active = null;
  let wantNew = newId != null ? 'id' + newId : null;
  let wantReply = replyId != null ? 'id' + replyId : null;

  const add = (s) => {
    const key = s.id ? 'id' + s.id : 'n' + (++seq);
    const name = h('input', { type: 'text', value: s.name || '', placeholder: 'Name, z. B. Ausführlich', maxlength: 100 });
    const delim = h('input', { type: 'checkbox', checked: s.delimiter !== false });
    const editor = signatureEditor(s.html || '', s.builder || null);
    const e = { key, id: s.id || null, name, delim, editor };
    e.panel = h('div', { class: 'sig-panel', hidden: true },
      h('div', { class: 'sig-panel-head' },
        h('label', { class: 'field grow' }, h('span', { class: 'field-label' }, 'Name der Signatur'), name),
        h('button', { type: 'button', class: 'btn btn-small btn-danger-outline', onclick: () => remove(e) }, icon('trash', 15), 'Löschen')),
      check('Trennzeile „-- “ über der Signatur', delim, 'Üblich in E-Mails. Abschalten, wenn die Signatur mit einem Gruß beginnt (z. B. „Mit freundlichen Grüßen“).'),
      editor.el);
    name.addEventListener('input', () => { drawTabs(); drawSelects(); });
    entries.push(e);
    body.append(e.panel);
    return e;
  };
  const remove = async (e) => {
    if (!(await confirmDialog('Signatur löschen?', `„${e.name.value || 'Ohne Namen'}“ wird beim Speichern entfernt.`, { okLabel: 'Löschen', danger: true }))) return;
    entries.splice(entries.indexOf(e), 1);
    e.panel.remove();
    if (wantNew === e.key) wantNew = null;
    if (wantReply === e.key) wantReply = null;
    show(entries[0] || null);
  };
  const label = (e, i) => e.name.value.trim() || t('Signatur ' + (i + 1));
  const drawTabs = () => {
    mount(tabs, entries.map((e, i) => h('button', { type: 'button', role: 'tab', class: 'sig-tab' + (e === active ? ' active' : ''), onclick: () => show(e) },
      label(e, i), e.key === wantNew ? h('small', { class: 'sig-badge' }, 'Neu') : null, e.key === wantReply ? h('small', { class: 'sig-badge' }, 'Antwort') : null)),
    h('button', { type: 'button', class: 'sig-tab add', title: 'Weitere Signatur', onclick: () => {
      const e = add({ name: entries.length ? '' : 'Standard', delimiter: true });
      if (!entries.length || entries.length === 1) { wantNew = wantNew || e.key; wantReply = wantReply || e.key; }
      show(e);
      e.name.focus();
    } }, icon('plus', 14), 'Neue Signatur'));
  };
  const drawSelects = () => {
    for (const [sel, want] of [[newSel, wantNew], [replySel, wantReply]]) {
      mount(sel, h('option', { value: '' }, 'Keine'), entries.map((e, i) => h('option', { value: e.key, selected: e.key === want }, label(e, i))));
    }
  };
  newSel.addEventListener('change', () => { wantNew = newSel.value || null; drawTabs(); });
  replySel.addEventListener('change', () => { wantReply = replySel.value || null; drawTabs(); });
  const show = (e) => {
    active = e;
    entries.forEach((x) => { x.panel.hidden = x !== e; });
    drawTabs(); drawSelects();
  };
  items.forEach(add);
  if (!entries.length) {
    const e = add({ name: 'Standard', delimiter: true });
    wantNew = e.key; wantReply = e.key;
  }
  show(entries[0]);
  return {
    el: h('div', { class: 'sig-manager' },
      h('div', { class: 'grid2' },
        field('Standard für neue Nachrichten', newSel),
        field('Standard für Antworten und Weiterleitungen', replySel)),
      tabs, body),
    collect() {
      return {
        signatures: entries.map((e) => ({ key: e.key, id: e.id, name: e.name.value, html: e.editor.getHtml(), builder: e.editor.getBuilder(), delimiter: e.delim.checked })),
        sig_new: wantNew, sig_reply: wantReply,
      };
    },
  };
}

// ---------------------------------------------------------------- Automatische Antwort (MultiMailClient)
/** Warnt, wenn die automatische Antwort und die Sieve-Abwesenheitsnotiz gleichzeitig eingeschaltet sind. */
function replyConflict() {
  const st = { app: false, sieve: false, warns: [] };
  st.set = (k, v) => { st[k] = v; st.warns.forEach((w) => { w.hidden = !(st.app && st.sieve); }); };
  st.warn = () => { const w = h('p', { class: 'warn-text small', hidden: true }, icon('alert', 14), ' Die automatische Antwort und die Abwesenheitsnotiz auf dem Mailserver sind beide eingeschaltet – Absender bekommen dann zwei Antworten. Bitte nur eine von beiden nutzen.'); st.warns.push(w); st.set('app', st.app); return w; };
  return st;
}

function autoReplyCard(a, both) {
  const box = h('div', null, h('div', { class: 'spinner tiny' }));
  const el = card('Automatische Antwort', box);
  (async () => {
    let c;
    try { c = await api(`/api/accounts/${a.id}/auto-reply`); } catch (e) { mount(box, h('p', { class: 'error-text' }, e.message)); return; }
    const fmtDay = (d) => new Date(d + 'T12:00:00').toLocaleDateString(LOCALE);
    const enabled = h('input', { type: 'checkbox', checked: c.enabled });
    const subject = h('input', { type: 'text', value: c.subject, maxlength: 300 });
    const body = h('textarea', { rows: 7, placeholder: 'Guten Tag,\n\nvielen Dank für Ihre Nachricht. Ich bin bis einschließlich … nicht erreichbar und antworte danach. In dringenden Fällen wenden Sie sich bitte an …\n\nViele Grüße' }, c.body);
    const start = h('input', { type: 'date', value: c.start });
    const end = h('input', { type: 'date', value: c.end });
    const days = h('input', { type: 'number', min: 1, max: 30, value: c.days });
    const direct = h('input', { type: 'checkbox', checked: c.only_direct });
    const known = h('input', { type: 'checkbox', checked: c.only_known });
    const period = (c.start ? ' ab ' + fmtDay(c.start) : '') + (c.end ? ' bis einschließlich ' + fmtDay(c.end) : '');
    const status = {
      off: h('p', { class: 'muted small' }, 'Ausgeschaltet.'),
      active: h('p', { class: 'ok-text' }, icon('check', 14), ` Eingeschaltet${period}. Bisher ${c.sent_count === 1 ? '1 Antwort' : c.sent_count + ' Antworten'} verschickt.`),
      scheduled: h('p', { class: 'ok-text' }, icon('clock', 14), ` Geplant${period}.`),
      ended: h('p', { class: 'muted' }, `Der Zeitraum ist vorbei${period} – es werden keine Antworten mehr verschickt.`),
    }[c.state];
    both.set('app', c.enabled && c.state !== 'ended');
    const save = async (btn) => {
      btn.disabled = true;
      try {
        const r = await post(`/api/accounts/${a.id}/auto-reply`, {
          enabled: enabled.checked, subject: subject.value, body: body.value, start: start.value, end: end.value,
          days: days.value, only_direct: direct.checked, only_known: known.checked,
        });
        toast(r.enabled ? (r.state === 'scheduled' ? 'Automatische Antwort ist geplant.' : 'Automatische Antwort ist eingeschaltet.') : 'Automatische Antwort ist ausgeschaltet.', 'success');
        el.replaceWith(autoReplyCard(a, both));
      } catch (e) { errorToast(e); btn.disabled = false; }
    };
    const recent = c.recent.length ? h('details', { class: 'auto-reply-log' },
      h('summary', null, 'Zuletzt beantwortet'),
      h('ul', null, c.recent.map((r) => h('li', { class: r.status === 'failed' ? 'error-text' : '' },
        h('span', null, r.address), h('small', { class: 'muted' }, ' · ', formatFullDate(r.at), r.status === 'failed' ? ' · fehlgeschlagen: ' + r.reason : ''))))) : null;
    mount(box,
      status,
      check('Automatisch antworten', enabled, 'MultiMailClient beantwortet neue Nachrichten an dieses Postfach mit dem Text unten – beim regelmäßigen Abruf durch den Cronjob, also auch wenn die Oberfläche geschlossen ist. Es zählt nur Post, die nach dem Einschalten eintrifft.'),
      field('Betreff', subject, '{betreff} wird durch den Betreff der eingegangenen Nachricht ersetzt.'),
      field('Text', body),
      h('div', { class: 'grid3e' },
        field('Von (optional)', start),
        field('Bis einschließlich (optional)', end),
        field('Pro Absender höchstens alle … Tage', days)),
      check('Nur antworten, wenn meine Adresse in An oder Cc steht', direct, 'Empfohlen: keine Antworten auf Blindkopien und Verteiler.'),
      check('Nur Absendern antworten, denen ich schon geschrieben habe', known, 'Unbekannte Absender und mögliche Spam-Adressen bekommen dann keine Antwort.'),
      h('p', { class: 'muted small' }, 'Nie beantwortet werden: Newsletter und Mailinglisten, automatisch erzeugte Mails (z. B. andere Abwesenheitsnotizen, Zustellfehler), „noreply“-Adressen, Spam und eigene Adressen. Höchstens 30 Antworten pro Stunde. Ohne regelmäßigen Cronjob gehen Antworten nur raus, solange MultiMailClient im Browser geöffnet ist.'),
      both.warn(),
      recent,
      h('div', { class: 'actions' }, h('button', { class: 'btn btn-primary', onclick: (e) => save(e.currentTarget) }, 'Automatische Antwort speichern')));
  })();
  return el;
}

// ---------------------------------------------------------------- Abwesenheitsnotiz (Sieve)
function vacationCard(a, both) {
  const box = h('div', null, h('div', { class: 'spinner tiny' }), h('span', { class: 'muted small' }, ' Mailserver wird gefragt …'));
  const el = card('Abwesenheitsnotiz auf dem Mailserver', box);
  (async () => {
    let st;
    try { st = await api(`/api/accounts/${a.id}/vacation`); } catch (e) { mount(box, h('p', { class: 'error-text' }, e.message)); return; }
    if (!st.available) {
      mount(box, h('p', { class: 'muted' }, 'Für dieses Konto nicht verfügbar: ', st.reason || 'Der Mailserver bietet keine Sieve-Filter an.'),
        h('p', { class: 'muted small' }, 'Die Abwesenheitsnotiz läuft direkt auf dem Mailserver (ManageSieve). Nutzen Sie stattdessen die „Automatische Antwort“ oben – sie wird von MultiMailClient verschickt und funktioniert mit jedem Postfach.'));
      return;
    }
    const c = st.config || {};
    both?.set('sieve', !!st.enabled);
    const enabled = h('input', { type: 'checkbox', checked: !!st.enabled });
    const subject = h('input', { type: 'text', value: c.subject || 'Abwesenheitsnotiz', maxlength: 200 });
    const text = h('textarea', { rows: 6, placeholder: 'Vielen Dank für Ihre Nachricht. Ich bin bis einschließlich … nicht im Büro …' }, c.text || '');
    const from = h('input', { type: 'date', value: c.from || '' });
    const until = h('input', { type: 'date', value: c.until || '' });
    const days = h('input', { type: 'number', min: 1, max: 30, value: c.days || 1 });
    const status = h('p', { class: st.enabled ? 'ok-text' : 'muted small' }, st.enabled
      ? (c.from || c.until ? `Eingeschaltet${c.from ? ' ab ' + new Date(c.from).toLocaleDateString(LOCALE) : ''}${c.until ? ' bis ' + new Date(c.until).toLocaleDateString(LOCALE) : ''}.` : 'Eingeschaltet.')
      : 'Ausgeschaltet.');
    const save = async (btn) => {
      btn.disabled = true;
      try {
        await post(`/api/accounts/${a.id}/vacation`, { enabled: enabled.checked, subject: subject.value, text: text.value, from: from.value, until: until.value, days: days.value });
        toast(enabled.checked ? 'Abwesenheitsnotiz ist eingeschaltet.' : 'Abwesenheitsnotiz ist ausgeschaltet.', 'success');
        el.replaceWith(vacationCard(a, both));
      } catch (e) { errorToast(e); btn.disabled = false; }
    };
    mount(box,
      status,
      check('Abwesenheitsnotiz einschalten', enabled, 'Der Mailserver beantwortet eingehende Nachrichten automatisch – auch wenn MultiMailClient geschlossen ist. Newsletter und Mailinglisten erhalten keine Antwort.'),
      field('Betreff', subject),
      field('Text', text),
      h('div', { class: 'grid3e' },
        field('Von (optional)', from),
        field('Bis einschließlich (optional)', until),
        field('Erneut antworten nach … Tagen', days)),
      h('p', { class: 'muted small' }, 'Wer mehrmals schreibt, erhält die Notiz höchstens einmal in diesem Zeitraum.'),
      both ? both.warn() : null,
      st.other_active ? h('p', { class: 'muted small' }, `Auf dem Server ist bereits der Filter „${st.other_active}“ aktiv. ` + (st.can_include ? 'Er bleibt wirksam und wird beim Ausschalten wieder allein aktiviert.' : 'Der Server kann Filter nicht verknüpfen – während der Abwesenheit ist er außer Kraft und wird beim Ausschalten wieder aktiviert.')) : null,
      h('div', { class: 'actions' }, h('button', { class: 'btn btn-primary', onclick: (e) => save(e.currentTarget) }, 'Abwesenheitsnotiz speichern')));
  })();
  return el;
}

function folderSettings(a) {
  const roles = [['', '–'], ['inbox', 'Posteingang'], ['sent', 'Gesendet'], ['drafts', 'Entwürfe'], ['trash', 'Papierkorb'], ['junk', 'Spam'], ['archive', 'Archiv']];
  const rows = a.folders.filter((f) => f.selectable).map((f) => h('tr', null,
    h('td', { style: { paddingLeft: (8 + f.depth * 14) + 'px' }, title: f.path }, f.label),
    h('td', null, h('select', { onchange: async (e) => {
      try { applyCounts(await post(`/api/folders/${f.id}/settings`, { role: e.target.value })); toast('Gespeichert.', 'success'); } catch (err) { errorToast(err); }
    } }, roles.map(([v, l]) => h('option', { value: v, selected: (f.role || '') === v }, l)))),
    h('td', null, h('input', { type: 'checkbox', checked: f.sync_enabled, title: 'Abrufen', onchange: async (e) => {
      try { applyCounts(await post(`/api/folders/${f.id}/settings`, { sync_enabled: e.target.checked })); } catch (err) { errorToast(err); }
    } })),
    h('td', { class: 'num' }, String(f.total)),
    h('td', null, !f.role ? h('button', { class: 'icon-btn small', title: 'Ordner löschen', onclick: async () => {
      if (!(await confirmDialog('Ordner löschen?', `„${f.name}“ und alle darin enthaltenen Nachrichten werden auf dem Server gelöscht.`, { okLabel: 'Löschen', danger: true }))) return;
      try { applyCounts(await post(`/api/folders/${f.id}/delete`)); toast('Ordner gelöscht.', 'success'); route(); } catch (err) { errorToast(err); }
    } }, icon('trash', 16)) : null)));
  return card('Ordner',
    h('p', { class: 'muted small' }, 'Rollen werden automatisch erkannt. Hier können Sie sie korrigieren und festlegen, welche Ordner abgerufen werden.'),
    h('div', { class: 'table-wrap' }, h('table', { class: 'table' },
      h('thead', null, h('tr', null, h('th', null, 'Ordner'), h('th', null, 'Rolle'), h('th', null, 'Abrufen'), h('th', { class: 'num' }, 'Nachrichten'), h('th'))),
      h('tbody', null, rows))));
}

// ---------------------------------------------------------------- Allgemein
async function generalTab(el) {
  const s = (await api('/api/settings')).settings;
  const theme = h('select', null, [['auto', 'Wie System'], ['light', 'Hell'], ['dark', 'Dunkel']].map(([v, l]) => h('option', { value: v, selected: s.theme === v }, l)));
  const language = h('select', { 'aria-label': 'Sprache / Language' }, [['de', 'Deutsch'], ['en', 'English']].map(([v, l]) => h('option', { value: v, selected: (s.language || 'de') === v, lang: v }, document.createTextNode(l))));
  const density = h('select', null, [['comfortable', 'Normal – luftig, mit Vorschauzeile'], ['compact', 'Kompakt – mehr Nachrichten auf einen Blick']].map(([v, l]) => h('option', { value: v, selected: s.density === v }, l)));
  // Vorschau sofort, gespeichert wird mit „Speichern“
  density.addEventListener('change', () => { document.documentElement.dataset.density = density.value; });
  theme.addEventListener('change', () => { document.documentElement.dataset.theme = theme.value; });
  const uiStyle = h('select', null, [['modern', 'Modern'], ['classic', 'Klassisch']].map(([v, l]) => h('option', { value: v, selected: (s.ui_style || 'modern') === v }, l)));
  uiStyle.addEventListener('change', () => { document.documentElement.classList.toggle('ui-modern', uiStyle.value !== 'classic'); });
  const images = h('select', null, [['block', 'Blockieren (empfohlen)'], ['allow', 'Immer laden']].map(([v, l]) => h('option', { value: v, selected: s.images_default === v }, l)));
  const markRead = h('input', { type: 'checkbox', checked: s.mark_read_on_open });
  const senderIcons = h('input', { type: 'checkbox', checked: s.sender_icons });
  const interval = h('input', { type: 'number', min: 30, max: 3600, value: s.sync_interval });
  const pageSize = h('input', { type: 'number', min: 10, max: 200, value: s.page_size });
  const tz = h('input', { type: 'text', value: s.timezone });
  const cache = h('input', { type: 'number', min: 20, max: 10000, value: s.mail_cache_mb });
  const privacy = h('input', { type: 'url', value: s.privacy_url, placeholder: 'https://…' });
  const fulltext = h('input', { type: 'checkbox', checked: s.search_fulltext });
  const linkMb = h('select', null, [[0, 'Nie automatisch'], [5, 'ab 5 MB'], [10, 'ab 10 MB'], [15, 'ab 15 MB'], [20, 'ab 20 MB']].map(([v, l]) => h('option', { value: v, selected: Number(s.link_threshold_mb ?? 10) === v }, l)));
  const linkDays = h('select', null, [[3, '3 Tage'], [7, '7 Tage'], [14, '14 Tage'], [30, '30 Tage'], [90, '90 Tage']].map(([v, l]) => h('option', { value: v, selected: Number(s.link_days ?? 14) === v }, l)));
  const undo = h('select', null, [[0, 'Aus – sofort senden'], [5, '5 Sekunden'], [10, '10 Sekunden'], [20, '20 Sekunden'], [30, '30 Sekunden']].map(([v, l]) => h('option', { value: v, selected: Number(s.undo_send_seconds) === v }, l)));
  mount(el,
    card('Darstellung',
      field('Sprache / Language', language),
      field('Erscheinungsbild', uiStyle, 'Modern: Spalten als schwebende Karten mit runden Ecken. Klassisch: die bisherige, flächige Ansicht.'),
      field('Farbschema', theme),
      field('Darstellungsdichte', density, 'Kompakt verkleinert Abstände, Schrift und Spalten. Umschalten jederzeit mit der Taste „d“.'),
      field('Externe Bilder in HTML-Mails', images, 'Blockieren verhindert Tracking-Pixel. Pro Absender freischaltbar.'),
      check('Nachrichten beim Öffnen als gelesen markieren', markRead),
      check('Logos der Absender anzeigen', senderIcons, 'Zeigt das Website-Symbol (Favicon) der Absender-Domain statt der Initialen – nicht bei Gmail, GMX & Co. Der Server holt es einmal ab und speichert es; Ihr Browser kontaktiert keine fremden Seiten.'),
      field('Nachrichten pro Seite', pageSize)),
    notifyCard(),
    morningCard(),
    card('Senden',
      field('Senden rückgängig machen', undo, 'So lange wartet MultiMailClient nach „Senden“ – in dieser Zeit lässt sich die Nachricht zurückholen und weiter bearbeiten.'),
      field('Große Anhänge als Download-Link', linkMb, 'Die Datei bleibt auf Ihrem Server, die Mail enthält nur einen Link. Im Editor lässt sich das je Anhang umschalten. Über 25 MB geht immer ein Link.'),
      field('Download-Links gültig für', linkDays, 'Danach löscht der Cronjob die Dateien.')),
    sharedFilesCard(),
    card('Abruf',
      field('Abruf-Intervall bei geöffneter App (Sekunden)', interval),
      field('Zwischenspeicher für Nachrichten (MB)', cache),
      field('Zeitzone', tz, 'z. B. Europe/Berlin – für Zitatzeilen.'),
      h('p', { class: 'muted small' }, 'Letzter Cron-Lauf: ', s.cron_last_run ? formatFullDate(s.cron_last_run) : 'noch nie – Hinweise zum Cronjob siehe README.')),
    searchCard(fulltext),
    offlineCard(),
    card('Rechtliches',
      field('Link zur Datenschutzerklärung (optional)', privacy, 'Wird auf der Seite „Aktualisierung“ verlinkt.')),
    h('div', { class: 'actions' }, h('button', { class: 'btn btn-primary', onclick: async () => {
      try {
        const r = await post('/api/settings', {
          theme: theme.value, ui_style: uiStyle.value, density: density.value, images_default: images.value, mark_read_on_open: markRead.checked, sender_icons: senderIcons.checked, sync_interval: Number(interval.value),
          page_size: Number(pageSize.value), timezone: tz.value, mail_cache_mb: Number(cache.value), privacy_url: privacy.value, undo_send_seconds: Number(undo.value),
          link_threshold_mb: Number(linkMb.value), link_days: Number(linkDays.value),
          search_fulltext: fulltext.checked, language: language.value,
        });
        if ((r.settings.language || 'de') !== (state.settings.language || 'de')) { location.reload(); return; }
        state.settings = r.settings; applyTheme(); toast('Gespeichert.', 'success');
      } catch (e) { errorToast(e); }
    } }, 'Speichern')));
}

// Aktive Download-Links (große Anhänge) mit Ablaufdatum und Anzahl Downloads; zurückziehen löscht die Datei
function sharedFilesCard() {
  const box = h('div', { class: 'muted small' }, 'Lädt …');
  const draw = (files) => mount(box, !files.length
    ? h('p', { class: 'muted small' }, 'Keine aktiven Download-Links.')
    : h('div', { class: 'table-wrap' }, h('table', { class: 'table shared-files' },
      h('thead', null, h('tr', null, h('th', null, 'Datei'), h('th', null, 'Mail'), h('th', null, 'Gültig bis'), h('th', null, 'Downloads'), h('th', null, ''))),
      h('tbody', null, files.map((f) => h('tr', null,
        h('td', null, f.filename, ' ', h('small', { class: 'muted' }, formatSize(f.size))),
        h('td', null, f.subject || '(kein Betreff)', h('div', { class: 'muted small' }, f.recipients)),
        h('td', null, formatFullDate(f.expires_at)),
        h('td', null, String(f.downloads)),
        h('td', null, h('button', { class: 'btn btn-small btn-danger-outline', onclick: async () => {
          if (!await confirmDialog('Download-Link zurückziehen?', `„${f.filename}“ wird gelöscht; der Link funktioniert dann nicht mehr.`, { okLabel: 'Zurückziehen', danger: true })) return;
          try { draw((await post(`/api/shared-files/${f.id}/delete`)).files); toast('Zurückgezogen.', 'success'); } catch (e) { errorToast(e); }
        } }, 'Zurückziehen'))))))));
  api('/api/shared-files').then((r) => draw(r.files)).catch((e) => mount(box, h('p', { class: 'error-text small' }, e.message)));
  return card('Download-Links', box);
}

// Morgen-Mail: Tagesüberblick jeden Morgen per E-Mail (Cronjob)
function morningCard() {
  const box = h('div');
  const draw = async () => {
    let c;
    try { c = await api('/api/morning-mail'); } catch (e) { errorToast(e); return; }
    const save = async (patch) => {
      try { c = await post('/api/morning-mail', patch); toast('Gespeichert.', 'success'); draw(); } catch (e) { errorToast(e); draw(); }
    };
    const on = h('input', { type: 'checkbox', checked: c.enabled, onchange: (e) => save({ enabled: e.target.checked }) });
    const time = h('input', { type: 'time', value: c.time, step: 300, onchange: (e) => save({ time: e.target.value }) });
    const weekend = h('input', { type: 'checkbox', checked: c.weekend, onchange: (e) => save({ weekend: e.target.checked }) });
    const ai = h('input', { type: 'checkbox', checked: c.ai, disabled: !state.settings.ai_rewrite_configured, onchange: (e) => save({ ai: e.target.checked }) });
    const acc = h('select', { onchange: (e) => save({ account_id: Number(e.target.value) }) },
      h('option', { value: 0 }, 'erstes Konto'),
      state.accounts.map((a) => h('option', { value: a.id, selected: a.id === c.account_id }, `${a.name} – ${a.email}`)));
    const test = h('button', { class: 'btn btn-small', onclick: async () => {
      test.disabled = true; test.textContent = t('Wird verschickt …');
      try { const r = await post('/api/morning-mail/test'); toast(`Probe an ${r.to} verschickt.`, 'success'); } catch (e) { errorToast(e); }
      test.disabled = false; test.textContent = t('Probe jetzt senden');
    } }, 'Probe jetzt senden');
    mount(box,
      check('Jeden Morgen einen Tagesüberblick per E-Mail', on, 'Termine von heute und morgen, wichtige ungelesene Post und offene KI-Freigaben – als Mail an Sie selbst. Verschickt vom Cronjob (siehe README), auch wenn MultiMailClient geschlossen ist.'),
      c.enabled ? h('div', { class: 'grid2' }, field('Uhrzeit', time), field('Von und an', acc)) : null,
      c.enabled ? check('Auch am Wochenende', weekend) : null,
      c.enabled ? check('Mit Zusammenfassung der KI', ai, state.settings.ai_rewrite_configured
        ? 'Die KI wählt die wichtigsten Mails aus und schreibt eine kurze Einleitung. Übertragen werden nur Absender, Betreff und Vorschau ungelesener Mails sowie die Termine.'
        : 'Dafür unter „KI-Schnittstelle“ eine KI einrichten. Ohne KI enthält die Mail eine schlichte Liste.') : null,
      c.enabled && !state.settings.cron_last_run ? h('p', { class: 'muted small warn-text' }, 'Der Cronjob ist noch nie gelaufen – ohne ihn kommt keine Morgen-Mail.') : null,
      h('div', { class: 'row-actions' }, test, c.last ? h('small', { class: 'muted' }, 'Zuletzt verschickt am ' + new Date(c.last + 'T12:00:00').toLocaleDateString(LOCALE)) : null));
  };
  draw();
  return card('Morgen-Mail', box);
}

function offlineCard() {
  const box = h('div');
  const draw = async () => {
    if (!offlineSupported()) {
      mount(box, h('p', { class: 'muted' }, 'Dieser Browser unterstützt kein Offline-Lesen – oder die Seite wird nicht über HTTPS aufgerufen.'));
      return;
    }
    const on = offlineEnabled();
    const cb = h('input', { type: 'checkbox', checked: on, onchange: async (e) => {
      try { await setOffline(e.target.checked); toast(e.target.checked ? 'Offline-Lesen eingeschaltet.' : 'Offline-Lesen ausgeschaltet, Gespeichertes gelöscht.', 'success'); } catch (err) { errorToast(err); }
      draw();
    } });
    const usage = on ? await offlineUsage() : null;
    mount(box,
      check('Auf diesem Gerät für unterwegs speichern', cb, 'Speichert die App, zuletzt angesehene Listen, geöffnete Nachrichten und den Kalender im Browser dieses Geräts – nur hier, nicht für andere Geräte. Ohne Verbindung lässt sich dann lesen; geschriebene Nachrichten warten im Ausgang und gehen beim Wiederverbinden hinaus. Anhänge werden nicht gespeichert. Abmelden löscht alles.'),
      usage !== null ? h('p', { class: 'muted small' }, `Belegt im Browser: etwa ${formatSize(usage)}.`) : null,
      h('p', { class: 'muted small' }, 'Nur auf eigenen Geräten einschalten, nicht auf gemeinsam genutzten Rechnern.'));
  };
  draw();
  return card('Offline', box);
}

function searchCard(fulltext) {
  const info = h('p', { class: 'muted small' }, '…');
  const draw = (st) => {
    if (!st.available) { mount(info, 'Der Datenbankserver unterstützt keinen Volltextindex – gesucht wird in Betreff, Absendern, Empfängern und der Vorschau.'); return; }
    if (!st.enabled) { mount(info, 'Ausgeschaltet – gesucht wird in Betreff, Absendern, Empfängern und der Vorschau.'); return; }
    const pct = st.total ? Math.round((st.indexed / st.total) * 100) : 100;
    mount(info, `${st.indexed.toLocaleString(LOCALE)} von ${st.total.toLocaleString(LOCALE)} Nachrichten indexiert (${pct} %, ${st.mb.toLocaleString(LOCALE)} MB).`
      + (st.indexed < st.total ? ' Der Rest folgt im Hintergrund über den Cronjob.' : ''), ' ',
      h('button', { class: 'link-btn small', onclick: async () => {
        if (!(await confirmDialog('Suchindex neu aufbauen?', 'Der Index wird geleert und im Hintergrund neu aufgebaut. Bis dahin findet die Suche Wörter aus dem Nachrichtentext nur teilweise.', { okLabel: 'Neu aufbauen' }))) return;
        try { draw(await post('/api/search-index/rebuild')); } catch (e) { errorToast(e); }
      } }, 'Neu aufbauen'));
  };
  api('/api/search-index').then(draw).catch((e) => mount(info, e.message));
  return card('Suche',
    check('Volltextsuche im Nachrichtentext', fulltext, 'Speichert den Text (ohne zitierten Verlauf, höchstens 8000 Zeichen je Nachricht) in der Datenbank, damit die Suche auch Wörter aus dem Inhalt findet. Ausschalten löscht den Index.'),
    info);
}

function notifyCard() {
  const box = h('div');
  const texts = {
    on: 'Eingeschaltet. Neue Nachrichten im Posteingang werden gemeldet, solange MultiMailClient in einem Tab geöffnet ist – auch im Hintergrund.',
    off: 'Ausgeschaltet.',
    denied: 'Der Browser hat Benachrichtigungen für diese Seite blockiert. Freigeben lässt sich das über das Schloss-Symbol in der Adresszeile.',
    unsupported: 'Dieser Browser unterstützt keine Benachrichtigungen – oder die Seite wird nicht über HTTPS aufgerufen.',
  };
  const draw = () => {
    const st = notifyState();
    const input = h('input', { type: 'checkbox', checked: st === 'on', disabled: st === 'unsupported' || st === 'denied', onchange: async (e) => {
      const r = await setNotify(e.target.checked);
      if (r === 'on') toast('Benachrichtigungen eingeschaltet.', 'success');
      draw();
    } });
    mount(box,
      check('Bei neuen Nachrichten benachrichtigen (nur dieser Browser)', input),
      h('p', { class: 'muted small' }, texts[st]),
      h('p', { class: 'muted small' }, 'Die Anzahl ungelesener Nachrichten steht außerdem immer im Titel des Browser-Tabs. Benachrichtigungen zeigen Absender und Betreff; geprüft wird im eingestellten Abruf-Intervall.'));
  };
  draw();
  return card('Benachrichtigungen', box, pushBox());
}

/** Web-Push: Meldungen auch bei geschlossenem Browser-Tab – über den Push-Dienst des Browsers, Inhalt verschlüsselt. */
function pushBox() {
  const box = h('div', { class: 'push-box' });
  let info = null;
  let mine = null;
  let diag = null;
  const load = async () => {
    try {
      [info, mine, diag] = await Promise.all([api('/api/push'), pushSubscription().catch(() => null), pushDiagnosis().catch(() => null)]);
    } catch (e) { mount(box, h('p', { class: 'muted small' }, 'Push-Einstellungen nicht verfügbar: ' + e.message)); return; }
    draw();
  };
  const draw = async () => {
    const myHash = mine ? await sha256hex(mine.endpoint) : null;
    const here = myHash ? info.devices.find((d) => d.endpoint_hash === myHash) : null;
    const toggle = h('input', { type: 'checkbox', checked: !!here, disabled: !pushSupported(), onchange: async (e) => {
      toggle.disabled = true;
      try {
        if (e.target.checked) { await enablePush(info.public_key, deviceLabel()); toast('Push für diesen Browser eingeschaltet.', 'success'); } else { await disablePush(); toast('Push für diesen Browser ausgeschaltet.', 'success'); }
      } catch (err) { errorToast(err); }
      toggle.disabled = false;
      load();
    } });
    const mode = h('select', null, [['all', 'Alle neuen Nachrichten im Posteingang'], ['known', 'Nur von Absendern, denen ich schon geschrieben habe'], ['off', 'Keine – nur Terminerinnerungen']].map(([v, l]) => h('option', { value: v, selected: info.mail === v }, l)));
    mode.addEventListener('change', async () => {
      try { await post('/api/push/settings', { mail: mode.value }); toast('Gespeichert.', 'success', 2000); } catch (err) { errorToast(err); }
    });
    const service = (host) => (/google/.test(host) ? 'Google' : /mozilla|mozaws/.test(host) ? 'Mozilla' : /apple/.test(host) ? 'Apple' : /windows/.test(host) ? 'Microsoft' : host);
    mount(box,
      h('h4', null, 'Push – auch bei geschlossenem Browser'),
      check('Push-Benachrichtigungen auf diesem Gerät', toggle,
        pushSupported() ? 'Der Server meldet neue Post und Terminerinnerungen über den Push-Dienst des Browsers (Google, Mozilla, Apple oder Microsoft). Der Inhalt ist Ende-zu-Ende verschlüsselt; der Push-Dienst sieht ihn nicht. Neue Post wird gemeldet, sobald der Cronjob sie abgerufen hat.'
          : needsHomeScreen()
            ? 'Auf dem iPhone gibt es Push nur für Apps auf dem Home-Bildschirm: in Safari unten auf „Teilen“ tippen, dann „Zum Home-Bildschirm“. MultiMailClient von dort öffnen und hier einschalten.'
            : 'Dieser Browser unterstützt kein Web-Push – oder die Seite wird nicht über HTTPS aufgerufen.'),
      pushSupported() ? diagLine(diag, here) : null,
      field('Bei neuen Mails melden', mode, 'Newsletter und automatische Nachrichten werden nie gemeldet.'),
      info.devices.length ? h('div', { class: 'push-devices' },
        h('p', { class: 'muted small' }, 'Angemeldete Geräte:'),
        h('ul', null, info.devices.map((d) => h('li', null,
          h('span', null, d.label || 'Gerät', here && here.id === d.id ? h('small', { class: 'pill muted' }, 'dieses Gerät') : null,
            h('small', { class: 'muted' }, ' · ' + service(d.host) + (d.last_ok_at ? ' · zuletzt erreicht ' + formatFullDate(d.last_ok_at) : '')),
            d.last_error ? h('small', { class: 'warn-text block' }, icon('alert', 13), ' ', 'Letzter Fehler:', ' ', d.last_error) : null),
          h('button', { class: 'icon-btn', title: 'Gerät abmelden', onclick: async () => {
            try { await post(`/api/push/devices/${d.id}/delete`); if (here && here.id === d.id) await disablePush(); load(); } catch (err) { errorToast(err); }
          } }, icon('trash', 15))))),
        h('button', { class: 'btn btn-small', onclick: async (ev) => {
          ev.currentTarget.disabled = true;
          try {
            const r = await post('/api/push/test');
            const failed = (r.devices || []).filter((d) => d.last_error);
            if (r.delivered) toast(`Testnachricht an ${r.delivered} Gerät${r.delivered > 1 ? 'e' : ''} geschickt.`, 'success');
            if (failed.length || !r.delivered) toast(failed.length ? t('Nicht zugestellt:') + ' ' + failed.map((d) => (d.label || 'Gerät') + ' – ' + d.last_error).join('; ') : 'Kein Gerät erreicht.', 'error', 12000);
            load();
          } catch (err) { errorToast(err); }
        } }, 'Testnachricht senden')) : null,
      backgroundBox(info.background));
  };
  load();
  return box;
}

/** Kurzer Befund für diesen Browser: Erlaubnis, Service Worker, Abo – damit klar ist, woran es hängt. */
function diagLine(d, here) {
  if (!d) return null;
  const perm = { granted: 'erlaubt', denied: 'blockiert', default: 'noch nicht gefragt' }[d.permission] || d.permission;
  const worker = { active: 'läuft', starting: 'startet', none: 'nicht registriert' }[d.worker] || d.worker;
  const sub = here ? 'beim Server angemeldet' : d.subscribed ? 'im Browser vorhanden, aber nicht beim Server' : 'keins';
  const parts = [h('span', null, 'Dieser Browser:'), ' ', h('span', null, 'Benachrichtigungen'), ' ', h('strong', null, perm), ' · ',
    h('span', null, 'Service Worker'), ' ', h('strong', null, worker), ' · ', h('span', null, 'Push-Abo'), ' ', h('strong', null, sub)];
  let hint = null;
  if (d.permission === 'denied') hint = 'Der Browser meldet „blockiert“. Freigeben über das Schloss-Symbol in der Adresszeile – unter macOS zusätzlich in den Systemeinstellungen → Mitteilungen für den Browser.';
  else if (d.error) hint = h('span', null, 'Service Worker:', ' ', d.error);
  return h('p', { class: 'muted small push-diag' }, parts, hint ? h('span', { class: 'block warn-text' }, hint) : null);
}

/** Abruf im Hintergrund: Ohne regelmäßigen Aufruf holt der Server keine Post, solange keine Seite offen ist. */
function backgroundBox(bg) {
  if (!bg) return null;
  const when = bg.last_run ? formatFullDate(bg.last_run) : null;
  const copyRow = (value) => h('div', { class: 'code-row' }, h('code', null, value), h('button', { class: 'btn btn-small', onclick: () => copyText(value) }, 'Kopieren'));
  return h('div', { class: 'push-bg' },
    h('h4', null, 'Abruf im Hintergrund'),
    bg.ok
      ? h('p', { class: 'ok-text small' }, icon('check', 15), ' ', 'Läuft – zuletzt:', ' ', when, '. ', 'Neue Mails kommen auch an, wenn MultiMailClient nirgends geöffnet ist.')
      : h('p', { class: 'warn-text small' }, icon('alert', 15), ' ',
        when ? ['Läuft nicht mehr – zuletzt:', ' ', when, '. '] : ['Noch nie gelaufen.', ' '],
        'Ohne ihn holt der Server neue Mails nur, solange MultiMailClient irgendwo geöffnet ist – und erst dann gibt es Push-Meldungen.'),
    bg.webcron_url ? [
      h('p', { class: 'muted small' }, bg.ok ? 'Eingerichtet ist er über eine dieser beiden Möglichkeiten:' : 'Einrichten in der Verwaltung Ihres Hosters unter „Cronjobs“, alle 5 Minuten – eine der beiden Möglichkeiten:'),
      h('p', { class: 'small' }, h('strong', null, 'Adresse aufrufen lassen'), ' (Webcron – bei vielen Hostern die einzige Art):'),
      copyRow(bg.webcron_url),
      h('p', { class: 'small' }, h('strong', null, 'oder PHP-Befehl'), ' (wenn der Hoster Befehle erlaubt):'),
      copyRow(bg.cron_command),
      h('p', { class: 'muted small' }, 'Die Adresse enthält einen geheimen Schlüssel – nicht weitergeben.'),
    ] : (bg.ok ? null : h('p', { class: 'muted small' }, 'Einrichten kann das ein Admin unter Einstellungen → Allgemein.')));
}

async function sha256hex(text) {
  const buf = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(text));
  return [...new Uint8Array(buf)].map((b) => b.toString(16).padStart(2, '0')).join('');
}

// ---------------------------------------------------------------- KI-Schnittstelle (MCP)
async function aiTab(el) {
  const [tok, s] = await Promise.all([api('/api/tokens'), api('/api/settings')]);
  const name = h('input', { type: 'text', placeholder: 'z. B. Claude Desktop' });
  const scopes = Object.entries(tok.scopes).map(([k, label]) => ({ k, input: h('input', { type: 'checkbox', checked: k !== 'unsubscribe' ? true : false }), label }));
  const out = h('div');
  const unsubMail = h('input', { type: 'checkbox', checked: s.settings.ai_unsubscribe_mailto });
  unsubMail.addEventListener('change', async () => {
    try { await post('/api/settings', { ai_unsubscribe_mailto: unsubMail.checked }); toast('Gespeichert.', 'success'); } catch (e) { errorToast(e); }
  });

  // ---- KI im Postfach: Claude oder ein OpenAI-kompatibler Dienst
  const byId = (id) => s.settings.ai_providers.find((p) => p.id === id) || s.settings.ai_providers[0];
  let cur = byId(s.settings.ai_provider);
  const providerSel = h('select', { 'aria-label': 'Anbieter' }, s.settings.ai_providers.map((p) => h('option', { value: p.id, selected: p.id === cur.id }, p.name)));
  const keyInput = h('input', { type: 'password', autocomplete: 'off', spellcheck: 'false' });
  const baseInput = h('input', { type: 'url', spellcheck: 'false', placeholder: 'https://…/v1' });
  const modelList = h('datalist', { id: 'ai-model-list' });
  const modelInput = h('input', { type: 'text', spellcheck: 'false', list: 'ai-model-list' });
  const keyState = h('span', { class: 'key-state' });
  const keyHint = h('small', { class: 'hint' });
  const modelHint = h('small', { class: 'hint' });
  const privacy = h('span');
  const keyField = h('label', { class: 'field' }, h('span', { class: 'field-label' }), keyInput, keyHint);
  const baseField = field('Server-Adresse', baseInput, 'Adresse der Schnittstelle, meist mit /v1 am Ende.');
  const loadBtn = h('button', { class: 'btn btn-small', type: 'button', onclick: async () => {
    loadBtn.disabled = true;
    try {
      await saveAi();
      const r = await post('/api/ai/models', { provider: cur.id });
      mount(modelList, r.items.map((m) => h('option', { value: m })));
      toast(r.items.length ? t(`${r.items.length} Modelle gefunden – beim Tippen ins Modellfeld erscheinen sie zur Auswahl.`) : t('Der Dienst nennt keine Modelle. Bitte den Namen selbst eintragen.'), 'info', 5000);
      modelInput.focus();
    } catch (e) { errorToast(e); } finally { loadBtn.disabled = false; }
  } }, icon('refresh', 15), 'Modelle laden');
  const draw = () => {
    cur = byId(providerSel.value);
    keyField.querySelector('.field-label').textContent = t(cur.key_required ? 'API-Schlüssel' : 'API-Schlüssel (falls nötig)');
    keyInput.value = '';
    keyInput.placeholder = cur.has_key ? t('•••••••• (gespeichert – zum Ändern neu eingeben)') : (cur.id === 'anthropic' ? 'sk-ant-…' : '');
    keyHint.textContent = t(cur.key_hint) + ' ' + t('Der Schlüssel wird verschlüsselt gespeichert und nie wieder angezeigt.');
    baseField.hidden = !cur.editable;
    baseInput.value = cur.editable ? cur.base : '';
    modelInput.value = cur.model;
    modelInput.placeholder = t(cur.model_hint);
    modelHint.textContent = cur.id === 'anthropic'
      ? t('Standard: claude-opus-5-5. Andere Claude-Modelle sind möglich, z. B. claude-sonnet-5-5 (günstiger) oder claude-haiku-5-5 (am günstigsten).')
      : t('Tragen Sie den Namen des Modells ein oder wählen Sie ihn nach „Modelle laden“ aus.');
    mount(modelList);
    mount(keyState, cur.has_key
      ? [icon('check', 16), h('span', { class: 'ok-text' }, 'Schlüssel hinterlegt')]
      : (cur.key_required ? h('span', { class: 'muted' }, 'Noch kein Schlüssel hinterlegt') : null));
    removeBtn.hidden = !cur.has_key;
    const host = (() => { try { return new URL(cur.editable ? (baseInput.value || cur.base) : cur.base).host; } catch { return ''; } })();
    mount(privacy, host
      ? t(`Datenschutz: Für die KI-Funktionen wird der jeweilige Text bzw. die geöffnete Mail an ${host} übertragen – nur auf Knopfdruck, ohne Anhänge. Ohne Einrichtung findet keine Übertragung statt.`)
      : t('Datenschutz: Ohne Einrichtung findet keine Übertragung statt.'));
  };
  providerSel.addEventListener('change', draw);
  const saveAi = async (removeKey = false) => {
    const body = { ai_target: cur.id, ai_provider: cur.id, ai_model: modelInput.value.trim() };
    if (cur.editable) body.ai_base_url = baseInput.value.trim();
    if (removeKey) body.ai_api_key = '';
    else if (keyInput.value.trim()) body.ai_api_key = keyInput.value.trim();
    const r = await post('/api/settings', body);
    s.settings = r.settings;
    state.settings = r.settings;
    const keep = cur.id;
    providerSel.value = keep;
    draw();
  };
  const removeBtn = h('button', { class: 'btn btn-danger-outline', onclick: async () => {
    if (!(await confirmDialog('Schlüssel entfernen?', 'Die KI-Funktionen sind danach abgeschaltet, bis ein Schlüssel hinterlegt ist.', { okLabel: 'Entfernen', danger: true }))) return;
    try { await saveAi(true); toast('Schlüssel entfernt.', 'success'); } catch (e) { errorToast(e); }
  } }, 'Schlüssel entfernen');
  const testBtn = h('button', { class: 'btn', onclick: async () => {
    testBtn.disabled = true;
    try {
      await saveAi();
      const r = await post('/api/ai/test');
      toast(r.message, 'success', 5000);
    } catch (e) { errorToast(e); } finally { testBtn.disabled = false; }
  } }, 'Verbindung testen');
  draw();

  mount(el,
    card('KI im Postfach',
      h('p', null, 'Umformulieren, Zusammenfassen, Antwortvorschläge, Übersetzen, Termin aus Mail, Ordnervorschlag und Tagesüberblick. Wählen Sie, welche KI das übernimmt: Claude, ChatGPT, Mistral, Gemini, ein Dienst über OpenRouter oder ein eigenes Modell, z. B. mit Ollama.'),
      h('div', { class: 'banner banner-info' }, icon('shield', 18), privacy),
      field('Anbieter', providerSel),
      baseField,
      keyField,
      keyState,
      h('label', { class: 'field' }, h('span', { class: 'field-label' }, 'Modell'), h('div', { class: 'row-inline' }, modelInput, loadBtn), modelList, modelHint),
      h('div', { class: 'actions' },
        h('button', { class: 'btn btn-primary', onclick: async () => { try { await saveAi(); toast('Gespeichert.', 'success'); } catch (e) { errorToast(e); } } }, 'Speichern'),
        testBtn, removeBtn)),
    card('KI anbinden (MCP)',
      h('p', null, 'Über das Model Context Protocol (MCP) kann eine KI wie Claude Ihre Postfächer lesen, Nachrichten ordnen, Antworten vorbereiten und Newsletter abbestellen.'),
      h('ul', { class: 'bullets' },
        h('li', null, h('strong', null, 'Senden nur mit Ihrer Freigabe: '), 'Von der KI vorbereitete E-Mails landen unter „KI-Freigaben“ und gehen erst raus, wenn Sie sie prüfen und freigeben.'),
        h('li', null, 'Inhalte von E-Mails werden der KI als nicht vertrauenswürdig gekennzeichnet.'),
        h('li', null, 'Jeder Zugriff, der etwas verändert, wird im Protokoll festgehalten.')),
      h('div', { class: 'code-row' }, h('code', null, tok.endpoint), h('button', { class: 'btn btn-small', onclick: () => copyText(tok.endpoint) }, 'Kopieren'))),
    card('Neues Zugangstoken',
      field('Name', name),
      h('div', { class: 'scopes' }, scopes.map((x) => check(x.label, x.input))),
      h('button', { class: 'btn btn-primary', onclick: async () => {
        try {
          const r = await post('/api/tokens', { name: name.value, scopes: scopes.filter((x) => x.input.checked).map((x) => x.k) });
          name.value = '';
          showToken(out, r);
          refreshList();
        } catch (e) { errorToast(e); }
      } }, 'Token erzeugen'),
      out),
    card('Aktive Tokens', h('div', { class: 'token-list' })),
    card('Newsletter-Abmeldung durch die KI',
      check('Abmelde-Mails ohne Rückfrage senden', unsubMail, 'Manche Newsletter verlangen eine Abmeldung per E-Mail. Ist dies aus, legt die KI dafür einen Entwurf zur Freigabe an. One-Click-Abmeldungen per Web laufen immer automatisch.')));

  const listEl = el.querySelector('.token-list');
  async function refreshList() {
    const r = await api('/api/tokens');
    if (!r.items.length) { mount(listEl, h('p', { class: 'muted' }, 'Keine aktiven Tokens.')); return; }
    mount(listEl, h('div', { class: 'table-wrap' }, h('table', { class: 'table' },
      h('thead', null, h('tr', null, h('th', null, 'Name'), h('th', null, 'Token'), h('th', null, 'Rechte'), h('th', null, 'Zuletzt benutzt'), h('th'))),
      h('tbody', null, r.items.map((x) => h('tr', null,
        h('td', null, x.name), h('td', null, h('code', null, x.prefix + '…')), h('td', null, x.scopes.join(', ')),
        h('td', null, x.last_used_at ? formatFullDate(x.last_used_at.replace(' ', 'T') + 'Z') : 'nie'),
        h('td', null, h('button', { class: 'btn btn-small btn-danger-outline', onclick: async () => {
          if (!(await confirmDialog('Token widerrufen?', `„${x.name}“ verliert sofort den Zugriff.`, { okLabel: 'Widerrufen', danger: true }))) return;
          try { await post(`/api/tokens/${x.id}/revoke`); refreshList(); } catch (e) { errorToast(e); }
        } }, 'Widerrufen'))))))));
  }
  refreshList();
}

function showToken(out, r) {
  const header = `Authorization: Bearer ${r.token}`;
  const claudeCode = `claude mcp add --transport http multimailclient ${r.endpoint} --header "${header}"`;
  const desktop = JSON.stringify({ mcpServers: { multimailclient: { command: 'npx', args: ['-y', 'mcp-remote', r.endpoint, '--header', header] } } }, null, 2);
  const row = (label, text) => h('div', { class: 'snippet' }, h('div', { class: 'snippet-head' }, h('strong', null, label), h('button', { class: 'btn btn-small', onclick: () => copyText(text) }, 'Kopieren')), h('pre', null, text));
  mount(out, h('div', { class: 'banner banner-info column' },
    h('strong', null, 'Token erzeugt – es wird nur dieses eine Mal angezeigt.'),
    row('Token', r.token),
    row('Claude Code', claudeCode),
    row('Claude Desktop (claude_desktop_config.json)', desktop),
    row('Adresse mit eingebettetem Token (für Clients ohne Kopfzeilen, z. B. benutzerdefinierte Konnektoren)', r.endpoint_with_token),
    row('Name für den Konnektor (z. B. in claude.ai unter Einstellungen → Konnektoren)', 'MultiMailClient'),
    h('small', { class: 'hint' }, 'Den angezeigten Namen vergibt Claude beim Hinzufügen. Tragen Sie dort „MultiMailClient“ ein, sonst nennt Claude die Verbindung womöglich nach Ihrer Domain.'),
    h('small', { class: 'hint' }, 'Die Adresse mit Token ist ein Geheimnis – behandeln Sie sie wie ein Passwort.')));
}

// ---------------------------------------------------------------- Abmeldungen & Protokoll



// ---------------------------------------------------------------- Geräte & Abgleich (CardDAV/CalDAV)
async function devicesTab(el) {
  const copyRow = (value) => h('div', { class: 'code-row' }, h('code', null, value), h('button', { class: 'btn btn-small', onclick: () => copyText(value) }, 'Kopieren'));
  const list = h('div');
  let info = await api('/api/dav/devices');
  const host = info.host;
  const create = () => {
    const name = h('input', { type: 'text', value: /iPhone/.test(navigator.userAgent) ? 'iPhone' : /iPad/.test(navigator.userAgent) ? 'iPad' : '', placeholder: 'z. B. iPhone, iPad, Thunderbird', maxlength: 100 });
    const pw = h('input', { type: 'password', autocomplete: 'current-password' });
    const submit = async () => {
      try {
        const r = await post('/api/dav/devices', { name: name.value, password: pw.value });
        m.close();
        info = { ...info, items: r.items };
        draw();
        showPassword(r.created);
      } catch (e) { errorToast(e); }
    };
    const m = modal('Gerätepasswort erstellen', h('div', null,
      h('p', null, 'Jedes Gerät bekommt ein eigenes Passwort. Geht ein Gerät verloren, widerrufen Sie nur dessen Passwort.'),
      field('Name des Geräts', name),
      field('Ihr Anmeldepasswort (zur Bestätigung)', pw)), {
      actions: [{ label: 'Abbrechen' }, { label: 'Erstellen', primary: true, onclick: () => { submit(); return false; } }],
    });
    pw.addEventListener('keydown', (e) => { if (e.key === 'Enter') submit(); });
    setTimeout(() => (name.value ? pw : name).focus(), 0);
  };
  const showPassword = (c) => {
    modal('Gerätepasswort für „' + c.name + '“', h('div', null,
      h('p', null, 'Tragen Sie dieses Passwort auf dem Gerät ein. Es wird nur jetzt angezeigt.'),
      h('div', { class: 'device-password' }, c.password),
      h('div', { class: 'btn-row' }, h('button', { class: 'btn', onclick: () => copyText(c.password) }, 'Kopieren')),
      h('dl', { class: 'device-facts' },
        h('dt', null, 'Server'), h('dd', null, h('code', null, host)),
        h('dt', null, 'Benutzername'), h('dd', null, h('code', null, info.username)),
        h('dt', null, 'Passwort'), h('dd', null, 'das Gerätepasswort oben'))), { actions: [{ label: 'Fertig', primary: true }] });
  };
  const revoke = async (d) => {
    if (!(await confirmDialog('Gerätepasswort widerrufen?', `„${d.name}“ kann danach Kalender und Kontakte nicht mehr abgleichen.`, { okLabel: 'Widerrufen', danger: true }))) return;
    try { info = { ...info, items: (await post(`/api/dav/devices/${d.id}/revoke`)).items }; draw(); toast('Widerrufen.', 'success'); } catch (e) { errorToast(e); }
  };
  const draw = () => mount(list,
    info.items.length ? h('ul', { class: 'passkey-list' }, info.items.map((d) => h('li', null,
      h('span', { class: 'device-info' },
        h('span', { class: 'passkey-name' }, icon('key', 16), ' ', d.name),
        h('small', { class: 'muted' }, d.last_used_at ? 'zuletzt verbunden ' + formatFullDate(d.last_used_at) : 'noch nicht verbunden'),
        h('small', { class: 'muted' }, 'erstellt ' + formatFullDate(d.created_at))),
      h('span', { class: 'passkey-actions' }, h('button', { class: 'btn btn-small btn-danger-outline', onclick: () => revoke(d) }, 'Widerrufen'))))) : h('p', { class: 'muted small' }, 'Noch kein Gerät eingerichtet.'),
    h('button', { class: 'btn btn-primary', onclick: create }, icon('plus', 16), 'Gerätepasswort erstellen'));
  draw();
  const steps = (...items) => h('ol', { class: 'howto' }, items.map((x) => h('li', null, x)));
  mount(el,
    card('Kalender und Kontakte auf dem Telefon',
      h('p', null, 'Termine und Kontakte gleichen sich mit iPhone, iPad, Mac, Android und Thunderbird ab – in beide Richtungen. Jedes Postfach erscheint als eigener Kalender.'),
      info.https ? null : h('p', { class: 'warn-text' }, icon('alert', 15), ' ', 'Diese Seite ist nicht verschlüsselt (http). Telefone verlangen für den Abgleich in der Regel https.'),
      field('Server-Adresse', copyRow(info.server)),
      field('Benutzername', copyRow(info.username)),
      h('h3', null, 'Geräte'),
      list),
    card('iPhone und iPad',
      h('p', null, 'Am einfachsten mit dem Einrichtungsprofil:'),
      steps(
        'Oben ein Gerätepasswort erstellen.',
        'Diese Seite auf dem iPhone in Safari öffnen und „Profil laden“ tippen.',
        'Einstellungen öffnen, „Profil geladen“ tippen und installieren. Bei der Frage nach dem Passwort das Gerätepasswort eingeben (einmal für Kalender, einmal für Kontakte).'),
      h('div', { class: 'btn-row' }, h('a', { class: 'btn', href: BASE + '/settings/dav.mobileconfig' }, icon('download', 16), 'Profil laden')),
      h('details', null, h('summary', null, 'Ohne Profil von Hand einrichten'),
        steps(
          'Einstellungen → Apps → Kalender → Kalenderaccounts → Account hinzufügen → Andere → CalDAV-Account hinzufügen.',
          h('span', null, 'Server: ', h('code', null, host), ', Benutzername: ', h('code', null, info.username), ', Passwort: das Gerätepasswort.'),
          'Für Kontakte genauso unter Apps → Kontakte → Accounts → Andere → CardDAV-Account hinzufügen.'))),
    card('Android, Mac und Thunderbird',
      h('ul', { class: 'howto' },
        h('li', null, h('strong', null, 'Android: '), 'App „DAVx⁵“ installieren, „Mit URL und Benutzername anmelden“ wählen und die Server-Adresse von oben eintragen.'),
        h('li', null, h('strong', null, 'Mac: '), 'Systemeinstellungen → Internetaccounts → Andere → CalDAV- bzw. CardDAV-Account, Accounttyp „Manuell“. Das Profil oben funktioniert auf dem Mac ebenfalls.'),
        h('li', null, h('strong', null, 'Thunderbird: '), 'Kalender → Neuer Kalender → Im Netzwerk; Adressbuch → Neues CardDAV-Adressbuch. Jeweils die Server-Adresse von oben.'))),
    card('Gut zu wissen',
      h('ul', { class: 'howto' },
        h('li', null, 'Zusagen und Absagen auf dem Telefon schickt MultiMailClient als Antwort an die einladende Person.'),
        h('li', null, 'Einladungen an andere verschickt das Telefon nicht. Termine mit Teilnehmenden bitte hier anlegen.'),
        h('li', null, 'Erinnerungen werden übernommen. Neue Kalender entstehen mit neuen Postfächern.'),
        h('li', null, 'Abonnierte Kalender (z. B. Feiertage) und die gelernten Adressen werden nicht abgeglichen.'))));
}

// ---------------------------------------------------------------- Textbausteine
// ---------------------------------------------------------------- Schlagworte und gespeicherte Suchen
async function tagsTab(el) {
  const [tagRows, s] = await Promise.all([api('/api/tags'), api('/api/searches')]);
  const tagList = h('div', { class: 'tag-admin' });
  const drawTags = (items) => {
    applyCounts({ tags: items });
    mount(tagList, items.length ? items.map((tag) => {
      const label = h('input', { type: 'text', value: tag.label, maxlength: 40 });
      const color = h('input', { type: 'color', value: tag.color });
      const save = async () => {
        try { drawTags((await post('/api/tags/' + tag.id, { label: label.value, color: color.value })).items); toast('Gespeichert.', 'success', 1500); } catch (e) { errorToast(e); }
      };
      label.addEventListener('change', save);
      color.addEventListener('change', save);
      return h('div', { class: 'tag-admin-row' }, color, label, h('code', { class: 'muted small', title: 'IMAP-Schlagwort auf dem Server' }, tag.keyword),
        h('a', { class: 'btn btn-small', href: '#/t/' + encodeURIComponent(tag.keyword) }, 'Anzeigen'),
        h('button', { class: 'icon-btn', title: 'Löschen', onclick: async () => {
          if (!(await confirmDialog('Schlagwort löschen?', `„${tag.label}“ verschwindet aus der Auswahl. An den Nachrichten auf dem Server bleibt es erhalten.`, { okLabel: 'Löschen', danger: true }))) return;
          try { drawTags((await post(`/api/tags/${tag.id}/delete`)).items); } catch (e) { errorToast(e); }
        } }, icon('trash', 16)));
    }) : h('p', { class: 'muted' }, 'Noch keine Schlagworte.'));
  };
  drawTags(tagRows.items);
  const newLabel = h('input', { type: 'text', placeholder: 'Neues Schlagwort, z. B. „Rechnung“', maxlength: 40 });
  const add = async () => {
    if (!newLabel.value.trim()) return;
    try { drawTags((await post('/api/tags', { label: newLabel.value })).items); newLabel.value = ''; } catch (e) { errorToast(e); }
  };
  newLabel.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); add(); } });

  const searchList = h('div', { class: 'tag-admin' });
  const drawSearches = (items) => {
    applyCounts({ searches: items });
    mount(searchList, items.length ? items.map((x) => {
      const name = h('input', { type: 'text', value: x.name, maxlength: 100 });
      const query = h('input', { type: 'text', value: x.query, maxlength: 1000 });
      const save = async () => {
        try { drawSearches((await post('/api/searches/' + x.id, { name: name.value, query: query.value })).items); toast('Gespeichert.', 'success', 1500); } catch (e) { errorToast(e); }
      };
      name.addEventListener('change', save);
      query.addEventListener('change', save);
      return h('div', { class: 'tag-admin-row search-row' }, icon('bookmark', 16), name, query,
        h('button', { class: 'icon-btn', title: 'Löschen', onclick: async () => {
          try { drawSearches((await post(`/api/searches/${x.id}/delete`)).items); } catch (e) { errorToast(e); }
        } }, icon('trash', 16)));
    }) : h('p', { class: 'muted' }, 'Noch keine gespeicherten Suchen. Suchen Sie in der Liste und klicken Sie auf das Lesezeichen neben dem Suchfeld.'));
  };
  drawSearches(s.items);

  mount(el,
    card('Schlagworte',
      h('p', { class: 'hint' }, 'Farbige Schlagworte für Nachrichten (Taste „t“). Sie werden als IMAP-Schlagwort auf dem Server gespeichert und sind damit auf allen Geräten sichtbar. Suche: tag:name'),
      tagList,
      h('div', { class: 'toolbar-row' }, newLabel, h('button', { class: 'btn', onclick: add }, icon('plus', 16), 'Hinzufügen'))),
    card('Gespeicherte Suchen',
      h('p', { class: 'hint' }, 'Erscheinen in der Seitenleiste mit der Zahl ungelesener Treffer. Suchbegriffe: von:, an:, betreff:, ist:ungelesen, ist:markiert, hat:anhang, hat:termin, tag:'),
      searchList));
}

/** Speicherplatz des Postfachs (sofern der Server ihn meldet). */
function quotaBar(a) {
  if (!a.quota_total) return null;
  const pct = Math.min(100, Math.round((a.quota_used / a.quota_total) * 100));
  return h('div', { class: 'quota' + (pct >= 90 ? ' full' : '') },
    h('div', { class: 'quota-track' }, h('div', { class: 'quota-fill', style: { width: pct + '%' } })),
    h('span', { class: 'small ' + (pct >= 90 ? 'error-text' : 'muted') }, `${formatSize(a.quota_used)} von ${formatSize(a.quota_total)} belegt (${pct} %)` + (pct >= 90 ? ' – bald voll: Papierkorb leeren oder große Anhänge löschen.' : '')));
}

async function snippetsTab(el) {
  let items = (await api('/api/snippets')).items;
  const listBox = h('div', { class: 'snippet-list' });
  const draw = () => mount(listBox, items.length ? items.map((s) => h('div', { class: 'contact-row' },
    icon(s.kind === 'template' ? 'file' : 'snippet', 18),
    h('div', { class: 'grow' }, h('strong', null, s.name, s.kind === 'template' ? h('span', { class: 'pill', style: 'margin-left:8px' }, 'Vorlage') : null),
      h('div', { class: 'muted small snippet-preview' }, s.kind === 'template' && s.subject ? 'Betreff: ' + s.subject + ' – ' : '', s.body_html.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 140))),
    s.shortcut ? h('kbd', { title: t('Im Text #' + s.shortcut + ' tippen und Tab drücken') }, '#' + s.shortcut) : null,
    h('button', { class: 'icon-btn', title: 'Bearbeiten', onclick: () => edit(s) }, icon('pen', 16)),
    h('button', { class: 'icon-btn', title: 'Löschen', onclick: async () => {
      if (!(await confirmDialog('Textbaustein löschen?', `„${s.name}“ wird gelöscht.`, { okLabel: 'Löschen', danger: true }))) return;
      try { items = (await post(`/api/snippets/${s.id}/delete`)).items; draw(); } catch (e) { errorToast(e); }
    } }, icon('trash', 16)))) : h('p', { class: 'muted' }, 'Noch keine Textbausteine oder Vorlagen.'));
  const edit = (s = null, kind = s?.kind || 'snippet') => {
    const isTpl = kind === 'template';
    const subj = h('input', { type: 'text', value: s?.subject || '', placeholder: 'z. B. Angebot {datum}', maxlength: 1000 });
    const toF = h('input', { type: 'text', value: s?.to || '', placeholder: 'optional, kommagetrennt', spellcheck: 'false' });
    const ccF = h('input', { type: 'text', value: s?.cc || '', placeholder: 'optional', spellcheck: 'false' });
    const name = h('input', { type: 'text', value: s?.name || '', placeholder: 'z. B. Terminbestätigung', maxlength: 100 });
    const shortcut = h('input', { type: 'text', value: s?.shortcut || '', placeholder: 'z. B. termin', maxlength: 40, spellcheck: 'false' });
    const box = h('div', { class: 'snippet-editor' });
    const dlg = modal(isTpl ? (s ? 'Vorlage bearbeiten' : 'Neue Vorlage') : (s ? 'Textbaustein bearbeiten' : 'Neuer Textbaustein'), h('div', null,
      h('div', { class: 'grid2' }, field('Name', name), field('Kürzel (optional)', shortcut, 'Im Text „#kürzel“ tippen und Tab drücken.')),
      isTpl ? h('div', null, field('Betreff', subj), h('div', { class: 'grid2' }, field('An', toF), field('Cc', ccF))) : null,
      h('div', { class: 'field' }, h('span', { class: 'field-label' }, 'Text'), box),
      h('p', { class: 'muted small' }, 'Platzhalter: {vorname} und {name} werden beim Einfügen mit dem ersten Empfänger gefüllt, {datum} mit dem heutigen Datum.')), {
      wide: true,
      actions: [{ label: 'Abbrechen' }, { label: 'Speichern', primary: true, onclick: async () => {
        const html = quill ? (quill.getText().trim() ? (typeof quill.getSemanticHTML === 'function' ? quill.getSemanticHTML() : quill.root.innerHTML) : '') : box.textContent;
        try {
          items = (await post(s ? `/api/snippets/${s.id}` : '/api/snippets', { name: name.value, shortcut: shortcut.value, body_html: html.replace(/&nbsp;/g, ' '), kind, subject: subj.value, to: toF.value, cc: ccF.value })).items;
          draw(); toast('Gespeichert.', 'success');
        } catch (e) { errorToast(e); return false; }
      } }],
    });
    let quill = null;
    if (window.Quill) {
      registerQuillFormats();
      quill = new window.Quill(box, { theme: 'snow', placeholder: 'Text des Bausteins …', modules: { toolbar: [['bold', 'italic', 'underline'], [{ list: 'ordered' }, { list: 'bullet' }], ['link'], ['clean']] } });
      labelQuill(quill, 'Text des Bausteins');
      if (s?.body_html) quill.clipboard.dangerouslyPasteHTML(s.body_html);
    }
    return dlg;
  };
  draw();
  mount(el, card('Textbausteine & Vorlagen',
    h('p', { class: 'muted' }, 'Wiederkehrende Texte – Antworten, Anfahrtsbeschreibungen, Bankverbindung. Beim Schreiben über den Knopf „Textbaustein“ einfügen oder per Kürzel: „#kürzel“ tippen und Tab drücken.'),
    h('p', { class: 'muted' }, 'Vorlagen bringen zusätzlich Betreff und Empfänger mit – etwa für den monatlichen Bericht an dieselben Leute. Sie stehen beim Schreiben im selben Menü.'),
    h('div', { class: 'toolbar-row' }, h('button', { class: 'btn btn-primary', onclick: () => edit() }, icon('plus', 16), 'Neuer Textbaustein'),
      h('button', { class: 'btn', onclick: () => edit(null, 'template') }, icon('plus', 16), 'Neue Vorlage')),
    listBox));
}
