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
