// MultiMailClient – Service Worker: Benachrichtigungen (Web-Push) und, wenn auf diesem Gerät eingeschaltet,
// Offline-Lesen. Wird unter <App>/sw.js ausgeliefert und gilt damit für die ganze App.
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));

/** Adresse der App (mit abschließendem „/“). Ältere Registrierungen lagen unter …/assets/js/. */
const appBase = () => self.registration.scope.replace(/assets\/js\/?$/, '');

// ---------------------------------------------------------------- Offline-Lesen

const SHELL = 'mmc-shell';
const DATA = 'mmc-data';
const META = 'mmc-meta';
const MAX_ENTRIES = 500;
let offlineOn = null;

async function isOffline() {
  if (offlineOn === null) {
    const r = await (await caches.open(META)).match('offline-enabled');
    offlineOn = !!r;
  }
  return offlineOn;
}

async function setOffline(on) {
  offlineOn = on;
  const meta = await caches.open(META);
  if (on) {
    await meta.put('offline-enabled', new Response('1'));
  } else {
    await meta.delete('offline-enabled');
    await Promise.all([caches.delete(SHELL), caches.delete(DATA)]);
  }
}

self.addEventListener('message', (e) => {
  const d = e.data || {};
  if (typeof d.mmcOffline === 'boolean') e.waitUntil(setOffline(d.mmcOffline));
  // Abmelden: alles Gespeicherte entfernen
  if (d.mmcClear) e.waitUntil(setOffline(false));
});

/** Was offline verfügbar sein soll: App, Assets, Listen, Nachrichten, Kalender – keine Anhänge, keine Exporte. */
function kind(url) {
  const base = new URL(appBase());
  if (url.origin !== base.origin || !url.pathname.startsWith(base.pathname)) return null;
  const p = '/' + url.pathname.slice(base.pathname.length);
  if (p === '/' || p === '/manifest.webmanifest') return 'shell';
  if (p.startsWith('/assets/')) return 'shell';
  if (/^\/api\/(bootstrap|counts|messages|calendar|drafts|contacts\/suggest|snippets|signatures)/.test(p)) {
    if (/\/(attachments|eml|pdf|raw|download)\b/.test(p)) return null;
    return 'data';
  }
  if (/^\/message\/\d+\/html/.test(p) || /^\/draft\/\d+\/quote/.test(p) || p.startsWith('/favicon/')) return 'data';
  return null;
}

async function trim(cache) {
  const keys = await cache.keys();
  for (let i = 0; i < keys.length - MAX_ENTRIES; i++) await cache.delete(keys[i]);
}

self.addEventListener('fetch', (e) => {
  const req = e.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  const k = req.mode === 'navigate' && url.pathname === new URL(appBase()).pathname ? 'shell' : kind(url);
  if (!k) return;
  e.respondWith((async () => {
    const on = await isOffline();
    try {
      const res = await fetch(req);
      // Umgeleiteten Seitenaufruf (z. B. zur Anmeldung) als echte Umleitung weitergeben – Safari zeigt eine vom
      // Service Worker durchgereichte umgeleitete Antwort sonst nicht an (leere Seite in der Home-Bildschirm-App).
      if (req.mode === 'navigate' && res.redirected) return Response.redirect(res.url, 302);
      // Nur vollständige, erfolgreiche Antworten aufheben (keine Anmeldeseite, keine Fehler)
      if (on && res.ok && res.type === 'basic' && !res.redirected && !res.headers.get('X-MMC-Login')) {
        const copy = res.clone();
        const cache = await caches.open(k === 'shell' ? SHELL : DATA);
        e.waitUntil(cache.put(req.mode === 'navigate' ? appBase() : req, copy).then(() => (k === 'data' ? trim(cache) : null)));
      }
      return res;
    } catch (err) {
      if (!on) throw err;
      const cache = await caches.open(k === 'shell' ? SHELL : DATA);
      const hit = await cache.match(req.mode === 'navigate' ? appBase() : req, { ignoreVary: true });
      if (hit) return hit;
      if (k === 'data') {
        return new Response(JSON.stringify({ ok: false, offline: true, error: 'Offline – diese Daten wurden auf diesem Gerät noch nicht gespeichert.' }),
          { status: 503, headers: { 'Content-Type': 'application/json' } });
      }
      throw err;
    }
  })());
});

