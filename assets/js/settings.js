// MultiMailClient – Einstellungen: Konten, Allgemein, KI-Schnittstelle, Sicherheit, Aktualisierung, Protokoll.
import { signatureEditor } from './sigeditor.js';
import { h, icon, api, post, mount, toast, errorToast, BASE, confirmDialog, promptDialog, copyText, modal, formatFullDate, formatSize, LOCALE, t } from './lib.js';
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
  const fn = { accounts: accountsTab, general: generalTab, rules: rulesTab, ai: aiTab, security: securityTab, update: updateTab, unsubscribes: unsubscribesTab, audit: auditTab, devices: devicesTab, snippets: snippetsTab, tags: tagsTab, backup: backupTab, health: healthTab, booking: bookingTab }[tab] || accountsTab;
  Promise.resolve(fn(content, sub)).catch(errorToast);
}

const field = (label, input, hint) => h('label', { class: 'field' }, h('span', { class: 'field-label' }, label), input, hint ? h('small', { class: 'hint' }, hint) : null);
const check = (label, input, hint) => h('label', { class: 'check' }, input, h('span', null, label, hint ? h('small', { class: 'hint block' }, hint) : null));
const card = (title, ...children) => h('section', { class: 'card' }, title ? h('h2', null, title) : null, ...children);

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
  preset.addEventListener('change', () => applyPreset(preset.value));
  f.email.addEventListener('change', () => {
    const domain = f.email.value.split('@')[1]?.toLowerCase();
    if (!domain) return;
    f.name.placeholder = f.email.value;
    if (f.imap_host.value) return;
    const hit = Object.entries(PRESETS).find(([, p]) => (p[2] || []).includes(domain));
    if (hit) { preset.value = hit[0]; applyPreset(hit[0]); }
    else { f.imap_host.value = 'imap.' + domain; f.smtp_host.value = 'smtp.' + domain; }
  });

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
      isNew ? field('Anbieter', preset, 'Füllt die Serverdaten aus. Bei eigener Domain die Angaben des Hosters verwenden.') : null,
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
          theme: theme.value, density: density.value, images_default: images.value, mark_read_on_open: markRead.checked, sender_icons: senderIcons.checked, sync_interval: Number(interval.value),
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

// ---------------------------------------------------------------- Sicherheit
async function securityTab(el) {
  const cur = h('input', { type: 'password', autocomplete: 'current-password' });
  const nw = h('input', { type: 'password', autocomplete: 'new-password', minlength: 10 });
  const nw2 = h('input', { type: 'password', autocomplete: 'new-password' });
  const totpBox = h('div');
  const drawTotp = () => {
    if (state.user.totp_enabled) {
      const pw = h('input', { type: 'password', autocomplete: 'current-password' });
      mount(totpBox, h('p', { class: 'ok-text' }, icon('check', 16), ' Zwei-Faktor-Anmeldung ist aktiv.'),
        field('Passwort zum Abschalten', pw),
        h('button', { class: 'btn btn-danger-outline', onclick: async () => {
          try { await post('/api/security/totp/disable', { password: pw.value }); state.user.totp_enabled = false; drawTotp(); toast('Zwei-Faktor-Anmeldung abgeschaltet.', 'success'); } catch (e) { errorToast(e); }
        } }, 'Abschalten'));
    } else {
      mount(totpBox, h('p', { class: 'muted' }, 'Schützen Sie den Zugang zusätzlich mit einem Code aus einer Authenticator-App (z. B. Aegis, 2FAS, Google Authenticator).'),
        h('button', { class: 'btn', onclick: setupTotp }, 'Einrichten'));
    }
  };
  const setupTotp = async () => {
    try {
      const r = await post('/api/security/totp/setup');
      const code = h('input', { type: 'text', inputmode: 'numeric', autocomplete: 'one-time-code', placeholder: '123456' });
      let qrImg = null;
      if (window.qrcode) {
        const qr = window.qrcode(0, 'M'); qr.addData(r.uri); qr.make();
        qrImg = h('img', { src: qr.createDataURL(5, 8), alt: 'QR-Code', class: 'qr' });
      }
      mount(totpBox, h('p', null, 'Scannen Sie den QR-Code mit Ihrer Authenticator-App oder geben Sie den Schlüssel ein:'),
        qrImg, h('div', { class: 'code-row' }, h('code', null, r.secret), h('button', { class: 'btn btn-small', onclick: () => copyText(r.secret) }, 'Kopieren')),
        field('Code aus der App', code),
        h('button', { class: 'btn btn-primary', onclick: async () => {
          try { await post('/api/security/totp/enable', { code: code.value }); state.user.totp_enabled = true; drawTotp(); toast('Zwei-Faktor-Anmeldung aktiviert.', 'success'); } catch (e) { errorToast(e); }
        } }, 'Aktivieren'));
    } catch (e) { errorToast(e); }
  };
  mount(el,
    card('Passwort ändern',
      field('Aktuelles Passwort', cur), field('Neues Passwort (mind. 10 Zeichen)', nw), field('Neues Passwort wiederholen', nw2),
      h('button', { class: 'btn btn-primary', onclick: async () => {
        if (nw.value !== nw2.value) { toast('Die Passwörter stimmen nicht überein.', 'error'); return; }
        try { await post('/api/security/password', { current: cur.value, new: nw.value }); cur.value = nw.value = nw2.value = ''; toast('Passwort geändert.', 'success'); } catch (e) { errorToast(e); }
      } }, 'Passwort ändern')),
    card('Zwei-Faktor-Anmeldung', totpBox),
    passkeyCard(),
    sessionsCard(),
    smimeCard(),
    pgpCard(),
    spamCard(),
    card('Schutz vor schädlichen E-Mails',
      h('ul', { class: 'bullets' },
        h('li', null, 'HTML-Mails werden serverseitig bereinigt (Skripte, Formulare, Ereignis-Attribute und gefährliche Links werden entfernt).'),
        h('li', null, 'Die Anzeige erfolgt in einem abgeschotteten Rahmen ohne Skriptausführung, zusätzlich abgesichert durch eine strenge Content-Security-Policy.'),
        h('li', null, 'Externe Bilder werden standardmäßig blockiert (kein Tracking).'),
        h('li', null, 'Anhänge werden immer heruntergeladen statt im Browser ausgeführt.'))));
  drawTotp();
}

/** Angemeldete Geräte: Liste mit „Abmelden“ je Gerät und für alle anderen. */
function sessionsCard() {
  const box = h('div');
  const ago = (iso) => {
    const min = Math.round((Date.now() - new Date(iso).getTime()) / 60000);
    if (min < 5) return 'gerade aktiv';
    if (min < 60) return `vor ${min} Minuten aktiv`;
    if (min < 1440) return `vor ${Math.round(min / 60)} Stunden aktiv`;
    return `zuletzt aktiv am ${new Date(iso).toLocaleDateString(LOCALE, { day: '2-digit', month: '2-digit', year: 'numeric' })}`;
  };
  const draw = async () => {
    let items;
    try { items = (await api('/api/security/sessions')).items; } catch (e) { errorToast(e); return; }
    const others = items.filter((s) => !s.current);
    mount(box,
      h('p', { class: 'muted' }, 'Hier sind Sie gerade angemeldet. Kennen Sie ein Gerät nicht, melden Sie es ab und ändern Sie Ihr Passwort.'),
      h('ul', { class: 'session-list' }, items.map((s) => h('li', null,
        h('span', { class: 'session-icon' }, icon(s.mobile ? 'phone' : 'monitor', 18)),
        h('div', { class: 'session-main' },
          h('div', null, h('b', null, s.browser), s.os ? h('span', null, ' · ', s.os) : null, s.current ? h('span', { class: 'badge badge-ok' }, 'Dieses Gerät') : null),
          h('div', { class: 'muted small' }, h('span', null, s.current ? 'gerade aktiv' : ago(s.last_seen_at)), s.ip ? h('span', null, ' · ', s.ip) : null)),
        s.current ? null : h('button', { class: 'btn btn-small', onclick: async () => {
          try { await post(`/api/security/sessions/${s.id}/revoke`); toast('Abgemeldet.', 'success'); draw(); } catch (e) { errorToast(e); }
        } }, 'Abmelden')))),
      others.length > 1 ? h('button', { class: 'btn btn-danger-outline', onclick: async () => {
        if (!(await confirmDialog('Alle anderen Geräte abmelden?', 'Dort muss man sich danach neu anmelden. Dieses Gerät bleibt angemeldet.', { okLabel: 'Abmelden', danger: true }))) return;
        try { const r = await post('/api/security/sessions/others/revoke'); toast(`${r.count} Gerät(e) abgemeldet.`, 'success'); draw(); } catch (e) { errorToast(e); }
      } }, 'Alle anderen abmelden') : null);
  };
  draw();
  return card('Angemeldete Geräte', box);
}

