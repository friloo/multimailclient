// Einstellungen: Push-Bereich (1.7.4) und Abruf im Hintergrund (1.7.0/1.7.3).
import { test, expect, ADMIN, PASSWORD } from './helpers.mjs';

test('Benachrichtigungen: Befundzeile, Webcron-Adresse im neuen Format', async ({ page }) => {
  await page.goto('/#/settings/general');
  const push = page.locator('.push-box');
  await expect(push.locator('h4').first()).toBeVisible();
  await expect(push.locator('.push-bg')).toContainText('Abruf im Hintergrund');
  await expect(push.locator('.push-bg code').first()).toContainText('/cron/');
  await expect(push.locator('.push-bg code').first()).not.toContainText('?key=');
});

test('alle Einstellungsseiten öffnen sich ohne Fehler', async ({ page }) => {
  await page.goto('/#/settings/general');
  // auf dem Handy ist die Leiste eine Auswahlliste – die Links gibt es trotzdem
  const tabs = page.locator('.settings-tabs a');
  await expect(tabs.first()).toBeAttached();
  const hrefs = await tabs.evaluateAll((els) => [...new Set(els.map((a) => a.getAttribute('href')))]);
  expect(hrefs.length).toBeGreaterThan(3);
  for (const href of hrefs) {
    await page.goto('/' + href);
    await expect(page.locator('.card, .settings h2, .settings-content').first()).toBeVisible();
  }
});

test('Regel-Testlauf zeigt Treffer im Posteingang, ohne etwas zu ändern', async ({ page }, testInfo) => {
  test.skip(/iphone|android/.test(testInfo.project.name), 'Regel-Editor – einmal auf dem Desktop genügt');
  await page.goto('/#/settings/rules');
  await page.getByRole('button', { name: 'Regel hinzufügen' }).click();
  await page.locator('.cond-row input[data-k=value]').fill('kunde.example');
  await page.getByRole('button', { name: 'Testlauf' }).click();
  const box = page.locator('.rule-preview');
  await expect(box).toContainText('1 Treffer');
  await expect(box.locator('li')).toHaveCount(1);
  await expect(box).toContainText('Angebot Gartenbau');
  // Keine Bedingung → verständlicher Fehler
  await page.locator('.cond-row input[data-k=value]').fill('');
  await page.getByRole('button', { name: 'Testlauf' }).click();
  await expect(box).toContainText('mindestens eine Bedingung');
  await page.getByRole('button', { name: 'Abbrechen' }).click();
  expect((await (await page.request.get('/api/rules')).json()).items.filter((r) => r.name.includes('kunde.example'))).toHaveLength(0);
});

test('Angemeldete Geräte: anderes Gerät abmelden', async ({ page, browser }) => {
  // Zweites „Gerät“ meldet sich an
  const other = await browser.newContext({ storageState: { cookies: [], origins: [] }, userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36 Edg/130.0' });
  const p2 = await other.newPage();
  await p2.goto('/login');
  await p2.fill('input[name=username]', ADMIN);
  await p2.fill('input[name=password]', PASSWORD);
  await p2.click('button[type=submit]');
  await expect(p2.locator('.msg-list, .msg-item').first()).toBeVisible();

  await page.goto('/#/settings/security');
  const card = page.locator('.card', { hasText: 'Angemeldete Geräte' });
  await expect(card).toContainText('Dieses Gerät');
  const row = card.locator('.session-list li', { hasText: 'Edge' }).first();
  await expect(row).toContainText('Windows');
  await row.getByRole('button', { name: 'Abmelden' }).click();
  await expect(page.locator('.toast', { hasText: 'Abgemeldet.' })).toBeVisible();

  // Das andere Gerät ist beim nächsten Aufruf abgemeldet
  const status = await p2.evaluate(async () => (await fetch('/api/security/sessions', { headers: { Accept: 'application/json' } })).status);
  expect(status).toBe(401);
  await other.close();
  // Dieses bleibt angemeldet
  await page.reload();
  await expect(card).toContainText('Dieses Gerät');
});
