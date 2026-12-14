// Mail oder Editor in einem eigenen Browserfenster („?popout=1“) – und Abgleich zwischen den Fenstern.
import { BASE, toast } from './lib.js';

export const POPOUT = new URLSearchParams(location.search).has('popout');

const channel = 'BroadcastChannel' in window ? new BroadcastChannel('mmc-windows') : null;

/** Anderen Fenstern melden, dass sich Nachrichten oder Entwürfe geändert haben. */
export function broadcast(type = 'changed') {
  try { channel?.postMessage({ type }); } catch { /* egal */ }
}

export function onBroadcast(fn) {
  channel?.addEventListener('message', (e) => fn(e.data || {}));
}

/** Öffnet einen Ausschnitt der Anwendung in einem eigenen Fenster. */
export function openWindow(hash, name = '') {
  const w = window.open(`${BASE}/?popout=1${hash}`, name || '_blank', 'popup=yes,width=980,height=820');
  if (!w) toast('Das Fenster wurde vom Browser blockiert – bitte Pop-ups für diese Seite erlauben.', 'error', 6000);
  return w;
}

/** Fenster schließen; geht das nicht (nicht per Skript geöffnet), zur normalen Ansicht wechseln. */
export function closeWindow() {
  window.close();
  setTimeout(() => { if (!window.closed) location.href = `${BASE}/#/v/inbox`; }, 250);
}
