// MultiMailClient – Verfassen, Entwürfe und KI-Freigaben.
import { h, icon, api, post, mount, toast, errorToast, BASE, confirmDialog, modal, promptDialog, popupMenu, formatSize, formatListDate, addrText, addrShort, debounce, actionToast, formatWhen, timePresets, pickDateTime, pullToRefresh, LOCALE, t, LANG } from './lib.js';
import { state, applyCounts, toggleDrawer, accountById } from './app.js';
import { queueSend } from './offline.js';
import { POPOUT, broadcast, openWindow } from './popout.js';

let open = null; // aktuell geöffnetes Fenster

// ---- Handy: Zurück-Geste schließt den Editor (Entwurf bleibt), statt die App zu verlassen
const narrowScreen = () => window.matchMedia('(max-width: 760px)').matches;
let backPending = null; // Promise, solange ein history.back() des Editors noch läuft
let keepHistory = false; // beim direkten Wechsel zu einem anderen Entwurf den Verlaufseintrag behalten
const ownEntry = () => !!(history.state && history.state.mmcCompose);
window.addEventListener('popstate', () => {
  if (open && !ownEntry()) open.close();
});
function pushComposeEntry() {
  if (POPOUT || !narrowScreen() || ownEntry()) return;
  history.pushState({ ...(history.state || {}), mmcCompose: 1 }, '');
}
function dropComposeEntry() {
  if (keepHistory || !ownEntry()) return;
  backPending = new Promise((resolve) => {
    const done = () => { window.removeEventListener('popstate', done); backPending = null; resolve(); };
    window.addEventListener('popstate', done);
    setTimeout(done, 600);
  });
  history.back();
}
/** Nach dem Schließen woanders hin: erst warten, bis der Verlaufseintrag des Editors entfernt ist. */
const afterClose = () => backPending || Promise.resolve();

// ---- Handy: Bildschirmtastatur – Editor auf den sichtbaren Bereich begrenzen, damit Kopf und Schließen sichtbar bleiben
function fitToViewport(shell) {
  const vv = window.visualViewport;
  if (!vv || POPOUT) return () => {};
  const fit = () => {
    if (!narrowScreen()) { shell.style.top = ''; shell.style.height = ''; return; }
    shell.style.top = vv.offsetTop + 'px';
    shell.style.height = vv.height + 'px';
  };
  vv.addEventListener('resize', fit);
  vv.addEventListener('scroll', fit);
  fit();
  return () => { vv.removeEventListener('resize', fit); vv.removeEventListener('scroll', fit); };
}
const sigCache = new Map(); // Konto-ID → { items, sig_new_id, sig_reply_id }
let snippetCache = null;

export function resetComposeCaches() { sigCache.clear(); snippetCache = null; }

async function loadSnippets() {
  if (snippetCache === null) {
    try { snippetCache = (await api('/api/snippets')).items; } catch { snippetCache = []; }
    setTimeout(() => { snippetCache = null; }, 60000); // Änderungen in den Einstellungen nach spätestens einer Minute
  }
  return snippetCache;
}

/** Ist im Text von einem Anhang die Rede? (ohne Zitat) */
const ATTACH_WORDS = /\b(anbei|anhang|anhänge|angehängt|anhängend|beigefügt|beiliegend|im anhang|attached|attachment|enclosed)\b/i;
function mentionsAttachment(quill) {
  if (!quill) return false;
  const text = quill.getText().split(/\n(?:Am .{5,80} schrieb|On .{5,80} wrote|-{3,} ?(?:Ursprüngliche|Weitergeleitete|Original))/)[0];
  return ATTACH_WORDS.test(text);
}

/** „Senden rückgängig“: Nachricht ist mit kurzer Verzögerung geplant. */
function undoSendToast(draftId, seconds) {
  let left = seconds;
  let done = false;
  const label = h('span', null);
  const draw = () => { label.textContent = t(`Wird gesendet … ${left}`); };
  draw();
  const note = actionToast([icon('send', 16), label, h('button', { class: 'btn btn-small', onclick: async () => {
    if (done) return;
    done = true;
    clearInterval(timer);
    try {
      const r = await post(`/api/drafts/${draftId}/unschedule`);
      applyCounts(r);
      note.close();
      toast('Senden abgebrochen.', 'info', 2500);
      openCompose({ draftId });
    } catch (e) { note.close(); errorToast(e); }
  } }, 'Rückgängig')]);
  const timer = setInterval(async () => {
    left--;
    if (left > 0) { draw(); return; }
    clearInterval(timer);
    if (done) return;
    done = true;
    label.textContent = t('Wird gesendet …');
    note.el.querySelector('button')?.remove();
    try {
      let r = await post('/api/tick');
      let mine = r.sent.find((x) => x.id === draftId);
      if (!mine) { await new Promise((res) => setTimeout(res, 2500)); r = await post('/api/tick'); mine = r.sent.find((x) => x.id === draftId); }
      applyCounts(r.counts);
      note.close();
      window.dispatchEvent(new CustomEvent('mmc-send-done', { detail: { ok: !(mine && !mine.ok) } }));
      broadcast();
      if (mine && !mine.ok) toast('Senden fehlgeschlagen: ' + (mine.error || 'unbekannter Fehler') + ' – die Nachricht liegt unter „Entwürfe“.', 'error', 9000);
      else toast('Nachricht gesendet.', 'success', 2500);
    } catch (e) { note.close(); errorToast(e); window.dispatchEvent(new CustomEvent('mmc-send-done', { detail: { ok: false } })); }
  }, 1000);
}

/** Klartext aus der Schnellantwort als HTML-Absätze. */
export function textToHtml(text) {
  const esc = (x) => x.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  return text.trim().split(/\n{2,}/).map((p) => '<p>' + esc(p).replace(/\n/g, '<br>') + '</p>').join('');
}

/**
 * Schnellantwort aus dem Lesebereich: Antwort-Entwurf anlegen (mit Signatur und Zitat wie im Editor)
 * und senden – mit „Senden rückgängig“, wenn eingestellt. Gibt true zurück, wenn der Versand läuft.
 */
export async function quickReply({ mode, refId, text }) {
  const r = await post('/api/drafts', { mode, ref_message_id: refId, body_html: textToHtml(text) });
  const d = r.draft;
  if (!(d.to || []).length && !(d.cc || []).length) {
    openCompose({ draftId: d.id });
    return false;
  }
  if (!navigator.onLine) { openCompose({ draftId: d.id }); return false; }
  const undoSec = Number(state.settings.undo_send_seconds || 0);
  if (undoSec > 0) {
    applyCounts(await post(`/api/drafts/${d.id}/schedule`, { draft: {}, delay: undoSec }));
    undoSendToast(d.id, undoSec);
    return true;
  }
  const s = await post(`/api/drafts/${d.id}/send`, { draft: {} });
  applyCounts(s);
  toast(s.warning || 'Nachricht gesendet.', s.warning ? 'info' : 'success', s.warning ? 8000 : 3000);
  window.dispatchEvent(new CustomEvent('mmc-send-done', { detail: { ok: !s.warning } }));
  return true;
}

// Schnellauswahl fürs Umformulieren (Schlüssel wie in App\Ai\Rewriter::PRESETS)
const AI_PRESETS = [
  ['improve', 'Verbessern', 'sparkles'],
  ['friendly', 'Freundlicher', 'smile'],
  ['formal', 'Förmlicher', 'briefcase'],
  ['shorter', 'Kürzer', 'minimize'],
  ['longer', 'Ausführlicher', 'maximize'],
  ['fix', 'Rechtschreibung korrigieren', 'check'],
  ['en', 'Ins Englische übersetzen', 'globe'],
  ['de', 'Ins Deutsche übersetzen', 'globe'],
];

