// MultiMailClient – Einstellungen nur für Admins: Abmeldungen, Protokoll, Systemzustand, Sicherung.
import { h, icon, api, post, mount, toast, errorToast, BASE, confirmDialog, promptDialog, formatFullDate, modal } from './lib.js';
import { applyCounts } from './app.js';
import { check, card } from './settings-common.js';

export async function unsubscribesTab(el) {
  const r = await api('/api/unsubscribes');
  const labels = { done: 'erledigt', manual: 'manuell nötig', failed: 'fehlgeschlagen', pending: 'wartet auf Freigabe', unavailable: 'nicht möglich' };
  mount(el, card('Newsletter-Abmeldungen',
    r.items.length ? h('div', { class: 'table-wrap' }, h('table', { class: 'table' },
      h('thead', null, h('tr', null, h('th', null, 'Zeitpunkt'), h('th', null, 'Absender'), h('th', null, 'Weg'), h('th', null, 'Status'), h('th', null, 'Durch'))),
      h('tbody', null, r.items.map((x) => h('tr', null,
        h('td', null, formatFullDate(x.created_at.replace(' ', 'T') + 'Z')), h('td', null, x.sender), h('td', null, x.method),
        h('td', { title: x.detail }, labels[x.status] || x.status), h('td', null, x.actor)))))) : h('p', { class: 'muted' }, 'Noch keine Abmeldungen.')));
}

export async function auditTab(el) {
  const r = await api('/api/audit');
  mount(el, card('Protokoll',
    h('p', { class: 'muted small' }, 'Anmeldungen, Änderungen, Versand, KI-Zugriffe und Aktualisierungen (letzte 300 Einträge).'),
    h('div', { class: 'table-wrap' }, h('table', { class: 'table small' },
      h('thead', null, h('tr', null, h('th', null, 'Zeitpunkt'), h('th', null, 'Wer'), h('th', null, 'Aktion'), h('th', null, 'Details'))),
      h('tbody', null, r.items.map((x) => h('tr', null,
        h('td', { class: 'nowrap' }, formatFullDate(x.created_at.replace(' ', 'T') + 'Z')), h('td', null, x.actor), h('td', null, h('code', null, x.action)),
        h('td', { class: 'details' }, x.details && Object.keys(x.details).length ? JSON.stringify(x.details) : ''))))))));
}

// ---------------------------------------------------------------- Systemzustand (nur Admins)
const HEALTH_LABEL = { ok: 'in Ordnung', warn: 'prüfen', bad: 'Problem', info: '' };
export async function healthTab(el) {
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

// ---------------------------------------------------------------- Sicherung
export async function backupTab(el) {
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
      h('div', { class: 'actions' }, h('button', { class: 'btn', onclick: () => fileInput.click() }, icon('upload', 16), 'Sicherungsdatei wählen …'))),
    keyCard());
}

