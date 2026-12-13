// MultiMailClient – Service Worker nur für Benachrichtigungen (kein Zwischenspeicher, keine Offline-Funktion).
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));

self.addEventListener('notificationclick', (e) => {
  e.notification.close();
  const data = e.notification.data || {};
  e.waitUntil((async () => {
    const wins = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    const app = wins.find((w) => data.app && w.url.startsWith(data.app)) || wins[0];
    if (app) {
      await app.focus();
      if (data.id) app.postMessage({ mmcOpen: data.id });
      return;
    }
    if (data.app) await self.clients.openWindow(data.app + (data.id ? '#/v/inbox/' + data.id : ''));
  })());
});
