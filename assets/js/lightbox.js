// Vorschau für Anhänge (PDF und Bilder) in einer Lightbox über dem Postfach.
import { h, icon, formatSize, t } from './lib.js';

export const PREVIEW_MIME = /^(image\/(png|jpe?g|gif|webp)|application\/pdf)$/;

// Ohne eingebauten PDF-Betrachter (z. B. Chrome auf Android) bleibt ein Rahmen leer –
// dort öffnet die PDF wie bisher in einem neuen Tab.
export function canPreview(mime) {
  if (!PREVIEW_MIME.test(mime)) return false;
  if (mime === 'application/pdf' && navigator.pdfViewerEnabled === false) return false;
  return true;
}

/**
 * items: [{ name, mime, size, url }] – url liefert die Datei inline aus.
 */
export function openLightbox(items, start = 0) {
  if (!items.length) return;
  let index = Math.max(0, Math.min(start, items.length - 1));
  const prev = document.activeElement;

  const title = h('span', { class: 'lb-name' });
  const meta = h('small', { class: 'lb-meta' });
  const download = h('a', { class: 'icon-btn', title: 'Herunterladen', download: '' }, icon('download'));
  const newTab = h('a', { class: 'icon-btn', title: 'In neuem Tab öffnen', target: '_blank', rel: 'noopener' }, icon('external'));
  const closeBtn = h('button', { class: 'icon-btn', title: 'Schließen (Esc)', onclick: () => close() }, icon('close'));
  const prevBtn = h('button', { class: 'lb-nav lb-prev', title: 'Vorheriger Anhang (←)', onclick: () => go(-1) }, icon('chevronLeft', 28));
  const nextBtn = h('button', { class: 'lb-nav lb-next', title: 'Nächster Anhang (→)', onclick: () => go(1) }, icon('chevron', 28));
  const stage = h('div', { class: 'lb-stage' });

  const box = h('div', { class: 'lightbox', role: 'dialog', 'aria-modal': 'true', 'aria-label': 'Anhang-Vorschau' },
    h('div', { class: 'lb-bar' },
      h('div', { class: 'lb-title' }, title, meta),
      newTab, download, closeBtn),
    h('div', { class: 'lb-body', onmousedown: (e) => { if (e.target === e.currentTarget || e.target === stage) close(); } },
      items.length > 1 ? prevBtn : null,
      stage,
      items.length > 1 ? nextBtn : null));

  function show() {
    const it = items[index];
    title.textContent = it.name;
    title.title = it.name;
    meta.textContent = [formatSize(it.size), items.length > 1 ? t(`${index + 1} von ${items.length}`) : ''].filter(Boolean).join(' · ');
    download.href = it.url.replace(/([?&])inline=1&?/, '$1').replace(/[?&]$/, '');
    newTab.href = it.url;
    stage.replaceChildren(it.mime === 'application/pdf'
      ? h('iframe', { class: 'lb-pdf', src: it.url, title: it.name })
      : h('img', { class: 'lb-img', src: it.url, alt: it.name }));
  }
  function go(step) {
    index = (index + step + items.length) % items.length;
    show();
  }
  function onKey(e) {
    if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); }
    else if (items.length > 1 && e.key === 'ArrowLeft') { e.preventDefault(); e.stopPropagation(); go(-1); }
    else if (items.length > 1 && e.key === 'ArrowRight') { e.preventDefault(); e.stopPropagation(); go(1); }
  }
  function close() {
    document.removeEventListener('keydown', onKey, true);
    box.remove();
    document.body.classList.remove('lb-open');
    prev?.focus?.();
  }

  show();
  document.body.append(box);
  document.body.classList.add('lb-open');
  // capture: die Tastenkürzel des Postfachs (j/k, Pfeile …) sollen solange schweigen
  document.addEventListener('keydown', onKey, true);
  closeBtn.focus();
  return { close };
}