// ---------------------------------------------------------------- Empfängerfeld
export function recipientInput(initial = [], placeholder = '') {
  let value = [...initial];
  const chips = h('div', { class: 'chips' });
  const input = h('input', { type: 'text', placeholder, autocomplete: 'off', spellcheck: 'false' });
  const sugg = h('div', { class: 'suggestions', hidden: true });
  const wrap = h('div', { class: 'recipients', onclick: () => input.focus() }, chips, input, sugg);
  const listeners = [];
  const changed = () => listeners.forEach((fn) => fn());

  const draw = () => {
    mount(chips, value.map((a, i) => h('span', { class: 'chip' + (isValid(a.email) ? '' : ' invalid'), title: a.email },
      addrShort(a), h('button', { type: 'button', title: 'Entfernen', onclick: (e) => { e.stopPropagation(); value.splice(i, 1); draw(); changed(); } }, '×'))));
  };
  const isValid = (e) => /^[^\s@<>]+@[^\s@<>]+\.[^\s@<>]+$/.test(e);
  const parse = (text) => {
    const out = [];
    for (const part of text.split(/[,;\n]+/)) {
      const addr = part.trim();
      if (!addr) continue;
      const m = addr.match(/^(.*)<([^>]+)>$/);
      if (m) out.push({ name: m[1].trim().replace(/^"|"$/g, ''), email: m[2].trim() });
      else out.push({ name: '', email: addr });
    }
    return out;
  };
  const commit = () => {
    const typed = input.value.trim();
    if (!typed) return;
    value.push(...parse(typed));
    input.value = '';
    sugg.hidden = true;
    draw(); changed();
  };
  let active = -1;
  let items = [];
  const search = debounce(async () => {
    const q = input.value.trim();
    if (q.length < 1) { sugg.hidden = true; return; }
    try {
      const r = await api('/api/addresses?q=' + encodeURIComponent(q));
      items = r.items;
      active = -1;
      if (!items.length) { sugg.hidden = true; return; }
      mount(sugg, items.map((a, i) => h('button', { type: 'button', class: 'sugg', onmousedown: (e) => { e.preventDefault(); pick(i); } },
        h('strong', null, a.name || a.email), a.name ? h('small', null, a.email) : null)));
      sugg.hidden = false;
    } catch { sugg.hidden = true; }
  }, 200);
  const pick = (i) => { value.push(items[i]); input.value = ''; sugg.hidden = true; draw(); changed(); };
  input.addEventListener('input', search);
  input.addEventListener('keydown', (e) => {
    if (!sugg.hidden && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
      e.preventDefault();
      active = (active + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
      [...sugg.children].forEach((c, i) => c.classList.toggle('active', i === active));
      return;
    }
    if (e.key === 'Enter' || e.key === ',' || e.key === ';' || e.key === 'Tab') {
      if (!sugg.hidden && active >= 0) { e.preventDefault(); pick(active); return; }
      if (input.value.trim()) { e.preventDefault(); commit(); }
    } else if (e.key === 'Backspace' && !input.value && value.length) {
      value.pop(); draw(); changed();
    }
  });
  // Beim Verlassen des Feldes übernehmen – aber nicht, wenn nur das Fenster den Fokus verliert (Alt+Tab)
  input.addEventListener('blur', () => setTimeout(() => {
    if (document.activeElement === input) return; // schon wieder im Feld – weitertippen lassen
    sugg.hidden = true;
    if (document.hasFocus()) commit();
  }, 150));
  input.addEventListener('paste', () => setTimeout(() => { if (/[,;\n]/.test(input.value)) commit(); }, 0));
  draw();
  return {
    el: wrap,
    // Nur fertige Adressen – nie mitten im Tippen umwandeln (das Autospeichern liest das Feld laufend)
    get value() { return [...value]; },
    /** Für Senden/Schließen: angefangene Eingabe übernehmen. */
    final() { commit(); return [...value]; },
    onChange(fn) { listeners.push(fn); },
    focus() { input.focus(); },
    /** Adressen ergänzen (Text wie „Name <a@b.de>, c@d.de“), Doppelte überspringen. */
    add(text) {
      const have = new Set(value.map((a) => a.email.toLowerCase()));
      for (const a of parse(text)) if (!have.has(a.email.toLowerCase())) { value.push(a); have.add(a.email.toLowerCase()); }
      draw(); changed();
    },
  };
}

// ---------------------------------------------------------------- Editor
/** Inline-Stile statt CSS-Klassen – E-Mail-Programme kennen Quills Klassen nicht. Einmalig, für alle Editoren. */
export function registerQuillFormats() {
  const Quill = window.Quill;
  if (!Quill || registerQuillFormats.done) return;
  for (const p of ['attributors/style/align', 'attributors/style/background', 'attributors/style/color', 'attributors/style/direction']) {
    try { Quill.register(Quill.import(p), true); } catch { /* ignorieren */ }
  }
  try {
    const Font = Quill.import('attributors/style/font');
    Font.whitelist = SIG_FONTS;
    Quill.register(Font, true);
    const Size = Quill.import('attributors/style/size');
    Size.whitelist = SIG_SIZES;
    Quill.register(Size, true);
  } catch { /* ignorieren */ }
  registerQuillFormats.done = true;
}
export const SIG_FONTS = ['Arial', 'Georgia', 'Verdana', 'Tahoma', 'Trebuchet MS', 'Times New Roman', 'Courier New'];
export const SIG_SIZES = ['11px', '12px', '13px', '16px', '18px', '22px'];

/** Bedienelemente der Quill-Leiste für Bildschirmleser und Tooltips beschriften. */
const QL_LABELS = {
  'ql-header': 'Überschrift', 'ql-font': 'Schriftart', 'ql-size': 'Schriftgröße', 'ql-bold': 'Fett', 'ql-italic': 'Kursiv',
  'ql-underline': 'Unterstrichen', 'ql-strike': 'Durchgestrichen', 'ql-color': 'Textfarbe', 'ql-background': 'Hervorhebung',
  'ql-list:ordered': 'Nummerierte Liste', 'ql-list:bullet': 'Aufzählung', 'ql-indent:-1': 'Einzug verringern', 'ql-indent:+1': 'Einzug vergrößern',
  'ql-align': 'Ausrichtung', 'ql-blockquote': 'Zitat', 'ql-code-block': 'Code', 'ql-link': 'Link', 'ql-image': 'Bild', 'ql-clean': 'Formatierung entfernen',
};
export function labelQuill(quill, editorLabel = 'Nachrichtentext') {
  if (!quill) return quill;
  const tb = quill.getModule('toolbar')?.container;
  tb?.setAttribute('role', 'toolbar');
  tb?.setAttribute('aria-label', t('Formatierung'));
  tb?.querySelectorAll('button, .ql-picker').forEach((el) => {
    const cls = [...el.classList].find((c) => c.startsWith('ql-') && c !== 'ql-picker' && c !== 'ql-color-picker' && c !== 'ql-icon-picker');
    const label = QL_LABELS[cls + ':' + (el.value || '')] || QL_LABELS[cls];
    if (!label) return;
    const target = el.classList.contains('ql-picker') ? el.querySelector('.ql-picker-label') : el;
    target?.setAttribute('aria-label', t(label));
    target?.setAttribute('title', t(label));
  });
  quill.root.setAttribute('aria-label', t(editorLabel));
  quill.root.setAttribute('role', 'textbox');
  quill.root.setAttribute('aria-multiline', 'true');
  return quill;
}

function setupQuill(container) {
  const Quill = window.Quill;
  if (!Quill) return null;
  registerQuillFormats();
  return labelQuill(new Quill(container, {
    theme: 'snow',
    placeholder: 'Ihre Nachricht …',
    modules: {
      toolbar: [
        [{ header: [1, 2, 3, false] }],
        ['bold', 'italic', 'underline', 'strike'],
        [{ color: [] }, { background: [] }],
        [{ list: 'ordered' }, { list: 'bullet' }, { indent: '-1' }, { indent: '+1' }],
        [{ align: [] }],
        ['blockquote', 'code-block', 'link', 'image'],
        ['clean'],
      ],
    },
  }));
}

function editorHtml(quill) {
  if (!quill) return '';
  const text = quill.getText().trim();
  const hasImg = !!quill.root.querySelector('img');
  if (!text && !hasImg) return '';
  return typeof quill.getSemanticHTML === 'function' ? quill.getSemanticHTML() : quill.root.innerHTML;
}

// ---------------------------------------------------------------- Verfassen
/**
 * openCompose({ mode, refId, draftId, to })
 * mode: reply | reply_all | forward | undefined (neu)
 */
export async function openCompose(opts = {}) {
  if (open) {
    keepHistory = true;
    try { await open.close(true); } finally { keepHistory = false; }
  }
  if (!state.accounts.length) { toast('Bitte zuerst ein Mailkonto einrichten.', 'error'); location.hash = '#/settings/accounts'; return; }
  toggleDrawer(false);
  let draft;
  const shell = h('div', { class: 'compose', role: 'dialog', 'aria-label': 'Nachricht verfassen' }, h('div', { class: 'compose-loading' }, h('div', { class: 'spinner' })));
  document.body.append(shell);
  document.body.classList.add('composing');
  pushComposeEntry();
  shell.unfit = fitToViewport(shell);
  try {
    if (opts.draftId) {
      draft = (await api('/api/drafts/' + opts.draftId)).draft;
      if (draft.status === 'scheduled') {
        // Bearbeiten nur ungeplant – sonst könnte der Versand mitten in der Änderung starten
        const r = await post(`/api/drafts/${draft.id}/unschedule`);
        draft = r.draft;
        applyCounts(r);
        toast('Geplanter Versand aufgehoben. Zum erneuten Planen „Später senden“ wählen.', 'info', 6000);
      }
    } else {
      const body = {};
      if (opts.mode) { body.mode = opts.mode; body.ref_message_id = opts.refId; }
      if (opts.to) body.to = opts.to;
      if (opts.bodyHtml) body.body_html = opts.bodyHtml;
      const accId = state.route.folderId ? state.accounts.find((a) => a.folders.some((f) => f.id === state.route.folderId))?.id : null;
      if (accId && !opts.mode) body.account_id = accId;
      try {
        draft = (await post('/api/drafts', body)).draft;
      } catch (e) {
        // Ohne Verbindung: neue Nachricht nur lokal; gesendet wird sie über den Ausgang
        if (e.status !== 0 || opts.mode) throw e;
        const acc = state.accounts.find((a) => a.id === body.account_id) || state.accounts.find((a) => a.enabled) || state.accounts[0];
        draft = { id: null, local: true, account_id: acc.id, from_email: acc.email, to: opts.to || [], cc: [], bcc: [], subject: '',
          body_html: opts.bodyHtml || '', attachments: [], include_quote: false, source: 'user', status: 'draft' };
        toast('Keine Verbindung – die Nachricht geht beim Senden in den Ausgang.', 'info', 5000);
      }
      draft.fresh = true;
    }
  } catch (e) {
    shell.remove(); shell.unfit(); document.body.classList.remove('composing'); dropComposeEntry();
    errorToast(e);
    return;
  }
  buildCompose(shell, draft);
}

function buildCompose(shell, draft) {
  const isAi = draft.source === 'ai';
  const pending = draft.status === 'pending_approval';
  let dirty = false;
  let saving = null;
  let closed = false;

  const accounts = state.accounts.filter((a) => a.enabled);
  // Absender: Hauptadresse jedes Kontos und seine Aliase (Wert „Konto-ID|Adresse“)
  const curFrom = (draft.from_email || '').toLowerCase();
  const fromOptions = [];
  accounts.forEach((a) => {
    fromOptions.push(h('option', { value: `${a.id}|`, selected: a.id === draft.account_id && (!curFrom || curFrom === a.email.toLowerCase()) },
      `${a.display_name || a.name} <${a.email}>`));
    (a.aliases || []).forEach((al) => fromOptions.push(h('option', { value: `${a.id}|${al.email}`, selected: a.id === draft.account_id && curFrom === al.email.toLowerCase() },
      `${al.name || a.display_name || a.name} <${al.email}>`)));
  });
  const from = h('select', { class: 'from-select', 'aria-label': 'Absender' }, fromOptions);
  const fromValue = () => { const [id, email] = from.value.split('|'); return { account_id: Number(id), from_email: email || null }; };
  const to = recipientInput(draft.to, 'Empfänger');
  const cc = recipientInput(draft.cc, 'Cc');
  const bcc = recipientInput(draft.bcc, 'Bcc');
  const ccRow = h('div', { class: 'field-row', hidden: !draft.cc.length && !draft.bcc.length }, h('label', null, 'Cc'), cc.el);
  const bccRow = h('div', { class: 'field-row', hidden: !draft.cc.length && !draft.bcc.length }, h('label', null, 'Bcc'), bcc.el);
  const ccToggle = h('button', { type: 'button', class: 'link-btn small', hidden: !ccRow.hidden, onclick: () => { ccRow.hidden = false; bccRow.hidden = false; ccToggle.hidden = true; cc.focus(); } }, 'Cc/Bcc');
  const subject = h('input', { type: 'text', class: 'subject-input', value: draft.subject, placeholder: 'Betreff' });
  const editorBox = h('div', { class: 'editor' });
  const attList = h('div', { class: 'compose-atts' });
  const fileInput = h('input', { type: 'file', multiple: true, hidden: true });
  const status = h('span', { class: 'save-status muted small' });

  let includeQuote = draft.include_quote;
  const quoteBox = draft.ref_message_id ? h('div', { class: 'quote-box' },
    h('label', { class: 'check' }, h('input', { type: 'checkbox', checked: includeQuote, onchange: (e) => { includeQuote = e.target.checked; frame.hidden = !includeQuote; markDirty(); } }),
      draft.ref_mode === 'forward' ? 'Weitergeleitete Nachricht anhängen' : 'Ursprüngliche Nachricht zitieren'),
  ) : null;
  const frame = draft.ref_message_id ? h('iframe', { class: 'quote-frame', sandbox: 'allow-same-origin', src: `${BASE}/draft/${draft.id}/quote`, hidden: !includeQuote, title: 'Zitat' }) : null;
  if (frame) {
    quoteBox.append(frame);
    frame.addEventListener('load', () => { try { frame.style.height = Math.min(400, frame.contentDocument.documentElement.scrollHeight + 4) + 'px'; } catch { /* */ } });
  }

  // Signatur als eigener Block unter dem Text – so bleibt ihr Layout (Tabellen, Logo) unangetastet
  let sigHtml = draft.signature_html || '';
  let sigId = draft.signature_id || null;
  let sigRemoved = false;
  const sigWrap = h('div', { class: 'compose-sig' });
  const sigFor = (accId) => sigCache.get(accId)?.items || [];
  const defaultSig = (accId) => {
    const c = sigCache.get(accId);
    if (!c) return null;
    const want = draft.ref_mode ? c.sig_reply_id : c.sig_new_id;
    return c.items.find((x) => x.id === want) || null;
  };
  const useSig = (sg) => { sigId = sg ? sg.id : null; sigHtml = sg ? sg.html : ''; sigRemoved = !sg; drawSig(); markDirty(); };
  const drawSig = () => {
    const accId = fromValue().account_id;
    const list = sigFor(accId);
    const current = list.find((x) => x.id === sigId);
    const delimiter = current ? current.delimiter : true;
    const select = list.length > 1 || (list.length === 1 && !sigHtml) ? h('select', { class: 'sig-select', title: 'Signatur wählen', onchange: (e) => useSig(list.find((x) => x.id === Number(e.target.value)) || null) },
      h('option', { value: '', selected: !sigHtml }, 'Keine Signatur'),
      list.map((x) => h('option', { value: x.id, selected: sigHtml && x.id === sigId }, x.name))) : null;
    if (sigHtml) {
      const content = h('div', { class: 'compose-sig-content' });
      content.innerHTML = sigHtml; // serverseitig bereinigt (HtmlSanitizer)
      mount(sigWrap,
        h('div', { class: 'compose-sig-head' },
          select || h('span', { class: 'muted small' }, 'Signatur'),
          h('button', { type: 'button', class: 'link-btn small', title: 'Signatur aus dieser Nachricht entfernen', onclick: () => useSig(null) }, 'Entfernen')),
        delimiter ? h('div', { class: 'compose-sig-delim muted' }, '-- ') : null,
        content);
    } else if (select) {
      mount(sigWrap, h('div', { class: 'compose-sig-head' }, select));
    } else if (list.length === 1) {
      mount(sigWrap, h('button', { type: 'button', class: 'link-btn small', onclick: () => useSig(list[0]) }, '+ Signatur einfügen'));
    } else {
      mount(sigWrap);
    }
  };
  const loadSigs = async (accId) => {
    if (!sigCache.has(accId)) {
      try { sigCache.set(accId, await api(`/api/accounts/${accId}/signatures`)); } catch { sigCache.set(accId, { items: [], sig_new_id: null, sig_reply_id: null }); }
    }
  };

  const drawAtts = () => mount(attList, (draft.attachments || []).map((a) => h('span', { class: 'att-chip' + (a.as_link ? ' as-link' : '') },
    icon(a.as_link ? 'cloud' : 'paperclip', 14), h('span', null, a.filename), h('small', null, formatSize(a.size)),
    // Große Dateien gehen als Download-Link vom eigenen Server statt als Anhang
    h('button', { type: 'button', class: 'att-link-toggle', title: a.as_link ? 'Wird als Download-Link gesendet – klicken, um sie als Anhang zu senden' : 'Als Download-Link senden statt als Anhang',
      onclick: async () => {
        try {
          const r = await post(`/api/drafts/${draft.id}/attachments/${a.id}/link`, { on: !a.as_link });
          draft.attachments = r.attachments; drawAtts();
        } catch (e) { errorToast(e); }
      } }, a.as_link ? 'Link' : icon('cloud', 14)),
    h('button', { type: 'button', title: 'Entfernen', onclick: async () => {
      try { await post(`/api/drafts/${draft.id}/attachments/${a.id}/delete`); draft.attachments = draft.attachments.filter((x) => x.id !== a.id); drawAtts(); } catch (e) { errorToast(e); }
    } }, '×'))));
  drawAtts();

  const upload = async (files) => {
    if (draft.local) { toast('Anhänge lassen sich erst mit Verbindung hinzufügen.', 'error'); return; }
    for (const f of files) {
      const max = Number(state.settings.upload_max_bytes || 0);
      if (max && f.size > max) {
        toast(`„${f.name}“ ist größer als der Server beim Hochladen erlaubt (${formatSize(max)}, upload_max_filesize).`, 'error', 8000);
        continue;
      }
      const fd = new FormData();
      fd.append('file', f);
      const chip = h('span', { class: 'att-chip uploading' }, h('div', { class: 'spinner tiny' }), f.name);
      attList.append(chip);
      try {
        const r = await api(`/api/drafts/${draft.id}/attachments`, { method: 'POST', form: fd });
        draft.attachments = [...(draft.attachments || []), r.attachment];
        if (r.attachment.as_link) toast(`„${r.attachment.filename}“ ist groß und wird als Download-Link gesendet.`, 'info', 6000);
      } catch (e) { errorToast(e); }
      chip.remove();
      drawAtts();
    }
  };
  fileInput.addEventListener('change', () => { upload([...fileInput.files]); fileInput.value = ''; });

  const aiBanner = isAi ? h('div', { class: 'banner banner-ai' }, icon('bot', 18),
    h('div', null, h('strong', null, pending ? 'Von der KI vorbereitet – wartet auf Ihre Freigabe' : 'Von der KI vorbereitet'),
      draft.ai_note ? h('div', { class: 'small' }, draft.ai_note) : null,
      pending && draft.suggested_send_at && new Date(draft.suggested_send_at) > new Date() ? h('div', { class: 'small ai-suggest-when' },
        `Die KI schlägt als Versandzeitpunkt ${formatWhen(draft.suggested_send_at)} vor. `,
        h('button', { class: 'btn btn-sm', onclick: () => scheduleAt(new Date(draft.suggested_send_at)) }, icon('clock', 14), 'Freigeben & so planen')) : null)) : null;
  const errBanner = draft.error ? h('div', { class: 'banner banner-error' }, icon('alert', 18), h('span', null, 'Letzter Sendeversuch fehlgeschlagen: ' + draft.error)) : null;

  const aiBtn = h('button', { class: 'btn btn-ghost ai-rewrite-btn', title: 'Mit KI umformulieren', onmousedown: (e) => e.preventDefault(), onclick: (e) => aiMenu(e.currentTarget) }, icon('sparkles', 16), h('span', { class: 'hide-narrow' }, 'Umformulieren'));
  const aiUndo = h('div', { class: 'banner banner-ai ai-undo', hidden: true });
  const sendBtn = h('button', { class: 'btn btn-primary split-main', onclick: () => send() }, icon('send', 16), isAi && pending ? 'Freigeben & senden' : 'Senden');
  const laterBtn = h('button', { class: 'btn btn-primary split-more', title: 'Später senden …', 'aria-label': 'Später senden', onclick: (e) => laterMenu(e.currentTarget) }, icon('down', 16));
  let followupAt = draft.followup_at || null;
  const followChip = h('span', { class: 'followup-chip', hidden: true });
  const drawFollow = () => {
    followChip.hidden = !followupAt;
    if (followupAt) mount(followChip, icon('bell', 13), 'Erinnern ', formatWhen(followupAt), ' ohne Antwort',
      h('button', { type: 'button', title: 'Keine Erinnerung', onclick: () => { followupAt = null; drawFollow(); markDirty(); } }, '×'));
  };
  const followBtn = h('button', { class: 'icon-btn', title: 'Erinnern, falls keine Antwort kommt', onmousedown: (e) => e.preventDefault(), onclick: (e) => followMenu(e.currentTarget) }, icon('bell'));
  // S/MIME: Signieren/Verschlüsseln – nur sichtbar, wenn das Konto ein Zertifikat hat
  let smimeSign = !!draft.smime_sign;
  let smimeEnc = !!draft.smime_encrypt;
  let smimeOk = false;
  let smimeMissing = [];
  let smimePending = [];
  const signBtn = h('button', { class: 'icon-btn smime-toggle', hidden: true, onmousedown: (e) => e.preventDefault(), onclick: () => { smimeSign = !smimeSign; if (smimeSign && pgpEnc) { pgpEnc = false; drawPgp(); } drawSmime(); markDirty(); } }, icon('shieldCheck'));
  const encBtn = h('button', { class: 'icon-btn smime-toggle', hidden: true, onmousedown: (e) => e.preventDefault(), onclick: () => { smimeEnc = !smimeEnc; if (smimeEnc) { smimeSign = true; if (pgpEnc) { pgpEnc = false; drawPgp(); } } drawSmime(); markDirty(); } }, icon('lock'));
  const smimeChip = h('span', { class: 'followup-chip smime-chip', hidden: true });
  function drawSmime() {
    const show = smimeOk || smimeSign || smimeEnc;
    signBtn.hidden = encBtn.hidden = !show;
    signBtn.classList.toggle('on', smimeSign);
    encBtn.classList.toggle('on', smimeEnc);
    signBtn.setAttribute('aria-pressed', smimeSign ? 'true' : 'false');
    encBtn.setAttribute('aria-pressed', smimeEnc ? 'true' : 'false');
    signBtn.title = smimeSign ? 'Wird digital signiert (S/MIME) – zum Abschalten klicken' : 'Digital signieren (S/MIME)';
    encBtn.title = smimeEnc ? 'Wird verschlüsselt (S/MIME) – zum Abschalten klicken' : 'Verschlüsseln (S/MIME)';
    const problem = (smimeSign || smimeEnc) && !smimeOk ? 'Für dieses Konto fehlt ein gültiges S/MIME-Zertifikat'
      : smimeEnc && smimePending.length ? `Zertifikat für ${smimePending.join(', ')} wartet auf Ihre Bestätigung (Einstellungen → Sicherheit)`
        : smimeEnc && smimeMissing.length ? `Kein Zertifikat für ${smimeMissing.join(', ')} – so nicht verschlüsselbar` : '';
    smimeChip.hidden = !problem;
    if (problem) mount(smimeChip, icon('alert', 13), problem);
  }
  // PGP: nur Verschlüsseln (öffentliche Schlüssel der Empfänger); schließt S/MIME aus
  let pgpEnc = !!draft.pgp_encrypt;
  let pgpAny = false;
  let pgpMissing = [];
  const pgpBtn = h('button', { class: 'icon-btn smime-toggle', hidden: true, onmousedown: (e) => e.preventDefault(), onclick: () => {
    pgpEnc = !pgpEnc;
    if (pgpEnc) { smimeSign = false; smimeEnc = false; drawSmime(); }
    drawPgp(); markDirty();
  } }, icon('key'));
  const pgpChip = h('span', { class: 'followup-chip smime-chip', hidden: true });
  function drawPgp() {
    pgpBtn.hidden = !(pgpAny || pgpEnc);
    pgpBtn.classList.toggle('on', pgpEnc);
    pgpBtn.setAttribute('aria-pressed', pgpEnc ? 'true' : 'false');
    pgpBtn.title = pgpEnc ? 'Wird mit PGP verschlüsselt – zum Abschalten klicken' : 'Mit PGP verschlüsseln';
    const show = pgpEnc && pgpMissing.length;
    pgpChip.hidden = !show;
    if (show) {
      mount(pgpChip, icon('alert', 13), `Kein PGP-Schlüssel für ${pgpMissing.join(', ')}`, ' ',
        h('button', { class: 'link-btn small', onclick: async () => {
          try {
            const r = await post('/api/pgp/lookup', { emails: pgpMissing });
            if (r.found.length) toast(`Schlüssel gefunden: ${r.found.map((x) => x.email).join(', ')}`, 'success');
            if (r.not_found.length) toast(`Kein Schlüssel im Web Key Directory für ${r.not_found.join(', ')}. Sie können ihn unter Einstellungen → Sicherheit hinzufügen.`, 'error', 7000);
            checkPgp();
          } catch (e) { errorToast(e); }
        } }, 'Schlüssel suchen'));
    }
  }
  const checkPgp = debounce(async () => {
    const c = collect();
    try {
      const r = await post('/api/pgp/check', { emails: [...c.to, ...c.cc, ...c.bcc].map((a) => a.email || a) });
      pgpAny = r.any;
      pgpMissing = r.missing;
      drawPgp();
    } catch { /* ohne Prüfung bleibt alles, wie es ist */ }
  }, 400);
  const checkSmime = debounce(async () => {
    const c = collect();
    try {
      const r = await post('/api/smime/check', { account_id: c.account_id, emails: [...c.to, ...c.cc, ...c.bcc].map((a) => a.email || a) });
      smimeOk = r.available && r.identity;
      smimeMissing = r.missing;
      smimePending = r.pending || [];
      drawSmime();
    } catch { /* ohne Prüfung bleibt alles, wie es ist */ }
  }, 400);
  const snippetBtn = h('button', { class: 'icon-btn', title: 'Textbaustein einfügen (oder #kürzel + Tab)', onmousedown: (e) => e.preventDefault(), onclick: (e) => snippetMenu(e.currentTarget) }, icon('snippet'));
  const baseTitle = draft.ref_mode === 'forward' ? 'Weiterleiten' : draft.ref_mode ? 'Antworten' : 'Neue Nachricht';
  const titleEl = h('strong', { class: 'compose-title' }, draft.subject || baseTitle);
  subject.addEventListener('input', () => { titleEl.textContent = subject.value.trim() || baseTitle; });
  // Großes Fenster in der Mitte oder unten rechts angedockt – die Wahl bleibt gespeichert
  const sizeBtn = h('button', { class: 'icon-btn hide-narrow', onclick: () => {
    const big = !shell.classList.contains('maximized');
    shell.classList.toggle('maximized', big);
    localStorage.setItem('mmc.compose.big', big ? '1' : '0');
    drawSize();
  } });
  const drawSize = () => {
    const big = shell.classList.contains('maximized');
    sizeBtn.title = t(big ? 'Unten rechts andocken' : 'Groß in der Mitte');
    mount(sizeBtn, icon(big ? 'minimize' : 'maximize', 16));
  };
  if (localStorage.getItem('mmc.compose.big') === '1') shell.classList.add('maximized');
  if (POPOUT) shell.classList.add('popout');
  // In eigenem Fenster weiterschreiben: speichern, hier schließen, dort öffnen
  const popBtn = !POPOUT && !draft.local ? h('button', { class: 'icon-btn hide-narrow', title: 'In eigenem Fenster öffnen', 'aria-label': 'In eigenem Fenster öffnen', onclick: async () => {
    if (saving) await saving.catch(() => {});
    if (dirty) await save(true);
    closed = true;
    teardown();
    openWindow('#/compose/' + draft.id, 'mmc-compose-' + draft.id);
  } }, icon('external', 16)) : null;
  drawSize();
  // Formatierungsleiste auf dem Handy nur bei Bedarf
  const formatBtn = h('button', { class: 'icon-btn format-toggle', title: 'Formatierung', onmousedown: (e) => e.preventDefault(), onclick: () => {
    formatBtn.classList.toggle('on', shell.classList.toggle('show-format'));
  } }, icon('type'));
  const header = h('div', { class: 'compose-head' },
    titleEl,
    h('div', { class: 'spacer' }),
    POPOUT ? null : sizeBtn,
    popBtn,
    h('button', { class: 'icon-btn head-discard', title: 'Entwurf verwerfen', onclick: () => discard() }, icon('trash')),
    h('button', { class: 'icon-btn', title: 'Schließen (Entwurf bleibt erhalten)', onclick: () => close() }, icon('close')));

  mount(shell,
    header,
    h('div', { class: 'compose-body' },
      aiBanner, errBanner, aiUndo,
      h('div', { class: 'field-row' }, h('label', null, 'Von'), from),
      h('div', { class: 'field-row' }, h('label', null, 'An'), to.el, ccToggle),
      ccRow, bccRow,
      h('div', { class: 'field-row' }, h('label', null, 'Betreff'), subject),
      editorBox,
      sigWrap,
      attList,
      quoteBox),
    h('div', { class: 'compose-foot' },
      h('div', { class: 'split-btn' }, sendBtn, laterBtn),
      formatBtn,
      h('button', { class: 'icon-btn', title: 'Datei anhängen', onclick: () => fileInput.click() }, icon('paperclip')),
      snippetBtn,
      h('button', { class: 'icon-btn hide-xs', title: 'Freie Zeiten aus dem Kalender vorschlagen', onmousedown: (e) => e.preventDefault(), onclick: () => freeSlotsDialog() }, icon('calendar')),
      followBtn,
      signBtn,
      encBtn,
      pgpBtn,
      aiBtn,
      followChip,
      smimeChip,
      pgpChip,
      fileInput,
      status,
      h('div', { class: 'spacer' }),
      isAi && pending ? h('button', { class: 'btn btn-danger-outline', onclick: () => reject() }, 'Ablehnen') : null,
      h('button', { class: 'icon-btn foot-discard', title: 'Entwurf verwerfen', onclick: () => discard() }, icon('trash'))));

  const quill = setupQuill(editorBox);
  if (quill) {
    const html = draft.body_html || '';
    if (html) quill.clipboard.dangerouslyPasteHTML(html);
    quill.history.clear();
    quill.on('text-change', () => markDirty());
    quill.root.addEventListener('drop', (e) => {
      if (e.dataTransfer?.files?.length && ![...e.dataTransfer.files].every((f) => f.type.startsWith('image/'))) {
        e.preventDefault(); upload([...e.dataTransfer.files]);
      }
    });
  } else {
    editorBox.append(h('p', { class: 'muted' }, 'Editor konnte nicht geladen werden.'));
  }
  shell.addEventListener('dragover', (e) => { if (e.dataTransfer?.types?.includes('Files')) { e.preventDefault(); shell.classList.add('drop'); } });
  shell.addEventListener('dragleave', (e) => { if (e.target === shell) shell.classList.remove('drop'); });
  shell.addEventListener('drop', (e) => {
    shell.classList.remove('drop');
    if (e.defaultPrevented || !e.dataTransfer?.files?.length) return;
    if (e.target.closest('.ql-editor')) return;
    e.preventDefault(); upload([...e.dataTransfer.files]);
  });

  // ------------------------------------------------ Umformulieren mit Claude
  let aiBusy = false;
  let lastSel = null;
  quill?.on('selection-change', (range) => { if (range) lastSel = range; });
  function aiMenu(anchor) {
    if (!quill || aiBusy) return;
    if (!state.settings.ai_rewrite_configured) {
      confirmDialog('Die KI ist noch nicht eingerichtet', 'Zum Umformulieren muss zuerst eine KI eingerichtet werden (Claude, ChatGPT, Mistral, Gemini oder ein eigenes Modell). Jetzt in den Einstellungen einrichten? (Der Entwurf bleibt gespeichert.)', { okLabel: 'Zu den Einstellungen' })
        .then((ok) => { if (ok) { close(true).then(afterClose).then(() => { location.hash = '#/settings/ai'; }); } });
      return;
    }
    const sel = quill.getSelection() || lastSel;
    const hasSel = !!(sel && sel.length > 0);
    const items = AI_PRESETS.map(([key, label, ic]) => ({ label, icon: ic, onclick: () => aiRun(key, '', sel) }));
    items.push('-', { label: 'Eigene Anweisung …', icon: 'pen', onclick: async () => {
      const text = await promptDialog('Mit KI umformulieren', hasSel ? 'Was soll mit dem markierten Text geschehen?' : 'Was soll mit dem Text geschehen?', '');
      if (text && text.trim()) aiRun('custom', text.trim(), sel);
    } });
    items.unshift({ note: hasSel ? 'Nur die Markierung wird umformuliert.' : 'Der ganze Text wird umformuliert. Tipp: Text markieren, um nur einen Teil zu ändern.' });
    popupMenu(anchor, items);
  }
  async function aiRun(preset, instruction, sel) {
    const whole = !(sel && sel.length > 0);
    const index = whole ? 0 : sel.index;
    const length = whole ? quill.getLength() : sel.length;
    // Quill liefert Leerzeichen als &nbsp; – für die KI wieder normale Leerzeichen
    const html = (whole ? editorHtml(quill) : (typeof quill.getSemanticHTML === 'function' ? quill.getSemanticHTML(index, length) : quill.getText(index, length)))
      .replace(/&nbsp;|\u00a0/g, ' ');
    if (!html || !html.replace(/<[^>]*>/g, '').trim()) { toast('Es gibt noch keinen Text zum Umformulieren.', 'error'); return; }
    const before = quill.getContents();
    aiBusy = true;
    aiBtn.disabled = true;
    quill.enable(false);
    shell.classList.add('ai-working');
    mount(aiUndo, h('div', { class: 'spinner tiny' }), h('span', null, 'Die KI formuliert um …'));
    aiUndo.hidden = false;
    try {
      const r = await post('/api/ai/rewrite', { html, preset, instruction, selection: !whole });
      quill.enable(true);
      if (whole) {
        quill.setContents([], 'user');
        quill.clipboard.dangerouslyPasteHTML(0, r.html, 'user');
      } else {
        quill.deleteText(index, length, 'user');
        quill.clipboard.dangerouslyPasteHTML(index, r.html, 'user');
      }
      markDirty();
      mount(aiUndo, icon('sparkles', 18), h('span', null, 'Mit KI umformuliert. Bitte prüfen Sie den Text vor dem Senden.'),
        h('div', { class: 'spacer' }),
        h('button', { class: 'btn btn-small', onclick: () => { quill.setContents(before, 'user'); aiUndo.hidden = true; markDirty(); } }, 'Rückgängig'),
        h('button', { class: 'icon-btn', title: 'Hinweis schließen', onclick: () => { aiUndo.hidden = true; } }, icon('close', 16)));
    } catch (e) {
      quill.enable(true);
      aiUndo.hidden = true;
      errorToast(e);
    } finally {
      aiBusy = false;
      aiBtn.disabled = false;
      shell.classList.remove('ai-working');
    }
  }

  const collect = (final = false) => ({
    ...fromValue(),
    to: final ? to.final() : to.value, cc: final ? cc.final() : cc.value, bcc: final ? bcc.final() : bcc.value,
    subject: subject.value,
    body_html: editorHtml(quill),
    signature_html: sigHtml,
    signature_id: sigHtml ? sigId : null,
    include_quote: includeQuote,
    followup_at: followupAt,
    smime_sign: smimeSign,
    smime_encrypt: smimeEnc,
    pgp_encrypt: pgpEnc,
  });

  const save = async (final = false) => {
    if (draft.local) { status.textContent = t('Offline – nicht gespeichert'); return; }
    if (closed && !dirty) return;
    dirty = false;
    status.textContent = t('Speichert …');
    try {
      saving = post(`/api/drafts/${draft.id}`, collect(final));
      await saving;
      status.textContent = t('Gespeichert');
    } catch (e) {
      status.textContent = t('Nicht gespeichert');
      if (e.status === 422) toast(e.message, 'error');
    } finally { saving = null; }
  };
  const autosave = debounce(() => { if (dirty) save(); }, 2000);
  function markDirty() { dirty = true; status.textContent = ''; autosave(); }
  [to, cc, bcc].forEach((r) => r.onChange(() => { markDirty(); checkSmime(); checkPgp(); }));
  if (!draft.local) { checkSmime(); checkPgp(); }
  subject.addEventListener('input', markDirty);
  from.addEventListener('change', async () => {
    // Anderes Konto → dessen Standard-Signatur, solange sie nicht bewusst entfernt wurde
    const accId = fromValue().account_id;
    checkSmime();
    await loadSigs(accId);
    if (!sigRemoved) { const sg = defaultSig(accId); sigId = sg ? sg.id : null; sigHtml = sg ? sg.html : ''; }
    drawSig();
    markDirty();
  });
  drawSig();
  drawFollow();
  loadSigs(draft.account_id).then(() => {
    // Ältere Entwürfe ohne gespeicherte Signatur-ID: passende Signatur am Inhalt erkennen
    if (sigHtml && !sigId) sigId = sigFor(draft.account_id).find((x) => x.html === sigHtml)?.id || null;
    drawSig();
  });

  const isEmpty = () => {
    const c = collect(true);
    return !c.to.length && !c.cc.length && !c.bcc.length && !c.subject.trim() && !c.body_html && !(draft.attachments || []).length;
  };

  async function close(silent = false) {
    if (closed) return;
    if (draft.local && !isEmpty() && !(await confirmDialog('Ohne Verbindung schließen?', 'Der Entwurf lässt sich offline nicht speichern und geht verloren. Zum Senden später einfach „Senden“ wählen – die Nachricht wartet dann im Ausgang.', { okLabel: 'Verwerfen', danger: true }))) return;
    closed = true;
    if (draft.local) { teardown(); return; }
    if (draft.fresh && isEmpty() && !draft.ref_message_id) {
      post(`/api/drafts/${draft.id}/delete`).catch(() => {});
    } else if (dirty) {
      await save(true);
      if (!silent) toast('Als Entwurf gespeichert.', 'info', 2500);
    }
    teardown();
    api('/api/counts').then(applyCounts).catch(() => {});
  }
  function teardown(sending = false) {
    shell.remove();
    shell.unfit?.();
    document.body.classList.remove('composing');
    dropComposeEntry();
    document.removeEventListener('keydown', onKey);
    window.removeEventListener('beforeunload', onLeave);
    if (open?.shell === shell) open = null;
    broadcast();
    window.dispatchEvent(new CustomEvent('mmc-compose-closed', { detail: { sending } }));
    if (location.hash.startsWith('#/drafts') || location.hash.startsWith('#/approvals')) {
      import('./app.js').then((m) => m.route());
    }
  }
  async function discard() {
    if (!isEmpty() && !(await confirmDialog('Entwurf verwerfen?', 'Der Entwurf wird gelöscht.', { okLabel: 'Verwerfen', danger: true }))) return;
    closed = true;
    dirty = false; // ausstehendes Autospeichern verwerfen – der Entwurf existiert nicht mehr
    if (draft.local) { teardown(); return; }
    try { await post(`/api/drafts/${draft.id}/delete`); } catch (e) { errorToast(e); }
    teardown();
    api('/api/counts').then(applyCounts).catch(() => {});
  }
  /** Ohne Verbindung: in den Ausgang legen, gesendet wird beim Wiederverbinden. */
  function toOutbox(data) {
    queueSend({ draftId: draft.local ? null : draft.id, data });
    closed = true;
    dirty = false;
    teardown();
    toast('Keine Verbindung – die Nachricht liegt im Ausgang und wird gesendet, sobald Sie wieder online sind.', 'info', 7000);
  }
  async function reject() {
    if (!(await confirmDialog('Entwurf ablehnen?', 'Die KI erhält den Status „abgelehnt“. Es wird nichts gesendet.', { okLabel: 'Ablehnen', danger: true }))) return;
    closed = true;
    dirty = false; // ausstehendes Autospeichern verwerfen – der Entwurf existiert nicht mehr
    try { applyCounts(await post(`/api/drafts/${draft.id}/reject`)); toast('Entwurf abgelehnt.', 'info'); } catch (e) { errorToast(e); }
    teardown();
  }
  async function send() {
    const data = collect(true);
    if (!data.to.length && !data.cc.length && !data.bcc.length) { toast('Bitte mindestens einen Empfänger angeben.', 'error'); to.focus(); return; }
    if (!data.subject.trim() && !(await confirmDialog('Ohne Betreff senden?', 'Die Nachricht hat keinen Betreff.', { okLabel: 'Trotzdem senden' }))) return;
    if (!(draft.attachments || []).length && mentionsAttachment(quill)
      && !(await confirmDialog('Anhang vergessen?', 'Im Text ist von einem Anhang die Rede, es ist aber keine Datei angehängt.', { okLabel: 'Ohne Anhang senden' }))) { return; }
    if (isAi && pending && !(await confirmDialog('Freigeben und senden?', `Die von der KI vorbereitete Nachricht wird jetzt an ${data.to.concat(data.cc, data.bcc).map(addrText).join(', ')} gesendet.`, { okLabel: 'Senden' }))) return;
    if ((smimeSign || smimeEnc) && !smimeOk) { toast('Für dieses Konto fehlt ein gültiges S/MIME-Zertifikat. Signieren abschalten oder unter Einstellungen → Sicherheit eins hochladen.', 'error', 7000); return; }
    if (smimeEnc && smimeMissing.length) { toast(`Verschlüsseln geht nicht: Für ${smimeMissing.join(', ')} liegt kein Zertifikat vor.`, 'error', 7000); return; }
    if (pgpEnc && pgpMissing.length) { toast(`PGP-Verschlüsseln geht nicht: Für ${pgpMissing.join(', ')} liegt kein Schlüssel vor.`, 'error', 7000); return; }
    if (draft.local || !navigator.onLine) { toOutbox(data); return; }
    sendBtn.disabled = true;
    status.textContent = t('Wird gesendet …');
    if (saving) await saving.catch(() => {});
    const undoSec = Number(state.settings.undo_send_seconds || 0);
    if (undoSec > 0) {
      try {
        const r = await post(`/api/drafts/${draft.id}/schedule`, { draft: data, delay: undoSec });
        closed = true;
        dirty = false;
        applyCounts(r);
        teardown(true);
        undoSendToast(draft.id, undoSec);
      } catch (e) {
        if (e.status === 0) { toOutbox(data); return; }
        sendBtn.disabled = false;
        status.textContent = '';
        errorToast(e);
      }
      return;
    }
    try {
      const r = await post(`/api/drafts/${draft.id}/send`, { draft: data });
      closed = true;
      dirty = false; // ausstehendes Autospeichern verwerfen – der Entwurf existiert nicht mehr
      applyCounts(r);
      toast(r.warning || 'Nachricht gesendet.', r.warning ? 'info' : 'success', r.warning ? 8000 : 3000);
      teardown(true);
      window.dispatchEvent(new CustomEvent('mmc-send-done', { detail: { ok: !r.warning } }));
    } catch (e) {
      if (e.status === 0) { toOutbox(data); return; }
      sendBtn.disabled = false;
      status.textContent = '';
      errorToast(e);
    }
  }
  async function scheduleAt(date) {
    if (draft.local) { toast('Planen ist erst mit Verbindung möglich.', 'error'); return; }
    const data = collect(true);
    if (!data.to.length && !data.cc.length && !data.bcc.length) { toast('Bitte mindestens einen Empfänger angeben.', 'error'); to.focus(); return; }
    if (!(draft.attachments || []).length && mentionsAttachment(quill)
      && !(await confirmDialog('Anhang vergessen?', 'Im Text ist von einem Anhang die Rede, es ist aber keine Datei angehängt.', { okLabel: 'Ohne Anhang planen' }))) return;
    if (isAi && pending && !(await confirmDialog('Freigeben und planen?', `Die von der KI vorbereitete Nachricht wird ${formatWhen(date.toISOString())} an ${data.to.concat(data.cc, data.bcc).map(addrText).join(', ')} gesendet.`, { okLabel: 'Planen' }))) return;
    if (saving) await saving.catch(() => {});
    try {
      const r = await post(`/api/drafts/${draft.id}/schedule`, { draft: data, send_at: date.toISOString() });
      closed = true;
      dirty = false;
      applyCounts(r);
      toast(`Wird ${formatWhen(r.send_at)} gesendet. Unter „Entwürfe“ lässt sich das ändern.`, 'success', 5000);
      teardown();
    } catch (e) { errorToast(e); }
  }
  function laterMenu(anchor) {
    popupMenu(anchor, [
      { note: 'Später senden – auch wenn der Browser dann geschlossen ist (dafür muss der Cronjob eingerichtet sein).' },
      ...timePresets('send').map((p) => ({ label: p.label, icon: 'clock', onclick: () => scheduleAt(p.date) })),
      '-',
      { label: 'Zeitpunkt wählen …', icon: 'clock', onclick: async () => { const d = await pickDateTime('Später senden', { label: 'Senden am' }); if (d) scheduleAt(d); } },
    ]);
  }
  function followMenu(anchor) {
    popupMenu(anchor, [
      { note: 'Kommt bis dahin keine Antwort, erscheint die gesendete Nachricht wieder oben im Posteingang.' },
      ...timePresets('followup').map((p) => ({ label: p.label, icon: 'bell', onclick: () => { followupAt = p.date.toISOString(); drawFollow(); markDirty(); } })),
      { label: 'Zeitpunkt wählen …', icon: 'clock', onclick: async () => {
        const d = await pickDateTime('Erinnern, falls keine Antwort', { label: 'Erinnern am', initial: followupAt ? new Date(followupAt) : null });
        if (d) { followupAt = d.toISOString(); drawFollow(); markDirty(); }
      } },
      followupAt ? { label: 'Keine Erinnerung', icon: 'close', onclick: () => { followupAt = null; drawFollow(); markDirty(); } } : null,
    ]);
  }
  async function snippetMenu(anchor) {
    if (!quill) return;
    const sel = quill.getSelection() || lastSel;
    const items = await loadSnippets();
    popupMenu(anchor, [
      ...(items.length ? items.map((sn) => ({ label: sn.name + (sn.kind === 'template' ? ' (Vorlage)' : '') + (sn.shortcut ? '  #' + sn.shortcut : ''), icon: sn.kind === 'template' ? 'file' : 'snippet',
        onclick: () => (sn.kind === 'template' ? applyTemplate(sn, sel) : insertSnippet(sn, sel)) }))
        : [{ note: 'Noch keine Textbausteine oder Vorlagen angelegt.' }]),
      '-',
      { label: 'Textbausteine & Vorlagen verwalten …', icon: 'settings', onclick: () => close(true).then(afterClose).then(() => { location.hash = '#/settings/snippets'; }) },
    ]);
  }
  /** Vorlage: Empfänger ergänzen, Betreff setzen (nur wenn leer oder bestätigt), Text einfügen. */
  async function applyTemplate(sn, sel) {
    const fill = (text) => text.replace(/\{datum\}/gi, new Date().toLocaleDateString(LOCALE));
    if (sn.to) to.add(sn.to);
    if (sn.cc) { cc.add(sn.cc); ccRow.hidden = false; bccRow.hidden = false; ccToggle.hidden = true; }
    if (sn.subject) {
      const cur = subject.value.trim();
      if (!cur || cur === fill(sn.subject) || await confirmDialog('Betreff ersetzen?', `„${cur}“ durch „${fill(sn.subject)}“ ersetzen?`, { okLabel: 'Ersetzen' })) subject.value = fill(sn.subject);
    }
    if (sn.body_html.replace(/<[^>]+>/g, '').trim()) insertSnippet(sn, sel);
    else markDirty();
  }
  /** Freie Zeiten aus dem Kalender als Liste in den Text einfügen. */
  function freeSlotsDialog() {
    if (!quill) return;
    const sel = quill.getSelection() || lastSel;
    const dur = h('select', null, [[30, '30 Minuten'], [60, '1 Stunde'], [90, '1,5 Stunden'], [120, '2 Stunden']].map(([v, l]) => h('option', { value: v, selected: v === Number(localStorage.getItem('mmc.free.min') || 60) }, l)));
    const span = h('select', null, [[3, 'nächste 3 Werktage'], [7, 'nächste Woche'], [14, 'nächste 2 Wochen']].map(([v, l]) => h('option', { value: v, selected: v === 7 }, l)));
    const list = h('div', { class: 'free-slots' }, h('div', { class: 'spinner' }));
    let items = [];
    const fmtDay = new Intl.DateTimeFormat(LOCALE, { weekday: 'short', day: '2-digit', month: '2-digit' });
    const fmtTime = new Intl.DateTimeFormat(LOCALE, { hour: '2-digit', minute: '2-digit' });
    const label = (x) => `${fmtDay.format(new Date(x.start))}, ${fmtTime.format(new Date(x.start))}–${fmtTime.format(new Date(x.end))}${LANG === 'en' ? '' : ' Uhr'}`;
    const load = async () => {
      localStorage.setItem('mmc.free.min', dur.value);
      mount(list, h('div', { class: 'spinner' }));
      try {
        items = (await api(`/api/calendar/free?minutes=${dur.value}&days=${span.value}&limit=6`)).items;
        mount(list, items.length
          ? items.map((x) => { x.box = h('input', { type: 'checkbox', checked: true }); return h('label', { class: 'check' }, x.box, h('span', null, label(x))); })
          : h('p', { class: 'muted' }, 'In diesem Zeitraum ist werktags zwischen 9 und 17 Uhr nichts mehr frei.'));
      } catch (e) { mount(list, h('p', { class: 'error-text' }, e.message)); }
    };
    dur.addEventListener('change', load);
    span.addEventListener('change', load);
    load();
    modal('Freie Zeiten vorschlagen', h('div', { class: 'free-dialog' },
      h('div', { class: 'grid2' }, h('label', { class: 'field' }, h('span', { class: 'field-label' }, 'Dauer'), dur), h('label', { class: 'field' }, h('span', { class: 'field-label' }, 'Zeitraum'), span)),
      list,
      h('p', { class: 'muted small' }, 'Berücksichtigt alle sichtbaren Kalender; ganztägige Einträge blockieren nicht. Zwischen Terminen bleiben 15 Minuten Luft.')), {
      actions: [
        { label: 'Abbrechen' },
        { label: 'Einfügen', primary: true, onclick: () => {
          const chosen = items.filter((x) => x.box?.checked);
          if (!chosen.length) { toast('Bitte mindestens einen Termin wählen.', 'error'); return false; }
          const esc = (text) => text.replace(/[&<>]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' }[c]));
          const html = t('<p>Passt Ihnen einer dieser Termine?</p><ul>') + chosen.map((x) => `<li>${esc(label(x))}</li>`).join('') + '</ul><p><br></p>';
          const index = sel ? sel.index : Math.max(0, quill.getLength() - 1);
          quill.clipboard.dangerouslyPasteHTML(index, html, 'user');
          quill.focus();
          markDirty();
        } },
      ],
    });
  }
  function insertSnippet(sn, sel, replaceLen = 0) {
    const first = collect().to[0] || {};
    const full = (first.name || '').trim();
    const esc = (text) => text.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    const html = sn.body_html
      .replace(/\{vorname\}/gi, esc(full.split(/\s+/)[0] || ''))
      .replace(/\{name\}/gi, esc(full))
      .replace(/\{datum\}/gi, new Date().toLocaleDateString(LOCALE));
    const index = sel ? sel.index : Math.max(0, quill.getLength() - 1);
    if (replaceLen) quill.deleteText(index - replaceLen, replaceLen, 'user');
    const at = index - replaceLen;
    quill.clipboard.dangerouslyPasteHTML(at, html, 'user');
    quill.focus();
    markDirty();
  }
  // „#kürzel“ + Tab → Textbaustein (vor Quills eigener Tab-Taste abfangen)
  editorBox.addEventListener('keydown', async (e) => {
    if (e.key !== 'Tab' || e.shiftKey || !quill) return;
    const sel = quill.getSelection();
    if (!sel || sel.length) return;
    const before = quill.getText(Math.max(0, sel.index - 41), Math.min(41, sel.index));
    const m = before.match(/(?:^|\s)#([\p{L}\p{N}_-]{1,40})$/u);
    if (!m) return;
    const sn = (snippetCache || []).find((x) => x.shortcut && x.shortcut === m[1].toLowerCase());
    if (!sn) return;
    e.preventDefault();
    e.stopPropagation();
    insertSnippet(sn, sel, m[1].length + 1);
  }, true);
  loadSnippets();

  const onKey = (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); send(); }
    if (e.key === 'Escape' && !document.querySelector('.modal-backdrop')) { e.preventDefault(); close(); }
  };
  document.addEventListener('keydown', onKey);
  // Fenster/Tab schließen, während noch Ungespeichertes da ist: nachfragen (Autospeichern läuft nach 2 s)
  function onLeave(e) { if (dirty && !closed) { e.preventDefault(); e.returnValue = ''; } }
  window.addEventListener('beforeunload', onLeave);

  open = { shell, close };
  if (!draft.to.length) setTimeout(() => to.focus(), 50);
  else if (!draft.subject) setTimeout(() => subject.focus(), 50);
  else setTimeout(() => quill?.focus(), 50);
}

// ---------------------------------------------------------------- Entwurfslisten
export async function renderDraftList(pane, which) {
  const title = which === 'approvals' ? 'KI-Freigaben' : 'Entwürfe';
  const listEl = h('div', { class: 'msg-list' }, h('div', { class: 'list-loading' }, h('div', { class: 'spinner' })));
  mount(pane,
    h('header', { class: 'pane-head' },
      h('button', { class: 'icon-btn only-narrow', title: 'Menü', onclick: () => toggleDrawer(true) }, icon('menu')),
      h('div', { class: 'pane-title' }, h('h1', null, title), which === 'approvals' ? h('small', null, 'Wird erst nach Ihrer Freigabe gesendet') : null)),
    listEl);
  pullToRefresh(listEl, () => renderDraftList(pane, which), { host: pane });
  try {
    const r = await api('/api/drafts?status=' + (which === 'approvals' ? 'pending' : 'drafts'));
    if (which !== 'approvals') {
      const sch = await api('/api/drafts?status=scheduled');
      sch.items.sort((x, y) => (x.send_at || '').localeCompare(y.send_at || ''));
      r.items = [...sch.items, ...r.items];
    }
    if (!r.items.length) {
      mount(listEl, h('div', { class: 'empty' }, icon(which === 'approvals' ? 'bot' : 'file', 40),
        h('p', null, which === 'approvals' ? 'Keine offenen Freigaben.' : 'Keine Entwürfe.')));
      return;
    }
    mount(listEl, r.items.map((d) => {
      const acc = accountById(d.account_id);
      const scheduled = d.status === 'scheduled';
      return h('a', { class: 'msg-item' + (scheduled ? ' scheduled' : ''), href: '#/' + which, onclick: (e) => { e.preventDefault(); openCompose({ draftId: d.id }); } },
        acc ? h('span', { class: 'acc-bar', style: { background: acc.color } }) : null,
        h('div', { class: 'avatar', style: { background: d.source === 'ai' ? '#7c3aed' : '#64748b' } }, d.source === 'ai' ? icon('bot', 18) : icon('file', 18)),
        h('div', { class: 'msg-main' },
          h('div', { class: 'row1' }, h('span', { class: 'from' }, d.to.length ? 'An: ' + d.to.map(addrShort).join(', ') : '(kein Empfänger)'),
            scheduled ? h('span', { class: 'date sched', title: 'Geplanter Versand' }, icon('clock', 13), ' ', formatWhen(d.send_at)) : h('span', { class: 'date' }, formatListDate(d.updated_at))),
          h('div', { class: 'row2' }, h('span', { class: 'subject' }, d.subject || '(kein Betreff)')),
          h('div', { class: 'row3' }, d.ai_note ? '🤖 ' + d.ai_note : (d.preview || ' '))));
    }));
  } catch (e) {
    mount(listEl, h('div', { class: 'empty' }, e.message));
  }
}
