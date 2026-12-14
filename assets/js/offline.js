// Offline: gespeicherte Daten lesen (Service Worker) und ein Ausgang, der beim Wiederverbinden sendet.
// Beides gilt nur für dieses Gerät und wird beim Abmelden gelöscht.
import { post, toast } from './lib.js';
import { registration } from './notify.js';

const KEY = 'mmc-offline';
const OUTBOX = 'mmc-outbox';
let flushing = false;

export function offlineSupported() {
  return 'serviceWorker' in navigator && 'caches' in window && window.isSecureContext;
}

export function offlineEnabled() {
  return offlineSupported() && localStorage.getItem(KEY) === '1';
}

async function tellWorker(msg) {
  const reg = await registration();
  await navigator.serviceWorker.ready.catch(() => null);
  (reg?.active || navigator.serviceWorker.controller)?.postMessage(msg);
}

/** Offline-Lesen auf diesem Gerät ein- oder ausschalten (aus = Gespeichertes löschen). */
export async function setOffline(on) {
  if (on) localStorage.setItem(KEY, '1');
  else localStorage.removeItem(KEY);
  await tellWorker({ mmcOffline: !!on });
  if (!on && 'caches' in window) await Promise.all(['mmc-shell', 'mmc-data'].map((c) => caches.delete(c)));
}

/** Belegter Speicher (ungefähr), sofern der Browser es verrät. */
export async function offlineUsage() {
  try { return (await navigator.storage?.estimate?.())?.usage ?? null; } catch { return null; }
}

/** Beim Abmelden: Zwischenspeicher und Ausgang dieses Geräts leeren. */
export async function clearOfflineData() {
  localStorage.removeItem(OUTBOX);
  try { await tellWorker({ mmcClear: true }); } catch { /* egal */ }
  if ('caches' in window) {
    try { await Promise.all(['mmc-shell', 'mmc-data', 'mmc-meta'].map((c) => caches.delete(c))); } catch { /* egal */ }
  }
}

// ---------------------------------------------------------------- Ausgang

export function outbox() {
  try { return JSON.parse(localStorage.getItem(OUTBOX) || '[]'); } catch { return []; }
}

function saveOutbox(list) {
  if (list.length) localStorage.setItem(OUTBOX, JSON.stringify(list));
  else localStorage.removeItem(OUTBOX);
  window.dispatchEvent(new CustomEvent('mmc-outbox'));
}

/**
 * Nachricht in den Ausgang legen. Gesendet wird sie, sobald der Server wieder erreichbar ist –
 * die Entscheidung zum Senden hat die Person mit „Senden“ bereits getroffen.
 */
export function queueSend(item) {
  const list = outbox().filter((x) => !(item.draftId && x.draftId === item.draftId));
  list.push({ ...item, queuedAt: new Date().toISOString(), key: 'o' + Date.now() + Math.random().toString(36).slice(2, 6) });
  saveOutbox(list);
}

export function dropFromOutbox(key) {
  saveOutbox(outbox().filter((x) => x.key !== key));
}

/** Ausgang abarbeiten; liefert die Zahl gesendeter Nachrichten. */
export async function flushOutbox(onCounts) {
  if (flushing || !navigator.onLine) return 0;
  const list = outbox();
  if (!list.length) return 0;
  flushing = true;
  let sent = 0;
  try {
    for (const item of list) {
      try {
        let id = item.draftId;
        if (!id) {
          // Offline neu geschrieben: Entwurf erst jetzt auf dem Server anlegen
          const r = await post('/api/drafts', { account_id: item.data.account_id });
          id = r.draft.id;
        }
        item.draftId = id;
        try {
          const r = await post(`/api/drafts/${id}/send`, { draft: item.data });
          onCounts?.(r);
        } catch (e) {
          if (e.status === 0 || e.status === 503) { saveOutbox(outbox().map((x) => (x.key === item.key ? item : x))); throw e; }
          // Endgültiger Fehler (z. B. Empfänger abgelehnt): Text als Entwurf sichern, dann melden
          await post(`/api/drafts/${id}`, item.data).catch(() => {});
          throw Object.assign(e, { saved: true });
        }
        dropFromOutbox(item.key);
        sent++;
      } catch (e) {
        if (e.status === 0 || e.status === 503) break; // weiterhin offline – später erneut
        dropFromOutbox(item.key);
        toast(`„${item.data.subject || '(ohne Betreff)'}“ wurde nicht gesendet: ${e.message}` + (e.saved ? ' Die Nachricht liegt unter „Entwürfe“.' : ''), 'error', 12000);
      }
    }
  } finally { flushing = false; }
  if (sent) toast(sent === 1 ? 'Nachricht aus dem Ausgang gesendet.' : `${sent} Nachrichten aus dem Ausgang gesendet.`, 'success', 5000);
  return sent;
}

/** Beim Start: Service Worker registrieren, Status anzeigen und Ausgang bei Verbindung senden. */
export function initOffline(onCounts) {
  if (offlineSupported()) registration().then(() => { if (offlineEnabled()) tellWorker({ mmcOffline: true }); });
  const apply = () => document.body.classList.toggle('is-offline', !navigator.onLine);
  window.addEventListener('online', () => { apply(); flushOutbox(onCounts); });
  window.addEventListener('offline', apply);
  apply();
  flushOutbox(onCounts);
}
