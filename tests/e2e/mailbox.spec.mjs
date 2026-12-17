// Postfach lesen: Posteingang, eigene Ordner (1.6.2: waren leer), Konto-Klick (1.6.3).
import { test, expect, openSidebar } from './helpers.mjs';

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
