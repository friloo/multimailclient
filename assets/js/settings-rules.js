// MultiMailClient – Einstellungen: Filterregeln mit Editor und Testlauf.
import { h, icon, api, post, mount, toast, errorToast, confirmDialog, modal, formatFullDate, t } from './lib.js';
import { state, applyCounts } from './app.js';
import { field, check, card } from './settings-common.js';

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

export async function rulesTab(el) {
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
