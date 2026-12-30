// Kontakte: Adressbuch mit allen Feldern (abgeglichen mit Telefonen über CardDAV) und die selbst gelernten Adressen.
import { h, icon, api, post, mount, toast, errorToast, debounce, confirmDialog, initials, colorFor, BASE, t } from './lib.js';
import { toggleDrawer } from './app.js';
import { openCompose } from './compose.js';

const EMAIL_LABELS = [['home', 'Privat'], ['work', 'Arbeit'], ['other', 'Andere']];
const PHONE_LABELS = [['mobile', 'Mobil'], ['iphone', 'iPhone'], ['home', 'Privat'], ['work', 'Arbeit'], ['main', 'Haupt'], ['fax', 'Fax'], ['pager', 'Pager'], ['other', 'Andere']];
const ADR_LABELS = [['home', 'Privat'], ['work', 'Arbeit'], ['other', 'Andere']];
const URL_LABELS = [['homepage', 'Website'], ['home', 'Privat'], ['work', 'Arbeit'], ['other', 'Andere']];

const st = { pane: null, q: '', items: [], total: 0, tab: 'cards', sel: null, listBox: null, detail: null, seq: 0 };

const labelText = (labels, key) => (labels.find(([k]) => k === key)?.[1]) || key;

export function renderContacts(pane, sub) {
  st.pane = pane;
  st.tab = sub === 'suggestions' ? 'suggestions' : 'cards';
  const tabs = h('div', { class: 'seg' },
    h('a', { class: 'seg-btn' + (st.tab === 'cards' ? ' active' : ''), href: '#/contacts' }, 'Kontakte'),
    h('a', { class: 'seg-btn' + (st.tab === 'suggestions' ? ' active' : ''), href: '#/contacts/suggestions' }, 'Gelernte Adressen'));
  const head = h('header', { class: 'pane-head cal-head contacts-head' },
    h('button', { class: 'icon-btn only-narrow', title: 'Menü', onclick: () => toggleDrawer(true) }, icon('menu')),
    h('div', { class: 'pane-title' }, h('h1', null, 'Kontakte')),
    tabs,
    h('a', { class: 'btn', href: '#/mailings', title: 'Eine Nachricht einzeln an viele Kontakte senden' }, icon('send', 16), h('span', { class: 'hide-narrow' }, 'Serienmail')),
    st.tab === 'cards' ? h('button', { class: 'btn btn-primary', onclick: () => { location.hash = '#/contacts/new'; } }, icon('plus', 16), h('span', { class: 'hide-narrow' }, 'Neuer Kontakt')) : null);
  if (st.tab === 'suggestions') {
    const body = h('div', { class: 'contacts-page' });
    mount(pane, head, body);
    suggestions(body);
    return;
  }
  const search = h('input', { type: 'search', placeholder: 'Name, Firma, Adresse oder Telefon …', value: st.q, 'aria-label': 'Kontakte durchsuchen' });
  search.addEventListener('input', debounce(() => { st.q = search.value.trim(); load(); }, 250));
  st.listBox = h('div', { class: 'contacts-list', role: 'list' });
  st.detail = h('div', { class: 'contact-detail' });
  const tools = h('div', { class: 'contacts-tools' },
    h('label', { class: 'btn btn-small' }, icon('upload', 14), 'Importieren', h('input', { type: 'file', accept: '.vcf,text/vcard,text/x-vcard', hidden: true, onchange: importFile })),
    h('a', { class: 'btn btn-small', href: BASE + '/contacts/cards.vcf' }, icon('download', 14), 'Exportieren'));
  mount(pane, head, h('div', { class: 'contacts-split' + (sub ? ' has-detail' : '') },
    h('div', { class: 'contacts-side' }, h('div', { class: 'att-search search' }, icon('search', 16), search), st.listBox, tools),
    st.detail));
  load();
  openSub(sub);
}

