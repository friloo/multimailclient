// MultiMailClient – Einstellungen: Sicherheit – Passwort, Zwei-Faktor, Passkeys, angemeldete Geräte, S/MIME, PGP, Spamfilter.
import { h, icon, api, post, mount, toast, errorToast, confirmDialog, promptDialog, copyText, modal, formatFullDate, LOCALE } from './lib.js';
import { state } from './app.js';
import { field, check, card } from './settings-common.js';

// ---------------------------------------------------------------- Sicherheit
export async function securityTab(el) {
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