// S/MIME: eigenes Zertifikat je Konto, Zertifikate anderer
const smDate = (d) => new Date(d + 'T12:00:00').toLocaleDateString(LOCALE, { day: '2-digit', month: '2-digit', year: 'numeric' });
function smimeCard() {
  const box = h('div');
  const pickFile = (accept, cb) => {
    const inp = h('input', { type: 'file', accept, hidden: true, onchange: () => { if (inp.files[0]) cb(inp.files[0]); inp.remove(); } });
    document.body.append(inp);
    inp.click();
  };
  const upload = async (url, file, extra = {}) => {
    const fd = new FormData();
    fd.append('file', file);
    for (const [k, v] of Object.entries(extra)) fd.append(k, v);
    return api(url, { method: 'POST', form: fd });
  };
  const importDialog = (acc, draw) => {
    let file = null;
    const fileLabel = h('span', { class: 'muted' }, 'Keine Datei gewählt');
    const pw = h('input', { type: 'password', autocomplete: 'off' });
    modal(`S/MIME-Zertifikat für ${acc.email}`, h('div', null,
      h('p', { class: 'muted small' }, 'Wählen Sie die Zertifikatsdatei (.p12 oder .pfx) mit privatem Schlüssel, wie Sie sie von Ihrer Zertifizierungsstelle oder aus Thunderbird/Outlook exportiert bekommen.'),
      h('div', { class: 'field' }, h('span', { class: 'field-label' }, 'Datei'),
        h('div', { class: 'row-gap' }, h('button', { class: 'btn btn-small', onclick: () => pickFile('.p12,.pfx,application/x-pkcs12', (f) => { file = f; fileLabel.textContent = f.name; }) }, 'Datei wählen …'), fileLabel)),
      field('Passwort der Datei', pw),
      h('p', { class: 'muted small' }, 'Der private Schlüssel wird mit dem Schlüssel dieser Installation verschlüsselt gespeichert; das Passwort der Datei wird nicht gespeichert. Wer Zugriff auf den Server und dessen Konfiguration hat, könnte damit in Ihrem Namen signieren – laden Sie das Zertifikat nur hoch, wenn Sie dem Server vertrauen.')), {
      actions: [{ label: 'Abbrechen' }, { label: 'Hochladen', primary: true, onclick: async () => {
        if (!file) { toast('Bitte eine Datei wählen.', 'error'); return false; }
        try { draw(await upload(`/api/smime/${acc.id}/import`, file, { password: pw.value })); toast('Zertifikat gespeichert. Neue Mails dieses Kontos werden signiert.', 'success'); return true; } catch (e) { errorToast(e); return false; }
      } }],
    });
  };
  const draw = (r) => {
    if (!r.available) { mount(box, h('p', { class: 'muted' }, 'Auf diesem Server fehlt die PHP-Erweiterung „openssl“ – S/MIME ist nicht verfügbar.')); return; }
    const accRows = r.accounts.map((x) => {
      const acc = state.accounts.find((a) => a.id === x.account_id);
      if (!acc) return null;
      const id = x.identity;
      return h('li', { class: 'booking-item' },
        h('div', { class: 'booking-main' },
          h('div', null, h('b', null, acc.email)),
          id ? h('div', { class: 'small ' + (id.expired ? 'error-text' : 'muted') }, id.subject, id.issuer ? ` · ausgestellt von ${id.issuer}` : '', id.not_after ? (id.expired ? ` · abgelaufen am ${smDate(id.not_after)}` : ` · gültig bis ${smDate(id.not_after)}`) : '')
            : h('div', { class: 'small muted' }, 'Kein Zertifikat'),
          id ? h('label', { class: 'check inline small' }, h('input', { type: 'checkbox', checked: id.sign_default, onchange: async (e) => {
            try { draw(await post(`/api/smime/${acc.id}/default`, { on: e.target.checked })); } catch (err) { errorToast(err); }
          } }), h('span', null, 'Neue Mails automatisch signieren')) : null),
        h('div', { class: 'booking-actions' },
          h('button', { class: 'btn btn-small', onclick: () => importDialog(acc, draw) }, id ? 'Ersetzen' : 'Zertifikat hochladen'),
          id ? h('button', { class: 'btn btn-small', onclick: async () => {
            if (!(await confirmDialog('Zertifikat entfernen?', `Mails von ${acc.email} werden dann nicht mehr signiert, und verschlüsselte Mails an dieses Konto sind hier nicht mehr lesbar.`, { okLabel: 'Entfernen', danger: true }))) return;
            try { draw(await post(`/api/smime/${acc.id}/delete`)); toast('Zertifikat entfernt.', 'success'); } catch (e) { errorToast(e); }
          } }, 'Entfernen') : null));
    });
    const SOURCE = {
      own: 'Ihr eigenes Zertifikat', manual: 'von Ihnen hinzugefügt', confirmed: 'von Ihnen bestätigt',
      ca: 'aus signierter Mail, Aussteller geprüft', legacy: 'vor Version 1.12.1 ohne Prüfung übernommen – bitte Fingerabdruck prüfen',
    };
    const certRows = r.certs.map((c) => h('li', { class: 'booking-item' + (c.source === 'legacy' ? ' smime-legacy' : '') },
      h('div', { class: 'booking-main' }, h('div', null, h('b', null, c.email), c.subject ? h('span', { class: 'muted' }, ' · ' + c.subject) : null),
        h('div', { class: 'small ' + (c.expired ? 'error-text' : 'muted') }, c.not_after ? (c.expired ? `abgelaufen am ${smDate(c.not_after)}` : `gültig bis ${smDate(c.not_after)}`) : '',
          c.issuer ? ` · ausgestellt von ${c.issuer}` : ''),
        h('div', { class: 'small ' + (c.source === 'legacy' ? 'warn-text' : 'muted') }, SOURCE[c.source] || c.source),
        c.changed_at ? h('div', { class: 'small warn-text' }, `Zertifikat gewechselt am ${smDate(c.changed_at)}`) : null,
        h('div', { class: 'small muted smime-fp' }, 'Fingerabdruck: ', h('code', null, c.fingerprint))),
      h('div', { class: 'booking-actions' }, h('button', { class: 'btn btn-small', onclick: async () => {
        try { draw(await post(`/api/smime/certs/${c.id}/delete`)); } catch (e) { errorToast(e); }
      } }, 'Vergessen'))));
    const candRows = r.candidates.map((c) => h('li', { class: 'booking-item' },
      h('div', { class: 'booking-main' },
        h('div', null, h('b', null, c.email), c.subject ? h('span', { class: 'muted' }, ' · ' + c.subject) : null),
        h('div', { class: 'small muted' }, c.ca_trusted ? `ausgestellt von ${c.issuer}` : `selbst ausgestellt oder Aussteller unbekannt${c.issuer ? ' (' + c.issuer + ')' : ''}`,
          c.not_after ? ` · gültig bis ${smDate(c.not_after)}` : ''),
        c.replaces ? h('div', { class: 'small error-text' }, 'Weicht vom gespeicherten Zertifikat ab. Übernehmen Sie es nur, wenn die Person bestätigt, dass sie ein neues hat – sonst könnte jemand ihre Adresse fälschen.') : null,
        h('div', { class: 'small muted smime-fp' }, 'Fingerabdruck: ', h('code', null, c.fingerprint))),
      h('div', { class: 'booking-actions' },
        h('button', { class: 'btn btn-small', onclick: async () => {
          if (!(await confirmDialog('Zertifikat übernehmen?', `Vergleichen Sie den Fingerabdruck mit ${c.email}, etwa am Telefon. Danach werden Mails an diese Adresse damit verschlüsselt.`, { okLabel: 'Übernehmen' }))) return;
          try { draw(await post(`/api/smime/candidates/${c.id}/confirm`)); toast('Zertifikat übernommen.', 'success'); } catch (e) { errorToast(e); }
        } }, 'Übernehmen'),
        h('button', { class: 'btn btn-small', onclick: async () => {
          try { draw(await post(`/api/smime/candidates/${c.id}/delete`)); } catch (e) { errorToast(e); }
        } }, 'Verwerfen'))));
    mount(box,
      h('p', { class: 'muted small' }, 'Mit einem S/MIME-Zertifikat werden Ihre Mails digital signiert (Empfänger sehen, dass sie unverändert von Ihnen stammen) und auf Wunsch verschlüsselt. Verschlüsselte Mails an Ihr Konto werden hier lesbar – aber nicht an die KI-Schnittstelle weitergegeben.'),
      h('ul', { class: 'booking-list' }, accRows),
      h('h3', { class: 'card-sub' }, 'Zertifikate Ihrer Kontakte'),
      h('p', { class: 'muted small' }, 'Zum Verschlüsseln braucht es das Zertifikat jedes Empfängers. Aus signierten Mails wird es automatisch übernommen, wenn eine bekannte Zertifizierungsstelle es für genau die Absenderadresse ausgestellt hat. Selbst ausgestellte oder geänderte Zertifikate erscheinen als Vorschlag zum Bestätigen.'),
      candRows.length ? h('div', { class: 'banner banner-news column' }, h('strong', null, 'Zur Bestätigung'), h('ul', { class: 'booking-list' }, candRows)) : null,
      certRows.length ? h('ul', { class: 'booking-list' }, certRows) : h('p', { class: 'muted' }, 'Noch keine.'),
      h('button', { class: 'btn btn-small', onclick: () => pickFile('.cer,.crt,.pem,.der', async (f) => {
        try { draw(await upload('/api/smime/certs/import', f)); toast('Zertifikat übernommen.', 'success'); } catch (e) { errorToast(e); }
      }) }, icon('plus', 15), 'Zertifikat hinzufügen'));
  };
  api('/api/smime').then(draw).catch(errorToast);
  return card('S/MIME (Signieren und Verschlüsseln)', box);
}

