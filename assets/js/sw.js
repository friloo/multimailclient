// MultiMailClient – Service Worker nur für Benachrichtigungen (kein Zwischenspeicher, keine Offline-Funktion).
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));

/** Adresse der App: der Service Worker liegt unter …/assets/js/. */
const appBase = () => self.registration.scope.replace(/assets\/js\/?$/, '');

// Web-Push vom eigenen Server (auch bei geschlossenem Browser-Tab). Inhalt ist Ende-zu-Ende verschlüsselt.
self.addEventListener('push', (e) => {
  let d = {};
  try { d = e.data ? e.data.json() : {}; } catch { d = { title: 'MultiMailClient', body: e.data ? e.data.text() : '' }; }
  const url = typeof d.url === 'string' && d.url.startsWith('#/') ? d.url : '#/';
  e.waitUntil((async () => {
    // Ist die App gerade sichtbar, meldet sie neue Post selbst – dann keine zweite Meldung.
    const wins = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    if (d.kind === 'mail' && wins.some((w) => w.visibilityState === 'visible' && w.focused && w.url.startsWith(appBase()))) return;
    await self.registration.showNotification(String(d.title || 'MultiMailClient').slice(0, 120), {
      body: String(d.body || '').slice(0, 400),
      tag: d.tag || undefined,
      icon: appBase() + 'assets/img/icon-192.png',
      badge: appBase() + 'assets/img/icon-192.png',
      data: { url, app: appBase() },
    });
  })());
});

self.addEventListener('notificationclick', (e) => {
  e.notification.close();
  const data = e.notification.data || {};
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
