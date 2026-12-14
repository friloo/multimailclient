// Signatur-Editor: Baukasten (Formular → Tabellen-Layout), visuell (Quill) mit Logo-Upload oder als HTML-Quelltext mit Vorschau.
import { h, icon, toast, confirmDialog } from './lib.js';
import { registerQuillFormats, SIG_FONTS, SIG_SIZES, labelQuill } from './compose.js';

const LOGO_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/svg+xml'];
const LOGO_MAX_INPUT = 5 * 1024 * 1024;   // Datei vom Rechner
const LOGO_MAX_STORED = 350 * 1024;       // eingebettet in die Signatur (Base64)
const LOGO_MAX_WIDTH = 600;               // gespeicherte Pixelbreite (scharf auf hochauflösenden Bildschirmen)
const LOGO_DISPLAY_WIDTH = 180;           // angezeigte Breite nach dem Einfügen

/** Kann der visuelle Editor dieses HTML verlustfrei darstellen? Tabellen-Layouts nicht. */
export function needsHtmlMode(html) {
  return /<(table|td|tr|th)\b/i.test(html || '');
}

/** Logo verkleinern und als data:-URL zurückgeben (wird beim Senden als eingebettetes Bild verschickt). */
export async function prepareLogo(file) {
  if (!LOGO_TYPES.includes(file.type)) throw new Error('Bitte ein Bild im Format PNG, JPG, GIF, WebP oder SVG wählen.');
  if (file.size > LOGO_MAX_INPUT) throw new Error('Das Bild ist zu groß (höchstens 5 MB).');
  const url = URL.createObjectURL(file);
  try {
    const img = await new Promise((resolve, reject) => {
      const i = new Image();
      i.onload = () => resolve(i);
      i.onerror = () => reject(new Error('Das Bild konnte nicht gelesen werden.'));
      i.src = url;
    });
    const nw = img.naturalWidth || 400;
    const nh = img.naturalHeight || Math.round(nw / 3);
    const jpeg = file.type === 'image/jpeg';
    let width = Math.min(nw, LOGO_MAX_WIDTH);
    let data = '';
    for (let attempt = 0; attempt < 4; attempt++) {
      const height = Math.max(1, Math.round(nh * width / nw));
      const c = document.createElement('canvas');
      c.width = width; c.height = height;
      const ctx = c.getContext('2d');
      if (jpeg) { ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, width, height); }
      ctx.imageSmoothingQuality = 'high';
      ctx.drawImage(img, 0, 0, width, height);
      data = c.toDataURL(jpeg ? 'image/jpeg' : 'image/png', 0.88);
      if (data.length <= LOGO_MAX_STORED) break;
      width = Math.round(width * 0.7);
    }
    if (data.length > LOGO_MAX_STORED) throw new Error('Das Logo ist auch verkleinert noch zu groß. Bitte eine einfachere Grafik wählen.');
    return { src: data, width: Math.min(LOGO_DISPLAY_WIDTH, width) };
  } finally {
    URL.revokeObjectURL(url);
  }
}