// PGP: öffentliche Schlüssel der Empfänger (Verschlüsseln beim Senden)
function pgpCard() {
  const box = h('div');
  const SOURCE = { manual: 'von Ihnen hinzugefügt', wkd: 'aus dem Web Key Directory der Domain' };
  const addDialog = (draw) => {
    const ta = h('textarea', { rows: 8, placeholder: '-----BEGIN PGP PUBLIC KEY BLOCK-----', spellcheck: 'false', class: 'mono' });
    const lookup = h('input', { type: 'email', placeholder: 'name@example.org' });
    const dlg = modal('PGP-Schlüssel hinzufügen', h('div', null,
      field('Öffentlichen Schlüssel einfügen', ta, 'Oder eine Datei (.asc, .gpg, .pgp) wählen:'),
      h('button', { class: 'btn btn-small', onclick: () => {
        const inp = h('input', { type: 'file', accept: '.asc,.gpg,.pgp,.key,.txt', hidden: true, onchange: async () => {
          const f = inp.files[0]; inp.remove();
          if (!f) return;
          const fd = new FormData(); fd.append('file', f);
          try { const r = await api('/api/pgp/import', { method: 'POST', form: fd }); draw(r); toast(`Schlüssel gespeichert für ${r.saved.map((x) => x.email).join(', ')}.`, 'success'); dlg.close(); } catch (e) { errorToast(e); }
        } });
        document.body.append(inp); inp.click();
      } }, 'Datei wählen …'),
      h('h3', { class: 'card-sub' }, 'Oder im Web Key Directory suchen'),
      h('div', { class: 'row-gap' }, lookup, h('button', { class: 'btn btn-small', onclick: async () => {
        if (!lookup.value.trim()) return;
        try {
          const r = await post('/api/pgp/lookup', { emails: [lookup.value.trim()] });
          draw(r);
          if (r.found.length) { toast(`Schlüssel gefunden und gespeichert: ${r.found[0].fingerprint}`, 'success', 6000); dlg.close(); }
          else toast('Die Domain veröffentlicht für diese Adresse keinen Schlüssel.', 'error');
        } catch (e) { errorToast(e); }
      } }, 'Suchen')),
      h('p', { class: 'muted small' }, 'Viele Anbieter (etwa Proton, Posteo, mailbox.org) veröffentlichen die Schlüssel ihrer Kunden so. Vergleichen Sie den Fingerabdruck trotzdem einmal mit der Person.')), {
      actions: [{ label: 'Schließen' }, { label: 'Speichern', primary: true, onclick: async () => {
        if (!ta.value.trim()) { toast('Bitte einen Schlüssel einfügen.', 'error'); return false; }
        try { const r = await post('/api/pgp/import', { key: ta.value }); draw(r); toast(`Schlüssel gespeichert für ${r.saved.map((x) => x.email).join(', ')}.`, 'success'); return true; } catch (e) { errorToast(e); return false; }
      } }],
    });
  };
  const draw = (r) => {
    mount(box,
      h('p', { class: 'muted small' }, 'Mails an Empfänger mit hinterlegtem öffentlichem PGP-Schlüssel lassen sich beim Schreiben mit dem Schlüssel-Knopf verschlüsseln (PGP/MIME, lesbar mit Thunderbird, Proton, Mailvelope, GnuPG). Liegt auch Ihr eigener öffentlicher Schlüssel hier, wird die Kopie in „Gesendet“ zusätzlich an Sie verschlüsselt. Private PGP-Schlüssel gehören nicht auf den Server: Signieren und Entschlüsseln mit PGP gibt es hier deshalb nicht.'),
      r.keys.length ? h('ul', { class: 'booking-list' }, r.keys.map((k) => h('li', { class: 'booking-item' },
        h('div', { class: 'booking-main' },
          h('div', null, h('b', null, k.email), k.user_id ? h('span', { class: 'muted' }, ' · ' + k.user_id) : null),
          h('div', { class: 'small ' + (k.expired ? 'error-text' : 'muted') }, k.algo, k.expires ? (k.expired ? ` · abgelaufen am ${smDate(k.expires)}` : ` · gültig bis ${smDate(k.expires)}`) : '', ' · ', SOURCE[k.source] || k.source),
          h('div', { class: 'small muted smime-fp' }, 'Fingerabdruck: ', h('code', null, k.fingerprint))),
        h('div', { class: 'booking-actions' }, h('button', { class: 'btn btn-small', onclick: async () => {
          try { draw(await post(`/api/pgp/${k.id}/delete`)); } catch (e) { errorToast(e); }
        } }, 'Vergessen')))))
        : h('p', { class: 'muted' }, 'Noch keine Schlüssel.'),
      h('button', { class: 'btn btn-small', onclick: () => addDialog(draw) }, icon('plus', 15), 'Schlüssel hinzufügen'));
  };
  api('/api/pgp').then(draw).catch(errorToast);
  return card('PGP (Verschlüsseln)', box);
}

