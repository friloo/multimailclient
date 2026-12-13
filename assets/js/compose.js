// MultiMailClient – Verfassen, Entwürfe und KI-Freigaben.
import { h, icon, api, post, mount, toast, errorToast, BASE, confirmDialog, promptDialog, popupMenu, formatSize, formatListDate, addrText, addrShort, debounce } from './lib.js';
import { state, applyCounts, toggleDrawer, accountById } from './app.js';

let open = null; // aktuell geöffnetes Fenster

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
function recipientInput(initial = [], placeholder = '') {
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
      const t = part.trim();
      if (!t) continue;
      const m = t.match(/^(.*)<([^>]+)>$/);
      if (m) out.push({ name: m[1].trim().replace(/^"|"$/g, ''), email: m[2].trim() });
      else out.push({ name: '', email: t });
    }
    return out;
  };
  const commit = () => {
    const t = input.value.trim();
    if (!t) return;
    value.push(...parse(t));
    input.value = '';
    sugg.hidden = true;
    draw(); changed();
  };
  let active = -1;
  let items = [];
  const search = debounce(async () => {
    const q = input.value.trim();
    if (q.length < 2) { sugg.hidden = true; return; }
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

function setupQuill(container) {
  const Quill = window.Quill;
  if (!Quill) return null;
  registerQuillFormats();
  return new Quill(container, {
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
  });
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
    await open.close(true);
  }
  if (!state.accounts.length) { toast('Bitte zuerst ein Mailkonto einrichten.', 'error'); location.hash = '#/settings/accounts'; return; }
  toggleDrawer(false);
  let draft;
  const shell = h('div', { class: 'compose', role: 'dialog', 'aria-label': 'Nachricht verfassen' }, h('div', { class: 'compose-loading' }, h('div', { class: 'spinner' })));
  document.body.append(shell);
  document.body.classList.add('composing');
  try {
    if (opts.draftId) {
      draft = (await api('/api/drafts/' + opts.draftId)).draft;
    } else {
      const body = {};
      if (opts.mode) { body.mode = opts.mode; body.ref_message_id = opts.refId; }
      if (opts.to) body.to = opts.to;
      if (opts.bodyHtml) body.body_html = opts.bodyHtml;
      const accId = state.route.folderId ? state.accounts.find((a) => a.folders.some((f) => f.id === state.route.folderId))?.id : null;
      if (accId && !opts.mode) body.account_id = accId;
      draft = (await post('/api/drafts', body)).draft;
      draft.fresh = true;
    }
  } catch (e) {
    shell.remove(); document.body.classList.remove('composing');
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
  const from = h('select', { class: 'from-select' }, fromOptions);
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
  let sigRemoved = false;
  const sigWrap = h('div', { class: 'compose-sig' });
  const drawSig = () => {
    const acc = accountById(fromValue().account_id);
    if (sigHtml) {
      const content = h('div', { class: 'compose-sig-content' });
      content.innerHTML = sigHtml; // serverseitig bereinigt (HtmlSanitizer)
      mount(sigWrap,
        h('div', { class: 'compose-sig-head' },
          h('span', { class: 'muted small' }, '-- Signatur'),
          h('button', { type: 'button', class: 'link-btn small', title: 'Signatur aus dieser Nachricht entfernen', onclick: () => { sigHtml = ''; sigRemoved = true; drawSig(); markDirty(); } }, 'Entfernen')),
        content);
    } else if (acc?.signature_html) {
      mount(sigWrap, h('button', { type: 'button', class: 'link-btn small', onclick: () => { sigHtml = acc.signature_html; sigRemoved = false; drawSig(); markDirty(); } }, '+ Signatur einfügen'));
    } else {
      mount(sigWrap);
    }
  };

  const drawAtts = () => mount(attList, (draft.attachments || []).map((a) => h('span', { class: 'att-chip' },
    icon('paperclip', 14), h('span', null, a.filename), h('small', null, formatSize(a.size)),
    h('button', { type: 'button', title: 'Entfernen', onclick: async () => {
      try { await post(`/api/drafts/${draft.id}/attachments/${a.id}/delete`); draft.attachments = draft.attachments.filter((x) => x.id !== a.id); drawAtts(); } catch (e) { errorToast(e); }
    } }, '×'))));
  drawAtts();

  const upload = async (files) => {
    for (const f of files) {
      const fd = new FormData();
      fd.append('file', f);
      const chip = h('span', { class: 'att-chip uploading' }, h('div', { class: 'spinner tiny' }), f.name);
      attList.append(chip);
      try {
        const r = await api(`/api/drafts/${draft.id}/attachments`, { method: 'POST', form: fd });
        draft.attachments = [...(draft.attachments || []), r.attachment];
      } catch (e) { errorToast(e); }
      chip.remove();
      drawAtts();
    }
  };
  fileInput.addEventListener('change', () => { upload([...fileInput.files]); fileInput.value = ''; });

  const aiBanner = isAi ? h('div', { class: 'banner banner-ai' }, icon('bot', 18),
    h('div', null, h('strong', null, pending ? 'Von der KI vorbereitet – wartet auf Ihre Freigabe' : 'Von der KI vorbereitet'),
      draft.ai_note ? h('div', { class: 'small' }, draft.ai_note) : null)) : null;
  const errBanner = draft.error ? h('div', { class: 'banner banner-error' }, icon('alert', 18), h('span', null, 'Letzter Sendeversuch fehlgeschlagen: ' + draft.error)) : null;

  const aiBtn = h('button', { class: 'btn btn-ghost ai-rewrite-btn', title: 'Mit Claude umformulieren', onmousedown: (e) => e.preventDefault(), onclick: (e) => aiMenu(e.currentTarget) }, icon('sparkles', 16), h('span', { class: 'hide-narrow' }, 'Umformulieren'));
  const aiUndo = h('div', { class: 'banner banner-ai ai-undo', hidden: true });
  const sendBtn = h('button', { class: 'btn btn-primary', onclick: () => send() }, icon('send', 16), isAi && pending ? 'Freigeben & senden' : 'Senden');
  const header = h('div', { class: 'compose-head' },
    h('strong', null, draft.ref_mode === 'forward' ? 'Weiterleiten' : draft.ref_mode ? 'Antworten' : 'Neue Nachricht'),
    h('div', { class: 'spacer' }),
    h('button', { class: 'icon-btn hide-narrow', title: 'Größe umschalten', onclick: () => shell.classList.toggle('maximized') }, icon('layers', 16)),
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
      sendBtn,
      h('button', { class: 'icon-btn', title: 'Datei anhängen', onclick: () => fileInput.click() }, icon('paperclip')),
      aiBtn,
      fileInput,
      status,
      h('div', { class: 'spacer' }),
      isAi && pending ? h('button', { class: 'btn btn-danger-outline', onclick: () => reject() }, 'Ablehnen') : null,
      h('button', { class: 'icon-btn', title: 'Entwurf verwerfen', onclick: () => discard() }, icon('trash'))));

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
      confirmDialog('Claude ist noch nicht eingerichtet', 'Zum Umformulieren wird ein API-Schlüssel von Anthropic benötigt. Jetzt in den Einstellungen hinterlegen? (Der Entwurf bleibt gespeichert.)', { okLabel: 'Zu den Einstellungen' })
        .then((ok) => { if (ok) { close(true).then(() => { location.hash = '#/settings/ai'; }); } });
      return;
    }
    const sel = quill.getSelection() || lastSel;
    const hasSel = !!(sel && sel.length > 0);
    const items = AI_PRESETS.map(([key, label, ic]) => ({ label, icon: ic, onclick: () => aiRun(key, '', sel) }));
    items.push('-', { label: 'Eigene Anweisung …', icon: 'pen', onclick: async () => {
      const text = await promptDialog('Mit Claude umformulieren', hasSel ? 'Was soll mit dem markierten Text geschehen?' : 'Was soll mit dem Text geschehen?', '');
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
    mount(aiUndo, h('div', { class: 'spinner tiny' }), h('span', null, 'Claude formuliert um …'));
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
      mount(aiUndo, icon('sparkles', 18), h('span', null, 'Mit Claude umformuliert. Bitte prüfen Sie den Text vor dem Senden.'),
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
    include_quote: includeQuote,
  });

  const save = async (final = false) => {
    if (closed && !dirty) return;
    dirty = false;
    status.textContent = 'Speichert …';
    try {
      saving = post(`/api/drafts/${draft.id}`, collect(final));
      await saving;
      status.textContent = 'Gespeichert';
    } catch (e) {
      status.textContent = 'Nicht gespeichert';
      if (e.status === 422) toast(e.message, 'error');
    } finally { saving = null; }
  };
  const autosave = debounce(() => { if (dirty) save(); }, 2000);
  function markDirty() { dirty = true; status.textContent = ''; autosave(); }
  [to, cc, bcc].forEach((r) => r.onChange(markDirty));
  subject.addEventListener('input', markDirty);
  from.addEventListener('change', () => {
    // Anderes Konto → dessen Signatur, solange sie nicht bewusst entfernt wurde
    if (!sigRemoved) sigHtml = accountById(fromValue().account_id)?.signature_html || '';
    drawSig();
    markDirty();
  });
  drawSig();

  const isEmpty = () => {
    const c = collect(true);
    return !c.to.length && !c.cc.length && !c.bcc.length && !c.subject.trim() && !c.body_html && !(draft.attachments || []).length;
  };

  async function close(silent = false) {
    if (closed) return;
    closed = true;
    if (draft.fresh && isEmpty() && !draft.ref_message_id) {
      post(`/api/drafts/${draft.id}/delete`).catch(() => {});
    } else if (dirty) {
      await save(true);
      if (!silent) toast('Als Entwurf gespeichert.', 'info', 2500);
    }
    teardown();
    api('/api/counts').then(applyCounts).catch(() => {});
  }
  function teardown() {
    shell.remove();
    document.body.classList.remove('composing');
    document.removeEventListener('keydown', onKey);
    if (open?.shell === shell) open = null;
    if (location.hash.startsWith('#/drafts') || location.hash.startsWith('#/approvals')) {
      import('./app.js').then((m) => m.route());
    }
  }
  async function discard() {
    if (!isEmpty() && !(await confirmDialog('Entwurf verwerfen?', 'Der Entwurf wird gelöscht.', { okLabel: 'Verwerfen', danger: true }))) return;
    closed = true;
    dirty = false; // ausstehendes Autospeichern verwerfen – der Entwurf existiert nicht mehr
    try { await post(`/api/drafts/${draft.id}/delete`); } catch (e) { errorToast(e); }
    teardown();
    api('/api/counts').then(applyCounts).catch(() => {});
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
    if (isAi && pending && !(await confirmDialog('Freigeben und senden?', `Die von der KI vorbereitete Nachricht wird jetzt an ${data.to.concat(data.cc, data.bcc).map(addrText).join(', ')} gesendet.`, { okLabel: 'Senden' }))) return;
    sendBtn.disabled = true;
    status.textContent = 'Wird gesendet …';
    if (saving) await saving.catch(() => {});
    try {
      const r = await post(`/api/drafts/${draft.id}/send`, { draft: data });
      closed = true;
      dirty = false; // ausstehendes Autospeichern verwerfen – der Entwurf existiert nicht mehr
      applyCounts(r);
      toast(r.warning || 'Nachricht gesendet.', r.warning ? 'info' : 'success', r.warning ? 8000 : 3000);
      teardown();
    } catch (e) {
      sendBtn.disabled = false;
      status.textContent = '';
      errorToast(e);
    }
  }
  const onKey = (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); send(); }
    if (e.key === 'Escape' && !document.querySelector('.modal-backdrop')) { e.preventDefault(); close(); }
  };
  document.addEventListener('keydown', onKey);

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
  try {
    const r = await api('/api/drafts?status=' + (which === 'approvals' ? 'pending' : 'drafts'));
    if (!r.items.length) {
      mount(listEl, h('div', { class: 'empty' }, icon(which === 'approvals' ? 'bot' : 'file', 40),
        h('p', null, which === 'approvals' ? 'Keine offenen Freigaben.' : 'Keine Entwürfe.')));
      return;
    }
    mount(listEl, r.items.map((d) => {
      const acc = accountById(d.account_id);
      return h('a', { class: 'msg-item', href: '#/' + which, onclick: (e) => { e.preventDefault(); openCompose({ draftId: d.id }); } },
        acc ? h('span', { class: 'acc-bar', style: { background: acc.color } }) : null,
        h('div', { class: 'avatar', style: { background: d.source === 'ai' ? '#7c3aed' : '#64748b' } }, d.source === 'ai' ? icon('bot', 18) : icon('file', 18)),
        h('div', { class: 'msg-main' },
          h('div', { class: 'row1' }, h('span', { class: 'from' }, d.to.length ? 'An: ' + d.to.map(addrShort).join(', ') : '(kein Empfänger)'),
            h('span', { class: 'date' }, formatListDate(d.updated_at))),
          h('div', { class: 'row2' }, h('span', { class: 'subject' }, d.subject || '(kein Betreff)')),
          h('div', { class: 'row3' }, d.ai_note ? '🤖 ' + d.ai_note : (d.preview || ' '))));
    }));
  } catch (e) {
    mount(listEl, h('div', { class: 'empty' }, e.message));
  }
}
