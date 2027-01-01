// Postfach lesen: Posteingang, eigene Ordner (1.6.2: waren leer), Konto-Klick (1.6.3).
import { test, expect, openSidebar, api, isMobile } from './helpers.mjs';

test('Posteingang zeigt die Testmails', async ({ page }) => {
  await page.goto('/');
  for (const subject of ['Angebot Gartenbau', 'Lieferung Dienstag', 'Grillen am Samstag?']) {
    await expect(page.locator('.msg-item', { hasText: subject })).toBeVisible();
  }
});

test('Nachricht öffnen zeigt den Inhalt', async ({ page }) => {
  await page.goto('/');
  await page.locator('.msg-item', { hasText: 'Angebot Gartenbau' }).click();
  // Textmails stehen direkt im Lesebereich, HTML-Mails in einem abgeschotteten iframe
  await expect(page.locator('.reader-scroll')).toContainText('anbei das Angebot');
});

test('eigener Ordner zeigt seine Nachrichten', async ({ page }, testInfo) => {
  await page.goto('/');
  await openSidebar(page, testInfo);
  await page.locator('.sidebar').getByText('E2E-Projekte', { exact: true }).click();
  await expect(page.locator('.msg-item', { hasText: 'Projektplan Q1' })).toBeVisible();
  await expect(page.locator('.msg-item', { hasText: 'Rückfragen Projektplan' })).toBeVisible();
});