async function importFile(e) {
  const file = e.target.files[0];
  e.target.value = '';
  if (!file) return;
  if (file.size > 20 * 1024 * 1024) { toast('Die Datei ist zu groß (höchstens 20 MB).', 'error'); return; }
  try {
    const r = await post('/api/cards/import', { vcf: await file.text() });
    toast(t(`${r.created} neu, ${r.updated} aktualisiert`) + (r.skipped ? t(`, ${r.skipped} nicht lesbar`) : '') + '.', 'success', 6000);
    load();
  } catch (err) { errorToast(err); }
}

export async function load() {
  const seq = ++st.seq;
  try {
    const r = await api('/api/cards?limit=1000&q=' + encodeURIComponent(st.q));
    if (seq !== st.seq) return;
    st.items = r.items;
    st.total = r.total;
    drawList();
  } catch (e) { errorToast(e); }
}

function avatar(c, cls = '') {
  const el = h('div', { class: 'avatar ' + cls, 'aria-hidden': 'true', style: { background: colorFor(c.fn || c.email || String(c.id)) } }, initials(c.fn || c.email || '?'));
  if (c.has_photo) {
    const img = h('img', { src: `${BASE}/api/cards/${c.id}/photo?v=${encodeURIComponent(c.etag || '')}`, alt: '' });
    img.addEventListener('load', () => el.classList.add('has-photo'));
    el.append(img);
  }
  return el;
}

function drawList() {
  if (!st.listBox) return;
  let letter = '';
  const rows = [];
  for (const c of st.items) {
    const l = c.letter || (c.fn || '#').slice(0, 1).toUpperCase();
    if (!st.q && l !== letter) { letter = l; rows.push(h('div', { class: 'contacts-letter', 'aria-hidden': 'true' }, l)); }
    rows.push(h('a', { class: 'contact-item' + (st.sel === c.id ? ' active' : ''), href: '#/contacts/' + c.id, role: 'listitem', 'data-id': c.id },
      avatar(c, 'small'),
      h('div', { class: 'grow' }, h('div', { class: 'contact-name' }, c.fn || c.email || '(ohne Namen)'),
        h('div', { class: 'muted small' }, c.org || c.email || c.phone))));
  }
  mount(st.listBox, rows.length ? rows : h('p', { class: 'muted empty-note' }, st.q ? 'Keine Treffer.' : 'Noch keine Kontakte. Legen Sie einen an, importieren Sie eine vCard-Datei oder übernehmen Sie Adressen aus „Gelernte Adressen“.'));
}

async function openSub(sub) {
  st.sel = sub && /^\d+$/.test(sub) ? Number(sub) : null;
  drawList();
  if (!st.detail) return;
  if (sub === 'new') { editForm(null); return; }
  if (!st.sel) {
    mount(st.detail, h('div', { class: 'reader-empty' }, icon('users', 56), h('p', null, 'Wählen Sie einen Kontakt aus.'),
      h('p', { class: 'muted small' }, 'Kontakte lassen sich mit iPhone, Android und anderen Programmen abgleichen – siehe Einstellungen → Geräte & Abgleich.')));
    return;
  }
  try {
    const c = (await api('/api/cards/' + st.sel)).card;
    showCard(c);
  } catch (e) { errorToast(e); location.hash = '#/contacts'; }
}

export function routeContacts(pane, sub, prevName) {
  if (prevName !== 'contacts' || !st.listBox || !pane.contains(st.listBox) || (sub === 'suggestions') !== (st.tab === 'suggestions')) {
    renderContacts(pane, sub);
    return;
  }
  pane.querySelector('.contacts-split')?.classList.toggle('has-detail', !!sub);
  openSub(sub);
}

