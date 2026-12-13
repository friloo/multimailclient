// Signatur-Editor: visuell (Quill) mit Logo-Upload oder als HTML-Quelltext mit Vorschau.
import { h, icon, toast, confirmDialog } from './lib.js';
import { registerQuillFormats, SIG_FONTS, SIG_SIZES } from './compose.js';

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

/**
 * signatureEditor(html) → { el, getHtml() }
 */
export function signatureEditor(initialHtml = '') {
  let mode = needsHtmlMode(initialHtml) ? 'html' : 'visual';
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

  const modeBtns = {
    visual: h('button', { type: 'button', class: 'seg-btn', onclick: () => switchMode('visual') }, 'Visuell'),
    html: h('button', { type: 'button', class: 'seg-btn', onclick: () => switchMode('html') }, 'HTML'),
  };
  const logoBtn = h('button', { type: 'button', class: 'btn btn-small', onclick: () => fileInput.click() }, icon('image', 16), 'Logo hochladen');
  const head = h('div', { class: 'sig-head' },
    h('div', { class: 'seg', role: 'group', 'aria-label': 'Bearbeitungsmodus' }, modeBtns.visual, modeBtns.html),
    h('div', { class: 'spacer' }),
    logoBtn);
  const el = h('div', { class: 'sig-wrap' }, head, imgBar, visualWrap, htmlBox, fileInput);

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
    quill.root.addEventListener('click', (e) => {
      const img = e.target.closest('img');
      selectImg(img && quill.root.contains(img) ? img : null);
    });
    quill.on('text-change', () => { if (selectedImg && !quill.root.contains(selectedImg)) selectImg(null); });
    if (mode === 'visual' && initialHtml) quill.clipboard.dangerouslyPasteHTML(initialHtml);
    quill.history.clear();
  } else {
    mode = 'html';
    modeBtns.visual.disabled = true;
  }
  source.value = mode === 'html' ? initialHtml : '';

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
  function drawPreview() {
    preview.srcdoc = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>body{margin:12px;font:14px/1.5 Arial,Helvetica,sans-serif;color:#1e293b;background:#fff}img{max-width:100%}</style></head><body>'
      + source.value + '</body></html>';
  }
  let previewTimer = null;
  source.addEventListener('input', () => { clearTimeout(previewTimer); previewTimer = setTimeout(drawPreview, 250); });

  async function switchMode(next) {
    if (next === mode) return;
    if (next === 'html') {
      source.value = quillHtml();
    } else {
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
    if (mode !== 'visual') selectImg(null);
    if (mode === 'html') drawPreview();
  }
  render();

  return {
    el,
    getHtml() {
      return mode === 'html' ? source.value.trim() : quillHtml();
    },
  };
}
