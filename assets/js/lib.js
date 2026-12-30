// MultiMailClient – Hilfsfunktionen. Fremde Daten (Betreff, Absender …) werden
// ausschließlich als Textknoten eingefügt, nie als HTML.

import { t, LOCALE, TRANSLATED_ATTRS } from './i18n.js';

export { t, LANG, LOCALE } from './i18n.js';
export const BASE = document.querySelector('meta[name="mmc-base"]')?.content || '';
let CSRF = document.querySelector('meta[name="mmc-csrf"]')?.content || '';
export const setCsrf = (token) => { if (token) CSRF = token; };

/** Element erzeugen: h('div', {class: 'x', onclick: fn}, 'Text', child, …) */
export function h(tag, attrs, ...children) {
  const el = document.createElement(tag);
  if (attrs) {
    for (const [k, v] of Object.entries(attrs)) {
      if (v === null || v === undefined || v === false) continue;
      if (k.startsWith('on') && typeof v === 'function') el.addEventListener(k.slice(2).toLowerCase(), v);
      else if (k === 'class') el.className = v;
      else if (k === 'style' && typeof v === 'object') {
        for (const [sk, sv] of Object.entries(v)) {
          if (sk.startsWith('--')) el.style.setProperty(sk, sv); else el.style[sk] = sv;
        }
      }
      else if (k === 'dataset') Object.assign(el.dataset, v);
      else if (k === 'value') el.value = v;
      else if (k === 'checked' || k === 'selected' || k === 'disabled' || k === 'multiple' || k === 'hidden') el[k] = !!v;
      else if (k === 'html') el.innerHTML = v; // NUR für serverseitig bereinigtes HTML
      else if (TRANSLATED_ATTRS.has(k) && typeof v === 'string') el.setAttribute(k, t(v));
      else el.setAttribute(k, v === true ? '' : String(v));
    }
  }
  append(el, children);
  return el;
}

function append(el, children) {
  for (const c of children.flat(Infinity)) {
    if (c === null || c === undefined || c === false) continue;
    el.append(c instanceof Node ? c : document.createTextNode(typeof c === 'string' ? t(c) : String(c)));
  }
}

export function clear(el) { while (el.firstChild) el.removeChild(el.firstChild); return el; }
export function mount(el, ...children) { clear(el); append(el, children); return el; }

