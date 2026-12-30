// Terminbuchung (1.12): öffentliche Seite ohne Anmeldung → Anfrage blockiert die Zeit → Bestätigen verschickt die Einladung.
import { test, expect, api } from './helpers.mjs';

test('Termin über die Buchungsseite anfragen und bestätigen', async ({ page, browser }) => {
  await page.goto('/');
  const accounts = (await api(page, 'GET', '/api/counts')).accounts;
  const title = 'Erstgespräch ' + Date.now();
  const who = 'Max Muster ' + Date.now().toString(36);
  const r = await api(page, 'POST', '/api/booking/pages', { title, duration_min: 30, days_ahead: 14, day_start: 9, day_end: 17, weekdays: '1234567', account_id: accounts[0].id });
  const p = r.pages.find((x) => x.title === title);
  const url = r.base_url + p.token;

  // Öffentliche Seite in einem Browser ohne Anmeldung
  const ctx = await browser.newContext({ storageState: { cookies: [], origins: [] } });
  const pub = await ctx.newPage();
  await pub.goto(url);
  await expect(pub.locator('h1')).toHaveText(title);
  const first = pub.locator('.book-times a').first();
  const time = await first.textContent();
  await first.click();
  await pub.fill('input[name=name]', who);
  await pub.fill('input[name=email]', 'max@kunde.example');
  await pub.fill('textarea[name=note]', 'Kurz über das Angebot sprechen.');
  await pub.waitForTimeout(3200); // Schutz gegen Formular-Roboter: frühestens nach drei Sekunden
  await pub.click('button[type=submit]');
  await expect(pub.locator('.book-done h2')).toHaveText('Anfrage gesendet');

  // Dieselbe Zeit ist danach nicht mehr frei
  await pub.goto(url);
  const firstDay = await pub.locator('.book-day').first().locator('.book-times a').allTextContents();
  expect(firstDay).not.toContain(time);
  await ctx.close();

  // Bestätigen in den Einstellungen
  await page.goto('/#/settings/booking');
  const item = page.locator('.booking-item', { hasText: who });
  await expect(item).toContainText('Kurz über das Angebot');
  await item.getByRole('button', { name: 'Bestätigen' }).click();
  await expect(page.locator('.toast', { hasText: 'Einladung an max@kunde.example gesendet' })).toBeVisible();
  await expect(page.locator('.booking-item', { hasText: who }).getByRole('button', { name: 'Bestätigen' })).toHaveCount(0);

  await api(page, 'POST', `/api/booking/pages/${p.id}/delete`);
});

test('Buchungsseite: Formular-Roboter und unbekannte Links werden abgewiesen', async ({ page, browser }) => {
  await page.goto('/');
  const accounts = (await api(page, 'GET', '/api/counts')).accounts;
  const r = await api(page, 'POST', '/api/booking/pages', { title: 'Robotertest', account_id: accounts[0].id, weekdays: '1234567' });
  const p = r.pages.find((x) => x.title === 'Robotertest');
  const ctx = await browser.newContext({ storageState: { cookies: [], origins: [] } });
  const res = await ctx.request.post(r.base_url + p.token, { form: { start: '2030-01-01T09:00:00Z', name: 'Bot', email: 'bot@spam.example', website: 'http://spam.example', form: '1.x' } });
  expect(res.status()).toBe(422);
  expect(await res.text()).toContain('Formular ist ungültig');
  expect((await ctx.request.get(r.base_url + '0'.repeat(24))).status()).toBe(404);
  await ctx.close();
  await api(page, 'POST', `/api/booking/pages/${p.id}/delete`);
});