// Lernender Spamfilter
function spamCard() {
  const box = h('div');
  const draw = async () => {
    let st;
    try { st = await api('/api/spam'); } catch (e) { errorToast(e); return; }
    const on = state.settings.spam_learning !== false;
    const cb = h('input', { type: 'checkbox', checked: on, onchange: async (e) => {
      try { const r = await post('/api/settings', { spam_learning: e.target.checked }); state.settings = r.settings; toast(e.target.checked ? 'Spamfilter eingeschaltet.' : 'Spamfilter ausgeschaltet.', 'success'); draw(); } catch (err) { errorToast(err); }
    } });
    const need = Math.max(0, 10 - st.spam) + Math.max(0, 10 - st.ham);
    mount(box,
      check('Aus „Als Spam verschieben“ und „Kein Spam“ lernen', cb, 'Neue Post im Posteingang landet automatisch im Spam-Ordner, wenn der Absender schon einmal Spam geschickt hat oder die Nachricht typischem Spam sehr ähnlich ist. Absender, die Sie als „Kein Spam“ markiert oder selbst angeschrieben haben, landen nie im Spam. Die Filterregeln laufen vorher.'),
      on ? h('p', { class: 'muted small' },
        `Gelernt: ${st.spam} Spam, ${st.ham} erwünscht · ${st.senders_spam} Absender als Spam bekannt, ${st.senders_ham} als erwünscht.`,
        h('br'),
        st.active ? 'Inhaltsprüfung ist aktiv.' : `Inhaltsprüfung startet nach je 10 Beispielen (noch ${need}). Bekannte Spam-Absender werden schon jetzt aussortiert.`,
        st.auto ? h('span', null, h('br'), `Bisher automatisch aussortiert: ${st.auto}` + (st.last ? ', zuletzt ' + formatFullDate(st.last) : '') + '.') : null) : null,
      on && (st.spam || st.ham) ? h('button', { class: 'link-btn', onclick: async () => {
        if (!(await confirmDialog('Gelerntes vergessen?', 'Der Spamfilter fängt danach von vorn an. Nachrichten bleiben, wo sie sind.', { okLabel: 'Vergessen', danger: true }))) return;
        try { await post('/api/spam/reset'); toast('Gelerntes gelöscht.', 'success'); draw(); } catch (e) { errorToast(e); }
      } }, 'Gelerntes vergessen …') : null);
  };
  draw();
  return card('Lernender Spamfilter', box);
}