// Web-Push vom eigenen Server (auch bei geschlossenem Browser-Tab). Inhalt ist Ende-zu-Ende verschlüsselt.
self.addEventListener('push', (e) => {
  let d = {};
  try { d = e.data ? e.data.json() : {}; } catch { d = { title: 'MultiMailClient', body: e.data ? e.data.text() : '' }; }
  const url = typeof d.url === 'string' && d.url.startsWith('#/') ? d.url : '#/';
  e.waitUntil((async () => {
    // Zahl ungelesener Mails am App-Symbol – auch wenn gleich keine Meldung erscheint
    if (typeof d.unread === 'number' && 'setAppBadge' in self.navigator) {
      try { await (d.unread > 0 ? self.navigator.setAppBadge(d.unread) : self.navigator.clearAppBadge()); } catch { /* egal */ }
    }
    // Ist die App gerade sichtbar, meldet sie neue Post selbst – dann keine zweite Meldung.
    const wins = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    if (d.kind === 'mail' && wins.some((w) => w.visibilityState === 'visible' && w.focused && w.url.startsWith(appBase()))) return;
    await self.registration.showNotification(String(d.title || 'MultiMailClient').slice(0, 120), {
      body: String(d.body || '').slice(0, 400),
      tag: d.tag || undefined,
      icon: appBase() + 'assets/img/icon-192.png',
      badge: appBase() + 'assets/img/icon-192.png',
      data: { url, app: appBase(), id: Number(d.id) || 0, act: typeof d.act === 'string' ? d.act : '' },
      // Knöpfe (Android, Chrome/Edge am Desktop); so viele, wie das System zeigt
      actions: d.id && d.act && Array.isArray(d.actions)
        ? d.actions.filter((a) => a && typeof a.action === 'string').slice(0, self.Notification?.maxActions || 2)
          .map((a) => ({ action: a.action, title: String(a.title || a.action).slice(0, 40) }))
        : [],
    });
  })());
});

self.addEventListener('notificationclick', (e) => {
  e.notification.close();
  const data = e.notification.data || {};
  if (e.action && data.id && data.act) {
    // Knopf in der Meldung: erledigen, ohne die App zu öffnen
    e.waitUntil(notificationAction(data, e.action));
    return;
  }
  e.waitUntil((async () => {
    const wins = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    const app = wins.find((w) => data.app && w.url.startsWith(data.app)) || wins[0];
    if (app) {
      await app.focus();
      if (data.id) app.postMessage({ mmcOpen: data.id });
      else if (data.url) app.postMessage({ mmcHash: data.url });
      return;
    }
    if (data.app) await self.clients.openWindow(data.app + (data.id ? '#/v/inbox/' + data.id : (data.url || '')));
  })());
});

async function notificationAction(data, action) {
  try {
    const res = await fetch(data.app + 'push/action', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      credentials: 'omit',
      body: JSON.stringify({ id: data.id, action, token: data.act }),
    });
    const out = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(out.error || 'HTTP ' + res.status);
    if (typeof out.unread === 'number' && 'setAppBadge' in self.navigator) {
      try { await (out.unread > 0 ? self.navigator.setAppBadge(out.unread) : self.navigator.clearAppBadge()); } catch { /* egal */ }
    }
    // Offene Fenster aktualisieren ihre Liste
    for (const w of await self.clients.matchAll({ type: 'window', includeUncontrolled: true })) w.postMessage({ mmcRefresh: true });
  } catch (err) {
    // Fehlgeschlagen: Meldung erneut zeigen, damit die Mail nicht untergeht
    await self.registration.showNotification('MultiMailClient', {
      body: String(err.message || err).slice(0, 200),
      tag: 'mail-' + data.id,
      icon: data.app + 'assets/img/icon-192.png',
      data: { url: '#/v/inbox/' + data.id, app: data.app, id: data.id },
    });
  }
}
