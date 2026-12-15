// MultiMailClient – Browser-Benachrichtigungen bei neuen Nachrichten (nur solange die App in einem Tab geöffnet ist).
import { api, post, BASE, t } from './lib.js';

const KEY = 'mmc-notify';
let lastId = null;
let swReg = null;

/**
 * Service Worker der App (Benachrichtigungen, Web-Push, Offline-Lesen). Liegt seit 1.5 unter <App>/sw.js;
 * eine ältere Registrierung unter …/assets/js/ wird abgelöst, ein Push-Abo dabei mitgenommen.
 */
let regPromise = null;
export function registration() {
  if (!('serviceWorker' in navigator) || !window.isSecureContext) return Promise.resolve(null);
  regPromise ??= (async () => {
    try {
      const all = await navigator.serviceWorker.getRegistrations();
      const old = all.find((r) => r.scope.endsWith('/assets/js/') && r.scope.startsWith(location.origin + BASE + '/'));
      swReg = await navigator.serviceWorker.register(BASE + '/sw.js', { scope: BASE + '/' });
      if (old) {
        const sub = await old.pushManager.getSubscription().catch(() => null);
        await old.unregister().catch(() => {});
        if (sub && localStorage.getItem('mmc-push') === '1') {
          try {
            await post('/api/push/unsubscribe', { endpoint: sub.endpoint });
            const info = await api('/api/push');
            if (info.public_key) await enablePush(info.public_key, deviceLabel());
          } catch { /* Push lässt sich in den Einstellungen neu einschalten */ }
        }
      }
    } catch { swReg = null; }
    return swReg;
  })();
  return regPromise;
}

let onOpen = null;
if ('serviceWorker' in navigator) {
  navigator.serviceWorker.addEventListener('message', (e) => {
    if (e.data?.mmcOpen && onOpen) onOpen(e.data.mmcOpen);
    else if (typeof e.data?.mmcHash === 'string' && e.data.mmcHash.startsWith('#/')) location.hash = e.data.mmcHash;
  });
}

export function notifySupported() {
  return 'Notification' in window && window.isSecureContext;
}

/** Vom Nutzer in diesem Browser eingeschaltet und erlaubt? */
export function notifyEnabled() {
  return notifySupported() && localStorage.getItem(KEY) === '1' && Notification.permission === 'granted';
}

export function notifyState() {
  if (!notifySupported()) return 'unsupported';
  if (Notification.permission === 'denied') return 'denied';
  return notifyEnabled() ? 'on' : 'off';
}

/** Ein- oder ausschalten; fragt beim Einschalten nach der Erlaubnis des Browsers. */
export async function setNotify(on) {
  if (!on) { localStorage.removeItem(KEY); return 'off'; }
  if (!notifySupported()) return 'unsupported';
  const perm = Notification.permission === 'granted' ? 'granted' : await Notification.requestPermission();
  if (perm !== 'granted') { localStorage.removeItem(KEY); return perm === 'denied' ? 'denied' : 'off'; }
  localStorage.setItem(KEY, '1');
  registration();
  return 'on';
}

/** Nach jedem Abgleich aufrufen: zeigt neue ungelesene Posteingangs-Nachrichten an. */
export async function checkNewMail(openMessage) {
  try {
    if (lastId === null) {
      lastId = (await api('/api/messages/newest?since=0')).max_id;
      return;
    }
    const r = await api('/api/messages/newest?since=' + lastId);
    lastId = Math.max(lastId, r.max_id);
    if (!r.items.length || !notifyEnabled()) return;
    if (!document.hidden && document.hasFocus()) return; // der Nutzer sieht die Liste ohnehin
    onOpen = openMessage;
    const icon = BASE + '/assets/img/icon-192.png';
    const reg = await registration();
    const app = location.href.split('#')[0];
    const show = (title, body, tag, id) => {
      if (reg) {
        reg.showNotification(title, { body, tag, icon, data: { id, app } }).catch(() => {});
        return;
      }
      try {
        const n = new Notification(title, { body, tag, icon });
        n.onclick = () => { window.focus(); if (id) openMessage(id); n.close(); };
      } catch { /* ohne Service Worker nicht möglich (z. B. Android) */ }
    };
    if (r.items.length <= 3) {
      r.items.slice().reverse().forEach((m) => show(m.from, (m.subject || t('(kein Betreff)')) + (m.account ? ` · ${m.account}` : ''), 'mmc-' + m.id, m.id));
    } else {
      show(`${r.items.length} neue Nachrichten`, r.items.slice(0, 3).map((m) => `${m.from}: ${m.subject || '(kein Betreff)'}`).join('\n'), 'mmc-batch', null);
    }
  } catch { /* still */ }
}