/** Schlüssel für gespeicherte Inhalte sichern und wieder einspielen. */
function keyCard() {
  const info = h('div', { class: 'key-info' }, h('span', { class: 'spinner tiny' }));
  const load = async () => {
    try {
      const r = await api('/api/keys');
      info.replaceChildren(...[
        h('p', null, h('span', { class: 'muted' }, r.ids.length > 1 ? 'Eingetragene Schlüssel: ' : 'Schlüssel-Kennung: '), ...r.ids.flatMap((id, i) => [i ? ', ' : '', h('code', null, id)])),
        r.backed_up ? h('p', { class: 'muted small' }, icon('check', 14), ' ', h('span', null, `Zuletzt gesichert am ${formatFullDate(r.backed_up)}`))
          : h('div', { class: 'banner banner-news' }, icon('alert', 16), h('span', null, 'Noch keine Schlüsselsicherung heruntergeladen.')),
        r.unreadable ? h('div', { class: 'banner banner-error' }, icon('alert', 16), h('span', null, `${r.unreadable} gespeicherte Einträge passen zu keinem eingetragenen Schlüssel. Spielen Sie die passende Schlüsselsicherung ein.`)) : null].filter(Boolean));
    } catch (e) { info.replaceChildren(h('p', { class: 'muted' }, e.message)); }
  };
  load();
  const pwField = (label, auto) => { const i = h('input', { type: 'password', autocomplete: auto }); return [i, h('label', { class: 'field' }, label, i)]; };

  const exportKey = () => {
    const [login, lf] = pwField('Ihr Anmeldepasswort', 'current-password');
    const [p1, f1] = pwField('Sicherungspasswort (mindestens 10 Zeichen)', 'new-password');
    const [p2, f2] = pwField('Sicherungspasswort wiederholen', 'new-password');
    const m = modal('Schlüssel sichern', h('div', null,
      h('p', { class: 'muted' }, 'Sie erhalten eine Datei mit dem Schlüssel, geschützt durch ein Sicherungspasswort. Bewahren Sie Datei und Passwort getrennt vom Server auf – etwa im Passwort-Manager. Ohne das Passwort lässt sich die Datei nicht verwenden.'),
      lf, f1, f2), {
      actions: [
        { label: 'Abbrechen' },
        { label: 'Herunterladen', primary: true, onclick: async () => {
          if (p1.value !== p2.value) { errorToast(new Error('Die beiden Sicherungspasswörter stimmen nicht überein.')); return false; }
          try {
            const r = await post('/api/keys/export', { password: login.value, key_password: p1.value });
            const url = URL.createObjectURL(new Blob([JSON.stringify(r.file, null, 2)], { type: 'application/json' }));
            const a = h('a', { href: url, download: r.filename });
            document.body.append(a); a.click(); a.remove();
            setTimeout(() => URL.revokeObjectURL(url), 5000);
            m.close();
            toast('Schlüsselsicherung heruntergeladen.', 'success');
            load();
          } catch (e) { errorToast(e); }
          return false;
        } },
      ],
    });
    login.focus();
  };

  const importKey = () => {
    const file = h('input', { type: 'file', accept: '.json,application/json' });
    const [login, lf] = pwField('Ihr Anmeldepasswort', 'current-password');
    const [kp, kf] = pwField('Sicherungspasswort der Datei', 'off');
    const m = modal('Schlüssel einspielen', h('div', null,
      h('p', { class: 'muted' }, 'Nach einem Serverumzug oder einer Neuinstallation: Der Schlüssel aus der Sicherung wird zusätzlich eingetragen. Der aktuelle Schlüssel bleibt – so sind alte und neue Inhalte lesbar.'),
      h('label', { class: 'field' }, 'Schlüsselsicherung (.json)', file), kf, lf), {
      actions: [
        { label: 'Abbrechen' },
        { label: 'Einspielen', primary: true, onclick: async () => {
          const f = file.files[0];
          if (!f) { errorToast(new Error('Bitte wählen Sie die Datei aus.')); return false; }
          let data;
          try { data = JSON.parse(await f.text()); } catch { errorToast(new Error('Die Datei konnte nicht gelesen werden.')); return false; }
          try {
            const r = await post('/api/keys/import', { data, key_password: kp.value, password: login.value });
            m.close();
            if (!r.added) toast('Dieser Schlüssel ist bereits eingetragen.', 'info');
            else if (r.unreadable_before && !r.unreadable_after) toast('Schlüssel eingespielt – alle gespeicherten Inhalte sind wieder lesbar.', 'success');
            else if (r.unreadable_before > r.unreadable_after) toast(`Schlüssel eingespielt – ${r.unreadable_before - r.unreadable_after} Einträge sind wieder lesbar, ${r.unreadable_after} noch nicht.`, 'success');
            else toast('Schlüssel eingespielt.', 'success');
            load();
          } catch (e) { errorToast(e); }
          return false;
        } },
      ],
    });
  };

  return card('Schlüssel für gespeicherte Inhalte',
    h('p', { class: 'muted' }, 'Mail-Zwischenspeicher, Anhänge, Entwürfe, Signaturen, Textbausteine, Kontakte, Termine, Serienmails und die Zugangsdaten der Konten liegen verschlüsselt auf dem Server. Der Schlüssel dazu steht in config/config.php.'),
    h('p', { class: 'muted' }, 'Sichern Sie ihn hier mit einem eigenen Passwort. Geht der Server verloren oder wird neu eingerichtet, spielen Sie die Sicherung wieder ein – sonst lassen sich diese Inhalte nicht mehr lesen.'),
    info,
    h('div', { class: 'actions' },
      h('button', { class: 'btn btn-primary', onclick: exportKey }, icon('download', 16), 'Schlüssel sichern …'),
      h('button', { class: 'btn', onclick: importKey }, icon('upload', 16), 'Schlüssel einspielen …')));
}