// ---------------------------------------------------------------- Icons (Lucide-Stil, MIT)
const ICONS = {
  activity: 'M22 12h-4l-3 9L9 3l-3 9H2',
  inbox: 'M22 12h-6l-2 3h-4l-2-3H2|M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z',
  mail: 'M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z|M22 6l-10 7L2 6',
  mailOpen: 'M21.2 8.4c.5.38.8.97.8 1.6v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V10a2 2 0 0 1 .8-1.6l8-6a2 2 0 0 1 2.4 0l8 6Z|m22 10-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 10',
  send: 'M22 2 11 13|M22 2 15 22 11 13 2 9 22 2z',
  star: 'M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z',
  file: 'M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z|M14 2v6h6',
  trash: 'M3 6h18|M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6|M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2',
  archive: 'M21 8v13H3V8|M1 3h22v5H1z|M10 12h4',
  alert: 'M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z|M12 9v4|M12 17h.01',
  reply: 'M9 17 4 12 9 7|M20 18v-2a4 4 0 0 0-4-4H4',
  replyAll: 'M7 17 2 12 7 7|M12 17 7 12 12 7|M22 18v-2a4 4 0 0 0-4-4H7',
  forward: 'M15 17 20 12 15 7|M4 18v-2a4 4 0 0 1 4-4h12',
  folder: 'M4 20h16a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.93a2 2 0 0 1-1.66-.9l-.82-1.2A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13c0 1.1.9 2 2 2z',
  folderMove: 'M2 9V5a2 2 0 0 1 2-2h3.9a2 2 0 0 1 1.69.9l.81 1.2a2 2 0 0 0 1.67.9H20a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H2|M2 13h10|m9 16 3-3-3-3',
  search: 'M11 19a8 8 0 1 0 0-16 8 8 0 0 0 0 16z|M21 21l-4.35-4.35',
  refresh: 'M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8|M21 3v5h-5|M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16|M8 16H3v5',
  settings: 'M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z|M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6z',
  logout: 'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4|M16 17l5-5-5-5|M21 12H9',
  menu: 'M3 12h18|M3 6h18|M3 18h18',
  back: 'M19 12H5|M12 19l-7-7 7-7',
  close: 'M18 6 6 18|M6 6l12 12',
  plus: 'M12 5v14|M5 12h14',
  pen: 'M17 3a2.85 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z',
  paperclip: 'm21.44 11.05-9.19 9.19a6 6 0 0 1-8.49-8.49l8.57-8.57A4 4 0 1 1 18 8.84l-8.59 8.57a2 2 0 0 1-2.83-2.83l8.49-8.48',
  more: 'M12 13a1 1 0 1 0 0-2 1 1 0 0 0 0 2z|M19 13a1 1 0 1 0 0-2 1 1 0 0 0 0 2z|M5 13a1 1 0 1 0 0-2 1 1 0 0 0 0 2z',
  check: 'M20 6 9 17l-5-5',
  bot: 'M12 8V4H8|M4 8h16v12H4z|M2 14h2|M20 14h2|M15 13v2|M9 13v2',
  image: 'M19 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V5a2 2 0 0 0-2-2z|M8.5 10a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3z|M21 15l-5-5L5 21',
  eye: 'M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z|M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6z',
  unsubscribe: 'M4 4h16c1.1 0 2 .9 2 2v6|M22 6l-10 7L2 6|M2 6v12c0 1.1.9 2 2 2h9|M17 17l5 5|M22 17l-5 5',
  newspaper: 'M4 22h16a2 2 0 0 0 2-2V4a2 2 0 0 0-2-2H8a2 2 0 0 0-2 2v16a2 2 0 0 1-2 2Zm0 0a2 2 0 0 1-2-2v-9c0-1.1.9-2 2-2h2|M18 14h-8|M15 18h-5|M10 6h8v4h-8V6Z',
  download: 'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4|M7 10l5 5 5-5|M12 15V3',
  code: 'M16 18l6-6-6-6|M8 6l-6 6 6 6',
  shield: 'M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z',
  shieldCheck: 'M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z|m9 12 2 2 4-4',
  lock: 'M5 11h14a2 2 0 0 1 2 2v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-7a2 2 0 0 1 2-2z|M7 11V7a5 5 0 0 1 10 0v4',
  key: 'M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0 3 3L22 7l-3-3m-3.5 3.5L19 4',
  cloud: 'M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z',
  list: 'M8 6h13|M8 12h13|M8 18h13|M3 6h.01|M3 12h.01|M3 18h.01',
  sun: 'M12 17a5 5 0 1 0 0-10 5 5 0 0 0 0 10z|M12 1v2|M12 21v2|M4.22 4.22l1.42 1.42|M18.36 18.36l1.42 1.42|M1 12h2|M21 12h2|M4.22 19.78l1.42-1.42|M18.36 5.64l1.42-1.42',
  chevron: 'm9 18 6-6-6-6',
  chevronLeft: 'm15 18-6-6 6-6',
  external: 'M15 3h6v6|M10 14 21 3|M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6',
  dot: 'M12 12m-4 0a4 4 0 1 0 8 0a4 4 0 1 0 -8 0',
  sparkles: 'M9.94 15.5A2 2 0 0 0 8.5 14.06l-6.14-1.58a.5.5 0 0 1 0-.96L8.5 9.94A2 2 0 0 0 9.94 8.5l1.58-6.14a.5.5 0 0 1 .96 0L14.06 8.5A2 2 0 0 0 15.5 9.94l6.14 1.58a.5.5 0 0 1 0 .96L15.5 14.06a2 2 0 0 0-1.44 1.44l-1.58 6.14a.5.5 0 0 1-.96 0z|M20 3v4|M22 5h-4|M4 17v2|M5 18H3',
  smile: 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20z|M8 14s1.5 2 4 2 4-2 4-2|M9 9h.01|M15 9h.01',
  briefcase: 'M16 20V4a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16|M4 6h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2z',
  type: 'M4 7V4h16v3|M9 20h6|M12 4v16',
  minimize: 'M4 14h6v6|M20 10h-6V4|M14 10l7-7|M3 21l7-7',
  maximize: 'M15 3h6v6|M9 21H3v-6|M21 3l-7 7|M3 21l7-7',
  globe: 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20z|M2 12h20|M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z',
  layers: 'm12.83 2.18a2 2 0 0 0-1.66 0L2.6 6.08a1 1 0 0 0 0 1.83l8.58 3.91a2 2 0 0 0 1.66 0l8.58-3.9a1 1 0 0 0 0-1.83Z|m22 17.65-9.17 4.16a2 2 0 0 1-1.66 0L2 17.65|m22 12.65-9.17 4.16a2 2 0 0 1-1.66 0L2 12.65',
  filter: 'M22 3H2l8 9.46V19l4 2v-8.54L22 3z',
  user: 'M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2|M12 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8z',
  phone: 'M7 2h10a2 2 0 0 1 2 2v16a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2z|M12 18h.01',
  monitor: 'M4 3h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z|M8 21h8|M12 17v4',
  bell: 'M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9|M10.3 21a1.94 1.94 0 0 0 3.4 0',
  up: 'm18 15-6-6-6 6',
  down: 'm6 9 6 6 6-6',
  clock: 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20z|M12 6v6l4 2',
  users: 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2|M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8z|M22 21v-2a4 4 0 0 0-3-3.87|M16 3.13a4 4 0 0 1 0 7.75',
  snippet: 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z|M14 2v6h6|M8 13h8|M8 17h5',
  printer: 'M6 9V2h12v7|M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2|M6 14h12v8H6z',
  keyboard: 'M20 5H4a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2z|M6 9h.01|M10 9h.01|M14 9h.01|M18 9h.01|M8 13h.01|M12 13h.01|M16 13h.01|M7 16h10',
  upload: 'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4|M17 8l-5-5-5 5|M12 3v12',
  plane: 'M17.8 19.2 16 11l3.5-3.5C21 6 21.5 4 21 3c-1-.5-3 0-4.5 1.5L13 8 4.8 6.2c-.5-.1-.9.1-1.1.5l-.3.5c-.2.5-.1 1 .3 1.3L9 12l-2 3H4l-1 1 3 2 2 3 1-1v-3l3-2 3.5 5.3c.3.4.8.5 1.3.3l.5-.2c.4-.3.6-.7.5-1.2z',
  calendar: 'M8 2v4|M16 2v4|M3 10h18|M5 4h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z|M8 14h.01|M12 14h.01|M16 14h.01|M8 18h.01|M12 18h.01',
  tag: 'M12.6 2.6A2 2 0 0 0 11.2 2H4a2 2 0 0 0-2 2v7.2a2 2 0 0 0 .6 1.4l8.7 8.7a2.4 2.4 0 0 0 3.4 0l6.6-6.6a2.4 2.4 0 0 0 0-3.4z|M7.5 7.5h.01',
  ban: 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20z|m4.9 4.9 14.2 14.2',
  bookmark: 'm19 21-7-4-7 4V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z',
  translate: 'm5 8 6 6|m4 14 6-6 2-3|M2 5h12|M7 2h1|m22 22-5-10-5 10|M14 18h6',
  database: 'M12 8c4.97 0 9-1.34 9-3s-4.03-3-9-3-9 1.34-9 3 4.03 3 9 3z|M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5|M3 12c0 1.66 4 3 9 3s9-1.34 9-3',
  thread: 'M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z|M8 9h8|M8 13h5',
};