function bdayText(b) {
  if (!b) return '';
  const m = /^(\d{4}|-)-(\d{2})-(\d{2})$/.exec(b);
  if (!m) return b;
  const d = new Date(2000, Number(m[2]) - 1, Number(m[3]));
  const text = d.toLocaleDateString(document.documentElement.lang || 'de', { day: 'numeric', month: 'long' });
  if (m[1] === '-') return text;
  const now = new Date();
  let age = now.getFullYear() - Number(m[1]);
  if (now.getMonth() + 1 < Number(m[2]) || (now.getMonth() + 1 === Number(m[2]) && now.getDate() < Number(m[3]))) age--;
  return `${text} ${m[1]} (${age})`;
}

function showCard(c) {
  const sub = [c.title, c.department, c.org].filter(Boolean).join(' · ');
  const rowsOf = (title, items) => items.length ? h('section', { class: 'contact-sec' }, h('h3', null, title), items) : null;
  const line = (label, content) => h('div', { class: 'contact-line' }, h('span', { class: 'muted small contact-label' }, label), h('div', { class: 'contact-value' }, content));
  const adr = (a) => {
    const text = [a.street, [a.postal, a.city].filter(Boolean).join(' '), a.region, a.country].filter(Boolean).join('\n');
    return h('a', { href: 'https://www.openstreetmap.org/search?query=' + encodeURIComponent(text.replace(/\n/g, ', ')), target: '_blank', rel: 'noopener noreferrer', class: 'pre-line' }, text);
  };
  const back = h('a', { class: 'icon-btn only-narrow', href: '#/contacts', title: 'Zurück' }, icon('back'));
  mount(st.detail, h('div', { class: 'contact-card' },
    h('div', { class: 'contact-top' }, back, avatar(c, 'xl'),
      h('div', { class: 'grow' }, h('h2', null, c.fn || '(ohne Namen)'), sub ? h('div', { class: 'muted' }, sub) : null, c.nickname ? h('div', { class: 'muted small' }, '„' + c.nickname + '“') : null),
      h('div', { class: 'btn-row' },
        h('a', { class: 'btn', href: `#/contacts/${c.id}/edit`, onclick: (e) => { e.preventDefault(); editForm(c); } }, icon('pen', 16), 'Bearbeiten'),
        h('button', { class: 'icon-btn', title: 'Löschen', onclick: async () => {
          if (!(await confirmDialog('Kontakt löschen?', `„${c.fn}“ wird gelöscht – auch auf verbundenen Telefonen.`, { okLabel: 'Löschen', danger: true }))) return;
          try { await post(`/api/cards/${c.id}/delete`); toast('Gelöscht.', 'success'); location.hash = '#/contacts'; load(); } catch (e) { errorToast(e); }
        } }, icon('trash', 16)))),
    rowsOf('E-Mail', c.emails.map((e) => line(labelText(EMAIL_LABELS, e.label), h('span', null,
      h('a', { href: '#', onclick: (ev) => { ev.preventDefault(); openCompose({ to: e.value }); } }, e.value))))),
    rowsOf('Telefon', c.phones.map((p) => line(labelText(PHONE_LABELS, p.label), h('a', { href: 'tel:' + p.value.replace(/[^\d+]/g, '') }, p.value)))),
    rowsOf('Adresse', c.addresses.map((a) => line(labelText(ADR_LABELS, a.label), adr(a)))),
    rowsOf('Web', c.urls.map((u) => line(labelText(URL_LABELS, u.label), /^https?:\/\//i.test(u.value) ? h('a', { href: u.value, target: '_blank', rel: 'noopener noreferrer' }, u.value) : u.value))),
    c.birthday ? rowsOf('Geburtstag', [line('', bdayText(c.birthday))]) : null,
    c.note ? rowsOf('Notiz', [h('div', { class: 'pre-line' }, c.note)]) : null));
}

/** Bild verkleinern (höchstens 400 px) und als JPEG-data-URL liefern. */
function shrinkImage(file) {
  return new Promise((resolve, reject) => {
    const img = new Image();
    img.onload = () => {
      const s = Math.min(1, 400 / Math.max(img.width, img.height));
      const c = document.createElement('canvas');
      c.width = Math.round(img.width * s);
      c.height = Math.round(img.height * s);
      c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
      URL.revokeObjectURL(img.src);
      resolve(c.toDataURL('image/jpeg', 0.85));
    };
    img.onerror = () => reject(new Error(t('Das Bild lässt sich nicht lesen.')));
    img.src = URL.createObjectURL(file);
  });
}

function editForm(c) {
  const v = c || { fn: '', given: '', family: '', prefix: '', middle: '', suffix: '', nickname: '', org: '', department: '', title: '', emails: [], phones: [], addresses: [], urls: [], birthday: '', note: '', has_photo: false };
  let photo; // undefined = unverändert, '' = entfernen, data-URL = neu
  const inp = (value, attrs = {}) => h('input', { type: 'text', value: value || '', ...attrs });
  const f = {
    prefix: inp(v.prefix, { placeholder: 'Dr.' }), given: inp(v.given, { autocomplete: 'off' }), family: inp(v.family, { autocomplete: 'off' }),
    org: inp(v.org), department: inp(v.department), title: inp(v.title), nickname: inp(v.nickname),
    note: h('textarea', { rows: 3 }, v.note || ''),
  };
  const opts = (labels, cur) => {
    const list = labels.some(([k]) => k === cur) || !cur ? labels : [...labels, [cur, cur]];
    return list.map(([k, l]) => h('option', { value: k, selected: k === cur }, l));
  };
  const multi = (items, labels, makeRow, emptyRow) => {
    const box = h('div', { class: 'contact-multi' });
    const rows = [];
    const add = (item) => {
      const r = makeRow(item, labels);
      const el = h('div', { class: 'contact-multi-row' }, r.el, h('button', { type: 'button', class: 'icon-btn', title: 'Entfernen', onclick: () => { el.remove(); rows.splice(rows.indexOf(r), 1); } }, icon('close', 14)));
      rows.push(r);
      box.append(el);
    };
    items.forEach(add);
    const addBtn = h('button', { type: 'button', class: 'link-btn', onclick: () => add(emptyRow) }, icon('plus', 14), ' hinzufügen');
    return { el: h('div', null, box, addBtn), values: () => rows.map((r) => r.value()) };
  };
  const simpleRow = (type) => (item, labels) => {
    const sel = h('select', { 'aria-label': 'Art' }, opts(labels, item.label));
    const val = h('input', { type, value: item.value || '' });
    return { el: h('div', { class: 'contact-pair' }, sel, val), value: () => ({ label: sel.value, value: val.value.trim() }) };
  };
  const adrRow = (item, labels) => {
    const sel = h('select', { 'aria-label': 'Art' }, opts(labels, item.label));
    const street = h('textarea', { rows: 2, placeholder: 'Straße und Hausnummer' }, item.street || '');
    const postal = inp(item.postal, { placeholder: 'PLZ', class: 'contact-postal' });
    const city = inp(item.city, { placeholder: 'Ort' });
    const region = inp(item.region, { placeholder: 'Bundesland' });
    const country = inp(item.country, { placeholder: 'Land' });
    return {
      el: h('div', { class: 'contact-adr' }, sel, street, h('div', { class: 'contact-pair' }, postal, city), h('div', { class: 'contact-pair' }, region, country)),
      value: () => ({ label: sel.value, street: street.value.trim(), postal: postal.value.trim(), city: city.value.trim(), region: region.value.trim(), country: country.value.trim() }),
    };
  };
  const emails = multi(v.emails, EMAIL_LABELS, simpleRow('email'), { label: 'home', value: '' });
  const phones = multi(v.phones, PHONE_LABELS, simpleRow('tel'), { label: 'mobile', value: '' });
  const adrs = multi(v.addresses, ADR_LABELS, adrRow, { label: 'home' });
  const urls = multi(v.urls, URL_LABELS, simpleRow('url'), { label: 'homepage', value: '' });
  const bm = /^(\d{4}|-)-(\d{2})-(\d{2})$/.exec(v.birthday || '');
  const bday = h('input', { type: 'date', value: bm ? (bm[1] === '-' ? `2000-${bm[2]}-${bm[3]}` : v.birthday) : '' });
  const noYear = h('input', { type: 'checkbox', checked: !!bm && bm[1] === '-' });
  const av = avatar(v.id ? v : { fn: v.fn || '?' }, 'xl');
  const photoBtns = h('div', { class: 'btn-row' },
    h('label', { class: 'btn btn-small' }, icon('image', 14), 'Foto wählen', h('input', { type: 'file', accept: 'image/*', hidden: true, onchange: async (e) => {
      const file = e.target.files[0];
      e.target.value = '';
      if (!file) return;
      try {
        photo = await shrinkImage(file);
        av.querySelector('img')?.remove();
        av.append(h('img', { src: photo, alt: '' }));
        av.classList.add('has-photo');
      } catch (err) { errorToast(err); }
    } })),
    h('button', { type: 'button', class: 'btn btn-small', onclick: () => { photo = ''; av.querySelector('img')?.remove(); av.classList.remove('has-photo'); } }, 'Foto entfernen'));
  const fieldRow = (label, el) => h('label', { class: 'field' }, h('span', { class: 'field-label' }, label), el);
  const save = async () => {
    const body = {
      prefix: f.prefix.value, given: f.given.value, family: f.family.value, middle: v.middle || '', suffix: v.suffix || '',
      org: f.org.value, department: f.department.value, title: f.title.value, nickname: f.nickname.value, note: f.note.value,
      emails: emails.values(), phones: phones.values(), addresses: adrs.values(), urls: urls.values(),
      birthday: bday.value ? (noYear.checked ? '--' + bday.value.slice(5) : bday.value) : '',
    };
    // Angezeigter Name: aus den Feldern neu bilden – außer die Namensfelder blieben gleich (dann bleibt z. B. „Mama“)
    const same = c && ['prefix', 'given', 'family', 'org'].every((k) => (body[k] || '').trim() === (v[k] || '').trim());
    body.fn = same ? v.fn : '';
    if (photo !== undefined) body.photo = photo;
    if (c) body.etag = c.etag;
    try {
      const r = await post(c ? `/api/cards/${c.id}` : '/api/cards', body);
      toast('Gespeichert.', 'success');
      await load();
      if (c && location.hash === '#/contacts/' + c.id) showCard(r.card);
      else location.hash = '#/contacts/' + r.card.id;
    } catch (e) { errorToast(e); }
  };
  const back = h('a', { class: 'icon-btn only-narrow', href: c ? '#/contacts/' + c.id : '#/contacts', title: 'Zurück' }, icon('back'));
  mount(st.detail, h('form', { class: 'contact-card contact-form', onsubmit: (e) => { e.preventDefault(); save(); } },
    h('div', { class: 'contact-top' }, back, av, h('div', { class: 'grow' }, h('h2', null, c ? 'Kontakt bearbeiten' : 'Neuer Kontakt'), photoBtns)),
    h('div', { class: 'contact-grid' },
      fieldRow('Vorname', f.given), fieldRow('Nachname', f.family), fieldRow('Titel', f.prefix), fieldRow('Spitzname', f.nickname),
      fieldRow('Firma', f.org), fieldRow('Abteilung', f.department), fieldRow('Position', f.title)),
    h('section', { class: 'contact-sec' }, h('h3', null, 'E-Mail'), emails.el),
    h('section', { class: 'contact-sec' }, h('h3', null, 'Telefon'), phones.el),
    h('section', { class: 'contact-sec' }, h('h3', null, 'Adresse'), adrs.el),
    h('section', { class: 'contact-sec' }, h('h3', null, 'Web'), urls.el),
    h('section', { class: 'contact-sec' }, h('h3', null, 'Geburtstag'),
      h('div', { class: 'contact-pair' }, bday, h('label', { class: 'check' }, noYear, h('span', null, 'Jahr unbekannt')))),
    h('section', { class: 'contact-sec' }, h('h3', null, 'Notiz'), f.note),
    h('div', { class: 'actions' },
      h('a', { class: 'btn', href: c ? '#/contacts/' + c.id : '#/contacts', onclick: (e) => { if (c) { e.preventDefault(); showCard(c); } } }, 'Abbrechen'),
      h('button', { type: 'submit', class: 'btn btn-primary' }, 'Speichern'))));
  f.given.focus();
}

// Selbst gelernte Adressen (Vorschläge beim Schreiben) – lassen sich als Kontakt übernehmen
function suggestions(el) {
  const q = h('input', { type: 'search', placeholder: 'Name oder Adresse suchen …', 'aria-label': 'Adressen durchsuchen' });
  const listBox = h('div', { class: 'contacts-list' });
  const info = h('p', { class: 'muted small' });
  let offset = 0;
  const PAGE = 100;
  const load2 = async (reset = true) => {
    if (reset) offset = 0;
    try {
      const r = await api(`/api/contacts?limit=${PAGE}&offset=${offset}&q=${encodeURIComponent(q.value.trim())}`);
      const rows = r.items.map(row);
      if (reset) mount(listBox, rows.length ? rows : h('p', { class: 'muted' }, q.value ? 'Keine Treffer.' : 'Noch keine Adressen.'));
      else { listBox.querySelector('.more')?.remove(); listBox.append(...rows); }
      offset += r.items.length;
      if (offset < r.total) listBox.append(h('button', { class: 'btn btn-small more', onclick: () => load2(false) }, 'Weitere laden'));
      info.textContent = t(`${r.total} Adresse${r.total === 1 ? '' : 'n'}`);
    } catch (e) { errorToast(e); }
  };
  const row = (c) => h('div', { class: 'contact-row' },
    h('div', { class: 'avatar small', style: { background: colorFor(c.email) } }, initials(c.name || c.email)),
    h('div', { class: 'grow' }, h('strong', null, c.name || c.email), c.name ? h('div', { class: 'muted small' }, c.email) : null),
    h('span', { class: 'muted small hide-narrow', title: 'Gesendet / empfangen' }, c.sent_count || c.received_count ? t(`${c.sent_count} gesendet · ${c.received_count} empfangen`) : t('von Hand')),
    h('button', { class: 'btn btn-small', title: 'Als Kontakt speichern', onclick: async () => {
      try { const r = await post('/api/cards/from-address', { email: c.email, name: c.name }); toast('Als Kontakt gespeichert.', 'success'); location.hash = '#/contacts/' + r.card.id; } catch (e) { errorToast(e); }
    } }, icon('plus', 14), h('span', { class: 'hide-narrow' }, 'Kontakt')),
    h('button', { class: 'icon-btn', title: 'Nicht mehr vorschlagen', onclick: async () => {
      if (!(await confirmDialog('Nicht mehr vorschlagen?', `${c.email} wird aus den gelernten Adressen entfernt und beim Schreiben nicht mehr vorgeschlagen – auch nicht, wenn neue Mails von dieser Adresse kommen.`, { okLabel: 'Entfernen', danger: true }))) return;
      try { await post(`/api/contacts/${c.id}/hide`); load2(); } catch (e) { errorToast(e); }
    } }, icon('trash', 16)));
  q.addEventListener('input', debounce(() => load2(), 250));
  mount(el, h('div', { class: 'card' },
    h('p', { class: 'muted' }, 'Diese Liste füllt sich von selbst: mit allen, denen Sie schreiben, und mit Absendern, die Ihnen schreiben (ohne Newsletter und automatische Absender). Sie dient nur den Vorschlägen beim Schreiben und wird nicht mit Telefonen abgeglichen – wichtige Adressen übernehmen Sie mit „Kontakt“ ins Adressbuch.'),
    h('div', { class: 'toolbar-row' }, q), info, listBox));
  load2();
}
