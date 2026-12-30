// Einstellungen: Push-Bereich (1.7.4) und Abruf im Hintergrund (1.7.0/1.7.3).
import { test, expect } from './helpers.mjs';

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
