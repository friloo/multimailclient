// MultiMailClient – Sprache der Oberfläche. Deutsch ist Standard und braucht kein Wörterbuch;
// für Englisch wird i18n-en.js nachgeladen. Übersetzt wird zentral in h()/mount() (lib.js):
// Textknoten und die Attribute title, aria-label, placeholder und alt.

export const LANG = document.documentElement.lang === 'en' ? 'en' : 'de';
export const LOCALE = LANG === 'en' ? (/^en-/i.test(navigator.language || '') ? navigator.language : 'en-GB') : 'de-DE';

let EN = null;
let PATTERNS = [];
let PREFIXES = [];

if (LANG === 'en') {
  const mod = await import('./i18n-en.js');
  EN = mod.EN;
  const esc = (s) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  PATTERNS = mod.EN_PATTERNS.map(([de, en]) => {
    const parts = de.split(/(\{#?\d\})/);
    const order = [];
    let re = '^';
    let anchor = '';
    for (const p of parts) {
      const m = /^\{(#?)(\d)\}$/.exec(p);
      if (m) { order.push(Number(m[2])); re += m[1] ? '([\\d.,\\u00a0\\u202f]+)' : '([\\s\\S]+?)'; }
      else { re += esc(p); if (p.length > anchor.length) anchor = p; }
    }
    return { re: new RegExp(re + '$'), order, en, anchor };
  });
  // Feste Satzanfänge, an die der Code etwas anhängt („Fehler: …“)
  PREFIXES = Object.keys(EN).filter((k) => k.length > 4 && /(: |\()$/.test(k)).sort((a, b) => b.length - a.length);
}

const cache = new Map();
const LETTER = /[A-Za-zÄÖÜäöüß]/;

/** Deutschen Oberflächentext in die eingestellte Sprache bringen (unbekannte Texte bleiben, wie sie sind). */
export function t(s, depth = 0) {
  if (!EN || typeof s !== 'string' || s === '') return s;
  const hit = EN[s];
  if (hit !== undefined) return hit;
  if (!LETTER.test(s)) return s;
  const cached = cache.get(s);
  if (cached !== undefined) return cached;
  const ws = /^(\s*)([\s\S]*?)(\s*)$/.exec(s);
  const core = ws[2];
  let out = EN[core];
  if (out === undefined && depth < 3) out = viaPattern(core, depth);
  if (out === undefined) out = viaPrefix(core, depth);
  const res = out === undefined ? s : ws[1] + out + ws[3];
  if (cache.size > 5000) cache.clear();
  cache.set(s, res);
  return res;
}

function viaPattern(core, depth) {
  for (const p of PATTERNS) {
    if (p.anchor && !core.includes(p.anchor)) continue;
    const m = p.re.exec(core);
    if (!m) continue;
    const vals = {};
    p.order.forEach((n, i) => { vals[n] = t(m[i + 1], depth + 1); });
    return p.en.replace(/\{#?(\d)\}/g, (_, n) => vals[n] ?? '');
  }
  return undefined;
}

function viaPrefix(core) {
  for (const k of PREFIXES) {
    if (!core.startsWith(k) || core.length <= k.length) continue;
    const rest = core.slice(k.length);
    return EN[k] + (EN[rest] ?? rest);
  }
  return undefined;
}

export const TRANSLATED_ATTRS = new Set(['title', 'aria-label', 'placeholder', 'alt']);