// ---------------------------------------------------------------- Web-Push (auch bei geschlossenem Browser-Tab)

export function pushSupported() {
  return notifySupported() && 'serviceWorker' in navigator && 'PushManager' in window;
}

function keyBytes(b64u) {
  const s = atob(b64u.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((b64u.length + 3) % 4));
  return Uint8Array.from(s, (c) => c.charCodeAt(0));
}

/** Aktuelles Push-Abo dieses Browsers (oder null). */
export async function pushSubscription() {
  if (!pushSupported()) return null;
  const reg = await registration();
  return reg ? reg.pushManager.getSubscription() : null;
}

/** Diesen Browser für Push anmelden; der Server kennt danach nur die Adresse beim Push-Dienst und die Schlüssel. */
export async function enablePush(publicKey, label) {
  if (!pushSupported()) throw new Error('Dieser Browser unterstützt keine Push-Benachrichtigungen.');
  const perm = Notification.permission === 'granted' ? 'granted' : await Notification.requestPermission();
  if (perm !== 'granted') throw new Error('Benachrichtigungen sind für diese Seite nicht erlaubt.');
  const reg = await registration();
  if (!reg) throw new Error('Der Service Worker ließ sich nicht registrieren.');
  await navigator.serviceWorker.ready;
  let sub = await reg.pushManager.getSubscription();
  const key = keyBytes(publicKey);
  if (sub) {
    // Abo mit einem anderen Serverschlüssel (z. B. nach Neuinstallation) erneuern
    const old = sub.options?.applicationServerKey ? new Uint8Array(sub.options.applicationServerKey) : null;
    if (old && (old.length !== key.length || old.some((b, i) => b !== key[i]))) { await sub.unsubscribe(); sub = null; }
  }
  if (!sub) sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
  const r = await post('/api/push/subscribe', { subscription: sub.toJSON(), label });
  localStorage.setItem('mmc-push', '1');
  return r;
}

export async function disablePush() {
  const sub = await pushSubscription();
  let r = null;
  if (sub) {
    r = await post('/api/push/unsubscribe', { endpoint: sub.endpoint });
    try { await sub.unsubscribe(); } catch { /* egal */ }
  }
  localStorage.removeItem('mmc-push');
  return r;
}

/** iPhone/iPad (auch iPad mit Desktop-Kennung). */
export function isIos() {
  return /iPhone|iPad|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
}

/** Als App vom Home-Bildschirm gestartet? */
export function isStandalone() {
  return window.matchMedia?.('(display-mode: standalone)').matches || navigator.standalone === true;
}

/** Auf dem iPhone geht Push erst, wenn die Seite als App zum Home-Bildschirm hinzugefügt wurde. */
export function needsHomeScreen() {
  return isIos() && !isStandalone();
}

/** Zahl ungelesener Mails am App-Symbol (wo der Browser das kann – u. a. installierte Apps auf iPhone und Android). */
export function setBadge(n) {
  try {
    if (!('setAppBadge' in navigator)) return;
    if (n > 0) navigator.setAppBadge(n).catch(() => {}); else navigator.clearAppBadge().catch(() => {});
  } catch { /* egal */ }
}

/** Vorschlag für den Gerätenamen, z. B. „Firefox auf Windows“. */
export function deviceLabel() {
  const ua = navigator.userAgent;
  const b = /Edg\//.test(ua) ? 'Edge' : /Firefox\//.test(ua) ? 'Firefox' : /Chrome\//.test(ua) ? 'Chrome' : /Safari\//.test(ua) ? 'Safari' : 'Browser';
  const o = /Android/.test(ua) ? 'Android' : /iPhone|iPad/.test(ua) ? 'iOS' : /Windows/.test(ua) ? 'Windows' : /Mac OS/.test(ua) ? 'macOS' : /Linux/.test(ua) ? 'Linux' : '';
  return o ? `${b} auf ${o}` : b;
}

/** Fällige Terminerinnerungen im geöffneten Programm anzeigen (Push zeigt sie ohnehin, falls eingerichtet). */
export async function showReminders(list, toast) {
  for (const r of list || []) {
    toast(`🔔 ${r.summary} – ${r.info}`, 'info', 15000);
    if (localStorage.getItem('mmc-push') === '1' || !notifyEnabled() || (!document.hidden && document.hasFocus())) continue;
    const reg = await registration();
    const opts = { body: r.info, tag: 'event-' + r.event_id + '-' + r.occ_start, icon: BASE + '/assets/img/icon-192.png', data: { url: r.url, app: location.href.split('#')[0] } };
    try { if (reg) await reg.showNotification(r.summary, opts); else new Notification(r.summary, opts); } catch { /* still */ }
  }
}
