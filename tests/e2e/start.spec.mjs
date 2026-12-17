// Anmeldung, Startseite und Webcron – hier lagen die Fehler aus 1.7.2 und 1.7.3.
import { test, expect, cronKey, ADMIN, PASSWORD } from './helpers.mjs';

test.describe('ohne Anmeldung', () => {
  test.use({ storageState: { cookies: [], origins: [] } });

  test('Startseite zeigt das Anmeldeformular direkt, ohne Umleitung', async ({ page }) => {
    const res = await page.goto('/');
    expect(res.status()).toBe(200);
    expect(new URL(page.url()).pathname).toBe('/');
    await expect(page.locator('input[name=password]')).toBeVisible();
  });

  test('Anmelden öffnet den Posteingang', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=username]', ADMIN);
    await page.fill('input[name=password]', PASSWORD);
    await page.click('button[type=submit]');
    await expect(page.locator('.msg-item', { hasText: 'Angebot Gartenbau' })).toBeVisible();
  });

  test('falsches Passwort wird abgelehnt', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[name=username]', ADMIN);
    await page.fill('input[name=password]', 'falsch-falsch');
    await page.click('button[type=submit]');
    await expect(page.locator('input[name=password]')).toBeVisible();
    await expect(page.locator('.msg-item')).toHaveCount(0);
  });

  test('Webcron: richtiger Schlüssel läuft, falscher wird verständlich abgelehnt', async ({ request }) => {
    const ok = await request.get('/cron/' + cronKey());
    expect(ok.status()).toBe(200);
    expect((await ok.json()).ok).toBe(true);
    const legacy = await request.get('/cron?key=' + cronKey());
    expect(legacy.status()).toBe(200);
    const bad = await request.get('/cron/falsch');
    expect(bad.status()).toBe(403);
    expect((await bad.json()).error).toContain('Schlüssel');
  });
});
