// MultiMailClient – Einstellungen: Aktualisierung (nur Admins).
import { h, icon, api, post, mount, toast, errorToast, confirmDialog, formatFullDate } from './lib.js';
import { card } from './settings-common.js';

// ---------------------------------------------------------------- Aktualisierung (Self-Updater)
const PRIVACY_TEXT = [
  'Bei der Suche nach Updates und beim Herunterladen einer neuen Fassung werden Daten an update.loheide.cloud übertragen. Übermittelt werden:',
  ['der bei Ihnen installierte Stand, damit die Gegenstelle weiß, was neu ist', 'technisch bedingt: Ihre IP-Adresse, Datum und Uhrzeit des Abrufs'],
  'Zweck: Bereitstellung der Aktualisierung.',
  'Nicht übertragen werden Inhalte aus diesem Programm: keine Dokumente, keine Datenbank, keine Eingaben. Die Verbindung ist verschlüsselt.',
];

let pollTimer = null;

export async function updateTab(el) {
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