test('Klick auf den Kontonamen öffnet dessen Posteingang', async ({ page }, testInfo) => {
  await page.goto('/#/v/sent');
  await openSidebar(page, testInfo);
  await page.locator('.sidebar a.acc-name').first().click();
  await expect(page).toHaveURL(/#\/f\/\d+/);
  await expect(page.locator('.msg-item', { hasText: 'Angebot Gartenbau' })).toBeVisible();
});

test('„Wartet auf mich“ zeigt unbeantwortete Mails von Menschen, älteste zuerst', async ({ page }, testInfo) => {
  await page.goto('/');
  await openSidebar(page, testInfo);
  await page.locator('.sidebar a.nav-item', { hasText: 'Wartet auf mich' }).click();
  await expect(page).toHaveURL(/#\/v\/waiting/);
  const items = page.locator('.msg-item');
  await expect(items.first()).toContainText('Angebot Gartenbau');
  await expect(items).toHaveCount(3);
  await expect(items.nth(1)).toContainText('Lieferung Dienstag');
  await expect(items.nth(2)).toContainText('Grillen am Samstag?');
  // noreply-Absender wartet nicht auf eine Antwort
  await expect(page.locator('.msg-item', { hasText: 'Ihre Bestellung' })).toHaveCount(0);
});

test('„Keine Antwort nötig“ nimmt eine Mail aus „Wartet auf mich“ – mit Rückgängig', async ({ page }, testInfo) => {
  await page.goto('/#/v/waiting');
  const items = page.locator('.msg-item');
  await expect(items).toHaveCount(3);
  await items.filter({ hasText: 'Lieferung Dienstag' }).click();
  await page.locator('.reader-toolbar button[title^="Keine Antwort nötig"]').click();
  await expect(page.locator('.toast', { hasText: 'Keine Antwort nötig' })).toBeVisible();
  await expect(items).toHaveCount(2);
  await expect(page.locator('.msg-item', { hasText: 'Lieferung Dienstag' })).toHaveCount(0);
  // bleibt im Posteingang
  await page.goto('/#/v/inbox');
  await expect(page.locator('.msg-item', { hasText: 'Lieferung Dienstag' })).toBeVisible();
  await page.goto('/#/v/waiting');
  await expect(items).toHaveCount(2);
  // Rückgängig über das Menü der Mail
  await page.goto('/#/v/inbox');
  await page.locator('.msg-item', { hasText: 'Lieferung Dienstag' }).click();
  await page.locator('.reader-toolbar button[title="Weitere Aktionen"]').click();
  await page.locator('.popup-menu', { hasText: 'Wieder unter' }).getByText('Wieder unter „Wartet auf mich“ zeigen').click();
  await expect(page.locator('.toast', { hasText: 'Steht wieder unter' })).toBeVisible();
  await page.goto('/#/v/waiting');
  await expect(items).toHaveCount(3);
});

test('Quelltext-Ansicht zeigt Absenderprüfung, Kopfzeilen und Rohtext – ohne Skripte', async ({ page }) => {
  await page.goto('/');
  const list = await api(page, 'GET', '/api/messages?view=inbox&limit=50');
  const msg = list.items.find((m) => m.subject === 'Angebot Gartenbau');
  const res = await page.request.get(`/message/${msg.id}/source?view=1`);
  expect(res.headers()['content-security-policy']).toContain('sandbox');
  expect(res.headers()['content-security-policy']).not.toContain('script');
  const html = await res.text();
  expect(html).toContain('Absenderprüfung');
  expect(html).toContain('anna@kunde.example');
  expect(html).toContain('anbei das Angebot');
  const raw = await page.request.get(`/message/${msg.id}/source?view=raw`);
  expect(raw.headers()['content-type']).toContain('text/plain');
});

test('Wartet auf andere: eigene Mails ohne Antwort, „Keine Antwort erwartet“ mit Rückgängig', async ({ page }, testInfo) => {
  await page.goto('/');
  const r = await api(page, 'GET', '/api/messages?view=awaiting');
  const subjects = r.items.map((m) => m.subject);
  expect(subjects).toContain('Angebot Website-Relaunch');
  expect(subjects).not.toContain('Termin nächste Woche?'); // Antwort kam
  expect(subjects).not.toContain('Re: Danke'); // Antwort ohne Frage
  await openSidebar(page, testInfo);
  await page.getByRole('link', { name: /Wartet auf andere/ }).click();
  await expect(page.getByRole('heading', { name: 'Wartet auf andere' })).toBeVisible();
  const item = page.locator('.msg-item', { hasText: 'Angebot Website-Relaunch' });
  await expect(item).toContainText('An: Frieda');
  await item.click();
  await page.getByRole('button', { name: /Keine Antwort erwartet/ }).click();
  await expect(page.locator('.msg-item', { hasText: 'Angebot Website-Relaunch' })).toHaveCount(0);
  await page.locator('.toast').getByRole('button', { name: 'Rückgängig' }).click();
  await expect(page.locator('.msg-item', { hasText: 'Angebot Website-Relaunch' })).toHaveCount(1);
});

test('Mehrere Mails archivieren und mit „Rückgängig“ zurückholen', async ({ page }, testInfo) => {
  await page.goto('/');
  await openSidebar(page, testInfo);
  await page.locator('.sidebar').getByText('E2E-Projekte', { exact: true }).click();
  const items = page.locator('.msg-item');
  await expect(items.filter({ hasText: 'Projektplan Q1' })).toBeVisible();
  const before = await items.count();
  for (const s of ['Projektplan Q1', 'Rückfragen Projektplan']) {
    await items.filter({ hasText: s }).locator('input[type=checkbox]').evaluate((el) => el.click());
  }
  await expect(page.locator('.bulkbar')).toContainText('2 ausgewählt');
  await page.locator('.bulkbar button[title="Archivieren"]').evaluate((el) => el.click());
  const note = page.locator('.toast', { hasText: 'Archiviert (2).' });
  await expect(note).toBeVisible();
  await expect(items).toHaveCount(before - 2);
  await note.getByRole('button', { name: 'Rückgängig' }).click();
  await expect(page.locator('.toast', { hasText: 'Zurückgeholt (2).' })).toBeVisible();
  await expect(items.filter({ hasText: 'Projektplan Q1' })).toBeVisible();
  await expect(items.filter({ hasText: 'Rückfragen Projektplan' })).toBeVisible();
});

test('Nachfassen: Erinnerung als Entwurf an die ursprünglichen Empfänger', async ({ page }) => {
  await page.goto('/#/v/awaiting');
  await page.locator('.msg-item', { hasText: 'Angebot Website-Relaunch' }).click();
  await page.locator('.reader-toolbar button[title="Nachfassen"]').click();
  await page.locator('.popup-menu').getByText('Erinnerung schreiben').click();
  const compose = page.locator('.compose');
  await expect(compose).toContainText('Frieda');
  await expect(compose.locator('input[name=subject], .subject input, input[placeholder*="Betreff"]').first()).toHaveValue(/Angebot Website-Relaunch/);
  await expect(compose.locator('[contenteditable=true]').first()).toContainText('an meine Nachricht unten erinnern');
  // Entwurf verwerfen
  const r = await api(page, 'GET', '/api/drafts?status=drafts');
  const d = (r.items || r.drafts || []).find((x) => /Website-Relaunch/.test(x.subject));
  expect(d.to.map((a) => a.email)).toEqual(['frieda@kunde.example']);
  await api(page, 'POST', `/api/drafts/${d.id}/delete`);
});

test('Befehlspalette (Strg+K): Einstellungen anspringen und Mails finden', async ({ page }) => {
  await page.goto('/');
  await expect(page.locator('.msg-item').first()).toBeVisible();
  await page.keyboard.press('Control+k');
  const pal = page.locator('.palette');
  await expect(pal).toBeVisible();
  await page.keyboard.type('sicherheit');
  await expect(pal.locator('.palette-item.sel')).toContainText('Sicherheit');
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/#\/settings\/security/);
  await expect(pal).toHaveCount(0);

  await page.keyboard.press('Control+k');
  await page.keyboard.type('Gartenbau');
  const hit = pal.locator('.palette-item', { hasText: 'Angebot Gartenbau' });
  await expect(hit).toBeVisible();
  await hit.click();
  await expect(page).toHaveURL(/#\/q\/Gartenbau\/\d+/);
  await expect(page.locator('.reader-scroll')).toContainText('anbei das Angebot');
});

test('Mail auf einen Ordner ziehen verschiebt sie – mit Rückgängig', async ({ page }, testInfo) => {
  test.skip(isMobile(testInfo), 'Ziehen gibt es nur am Computer');
  await page.goto('/');
  await page.locator('.sidebar a.acc-name').first().click();
  const items = page.locator('.msg-item');
  const mail = items.filter({ hasText: 'Grillen am Samstag?' });
  await expect(mail).toBeVisible();
  const target = page.locator('.sidebar .acc-folders a.nav-item', { hasText: 'E2E-Projekte' });
  await mail.dragTo(target);
  const note = page.locator('.toast', { hasText: 'Verschoben (1).' });
  await expect(note).toBeVisible();
  await expect(mail).toHaveCount(0);
  await note.getByRole('button', { name: 'Rückgängig' }).click();
  await expect(mail).toBeVisible();
});

test('Schnellantwort unter der Mail: Text und Zitat gehen raus', async ({ page }, testInfo) => {
  test.skip(isMobile(testInfo), 'einmal auf dem Desktop genügt');
  const token = `Schnellantwort-${Date.now()}`;
  await page.goto('/');
  await page.locator('.sidebar').getByText('E2E-Projekte', { exact: true }).click();
  await page.locator('.msg-item', { hasText: 'Projektplan Q1' }).click();
  const box = page.locator('.quick-reply');
  await box.locator('textarea').fill(`Danke, passt.\n\n${token}`);
  await expect(box).toHaveClass(/open/);
  await box.locator('textarea').press('Control+Enter');
  await expect(page.locator('.toast-action', { hasText: 'Wird gesendet' })).toBeVisible();
  await expect(page.locator('.toast-action', { hasText: 'Wird gesendet' })).toHaveCount(0, { timeout: 30_000 });
  await expect(box.locator('textarea')).toHaveValue('');

  let html = '';
  await expect.poll(async () => {
    await api(page, 'POST', '/api/sync', { force: true }).catch(() => null);
    const list = await api(page, 'GET', '/api/messages?view=sent');
    for (const m of (list.items || []).filter((x) => x.subject === 'AW: Projektplan Q1')) {
      html = await page.evaluate(async (id) => (await fetch(`/message/${id}/html`)).text(), m.id);
      if (html.includes(token)) return true;
    }
    return false;
  }, { timeout: 30_000, intervals: [1000, 2000, 3000] }).toBe(true);
  expect(html).toContain('Danke, passt.');
  expect(html).toContain('<blockquote'); // Zitat der ursprünglichen Mail
});