// Passkeys: Anmeldung per Fingerabdruck, Gesicht oder Geräte-PIN
const b64u = (buf) => btoa(String.fromCharCode(...new Uint8Array(buf))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
const fromB64u = (s) => Uint8Array.from(atob(s.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((s.length + 3) % 4)), (c) => c.charCodeAt(0));

function passkeyCard() {
  const box = h('div');
  const supported = !!(window.PublicKeyCredential && window.isSecureContext);
  const askPassword = (title, text, okLabel) => new Promise((resolve) => {
    let done = false;
    const pw = h('input', { type: 'password', autocomplete: 'current-password' });
    const finish = (v) => { if (!done) { done = true; resolve(v); } };
    const m = modal(title, h('div', null, h('p', null, text), field('Ihr Passwort', pw)), {
      actions: [
        { label: 'Abbrechen', onclick: () => finish(null) },
        { label: okLabel, primary: true, onclick: () => finish(pw.value) },
      ],
      onClose: () => finish(null),
    });
    pw.addEventListener('keydown', (e) => { if (e.key === 'Enter') { finish(pw.value); m.close(); } });
  });
  const add = async () => {
    const pw = await askPassword('Passkey hinzufügen', 'Zur Sicherheit bitte Ihr Passwort eingeben. Danach fragt Ihr Gerät nach Fingerabdruck, Gesicht oder PIN.', 'Weiter');
    if (pw === null) return;
    try {
      const o = await post('/api/security/passkeys/options', { password: pw });
      const cred = await navigator.credentials.create({ publicKey: {
        ...o,
        challenge: fromB64u(o.challenge),
        user: { ...o.user, id: fromB64u(o.user.id) },
        excludeCredentials: o.excludeCredentials.map((c) => ({ ...c, id: fromB64u(c.id) })),
      } });
      const guess = /iPhone|iPad/.test(navigator.userAgent) ? 'iPhone/iPad' : /Android/.test(navigator.userAgent) ? 'Android' : /Mac/.test(navigator.userAgent) ? 'Mac' : /Windows/.test(navigator.userAgent) ? 'Windows' : 'Passkey';
      await post('/api/security/passkeys', {
        name: guess,
        clientDataJSON: b64u(cred.response.clientDataJSON),
        attestationObject: b64u(cred.response.attestationObject),
      });
      toast('Passkey eingerichtet.', 'success');
      draw();
    } catch (e) {
      if (e && e.name === 'NotAllowedError') toast('Abgebrochen.', 'info');
      else if (e && e.name === 'InvalidStateError') toast('Dieser Passkey ist schon eingerichtet.', 'error');
      else errorToast(e);
    }
  };
  const remove = async (k) => {
    const pw = await askPassword('Passkey entfernen', `„${k.name}“ wird entfernt. Damit ist keine Anmeldung mehr möglich. Den Eintrag auf dem Gerät können Sie danach dort löschen.`, 'Entfernen');
    if (pw === null) return;
    try { await post(`/api/security/passkeys/${k.id}/delete`, { password: pw }); toast('Passkey entfernt.', 'success'); draw(); } catch (e) { errorToast(e); }
  };
  const rename = async (k) => {
    const name = await promptDialog('Passkey umbenennen', 'Name', k.name);
    if (!name) return;
    try { await post(`/api/security/passkeys/${k.id}/rename`, { name }); draw(); } catch (e) { errorToast(e); }
  };
  const draw = async () => {
    let items = [];
    try { items = (await api('/api/security/passkeys')).items; } catch (e) { errorToast(e); }
    mount(box,
      h('p', { class: 'muted' }, 'Mit einem Passkey melden Sie sich per Fingerabdruck, Gesicht oder Geräte-PIN an – ohne Passwort und ohne Code. Passkeys lassen sich nicht abfischen: Sie funktionieren nur auf dieser Adresse.'),
      items.length ? h('ul', { class: 'passkey-list' }, items.map((k) => h('li', null,
        h('span', { class: 'passkey-name' }, icon('key', 16), ' ', k.name),
        h('small', { class: 'muted' }, 'eingerichtet ' + formatFullDate(k.created_at) + (k.last_used_at ? ' · zuletzt benutzt ' + formatFullDate(k.last_used_at) : ' · noch nicht benutzt')),
        h('span', { class: 'passkey-actions' },
          h('button', { class: 'btn btn-small', onclick: () => rename(k) }, 'Umbenennen'),
          h('button', { class: 'btn btn-small btn-danger-outline', onclick: () => remove(k) }, 'Entfernen'))))) : null,
      supported
        ? h('button', { class: 'btn', onclick: add }, icon('plus', 16), ' Passkey hinzufügen')
        : h('p', { class: 'muted small' }, 'Dieser Browser unterstützt hier keine Passkeys. Passkeys brauchen eine verschlüsselte Verbindung (https).'));
  };
  draw();
  return card('Passkeys', box);
}

// ---------------------------------------------------------------- Aktualisierung (Self-Updater)
const PRIVACY_TEXT = [
  'Bei der Suche nach Updates und beim Herunterladen einer neuen Fassung werden Daten an update.loheide.cloud übertragen. Übermittelt werden:',
  ['der bei Ihnen installierte Stand, damit die Gegenstelle weiß, was neu ist', 'technisch bedingt: Ihre IP-Adresse, Datum und Uhrzeit des Abrufs'],
  'Zweck: Bereitstellung der Aktualisierung.',
  'Nicht übertragen werden Inhalte aus diesem Programm: keine Dokumente, keine Datenbank, keine Eingaben. Die Verbindung ist verschlüsselt.',
];

let pollTimer = null;

async function updateTab(el) {
  clearInterval(pollTimer);
  const info = await api('/admin/update/info');
  const channelSel = h('select', null, info.channels.map((c) => h('option', { value: c, selected: c === info.channel }, c === 'stable' ? 'stable (empfohlen)' : c)));
  const result = h('div', { class: 'update-result' });
  const progressBox = h('div', { class: 'update-progress', hidden: true });
  const checkBtn = h('button', { class: 'btn btn-primary' }, icon('refresh', 16), 'Nach Updates suchen');

  channelSel.addEventListener('change', async () => {
    try { await post('/admin/update/channel', { channel: channelSel.value }); toast('Kanal gespeichert.', 'success'); mount(result); } catch (e) { errorToast(e); channelSel.value = info.channel; }
  });

  checkBtn.addEventListener('click', async () => {
    checkBtn.disabled = true;
    mount(result, h('div', { class: 'muted' }, h('div', { class: 'spinner tiny' }), ' Prüfe …'));
    try {
      const r = await post('/admin/update/check');
      drawCheck(r);
    } catch (e) {
      mount(result, h('div', { class: 'banner banner-error' }, icon('alert', 18), h('span', null, e.message)));
    }
    checkBtn.disabled = false;
  });

  const drawCheck = (r) => {
    if (!r.has_update) {
      mount(result, h('div', { class: 'banner banner-ok' }, icon('check', 18),
        h('span', null, r.remembered_sha ? `Stand gemerkt (${r.latest_short}). Ihre Installation gilt damit als aktuell.` : 'Sie verwenden die neueste Fassung.')));
      return;
    }
    const facts = [];
    if (r.version) facts.push('Version ' + r.version);
    if (r.latest_short) facts.push('Stand ' + r.latest_short);
    if (r.released_at) facts.push('veröffentlicht ' + formatFullDate(r.released_at));
    const behind = r.versions_behind ? `${r.versions_behind} Version(en) zurück` : null;
    const switchNote = r.channel_switch ? h('p', { class: 'muted small' },
      r.channel_switch.direction === 'back'
        ? `Kanalwechsel von „${r.channel_switch.from_channel}“ zurück zu „${r.channel_switch.to_channel}“: Der Zielstand ist älter als der laufende – das ist hier normal.`
        : `Kanalwechsel von „${r.channel_switch.from_channel}“ zu „${r.channel_switch.to_channel}“.`) : null;
    const preview = r.changelog_preview && r.changelog_preview.entries.length ? h('div', { class: 'changelog-preview' },
      h('h3', null, 'Was ist neu?'),
      r.changelog_preview.entries.map((e) => h('div', { class: 'cl-entry' }, h('h4', null, e.heading || e.version || ''), h('div', { class: 'md', html: e.html }))),
      !r.changelog_preview.complete ? h('p', { class: 'small' }, 'Gekürzt – ', h('a', { href: r.changelog_url, target: '_blank', rel: 'noopener noreferrer' }, 'vollständiges Änderungsprotokoll'), '.') : null) : null;
    mount(result,
      h('div', { class: 'banner banner-info column' },
        h('strong', null, 'Neue Version verfügbar'),
        facts.length ? h('div', null, facts.join(' · ')) : null,
        behind ? h('div', { class: 'muted small' }, behind) : null,
        switchNote,
        h('button', { class: 'btn btn-primary', onclick: install }, icon('download', 16), 'Jetzt aktualisieren')),
      preview);
  };

  const drawProgress = (p) => {
    progressBox.hidden = false;
    const failed = p.step === 'error' || p.pct < 0;
    mount(progressBox,
      h('div', { class: 'progress' + (failed ? ' failed' : '') }, h('div', { class: 'bar', style: { width: (failed ? 100 : p.pct) + '%' } })),
      h('div', { class: failed ? 'error-text' : 'muted' }, failed ? 'Fehler: ' + p.text : `${p.pct} % – ${p.text}`));
  };

  const poll = () => {
    clearInterval(pollTimer);
    pollTimer = setInterval(async () => {
      if (!document.body.contains(progressBox)) { clearInterval(pollTimer); return; }
      try {
        const p = await api('/admin/update/progress');
        drawProgress(p);
        if (p.step === 'done' || p.step === 'error' || (!p.running && p.step !== 'starting')) {
          clearInterval(pollTimer);
          if (p.step === 'done') {
            toast('Aktualisierung abgeschlossen – die Seite wird neu geladen.', 'success', 3000);
            setTimeout(() => location.reload(), 2500);
          }
        }
      } catch { /* während des Updates kann ein Aufruf scheitern – weiter pollen */ }
    }, 2000);
  };

  async function install() {
    if (!(await confirmDialog('Jetzt aktualisieren?', 'Während der Aktualisierung (meist unter einer Minute) zeigt die Anwendung eine Wartungsseite. Ihre Daten bleiben erhalten.', { okLabel: 'Aktualisieren' }))) return;
    drawProgress({ pct: 0, step: 'starting', text: 'Wird gestartet …' });
    mount(result);
    poll();
    // Der Ablauf läuft serverseitig weiter; diese Anfrage darf auch abbrechen.
    post('/admin/update/install').catch((e) => { if (e.status === 409 || e.status === 403) errorToast(e); });
  }

  const migRows = info.migrations.map((m) => h('tr', null, h('td', null, h('code', null, m.name)),
    h('td', null, m.applied ? h('span', { class: 'ok-text' }, 'angewendet') : h('span', { class: 'warn-text' }, 'offen')),
    h('td', { class: 'muted small' }, m.applied_at || '')));
  const pending = info.migrations.filter((m) => !m.applied).length;

  mount(el,
    card('Aktualisierung',
      h('div', { class: 'version-line' },
        h('div', null, h('div', { class: 'muted small' }, 'Installiert'), h('strong', { class: 'big' }, info.release), info.short ? h('code', null, info.short) : h('span', { class: 'muted small' }, ' (Stand noch unbekannt)')),
        h('div', null, h('div', { class: 'muted small' }, 'Kanal'), channelSel)),
      h('div', { class: 'actions' }, checkBtn),
      h('div', { class: 'privacy-note' },
        h('p', null, PRIVACY_TEXT[0]),
        h('ul', null, PRIVACY_TEXT[1].map((item) => h('li', null, item))),
        h('p', null, PRIVACY_TEXT[2]),
        h('p', null, PRIVACY_TEXT[3]),
        h('p', null, 'Zugriffe auf die Update-Endpunkte werden serverseitig 400 Tage aufbewahrt, danach gelöscht.'),
        info.privacy_url ? h('p', null, 'Weitere Informationen in der ', h('a', { href: info.privacy_url, target: '_blank', rel: 'noopener noreferrer' }, 'Datenschutzerklärung'), '.') : null),
      progressBox,
      result),
    card('Datenbank-Migrationen',
      h('p', { class: 'muted small' }, pending ? `${pending} offene Migration(en). Normalerweise laufen sie nach einem Update automatisch.` : 'Alle Migrationen sind angewendet.'),
      h('div', { class: 'table-wrap' }, h('table', { class: 'table' }, h('tbody', null, migRows))),
      h('button', { class: 'btn', onclick: async (e) => {
        e.currentTarget.disabled = true;
        try { const r = await post('/admin/update/migrations'); toast(`${r.count} Migration(en) ausgeführt.`, 'success'); updateTab(el); } catch (err) { errorToast(err); e.currentTarget.disabled = false; }
      } }, 'Migrationen ausführen')),
    card('Änderungsprotokoll',
      h('p', { class: 'muted small' }, 'Neueste Version zuerst.'),
      info.changelog.length ? info.changelog.map((c) => h('div', { class: 'cl-entry' }, h('h3', null, c.heading), h('div', { class: 'md', html: c.html }))) : h('p', { class: 'muted' }, 'Kein Änderungsprotokoll vorhanden.')));

  if (info.running) { drawProgress(info.progress); poll(); }
  else if (info.progress.step === 'error') drawProgress(info.progress);
}

// ---------------------------------------------------------------- Abmeldungen & Protokoll
// ---------------------------------------------------------------- Filterregeln
let ruleMeta = null;
async function loadRuleMeta() {
  if (!ruleMeta) ruleMeta = await api('/api/rules');
  return ruleMeta;
}

function moveLabel(move) {
  if (!move) return null;
  const roles = { 'role:archive': 'ins Archiv', 'role:trash': 'in den Papierkorb', 'role:junk': 'in den Spam-Ordner' };
  if (roles[move]) return roles[move];
  const id = Number(move.split(':')[1]);
  for (const a of state.accounts) {
    const f = a.folders.find((x) => x.id === id);
    if (f) return `nach „${f.label}“`;
  }
  return 'in einen gelöschten Ordner';
}

function ruleSummary(r, meta) {
  const conds = r.conditions.map((c) => `${t(meta.fields[c.field])} ${t(meta.ops[c.op])}` + (c.value ? ` „${c.value}“` : '')).join(t(r.match_all ? ' und ' : ' oder '));
  const acts = [];
  if (r.actions.move) acts.push(t('verschieben') + ' ' + t(moveLabel(r.actions.move)));
  if (r.actions.mark_read) acts.push(t('als gelesen markieren'));
  if (r.actions.flag) acts.push(t('markieren (Stern)'));
  if (r.actions.tag) acts.push(t(`Schlagwort „${state.tags.find((x) => x.keyword === r.actions.tag)?.label || r.actions.tag}“`));
  if (r.actions.forward) acts.push(t('weiterleiten an') + ' ' + r.actions.forward + (r.forward_approved ? '' : t(' (noch nicht freigegeben)')));
  const acc = r.account_id ? state.accounts.find((a) => a.id === r.account_id)?.name || t('gelöschtes Konto') : t('alle Konten');
  return { conds, acts: acts.join(', '), acc };
}

async function rulesTab(el) {
  const meta = await loadRuleMeta();
  const draw = (items) => {
    meta.items = items;
    const list = items.length ? h('div', { class: 'rule-list' }, items.map((r, i) => {
      const sum = ruleSummary(r, meta);
      return h('div', { class: 'rule-row' + (r.enabled ? '' : ' disabled') },
        h('label', { class: 'switch', title: r.enabled ? 'Regel aktiv' : 'Regel pausiert' },
          h('input', { type: 'checkbox', checked: r.enabled, onchange: async (e) => {
            try { draw((await post('/api/rules/' + r.id, { ...r, enabled: e.target.checked })).items); } catch (err) { errorToast(err); e.target.checked = !e.target.checked; }
          } }), h('span', { class: 'slider' })),
        h('div', { class: 'grow' },
          h('strong', null, r.name),
          h('div', { class: 'small' }, h('span', { class: 'muted' }, 'Wenn '), sum.conds, h('span', { class: 'muted' }, ' → '), sum.acts),
          r.actions.forward && !r.forward_approved ? h('div', { class: 'forward-approve' }, icon('alert', 14),
            ' Weiterleiten ist erst aktiv, wenn Sie die Adresse freigeben. ',
            h('button', { class: 'btn btn-small', onclick: () => approveForward(r, draw) }, 'Freigeben …')) : null,
          h('div', { class: 'muted small' }, sum.acc, ' · ', r.hits ? `${r.hits}× angewendet` + (r.last_hit_at ? ', zuletzt ' + formatFullDate(r.last_hit_at) : '') : 'noch nicht angewendet')),
        h('div', { class: 'rule-btns' },
          h('button', { class: 'icon-btn small', title: 'Nach oben', disabled: i === 0, onclick: () => move(i, -1) }, icon('up', 16)),
          h('button', { class: 'icon-btn small', title: 'Nach unten', disabled: i === items.length - 1, onclick: () => move(i, 1) }, icon('down', 16)),
          h('button', { class: 'btn btn-small', onclick: () => openRuleEditor(r, () => rulesTab(el)) }, 'Bearbeiten'),
          h('button', { class: 'icon-btn small', title: 'Löschen', onclick: async () => {
            if (!(await confirmDialog('Regel löschen?', `„${r.name}“ wird gelöscht.`, { okLabel: 'Löschen', danger: true }))) return;
            try { draw((await post(`/api/rules/${r.id}/delete`)).items); } catch (err) { errorToast(err); }
          } }, icon('trash', 16))));
    })) : h('div', { class: 'empty-hint' }, icon('filter', 28), h('p', null, 'Noch keine Regeln.'),
      h('p', { class: 'muted small' }, 'Beispiel: Mails, deren Absender auf „@druckerei.de“ endet, automatisch in den Ordner „Rechnungen“ verschieben.'));

    const move = async (i, dir) => {
      const ids = items.map((x) => x.id);
      [ids[i], ids[i + dir]] = [ids[i + dir], ids[i]];
      try { draw((await post('/api/rules/order', { ids })).items); } catch (err) { errorToast(err); }
    };

    const fwd = meta.forwards || [];
    const FWD = { pending: 'wartet', sent: 'gesendet', failed: 'fehlgeschlagen', skipped: 'ausgelassen' };
    const forwardLog = fwd.length ? h('details', { class: 'forward-log' }, h('summary', null, `Letzte Weiterleitungen (${fwd.length})`),
      h('ul', null, fwd.map((f) => h('li', { class: f.status === 'failed' ? 'error-text' : '' },
        `${formatFullDate(f.created_at)} · ${f.subject || '(ohne Betreff)'} → ${f.target}: ${FWD[f.status] || f.status}` + (f.error ? ` (${f.error})` : ''))))) : null;
    mount(el, card('Filterregeln',
      h('p', { class: 'muted' }, 'Regeln werden auf neue Nachrichten im Posteingang angewendet, sobald sie abgerufen werden – von oben nach unten. Alle zutreffenden Regeln setzen ihre Markierungen; verschoben wird nach der ersten passenden Regel mit Ziel.'),
      list,
      forwardLog,
      h('div', { class: 'btn-row' },
        h('button', { class: 'btn btn-primary', onclick: () => openRuleEditor(null, () => rulesTab(el)) }, icon('plus', 16), 'Regel hinzufügen'),
        items.length ? h('button', { class: 'btn', onclick: async (e) => {
          if (!(await confirmDialog('Regeln jetzt anwenden?', 'Die aktiven Regeln werden einmalig auf die Nachrichten in allen Posteingängen angewendet (höchstens die neuesten 2000). Das kann einen Moment dauern.', { okLabel: 'Anwenden' }))) return;
          e.target.disabled = true;
          try {
            const r = await post('/api/rules/apply');
            applyCounts(r);
            toast(r.matched ? `${r.matched} Nachricht(en) betroffen, ${r.moved} verschoben.` : 'Keine Nachricht passt zu den Regeln.', 'success', 5000);
            draw(r.items);
          } catch (err) { errorToast(err); e.target.disabled = false; }
        } }, 'Jetzt auf Posteingänge anwenden') : null)));
  };
  draw(meta.items);
  ruleMeta = null;
}

async function approveForward(r, draw) {
  const pw = h('input', { type: 'password', autocomplete: 'current-password' });
  modal('Weiterleiten freigeben', h('div', null,
    h('p', null, `Die Regel „${r.name}“ leitet passende neue Nachrichten automatisch an `, h('strong', null, r.actions.forward), ' weiter – als Anhang, ohne weitere Rückfrage.'),
    h('p', { class: 'muted small' }, 'Bitte nur an eigene oder vertrauenswürdige Adressen. Die Freigabe gilt nur für diese Adresse; wird sie geändert, ist eine neue Freigabe nötig. Höchstens 60 Weiterleitungen je Stunde, automatisch erzeugte Nachrichten werden nie weitergeleitet.'),
    field('Ihr Passwort zur Bestätigung', pw)), {
    actions: [
      { label: 'Abbrechen' },
      { label: 'Freigeben', primary: true, onclick: async () => {
        try { draw((await post(`/api/rules/${r.id}/approve-forward`, { password: pw.value })).items); toast('Weiterleiten freigegeben.', 'success'); return true; } catch (e) { errorToast(e); return false; }
      } },
    ],
  });
  setTimeout(() => pw.focus(), 50);
}

/** Editor für eine Regel; `r` kann eine bestehende Regel oder eine Vorlage (ohne id) sein. */
export async function openRuleEditor(r, onSaved) {
  let meta;
  try { meta = await loadRuleMeta(); } catch (e) { errorToast(e); return; }
  ruleMeta = null;
  const v = r || {};
  const name = h('input', { type: 'text', value: v.name || '', placeholder: 'wird sonst aus der Bedingung gebildet', maxlength: 100 });
  const account = h('select', null, h('option', { value: '' }, 'Alle Konten'),
    state.accounts.map((a) => h('option', { value: a.id, selected: a.id === v.account_id }, a.name)));
  const matchAll = h('select', null, h('option', { value: '1', selected: v.match_all !== false }, 'alle Bedingungen'), h('option', { value: '0', selected: v.match_all === false }, 'mindestens eine Bedingung'));
  const condBox = h('div', { class: 'cond-list' });
  const fieldOps = meta.field_ops || { '*': Object.keys(meta.ops) };
  const addCond = (c = { field: 'from', op: 'contains', value: '' }) => {
    const fieldSel = h('select', { 'data-k': 'field' }, Object.entries(meta.fields).map(([k, l]) => h('option', { value: k, selected: k === c.field }, l)));
    const opSel = h('select', { 'data-k': 'op' });
    const val = h('input', { 'data-k': 'value', type: 'text', value: c.value, maxlength: 200 });
    const sync = (keepOp) => {
      const ops = fieldOps[fieldSel.value] || fieldOps['*'];
      const cur = keepOp && ops.includes(opSel.value || c.op) ? (opSel.value || c.op) : ops[0];
      mount(opSel, ops.map((k) => h('option', { value: k, selected: k === cur }, meta.ops[k])));
      opSel.value = cur;
      val.hidden = fieldSel.value === 'has_attachment';
      val.placeholder = t(fieldSel.value === 'size' ? 'z. B. 5m oder 500k' : 'z. B. @druckerei.de');
    };
    fieldSel.addEventListener('change', () => sync(false));
    sync(true);
    const row = h('div', { class: 'cond-row' }, fieldSel, opSel, val,
      h('button', { class: 'icon-btn small', title: 'Bedingung entfernen', onclick: () => { if (condBox.children.length > 1) row.remove(); } }, icon('close', 16)));
    condBox.append(row);
  };
  (v.conditions?.length ? v.conditions : [undefined]).forEach((c) => addCond(c));
  const a = v.actions || {};
  const moveSel = h('select');
  const moveHint = h('small', { class: 'hint' }, 'Eigene Ordner stehen zur Auswahl, sobald oben ein Konto gewählt ist.');
  const fillMove = () => {
    const accId = Number(account.value) || null;
    const cur = moveSel.value || a.move || '';
    const opts = [h('option', { value: '' }, 'nicht verschieben'),
      h('option', { value: 'role:archive' }, 'Archiv'), h('option', { value: 'role:trash' }, 'Papierkorb'), h('option', { value: 'role:junk' }, 'Spam')];
    const acc = accId ? state.accounts.find((x) => x.id === accId) : null;
    if (acc) {
      opts.push(h('optgroup', { label: acc.name }, acc.folders.filter((f) => f.selectable && f.role !== 'inbox').map((f) =>
        h('option', { value: 'folder:' + f.id }, '\u00a0'.repeat(f.depth * 2) + f.label))));
    }
    mount(moveSel, ...opts);
    moveHint.hidden = !!acc;
    moveSel.value = [...moveSel.options].some((o) => o.value === cur) ? cur : '';
  };
  account.addEventListener('change', fillMove);
  fillMove();
  const markRead = h('input', { type: 'checkbox', checked: !!a.mark_read });
  const flag = h('input', { type: 'checkbox', checked: !!a.flag });
  const tagSel = h('select', null, h('option', { value: '' }, 'kein Schlagwort'),
    state.tags.map((tagItem) => h('option', { value: tagItem.keyword, selected: tagItem.keyword === a.tag }, tagItem.label)));
  const forward = h('input', { type: 'email', value: a.forward || '', placeholder: 'name@example.org', maxlength: 254 });
  const body = () => ({
    name: name.value.trim(),
    account_id: account.value || null,
    match_all: matchAll.value === '1',
    enabled: v.enabled !== false,
    conditions: [...condBox.children].map((row) => Object.fromEntries([...row.querySelectorAll('[data-k]')].map((x) => [x.dataset.k, x.value.trim()]))),
    actions: { move: moveSel.value || null, mark_read: markRead.checked, flag: flag.checked, tag: tagSel.value || null, forward: forward.value.trim() || null },
  });
  const previewBox = h('div', { class: 'rule-preview', 'aria-live': 'polite' });
  const preview = async () => {
    mount(previewBox, h('div', { class: 'spinner tiny' }));
    try {
      const res = await post('/api/rules/preview', body());
      mount(previewBox,
        h('p', null, h('b', null, res.matched === 0 ? 'Keine Treffer' : res.matched === 1 ? '1 Treffer' : `${res.matched} Treffer`),
          ` unter den letzten ${res.checked} Mails im Posteingang`, res.matched > res.items.length ? ` – die neuesten ${res.items.length}:` : res.matched ? ':' : '.'),
        res.items.length ? h('ul', { class: 'rule-preview-list' }, res.items.map((m) => h('li', null,
          h('span', { class: 'rp-from' }, m.from_name || m.from_email), h('span', { class: 'rp-subj' }, m.subject || t('(kein Betreff)')),
          h('span', { class: 'rp-date muted' }, formatFullDate(m.date))))) : null,
        h('p', { class: 'hint' }, 'Ein Testlauf ändert nichts. Gespeicherte Regeln gelten für neu eingehende Mails; vorhandene erfasst „Auf Posteingänge anwenden“ in der Regelliste.'));
    } catch (e) { mount(previewBox, h('p', { class: 'error-text' }, e.message)); }
  };

  modal(v.id ? 'Regel bearbeiten' : 'Neue Regel', h('div', { class: 'rule-editor' },
    field('Name', name),
    field('Gilt für', account),
    h('div', { class: 'field' }, h('span', { class: 'field-label' }, 'Wenn ', matchAll, ' zutreffen'), condBox,
      h('button', { class: 'link-btn small', onclick: () => addCond() }, icon('plus', 14), ' Bedingung hinzufügen')),
    h('div', { class: 'field' }, h('span', { class: 'field-label' }, 'dann'),
      h('label', { class: 'inline-field' }, 'Verschieben:', moveSel), moveHint,
      check('Als gelesen markieren', markRead),
      check('Markieren (Stern)', flag),
      state.tags.length ? h('label', { class: 'inline-field' }, 'Schlagwort setzen:', tagSel) : null,
      h('label', { class: 'inline-field' }, 'Weiterleiten an:', forward),
      h('small', { class: 'hint' }, 'Weitergeleitet wird erst, nachdem Sie die Adresse in der Regelliste einmalig mit Ihrem Passwort freigegeben haben.')),
    previewBox), {
    wide: true,
    actions: [
      { label: 'Testlauf', onclick: () => { preview(); return false; } },
      { label: 'Abbrechen' },
      { label: 'Speichern', primary: true, onclick: async () => {
        try {
          await post(v.id ? '/api/rules/' + v.id : '/api/rules', body());
          toast('Regel gespeichert.', 'success');
          onSaved?.();
          return true;
        } catch (e) { errorToast(e); return false; }
      } },
    ],
  });
}

async function unsubscribesTab(el) {
  const r = await api('/api/unsubscribes');
  const labels = { done: 'erledigt', manual: 'manuell nötig', failed: 'fehlgeschlagen', pending: 'wartet auf Freigabe', unavailable: 'nicht möglich' };
  mount(el, card('Newsletter-Abmeldungen',
    r.items.length ? h('div', { class: 'table-wrap' }, h('table', { class: 'table' },
      h('thead', null, h('tr', null, h('th', null, 'Zeitpunkt'), h('th', null, 'Absender'), h('th', null, 'Weg'), h('th', null, 'Status'), h('th', null, 'Durch'))),
      h('tbody', null, r.items.map((x) => h('tr', null,
        h('td', null, formatFullDate(x.created_at.replace(' ', 'T') + 'Z')), h('td', null, x.sender), h('td', null, x.method),
        h('td', { title: x.detail }, labels[x.status] || x.status), h('td', null, x.actor)))))) : h('p', { class: 'muted' }, 'Noch keine Abmeldungen.')));
}

async function auditTab(el) {
  const r = await api('/api/audit');
  mount(el, card('Protokoll',
    h('p', { class: 'muted small' }, 'Anmeldungen, Änderungen, Versand, KI-Zugriffe und Aktualisierungen (letzte 300 Einträge).'),
    h('div', { class: 'table-wrap' }, h('table', { class: 'table small' },
      h('thead', null, h('tr', null, h('th', null, 'Zeitpunkt'), h('th', null, 'Wer'), h('th', null, 'Aktion'), h('th', null, 'Details'))),
      h('tbody', null, r.items.map((x) => h('tr', null,
        h('td', { class: 'nowrap' }, formatFullDate(x.created_at.replace(' ', 'T') + 'Z')), h('td', null, x.actor), h('td', null, h('code', null, x.action)),
        h('td', { class: 'details' }, x.details && Object.keys(x.details).length ? JSON.stringify(x.details) : ''))))))));
}

// ---------------------------------------------------------------- Terminbuchung
const WEEKDAYS = [['1', 'Mo'], ['2', 'Di'], ['3', 'Mi'], ['4', 'Do'], ['5', 'Fr'], ['6', 'Sa'], ['7', 'So']];
const bookingWhen = (b) => {
  const s = new Date(b.start), e = new Date(b.end);
  return s.toLocaleDateString(LOCALE, { weekday: 'short', day: '2-digit', month: '2-digit', year: 'numeric' }) + ', '
    + s.toLocaleTimeString(LOCALE, { hour: '2-digit', minute: '2-digit' }) + '–' + e.toLocaleTimeString(LOCALE, { hour: '2-digit', minute: '2-digit' });
};

async function bookingTab(el) {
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

// ---------------------------------------------------------------- Systemzustand (nur Admins)
const HEALTH_LABEL = { ok: 'in Ordnung', warn: 'prüfen', bad: 'Problem', info: '' };
async function healthTab(el) {
  mount(el, card('Systemzustand', h('div', { class: 'spinner' })));
  const r = await api('/api/health');
  const bad = r.checks.filter((c) => c.status === 'bad').length;
  const warn = r.checks.filter((c) => c.status === 'warn').length;
  const groups = [...new Set(r.checks.map((c) => c.group))];
  const alerts = h('input', { type: 'checkbox', checked: r.alerts !== false });
  alerts.addEventListener('change', async () => {
    try { await post('/api/settings', { health_alerts: alerts.checked }); toast('Gespeichert.', 'success'); } catch (e) { errorToast(e); }
  });
  const summary = bad ? ['bad', bad === 1 ? 'Ein Problem gefunden.' : `${bad} Probleme gefunden.`]
    : warn ? ['warn', warn === 1 ? 'Alles läuft, ein Punkt sollte geprüft werden.' : `Alles läuft, ${warn} Punkte sollten geprüft werden.`]
      : ['ok', 'Alles in Ordnung.'];
  mount(el,
    card('Systemzustand',
      h('div', { class: 'health-summary health-' + summary[0] }, icon(summary[0] === 'ok' ? 'check' : 'alert', 18), h('b', null, summary[1])),
      h('p', { class: 'muted small' }, 'Geprüft ', formatFullDate(r.checked_at), '. ',
        h('button', { class: 'link-btn small', onclick: () => healthTab(el) }, 'Erneut prüfen')),
      check('Bei Problemen benachrichtigen', alerts, 'Neue Probleme (rot) kommen als Push-Meldung, sobald sie eine Viertelstunde bestehen – und die Morgen-Mail nennt alles, was rot oder gelb ist. Dafür muss der Webcron laufen oder die Seite offen sein.')),
    groups.map((g) => card(g, h('ul', { class: 'health-list' }, r.checks.filter((c) => c.group === g).map((c) =>
      h('li', { class: 'health-' + c.status },
        h('span', { class: 'health-dot', title: HEALTH_LABEL[c.status] }),
        h('div', { class: 'health-main' },
          h('div', { class: 'health-row' }, h('span', { class: 'health-label' }, c.label), h('span', { class: 'health-value' }, c.value)),
          c.hint ? h('div', { class: 'muted small health-hint' }, c.hint) : null)))))));
}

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

// ---------------------------------------------------------------- Sicherung
async function backupTab(el) {
  const keysBox = h('input', { type: 'checkbox' });
  const keyPw = h('input', { type: 'password', class: 'input', autocomplete: 'new-password', minlength: 10 });
  keysBox.addEventListener('change', () => { keyPw.closest('.field').hidden = !keysBox.checked; if (keysBox.checked) keyPw.focus(); });
  const download = async () => {
    if (!keysBox.checked) { location.href = BASE + '/api/backup'; return; }
    try {
      const r = await post('/api/backup/export', { key_password: keyPw.value });
      const url = URL.createObjectURL(new Blob([JSON.stringify(r.backup, null, 2)], { type: 'application/json' }));
      const a = h('a', { href: url, download: r.filename });
      document.body.append(a); a.click(); a.remove();
      setTimeout(() => URL.revokeObjectURL(url), 5000);
      toast(`Sicherung mit ${(r.backup.smime_identities || []).length} S/MIME-Schlüssel(n) heruntergeladen.`, 'success');
    } catch (e) { errorToast(e); }
  };
  const fileInput = h('input', { type: 'file', accept: 'application/json,.json', hidden: true });
  const result = h('div');
  fileInput.addEventListener('change', async () => {
    const file = fileInput.files[0];
    fileInput.value = '';
    if (!file) return;
    let data;
    try { data = JSON.parse(await file.text()); } catch { toast('Die Datei ist keine gültige Sicherung.', 'error'); return; }
    const n = (data.accounts || []).length;
    if (!(await confirmDialog('Sicherung einlesen?', `Aus der Sicherung werden Einstellungen, ${n} Konto/Konten, Signaturen, Regeln, Textbausteine, Buchungsseiten, Zertifikate und Adressbuch-Einträge übernommen. Vorhandenes wird nicht überschrieben – bereits eingerichtete Konten bleiben, wie sie sind.`, { okLabel: 'Einlesen' }))) return;
    let keyPassword = '';
    if ((data.smime_identities || []).length) {
      keyPassword = await promptDialog('S/MIME-Schlüssel einlesen', 'Sicherungspasswort', '', { type: 'password', text: 'Die Sicherung enthält private S/MIME-Schlüssel. Geben Sie das Sicherungspasswort ein, das beim Herunterladen gesetzt wurde – oder lassen Sie das Feld leer, um sie auszulassen.' });
      if (keyPassword === null) return;
    }
    try {
      const r = (await post('/api/backup', { data, key_password: keyPassword })).result;
      applyCounts(await api('/api/counts'));
      mount(result, h('div', { class: 'banner banner-ok' }, icon('check', 18), h('div', null,
        h('strong', null, 'Sicherung eingelesen.'),
        h('div', { class: 'small' }, `${r.accounts} Konto/Konten neu angelegt (${r.accounts_skipped} bereits vorhanden), ${r.signatures} Signaturen, ${r.rules} Regeln (${r.rules_skipped} übersprungen), ${r.snippets} Textbausteine, ${r.contacts} Adressen.`),
        h('div', { class: 'small' }, `${r.booking_pages ?? 0} Buchungsseiten, ${r.smime_certs ?? 0} Zertifikate von Kontakten, ${r.smime_identities ?? 0} eigene S/MIME-Schlüssel`,
          r.smime_identities_skipped ? ` (${r.smime_identities_skipped} ausgelassen)` : null, `, ${r.pgp_keys ?? 0} PGP-Schlüssel.`),
        r.accounts ? h('div', { class: 'small' }, 'Neue Konten sind noch ausgeschaltet: Bitte unter „Konten“ jeweils das Passwort eintragen und „Konto aktiv“ einschalten.') : null)));
    } catch (e) { errorToast(e); }
  });
  mount(el,
    card('Sicherung herunterladen',
      h('p', { class: 'muted' }, 'Sichert die Einrichtung als Datei: Einstellungen, Konten (Server, Benutzer, Aliase – ohne Passwörter), Signaturen, Regeln, Textbausteine, Buchungsseiten (mit gleichem Link), Zertifikate Ihrer Kontakte und von Hand gepflegte Adressen.'),
      h('p', { class: 'muted small' }, 'Nicht enthalten: Passwörter, API-Schlüssel der KI, KI-Zugänge und die E-Mails selbst – die liegen auf Ihren Mailservern und werden nach dem Einrichten neu abgerufen.'),
      h('label', { class: 'check' }, keysBox, ' Eigene S/MIME-Schlüssel einschließen'),
      h('div', { class: 'field', hidden: true }, h('label', null, 'Sicherungspasswort (mind. 10 Zeichen)'), keyPw,
        h('div', { class: 'hint' }, 'Schützt die privaten Schlüssel in der Datei. Ohne dieses Passwort lassen sie sich nicht wiederherstellen – notieren Sie es sicher.')),
      h('div', { class: 'actions' }, h('button', { class: 'btn btn-primary', onclick: download }, icon('download', 16), 'Sicherung herunterladen'))),
    card('Sicherung einlesen',
      h('p', { class: 'muted' }, 'Zum Umzug auf einen neuen Server oder nach einer Neuinstallation. Vorhandene Konten, Regeln und Textbausteine bleiben unverändert; neue Konten werden ausgeschaltet angelegt, bis Sie das Passwort eintragen.'),
      fileInput, result,
      h('div', { class: 'actions' }, h('button', { class: 'btn', onclick: () => fileInput.click() }, icon('upload', 16), 'Sicherungsdatei wählen …'))));
}