// ---------------------------------------------------------------- Baukasten
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const hex = (v, fallback) => (/^#[0-9a-f]{6}$/i.test(v || '') ? v : fallback);
const nl2br = (s) => esc(s).replace(/\r?\n/g, '<br>');
const urlOf = (v) => { const t = String(v || '').trim(); return !t ? '' : /^https?:\/\//i.test(t) ? t : 'https://' + t; };
const shortUrl = (v) => String(v || '').trim().replace(/^https?:\/\//i, '').replace(/\/$/, '');

export const BUILDER_LAYOUTS = [
  ['side', 'Logo links'],
  ['top', 'Logo oben'],
  ['text', 'Nur Text'],
];

/** Baukasten-Felder → E-Mail-taugliches HTML (Tabellen, nur Inline-Stile). */
export function buildSignatureHtml(b) {
  const color = hex(b.color, '#1e293b');
  const accent = hex(b.accent, '#2563eb');
  const font = 'font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.5;color:' + color;
  const muted = 'color:#64748b';
  const link = `color:${accent};text-decoration:none`;
  const parts = [];
  if (b.name) parts.push(`<div style="font-size:16px;font-weight:bold;color:${color}">${esc(b.name)}</div>`);
  if (b.role) parts.push(`<div style="${muted}">${esc(b.role)}</div>`);
  if (b.company) parts.push(`<div style="font-weight:bold;margin-top:6px">${esc(b.company)}</div>`);
  const rows = [];
  const row = (label, html) => rows.push(`<span style="${muted}">${label}</span>&nbsp;${html}`);
  if (b.phone) row('Tel.', `<a href="tel:${esc(String(b.phone).replace(/[^\d+]/g, ''))}" style="${link}">${esc(b.phone)}</a>`);
  if (b.mobile) row('Mobil', `<a href="tel:${esc(String(b.mobile).replace(/[^\d+]/g, ''))}" style="${link}">${esc(b.mobile)}</a>`);
  if (b.email) row('E-Mail', `<a href="mailto:${esc(b.email)}" style="${link}">${esc(b.email)}</a>`);
  if (b.website) row('Web', `<a href="${esc(urlOf(b.website))}" style="${link}">${esc(shortUrl(b.website))}</a>`);
  if (rows.length) parts.push(`<div style="margin-top:6px">${rows.join('<br>')}</div>`);
  if (b.address) parts.push(`<div style="margin-top:6px">${nl2br(b.address)}</div>`);
  if (b.legal) parts.push(`<div style="margin-top:8px;font-size:11px;${muted}">${nl2br(b.legal)}</div>`);
  const text = parts.join('');
  const w = Math.max(40, Math.min(400, parseInt(b.logo_width, 10) || 140));
  let logo = b.logo ? `<img src="${esc(b.logo)}" width="${w}" alt="${esc(b.company || 'Logo')}" style="display:block;border:0;max-width:${w}px">` : '';
  if (logo && b.logo_link) logo = `<a href="${esc(urlOf(b.logo_link))}">${logo}</a>`;
  const layout = logo ? (b.layout || 'side') : 'text';
  const table = (inner) => `<table cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;${font}">${inner}</table>`;
  let body;
  if (layout === 'side') {
    body = table(`<tr><td valign="top" style="padding:0 16px 0 0">${logo}</td><td valign="top" style="padding:0 0 0 16px;border-left:2px solid ${accent}">${text}</td></tr>`);
  } else if (layout === 'top') {
    body = table(`<tr><td style="padding:0 0 10px 0">${logo}</td></tr><tr><td style="padding:8px 0 0 0;border-top:2px solid ${accent}">${text}</td></tr>`);
  } else {
    body = table(`<tr><td valign="top" style="padding:0 0 0 12px;border-left:2px solid ${accent}">${text}</td></tr>`);
  }
  const greeting = b.greeting ? `<p style="margin:0 0 12px 0;${font}">${nl2br(b.greeting)}</p>` : '';
  const disclaimer = b.disclaimer ? `<p style="margin:12px 0 0 0;font-family:Arial,Helvetica,sans-serif;font-size:10px;line-height:1.4;color:#94a3b8">${nl2br(b.disclaimer)}</p>` : '';
  return text || logo ? greeting + body + disclaimer : greeting + disclaimer;
}

function builderForm(initial, onChange) {
  const b = { layout: 'side', color: '#1e293b', accent: '#2563eb', logo_width: 140, ...(initial || {}) };
  const inputs = {};
  const inp = (key, attrs = {}) => {
    const el = attrs.rows ? h('textarea', { rows: attrs.rows, placeholder: attrs.placeholder || '' }, b[key] || '') : h('input', { type: attrs.type || 'text', value: b[key] ?? '', placeholder: attrs.placeholder || '' });
    el.addEventListener('input', () => { b[key] = el.value; onChange(); });
    inputs[key] = el;
    return el;
  };
  const fld = (label, el) => h('label', { class: 'field' }, h('span', { class: 'field-label' }, label), el);
  const layoutSel = h('div', { class: 'seg', role: 'group', 'aria-label': 'Aufbau' }, BUILDER_LAYOUTS.map(([k, label]) => h('button', {
    type: 'button', class: 'seg-btn' + (b.layout === k ? ' active' : ''), 'data-k': k,
    onclick: (e) => { b.layout = k; [...layoutSel.children].forEach((x) => x.classList.toggle('active', x.dataset.k === k)); onChange(); },
  }, label)));
  const logoInput = h('input', { type: 'file', accept: LOGO_TYPES.join(','), hidden: true });
  const logoPrev = h('div', { class: 'sb-logo' });
  const widthIn = h('input', { type: 'range', min: 40, max: 300, step: 5, value: b.logo_width });
  const widthLbl = h('span', { class: 'muted small' }, b.logo_width + ' px');
  widthIn.addEventListener('input', () => { b.logo_width = Number(widthIn.value); widthLbl.textContent = widthIn.value + ' px'; onChange(); });
  const drawLogo = () => {
    logoPrev.replaceChildren(...[
      b.logo ? h('img', { src: b.logo, alt: 'Logo', style: { maxWidth: '120px', maxHeight: '60px' } }) : h('span', { class: 'muted small' }, 'Kein Logo'),
      h('button', { type: 'button', class: 'btn btn-small', onclick: () => logoInput.click() }, icon('image', 15), b.logo ? 'Ändern' : 'Logo hochladen'),
      b.logo ? h('button', { type: 'button', class: 'btn btn-small btn-danger-outline', onclick: () => { b.logo = ''; drawLogo(); onChange(); } }, 'Entfernen') : null,
    ].filter(Boolean));
  };
  logoInput.addEventListener('change', async () => {
    const file = logoInput.files[0];
    logoInput.value = '';
    if (!file) return;
    try {
      const l = await prepareLogo(file);
      b.logo = l.src;
      if (!initial?.logo_width) { b.logo_width = Math.min(160, l.width); widthIn.value = b.logo_width; widthLbl.textContent = b.logo_width + ' px'; }
      drawLogo(); onChange();
    } catch (e) { toast(e.message, 'error'); }
  });
  drawLogo();
  const color = inp('color', { type: 'color' });
  const accent = inp('accent', { type: 'color' });
  const el = h('div', { class: 'sig-builder' },
    fld('Gruß', inp('greeting', { rows: 2, placeholder: 'Mit freundlichen Grüßen' })),
    h('div', { class: 'grid2' },
      fld('Name', inp('name', { placeholder: 'Max Mustermann' })),
      fld('Position', inp('role', { placeholder: 'Geschäftsführer' })),
      fld('Firma', inp('company', { placeholder: 'Beispiel GmbH' })),
      fld('Website', inp('website', { placeholder: 'www.beispiel.de' })),
      fld('Telefon', inp('phone', { placeholder: '+49 30 123456-0' })),
      fld('Mobil', inp('mobile', { placeholder: '+49 170 1234567' })),
      fld('E-Mail', inp('email', { type: 'email', placeholder: 'max@beispiel.de' })),
      fld('Anschrift', inp('address', { rows: 2, placeholder: 'Musterstraße 1\n12345 Musterstadt' }))),
    fld('Pflichtangaben (klein)', inp('legal', { rows: 2, placeholder: 'Geschäftsführer: … · Amtsgericht … HRB … · USt-IdNr. …' })),
    fld('Hinweis unter der Signatur (klein, optional)', inp('disclaimer', { rows: 2, placeholder: 'Diese E-Mail kann vertrauliche Informationen enthalten …' })),
    h('div', { class: 'grid2' },
      h('div', { class: 'field' }, h('span', { class: 'field-label' }, 'Logo'), logoPrev, logoInput,
        h('label', { class: 'sb-width' }, 'Breite ', widthIn, widthLbl)),
      fld('Link des Logos (optional)', inp('logo_link', { placeholder: 'www.beispiel.de' }))),
    h('div', { class: 'grid3e' },
      h('div', { class: 'field' }, h('span', { class: 'field-label' }, 'Aufbau'), layoutSel),
      fld('Textfarbe', color),
      fld('Akzentfarbe', accent)));
  return { el, data: () => ({ ...b }) };
}

/**
 * signatureEditor(html, builder) → { el, getHtml(), getBuilder() }
 * builder: gespeicherte Baukasten-Felder (dann startet der Editor im Baukasten).
 */
export function signatureEditor(initialHtml = '', initialBuilder = null) {
  let mode = initialBuilder ? 'builder' : needsHtmlMode(initialHtml) ? 'html' : 'visual';
  let quill = null;

  const fileInput = h('input', { type: 'file', accept: LOGO_TYPES.join(','), hidden: true });
  const visualBox = h('div', { class: 'sig-visual' });
  const visualWrap = h('div', { class: 'sig-editor' }, visualBox); // Quill setzt seine Werkzeugleiste davor
  const source = h('textarea', { class: 'sig-source', rows: 10, spellcheck: 'false', placeholder: '<p>Viele Grüße<br><strong>Ihr Name</strong></p>' });
  const preview = h('iframe', { class: 'sig-preview', sandbox: '', title: 'Vorschau der Signatur' });
  const htmlBox = h('div', { class: 'sig-html' }, source, h('div', { class: 'sig-preview-label muted small' }, 'Vorschau'), preview);

  // Leiste für ein angeklicktes Bild: Breite, Link, entfernen
  const widthInput = h('input', { type: 'range', min: 40, max: 400, step: 5 });
  const widthLabel = h('span', { class: 'muted small sig-img-w' });
  const linkInput = h('input', { type: 'url', placeholder: 'https://… (optional)' });
  let selectedImg = null;
  const imgBar = h('div', { class: 'sig-img-bar', hidden: true },
    icon('image', 16),
    h('label', null, 'Breite', widthInput, widthLabel),
    h('label', { class: 'sig-img-link' }, 'Link', linkInput),
    h('button', { type: 'button', class: 'btn btn-small btn-danger-outline', onclick: () => removeImg() }, 'Entfernen'));

  const builderPreview = h('iframe', { class: 'sig-preview', sandbox: '', title: 'Vorschau der Signatur' });
  let bTimer = null;
  const drawBuilderPreview = () => { clearTimeout(bTimer); bTimer = setTimeout(() => { builderPreview.srcdoc = previewDoc(buildSignatureHtml(builder.data())); }, 150); };
  const builder = builderForm(initialBuilder, drawBuilderPreview);
  const builderBox = h('div', { class: 'sig-builder-wrap' }, builder.el, h('div', { class: 'sig-preview-label muted small' }, 'Vorschau'), builderPreview);

  const modeBtns = {
    builder: h('button', { type: 'button', class: 'seg-btn', title: 'Felder ausfüllen – das Layout entsteht automatisch', onclick: () => switchMode('builder') }, 'Baukasten'),
    visual: h('button', { type: 'button', class: 'seg-btn', onclick: () => switchMode('visual') }, 'Visuell'),
    html: h('button', { type: 'button', class: 'seg-btn', onclick: () => switchMode('html') }, 'HTML'),
  };
  const logoBtn = h('button', { type: 'button', class: 'btn btn-small', onclick: () => fileInput.click() }, icon('image', 16), 'Logo hochladen');
  const head = h('div', { class: 'sig-head' },
    h('div', { class: 'seg', role: 'group', 'aria-label': 'Bearbeitungsmodus' }, modeBtns.builder, modeBtns.visual, modeBtns.html),
    h('div', { class: 'spacer' }),
    logoBtn);
  const el = h('div', { class: 'sig-wrap' }, head, imgBar, builderBox, visualWrap, htmlBox, fileInput);

  // ---- visueller Editor
  if (window.Quill) {
    registerQuillFormats();
    quill = new window.Quill(visualBox, {
      theme: 'snow',
      placeholder: 'Viele Grüße …',
      modules: {
        toolbar: {
          container: [
            [{ font: [false, ...SIG_FONTS.slice(1)] }, { size: [SIG_SIZES[0], SIG_SIZES[1], false, SIG_SIZES[3], SIG_SIZES[4], SIG_SIZES[5]] }],
            ['bold', 'italic', 'underline'],
            [{ color: [] }, { background: [] }],
            [{ align: [] }],
            ['link', 'image'],
            ['clean'],
          ],
          handlers: { image: () => fileInput.click() },
        },
      },
    });
    labelQuill(quill, 'Signatur');
    quill.root.addEventListener('click', (e) => {
      const img = e.target.closest('img');
      selectImg(img && quill.root.contains(img) ? img : null);
    });
    quill.on('text-change', () => { if (selectedImg && !quill.root.contains(selectedImg)) selectImg(null); });
    if (mode === 'visual' && initialHtml) quill.clipboard.dangerouslyPasteHTML(initialHtml);
    else if (mode === 'builder' && initialHtml && !needsHtmlMode(initialHtml)) quill.clipboard.dangerouslyPasteHTML(initialHtml);
    quill.history.clear();
  } else {
    if (mode === 'visual') mode = 'html';
    modeBtns.visual.disabled = true;
  }
  source.value = mode !== 'visual' ? initialHtml : '';

  function quillHtml() {
    if (!quill) return '';
    if (!quill.getText().trim() && !quill.root.querySelector('img')) return '';
    const html = typeof quill.getSemanticHTML === 'function' ? quill.getSemanticHTML() : quill.root.innerHTML;
    return html.replace(/&nbsp;/g, ' ').replace(/<p><\/p>/g, '<p><br></p>');
  }

  function selectImg(img) {
    quill?.root.querySelectorAll('img.sig-selected').forEach((x) => x.classList.remove('sig-selected'));
    selectedImg = img;
    imgBar.hidden = !img;
    if (!img) return;
    img.classList.add('sig-selected');
    const w = parseInt(img.getAttribute('width') || '', 10) || Math.round(img.getBoundingClientRect().width) || LOGO_DISPLAY_WIDTH;
    widthInput.value = String(w);
    widthLabel.textContent = w + ' px';
    linkInput.value = img.closest('a')?.getAttribute('href') || '';
  }
  function imgBlot() {
    const Quill = window.Quill;
    return selectedImg && Quill ? Quill.find(selectedImg) : null;
  }
  widthInput.addEventListener('input', () => {
    const blot = imgBlot();
    if (!blot) return;
    blot.format('width', widthInput.value);
    selectedImg.removeAttribute('height');
    widthLabel.textContent = widthInput.value + ' px';
    quill.update('user');
  });
  linkInput.addEventListener('change', () => {
    const blot = imgBlot();
    if (!blot) return;
    let href = linkInput.value.trim();
    if (href && !/^(https?:|mailto:)/i.test(href)) href = 'https://' + href;
    const idx = quill.getIndex(blot);
    quill.formatText(idx, 1, 'link', href || false, 'user');
    linkInput.value = href;
  });
  function removeImg() {
    const blot = imgBlot();
    if (!blot) return;
    quill.deleteText(quill.getIndex(blot), 1, 'user');
    selectImg(null);
  }

  // ---- Logo hochladen
  fileInput.addEventListener('change', async () => {
    const file = fileInput.files[0];
    fileInput.value = '';
    if (!file) return;
    let logo;
    try { logo = await prepareLogo(file); } catch (e) { toast(e.message, 'error'); return; }
    if (mode === 'html') {
      const tag = `<img src="${logo.src}" width="${logo.width}" alt="Logo" style="display:block;border:0">`;
      const pos = source.selectionStart ?? source.value.length;
      source.value = source.value.slice(0, pos) + tag + source.value.slice(source.selectionEnd ?? pos);
      drawPreview();
      return;
    }
    const range = quill.getSelection(true);
    const index = range ? range.index : quill.getLength() - 1;
    quill.insertEmbed(index, 'image', logo.src, 'user');
    const img = [...quill.root.querySelectorAll('img')].find((x) => x.getAttribute('src') === logo.src && !x.getAttribute('width'));
    if (img) {
      window.Quill.find(img)?.format('width', String(logo.width));
      img.setAttribute('alt', 'Logo');
      quill.update('user');
      selectImg(img);
    }
    quill.setSelection(index + 1, 0, 'silent');
  });

  // ---- HTML-Quelltext
  function previewDoc(html) {
    return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>body{margin:12px;font:14px/1.5 Arial,Helvetica,sans-serif;color:#1e293b;background:#fff}img{max-width:100%}</style></head><body>'
      + html + '</body></html>';
  }
  function drawPreview() { preview.srcdoc = previewDoc(source.value); }
  let previewTimer = null;
  source.addEventListener('input', () => { clearTimeout(previewTimer); previewTimer = setTimeout(drawPreview, 250); });

  const currentHtml = () => (mode === 'builder' ? buildSignatureHtml(builder.data()) : mode === 'html' ? source.value.trim() : quillHtml());
  async function switchMode(next) {
    if (next === mode) return;
    if (next === 'builder') {
      // Der Baukasten erzeugt das HTML neu – von Hand Geändertes geht dabei verloren
      const hasOwn = currentHtml() && !initialBuilder && mode !== 'builder';
      if (hasOwn && !(await confirmDialog('Baukasten verwenden?', 'Der Baukasten erstellt die Signatur aus den Feldern neu. Die bisherige Signatur wird dabei ersetzt.', { okLabel: 'Baukasten verwenden' }))) return;
    } else if (next === 'html') {
      source.value = currentHtml();
    } else {
      if (mode === 'builder') source.value = buildSignatureHtml(builder.data());
      if (needsHtmlMode(source.value) && !(await confirmDialog('Visuell bearbeiten?',
        'Diese Signatur ist mit einer Tabelle aufgebaut. Der visuelle Editor kann Tabellen nicht darstellen – beim Wechseln geht das Layout verloren.',
        { okLabel: 'Trotzdem wechseln', danger: true }))) return;
      quill.setContents([], 'silent');
      if (source.value.trim()) quill.clipboard.dangerouslyPasteHTML(source.value);
      quill.history.clear();
    }
    mode = next;
    render();
  }
  function render() {
    for (const [k, b] of Object.entries(modeBtns)) b.classList.toggle('active', k === mode);
    visualWrap.hidden = mode !== 'visual';
    htmlBox.hidden = mode !== 'html';
    builderBox.hidden = mode !== 'builder';
    logoBtn.hidden = mode === 'builder';
    if (mode !== 'visual') selectImg(null);
    if (mode === 'html') drawPreview();
    if (mode === 'builder') drawBuilderPreview();
  }
  render();

  return {
    el,
    getHtml() {
      return currentHtml();
    },
    /** Baukasten-Felder (nur im Baukasten-Modus, sonst null). */
    getBuilder() {
      return mode === 'builder' ? builder.data() : null;
    },
  };
}
