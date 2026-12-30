// Buchungsseite: Ist der Browser in einer anderen Zeitzone als der Kalender, die Ortszeit in Klammern ergänzen.
// Die Seite funktioniert auch ohne dieses Skript.
(() => {
  const note = document.querySelector('.book-tz');
  const pageTz = note?.dataset.tz || document.querySelector('[data-tz]')?.dataset.tz;
  let here;
  try { here = Intl.DateTimeFormat().resolvedOptions().timeZone; } catch { return; }
  if (!here || !pageTz || here === pageTz) return;
  const lang = document.documentElement.lang || 'de';
  const fmt = (iso, withDay) => new Intl.DateTimeFormat(lang, withDay
    ? { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }
    : { hour: '2-digit', minute: '2-digit' }).format(new Date(iso));
  const differs = (iso) => fmt(iso, true) !== new Intl.DateTimeFormat(lang, { timeZone: pageTz, weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }).format(new Date(iso));
  let changed = false;
  document.querySelectorAll('.book-times [data-start]').forEach((a) => {
    if (!differs(a.dataset.start)) return;
    a.append(' (' + fmt(a.dataset.start, false) + ')');
    changed = true;
  });
  document.querySelectorAll('.book-when[data-start]').forEach((b) => {
    if (!differs(b.dataset.start)) return;
    b.after(' (' + fmt(b.dataset.start, true) + ', ' + here + ')');
  });
  if (changed && note) note.append(' ' + note.dataset.local + ' (' + here + ').');
})();
