// MultiMailClient – Browser-Benachrichtigungen bei neuen Nachrichten (nur solange die App in einem Tab geöffnet ist).
import { api, BASE } from './lib.js';

const KEY = 'mmc-notify';
let lastId = null;
let swReg = null;

/** Service Worker nur fürs Anzeigen (auf Android geht es nicht anders). */
async function registration() {
  if (swReg || !('serviceWorker' in navigator)) return swReg;
  try {
    swReg = await navigator.serviceWorker.register(BASE + '/assets/js/sw.js', { scope: BASE + '/assets/js/' });
  } catch { swReg = null; }
  return swReg;
}

let onOpen = null;
if ('serviceWorker' in navigator) {
  navigator.serviceWorker.addEventListener('message', (e) => { if (e.data?.mmcOpen && onOpen) onOpen(e.data.mmcOpen); });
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
      r.items.slice().reverse().forEach((m) => show(m.from, (m.subject || '(kein Betreff)') + (m.account ? ` · ${m.account}` : ''), 'mmc-' + m.id, m.id));
    } else {
      show(`${r.items.length} neue Nachrichten`, r.items.slice(0, 3).map((m) => `${m.from}: ${m.subject || '(kein Betreff)'}`).join('\n'), 'mmc-batch', null);
    }
  } catch { /* still */ }
}