export function icon(name, size = 18, cls = '') {
  const NS = 'http://www.w3.org/2000/svg';
  const svg = document.createElementNS(NS, 'svg');
  svg.setAttribute('viewBox', '0 0 24 24');
  svg.setAttribute('width', size);
  svg.setAttribute('height', size);
  svg.setAttribute('fill', 'none');
  svg.setAttribute('stroke', 'currentColor');
  svg.setAttribute('stroke-width', '2');
  svg.setAttribute('stroke-linecap', 'round');
  svg.setAttribute('stroke-linejoin', 'round');
  svg.setAttribute('aria-hidden', 'true');
  svg.setAttribute('class', 'icon ' + cls);
  for (const d of (ICONS[name] || ICONS.dot).split('|')) {
    const p = document.createElementNS(NS, 'path');
    p.setAttribute('d', d);
    svg.appendChild(p);
  }
  return svg;
}

// ---------------------------------------------------------------- API
export class ApiError extends Error {
  constructor(message, status, data) { super(message); this.status = status; this.data = data; }
}

export async function api(path, { method = 'GET', body, form, signal } = {}) {
  const opts = { method, headers: { 'Accept': 'application/json' }, credentials: 'same-origin', signal };
  if (method !== 'GET') opts.headers['X-CSRF-Token'] = CSRF;
  if (form) opts.body = form;
  else if (body !== undefined) { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
  let res;
  try {
    res = await fetch(BASE + path, opts);
  } catch (e) {
    if (e.name === 'AbortError') throw e;
    throw new ApiError('Keine Verbindung zum Server.', 0);
  }
  let data = null;
  const ct = res.headers.get('Content-Type') || '';
  if (ct.includes('application/json')) data = await res.json().catch(() => null);
  if (res.status === 401 && data?.login) { location.href = BASE + '/login'; throw new ApiError('Bitte erneut anmelden.', 401); }
  if (res.status === 503 && data?.maintenance) { throw new ApiError(data.error, 503, data); }
  if (!res.ok || (data && data.ok === false)) throw new ApiError(data?.error || `Fehler ${res.status}`, res.status, data);
  return data;
}

export const post = (path, body) => api(path, { method: 'POST', body: body ?? {} });

// ---------------------------------------------------------------- UI-Helfer
let toastBox;
export function toast(message, type = 'info', timeout = 4000) {
  if (!toastBox) { toastBox = h('div', { class: 'toasts', role: 'status', 'aria-live': 'polite' }); document.body.append(toastBox); }
  const el = h('div', { class: 'toast toast-' + type }, message);
  toastBox.append(el);
  setTimeout(() => { el.classList.add('out'); setTimeout(() => el.remove(), 300); }, timeout);
}

/** Hinweis mit Knopf (z. B. „Rückgängig“), bleibt bis close() oder Zeitablauf. */
export function actionToast(content, { timeout = 0 } = {}) {
  if (!toastBox) { toastBox = h('div', { class: 'toasts', role: 'status', 'aria-live': 'polite' }); document.body.append(toastBox); }
  const box = h('div', { class: 'toast toast-info toast-action' }, content);
  toastBox.append(box);
  let done = false;
  const close = () => { if (done) return; done = true; box.classList.add('out'); setTimeout(() => box.remove(), 300); };
  if (timeout) setTimeout(close, timeout);
  return { el: box, close };
}

/** Datum für „zurückgestellt bis“ / „geplant für“: heute 14:00, morgen 08:00, Mo., 15.12., 08:00 */
export function formatWhen(iso) {
  if (!iso) return '';
  const d = new Date(iso);
  const now = new Date();
  const time = d.toLocaleTimeString(LOCALE, { hour: '2-digit', minute: '2-digit' });
  const day = (x) => new Date(x.getFullYear(), x.getMonth(), x.getDate()).getTime();
  const diff = Math.round((day(d) - day(now)) / 86400000);
  if (diff === 0) return 'heute ' + time;
  if (diff === 1) return 'morgen ' + time;
  return d.toLocaleDateString(LOCALE, { weekday: 'short', day: '2-digit', month: '2-digit', year: d.getFullYear() !== now.getFullYear() ? 'numeric' : undefined }) + ', ' + time;
}

/** Wert für <input type="datetime-local"> in lokaler Zeit */
export function localInputValue(date) {
  const p = (n) => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${p(date.getMonth() + 1)}-${p(date.getDate())}T${p(date.getHours())}:${p(date.getMinutes())}`;
}

/** Vorschläge für Zeitpunkte (Zurückstellen, Später senden, Erinnern) */
export function timePresets(kind = 'snooze') {
  const now = new Date();
  const at = (days, hour, min = 0) => { const d = new Date(now); d.setDate(d.getDate() + days); d.setHours(hour, min, 0, 0); return d; };
  const out = [];
  if (kind === 'send') out.push({ label: 'In 1 Stunde', date: new Date(now.getTime() + 3600e3) });
  if (now.getHours() < 17) out.push({ label: 'Später heute (' + (now.getHours() < 13 ? '13:00' : '18:00') + ')', date: at(0, now.getHours() < 13 ? 13 : 18) });
  out.push({ label: 'Morgen früh (08:00)', date: at(1, 8) });
  const dow = now.getDay(); // 0 = So
  if (kind !== 'send' && dow >= 1 && dow <= 4) out.push({ label: 'Am Wochenende (Sa. 09:00)', date: at(6 - dow, 9) });
  out.push({ label: 'Nächste Woche (Mo. 08:00)', date: at(((8 - dow) % 7) || 7, 8) });
  if (kind === 'followup') out.splice(0, out.length, { label: 'In 2 Tagen', date: at(2, 9) }, { label: 'In 1 Woche', date: at(7, 9) }, { label: 'In 2 Wochen', date: at(14, 9) });
  // Sonntags ist „Nächste Woche“ = „Morgen früh“ – doppelte Zeitpunkte weglassen
  const seen = new Set();
  return out.filter((p) => !seen.has(p.date.getTime()) && seen.add(p.date.getTime()));
}

/** Dialog: eigenes Datum wählen. Liefert ein Date oder null. */
export function pickDateTime(title, { label = 'Zeitpunkt', initial = null, extra = null } = {}) {
  return new Promise((resolve) => {
    const d0 = initial || (() => { const d = new Date(); d.setDate(d.getDate() + 1); d.setHours(8, 0, 0, 0); return d; })();
    const input = h('input', { type: 'datetime-local', value: localInputValue(d0), min: localInputValue(new Date()) });
    let result = null;
    const dlg = modal(title, h('div', { class: 'form' }, h('label', { class: 'field' }, h('span', null, label), input), extra), {
      actions: [
        { label: 'Abbrechen' },
        { label: 'Übernehmen', primary: true, onclick: () => {
          const d = new Date(input.value);
          if (isNaN(d.getTime()) || d.getTime() < Date.now() - 60e3) { toast('Bitte einen Zeitpunkt in der Zukunft wählen.', 'error'); return false; }
          result = d;
        } },
      ],
      onClose: () => resolve(result),
    });
    setTimeout(() => input.focus(), 30);
    return dlg;
  });
}

export function errorToast(e) {
  if (e?.name === 'AbortError') return;
  toast(e?.message || String(e), 'error', 7000);
}

const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"]), [contenteditable="true"]';

/** Fokus innerhalb eines Bereichs halten (Tab / Umschalt+Tab). */
export function trapFocus(e, container) {
  const items = [...container.querySelectorAll(FOCUSABLE)].filter((el) => el.offsetParent !== null);
  if (!items.length) return;
  const first = items[0];
  const last = items[items.length - 1];
  if (!container.contains(document.activeElement)) { e.preventDefault(); first.focus(); return; }
  if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
  else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
}

/** Kurze Ansage für Bildschirmleser (unsichtbar), z. B. die gerade geöffnete Nachricht. */
let announcer = null;
export function announce(text) {
  if (!announcer) {
    announcer = h('div', { class: 'sr-only', role: 'status', 'aria-live': 'polite' });
    document.body.append(announcer);
  }
  announcer.textContent = '';
  setTimeout(() => { announcer.textContent = t(text); }, 50);
}

/** Modaler Dialog. Liefert {close, el}. */
export function modal(title, content, { actions = [], wide = false, onClose } = {}) {
  const prev = document.activeElement;
  const close = () => { backdrop.remove(); document.removeEventListener('keydown', onKey); onClose?.(); prev?.focus?.(); };
  const onKey = (e) => {
    if (e.key === 'Escape') { close(); return; }
    // Tab bleibt im Dialog (Tastatur und Bildschirmleser)
    if (e.key === 'Tab' && backdrop === document.querySelector('.modal-backdrop:last-of-type')) trapFocus(e, box);
  };
  const box = h('div', { class: 'modal' + (wide ? ' modal-wide' : ''), role: 'dialog', 'aria-modal': 'true', 'aria-label': title },
    h('div', { class: 'modal-head' }, h('h2', null, title), h('button', { class: 'icon-btn', title: 'Schließen', 'aria-label': 'Schließen', onclick: close }, icon('close'))),
    h('div', { class: 'modal-body' }, content),
    actions.length ? h('div', { class: 'modal-foot' }, actions.map((a) => h('button', {
      class: 'btn ' + (a.primary ? 'btn-primary' : a.danger ? 'btn-danger' : ''),
      onclick: async (ev) => { const r = await a.onclick?.(ev, close); if (r !== false) close(); },
    }, a.label))) : null);
  const backdrop = h('div', { class: 'modal-backdrop', onmousedown: (e) => { if (e.target === backdrop) close(); } }, box);
  document.body.append(backdrop);
  document.addEventListener('keydown', onKey);
  setTimeout(() => box.querySelector('input, select, textarea, button.btn-primary')?.focus(), 30);
  return { close, el: box };
}

export function confirmDialog(title, text, { okLabel = 'OK', danger = false } = {}) {
  return new Promise((resolve) => {
    let done = false;
    modal(title, h('p', null, text), {
      actions: [
        { label: 'Abbrechen', onclick: () => { done = true; resolve(false); } },
        { label: okLabel, primary: !danger, danger, onclick: () => { done = true; resolve(true); } },
      ],
      onClose: () => { if (!done) resolve(false); },
    });
  });
}

export function promptDialog(title, label, value = '', { type = 'text', text } = {}) {
  return new Promise((resolve) => {
    const input = h('input', { type, value, autocomplete: type === 'password' ? 'off' : null });
    let done = false;
    const val = () => (type === 'password' ? input.value : input.value.trim());
    const m = modal(title, h('div', null, text ? h('p', { class: 'muted' }, text) : null, h('label', { class: 'field' }, label, input)), {
      actions: [
        { label: 'Abbrechen', onclick: () => { done = true; resolve(null); } },
        { label: 'OK', primary: true, onclick: () => { done = true; resolve(val()); } },
      ],
      onClose: () => { if (!done) resolve(null); },
    });
    input.addEventListener('keydown', (e) => { if (e.key === 'Enter') { done = true; resolve(val()); m.close(); } });
  });
}

/** Kleines Aufklappmenü an einem Knopf. items: [{label, icon, onclick, danger}] | '-' | {note} */
export function popupMenu(anchor, items) {
  document.querySelectorAll('.popup-menu').forEach((m) => m.remove());
  const menu = h('div', { class: 'popup-menu', role: 'menu' }, items.filter(Boolean).map((it) => it === '-' ? h('hr') : it.note ? h('div', { class: 'popup-note' }, it.note) :
    h('button', { class: 'popup-item' + (it.danger ? ' danger' : ''), role: 'menuitem', onclick: () => { menu.remove(); it.onclick(); } },
      it.color ? h('span', { class: 'acc-dot', style: { background: it.color } }) : it.icon ? icon(it.icon, 16) : null, h('span', null, it.label))));
  document.body.append(menu);
  const r = anchor.getBoundingClientRect();
  const mw = Math.max(200, menu.offsetWidth);
  let left = Math.min(r.left, window.innerWidth - mw - 8);
  let top = r.bottom + 4;
  if (top + menu.offsetHeight > window.innerHeight - 8) top = Math.max(8, r.top - menu.offsetHeight - 4);
  menu.style.left = Math.max(8, left) + 'px';
  menu.style.top = top + 'px';
  // Tastatur: Pfeile wandern, Esc schließt und kehrt zum Knopf zurück
  const entries = () => [...menu.querySelectorAll('.popup-item')];
  menu.addEventListener('keydown', (e) => {
    const list = entries();
    const i = list.indexOf(document.activeElement);
    if (e.key === 'ArrowDown') { e.preventDefault(); list[(i + 1) % list.length]?.focus(); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); list[(i - 1 + list.length) % list.length]?.focus(); }
    else if (e.key === 'Home') { e.preventDefault(); list[0]?.focus(); }
    else if (e.key === 'End') { e.preventDefault(); list[list.length - 1]?.focus(); }
    else if (e.key === 'Escape' || e.key === 'Tab') { e.preventDefault(); e.stopPropagation(); menu.remove(); anchor.focus?.(); }
  });
  anchor.setAttribute?.('aria-expanded', 'true');
  new MutationObserver((_, obs) => { if (!menu.isConnected) { anchor.setAttribute?.('aria-expanded', 'false'); obs.disconnect(); } }).observe(document.body, { childList: true });
  if (document.activeElement === anchor || anchor.contains?.(document.activeElement)) setTimeout(() => entries()[0]?.focus(), 0);
  setTimeout(() => document.addEventListener('click', function off(e) {
    if (!menu.contains(e.target)) { menu.remove(); document.removeEventListener('click', off); }
  }), 0);
  return menu;
}

// ---------------------------------------------------------------- Formatierung
const dtf = (opts) => new Intl.DateTimeFormat(LOCALE, opts);
export function formatListDate(iso) {
  if (!iso) return '';
  const d = new Date(iso);
  const now = new Date();
  if (d.toDateString() === now.toDateString()) return dtf({ hour: '2-digit', minute: '2-digit' }).format(d);
  const y = new Date(now); y.setDate(now.getDate() - 1);
  if (d.toDateString() === y.toDateString()) return 'Gestern';
  if (now - d < 6 * 864e5) return dtf({ weekday: 'short' }).format(d);
  if (d.getFullYear() === now.getFullYear()) return dtf({ day: 'numeric', month: 'short' }).format(d);
  return dtf({ day: '2-digit', month: '2-digit', year: '2-digit' }).format(d);
}
export function formatFullDate(iso) {
  if (!iso) return '';
  return dtf({ weekday: 'short', day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(new Date(iso));
}
export function formatSize(b) {
  if (b < 1024) return b + ' B';
  if (b < 1024 * 1024) return Math.round(b / 1024) + ' KB';
  return (b / 1024 / 1024).toFixed(1).replace('.', ',') + ' MB';
}
export function addrText(a) { return a?.name ? `${a.name} <${a.email}>` : (a?.email || ''); }
export function addrShort(a) { return a?.name || a?.email || ''; }
export function initials(name) {
  const parts = String(name || '?').replace(/[<>"@].*$/, '').trim().split(/\s+/).filter(Boolean);
  return ((parts[0]?.[0] || '?') + (parts[1]?.[0] || '')).toUpperCase();
}
export function colorFor(str) {
  let hash = 0; for (const c of String(str)) hash = (hash * 31 + c.charCodeAt(0)) >>> 0;
  return `hsl(${hash % 360} 45% 33%)`; // weiße Schrift: Kontrast ≥ 4,5 : 1 (WCAG AA)
}

/** Klartext mit klickbaren Links (sicher, nur http/https/mailto). */
export function linkifyText(text, onMailto) {
  const box = h('div', { class: 'mail-text' });
  const lines = String(text || '').split('\n');
  const re = /(https?:\/\/[^\s<>"')\]]+|mailto:[^\s<>"')\]]+|[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,})/gi;
  let quoteBlock = null;
  for (const line of lines) {
    const isQuote = /^\s*>/.test(line);
    const lineEl = h('div', { class: 'line' });
    let last = 0;
    for (const m of line.matchAll(re)) {
      lineEl.append(line.slice(last, m.index));
      let url = m[0];
      const isMail = !/^https?:/i.test(url);
      const href = isMail && !/^mailto:/i.test(url) ? 'mailto:' + url : url;
      const a = h('a', { href, target: '_blank', rel: 'noopener noreferrer' }, url);
      if (isMail && onMailto) a.addEventListener('click', (e) => { e.preventDefault(); onMailto(href.replace(/^mailto:/i, '')); });
      lineEl.append(a);
      last = m.index + url.length;
    }
    lineEl.append(line.slice(last) || (line === '' ? ' ' : ''));
    if (isQuote) {
      if (!quoteBlock) { quoteBlock = h('div', { class: 'quote' }); box.append(quoteBlock); }
      quoteBlock.append(lineEl);
    } else {
      quoteBlock = null;
      box.append(lineEl);
    }
  }
  return box;
}

export function debounce(fn, ms) {
  let timer;
  return (...args) => { clearTimeout(timer); timer = setTimeout(() => fn(...args), ms); };
}

export function copyText(text) {
  if (navigator.clipboard?.writeText) return navigator.clipboard.writeText(text).then(() => toast('In die Zwischenablage kopiert.', 'success'));
  const ta = h('textarea', { style: { position: 'fixed', opacity: '0' } }, text);
  document.body.append(ta); ta.select(); document.execCommand('copy'); ta.remove();
  toast('In die Zwischenablage kopiert.', 'success');
  return Promise.resolve();
}

/**
 * „Zum Aktualisieren ziehen“ für Touch-Geräte: steht die Liste ganz oben und wird nach unten gezogen,
 * erscheint ein Kreis; über der Schwelle losgelassen, läuft onRefresh (Promise) mit drehendem Symbol.
 * Waagerechte Gesten (Wischen) und normales Scrollen bleiben unberührt.
 */
export function pullToRefresh(scrollEl, onRefresh, { host = scrollEl.parentElement } = {}) {
  const TH = 70; const MAX = 110;
  const ind = h('div', { class: 'ptr', 'aria-hidden': 'true' }, icon('refresh', 20));
  let g = null; let busy = false;
  const place = (d, armed) => {
    ind.style.transform = `translate(-50%, ${Math.min(d, MAX) - 46}px) rotate(${d * 3}deg)`;
    ind.style.opacity = String(Math.min(1, d / TH));
    ind.classList.toggle('armed', armed);
  };
  const hide = () => { ind.classList.remove('spinning', 'armed', 'show'); ind.style.transform = ''; ind.style.opacity = ''; };
  scrollEl.addEventListener('touchstart', (e) => {
    if (busy || e.touches.length !== 1 || scrollEl.scrollTop > 0) { g = null; return; }
    // In einem inneren, bereits gescrollten Bereich (z. B. Zeitraster des Kalenders) nicht aktualisieren.
    for (let el = e.target; el && el !== scrollEl; el = el.parentElement) { if (el.scrollTop > 0) { g = null; return; } }
    if (!ind.isConnected) host.appendChild(ind);
    if (getComputedStyle(host).position === 'static') host.style.position = 'relative';
    ind.style.top = (scrollEl.getBoundingClientRect().top - host.getBoundingClientRect().top + host.scrollTop) + 'px';
    g = { x0: e.touches[0].clientX, y0: e.touches[0].clientY, d: 0, dir: null };
  }, { passive: true });
  scrollEl.addEventListener('touchmove', (e) => {
    if (!g) return;
    const dx = e.touches[0].clientX - g.x0; const dy = e.touches[0].clientY - g.y0;
    if (!g.dir) {
      if (Math.abs(dx) < 8 && Math.abs(dy) < 8) return;
      g.dir = dy > 0 && Math.abs(dy) > Math.abs(dx) * 1.2 && scrollEl.scrollTop <= 0 ? 'pull' : 'other';
      if (g.dir !== 'pull') { g = null; return; }
      ind.classList.add('show');
      ind.style.transition = 'none';
    }
    e.preventDefault(); // kein Gummiband-Effekt des Browsers währenddessen
    g.d = Math.max(0, dy) * 0.55; // gedämpft
    const armed = g.d >= TH;
    if (armed && !g.armed) navigator.vibrate?.(8);
    g.armed = armed;
    place(g.d, armed);
  }, { passive: false });
  const end = async () => {
    if (!g || g.dir !== 'pull') { g = null; return; }
    const armed = g.armed; g = null;
    ind.style.transition = '';
    if (!armed) { hide(); return; }
    busy = true;
    ind.classList.add('spinning');
    ind.style.transform = `translate(-50%, ${TH - 46}px)`;
    ind.style.opacity = '1';
    try { await onRefresh(); } catch (err) { errorToast(err); } finally {
      busy = false;
      hide();
    }
  };
  scrollEl.addEventListener('touchend', end);
  scrollEl.addEventListener('touchcancel', () => { g = null; hide(); });
}
