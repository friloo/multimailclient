// Terminbuchung (1.12): öffentliche Seite ohne Anmeldung → Anfrage blockiert die Zeit → Bestätigen verschickt die Einladung.
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { test, expect, api } from './helpers.mjs';

// Buchungen der Testperson wieder entfernen – sonst greift bei den späteren Browsern die Sperre gegen Massenanfragen
const cleanup = (name) => execFileSync('php', [path.join(path.dirname(fileURLToPath(import.meta.url)), 'booking-cleanup.php'), name]);

test('Termin über die Buchungsseite anfragen und bestätigen', async ({ page, browser }) => {
  await page.goto('/');
  const accounts = (await api(page, 'GET', '/api/counts')).accounts;
  const title = 'Erstgespräch ' + Date.now();
  const who = 'Max Muster ' + Date.now().toString(36);
  const r = await api(page, 'POST', '/api/booking/pages', { title, duration_min: 30, days_ahead: 14, day_start: 9, day_end: 17, weekdays: '1234567', account_id: accounts[0].id });
  const p = r.pages.find((x) => x.title === title);
  const url = r.base_url + p.token;

  // Öffentliche Seite in einem Browser ohne Anmeldung
  const ctx = await browser.newContext({ storageState: { cookies: [], origins: [] }, locale: 'de-DE', timezoneId: 'Europe/Berlin' });
  const pub = await ctx.newPage();
  await pub.goto(url);
  await expect(pub.locator('h1')).toHaveText(title);
  const first = pub.locator('.book-times a').first();
  const start = await first.getAttribute('data-start');
  await first.click();
  await pub.fill('input[name=name]', who);
  await pub.fill('input[name=email]', 'max@kunde.example');
  await pub.fill('textarea[name=note]', 'Kurz über das Angebot sprechen.');
  await pub.waitForTimeout(3200); // Schutz gegen Formular-Roboter: frühestens nach drei Sekunden
  await pub.click('button[type=submit]');
  await expect(pub.locator('.book-done h2')).toHaveText('Anfrage gesendet');

  // Dieselbe Zeit ist danach nicht mehr frei (genau dieser Zeitpunkt – der erste Tag kann inzwischen ein anderer sein)
  await pub.goto(url);
  await expect(pub.locator('.book-times a').first()).toBeVisible();
  await expect(pub.locator(`.book-times a[data-start="${start}"]`)).toHaveCount(0);
  await ctx.close();

  // Bestätigen in den Einstellungen
  await page.goto('/#/settings/booking');
  const item = page.locator('.booking-item', { hasText: who });
  await expect(item).toContainText('Kurz über das Angebot');
  await item.getByRole('button', { name: 'Bestätigen' }).click();
  await expect(page.locator('.toast', { hasText: 'Einladung an max@kunde.example gesendet' })).toBeVisible();
  await expect(page.locator('.booking-item', { hasText: who }).getByRole('button', { name: 'Bestätigen' })).toHaveCount(0);

  await api(page, 'POST', `/api/booking/pages/${p.id}/delete`);
  cleanup(who);
});

test('Buchungsseite: Formular-Roboter und unbekannte Links werden abgewiesen', async ({ page, browser }) => {
  await page.goto('/');
  const accounts = (await api(page, 'GET', '/api/counts')).accounts;
  const r = await api(page, 'POST', '/api/booking/pages', { title: 'Robotertest', account_id: accounts[0].id, weekdays: '1234567' });
  const p = r.pages.find((x) => x.title === 'Robotertest');
  const ctx = await browser.newContext({ storageState: { cookies: [], origins: [] }, locale: 'de-DE', timezoneId: 'Europe/Berlin' });
  const res = await ctx.request.post(r.base_url + p.token, { form: { start: '2030-01-01T09:00:00Z', name: 'Bot', email: 'bot@spam.example', website: 'http://spam.example', form: '1.x' } });
  expect(res.status()).toBe(422);
  expect(await res.text()).toContain('Formular ist ungültig');
  expect((await ctx.request.get(r.base_url + '0'.repeat(24))).status()).toBe(404);
  await ctx.close();
  await api(page, 'POST', `/api/booking/pages/${p.id}/delete`);
});

test('Gast: Link zum Verschieben und Absagen, .ics, Englisch und Ortszeit', async ({ page, browser }) => {
  await page.goto('/');
  const accounts = (await api(page, 'GET', '/api/counts')).accounts;
  const title = 'Guest call ' + Date.now();
  const who = 'Jane Doe ' + Date.now().toString(36);
  const r = await api(page, 'POST', '/api/booking/pages', { title, duration_min: 30, days_ahead: 14, day_start: 9, day_end: 17, weekdays: '1234567',
    account_id: accounts[0].id, buffer_min: 30, notice_hours: 24, max_per_day: 1 });
  const p = r.pages.find((x) => x.title === title);
  expect(p).toMatchObject({ buffer_min: 30, notice_hours: 24, max_per_day: 1, lang: 'auto' });

  // Gast in New York mit englischem Browser
  const ctx = await browser.newContext({ storageState: { cookies: [], origins: [] }, locale: 'en-US', timezoneId: 'America/New_York' });
  const pub = await ctx.newPage();
  await pub.goto(r.base_url + p.token);
  await expect(pub.locator('.book-step')).toHaveText('Choose a time');
  await expect(pub.locator('.book-tz')).toContainText('In brackets: your local time (America/New_York)');
  // Mindestvorlauf 24 Stunden: nichts vor morgen
  const firstStart = await pub.locator('.book-times a').first().getAttribute('data-start');
  expect(new Date(firstStart).getTime()).toBeGreaterThan(Date.now() + 23.5 * 3600_000);
  // Höchstens ein Termin pro Tag: nach der Buchung ist der ganze Tag weg
  const dayLabel = await pub.locator('.book-day h3').first().textContent();
  await pub.locator('.book-times a').first().click();
  await pub.fill('input[name=name]', who);
  await pub.fill('input[name=email]', 'jane@client.example');
  await pub.waitForTimeout(3200);
  await pub.click('button[type=submit]');
  await expect(pub.locator('.book-done h2')).toHaveText('Request sent');
  const manage = await pub.locator('a.book-manage').getAttribute('href');
  expect(manage).toMatch(/\/book\/m\/[a-f0-9]{32}$/);

  // Kalenderdatei
  const ics = await (await ctx.request.get(manage + '/termin.ics')).text();
  expect(ics).toContain('BEGIN:VEVENT');
  expect(ics).toContain('STATUS:TENTATIVE');

  await pub.goto(r.base_url + p.token);
  expect(await pub.locator('.book-day h3').allTextContents()).not.toContain(dayLabel);

  // Verschieben
  await pub.goto(manage);
  await expect(pub.locator('.book-status')).toHaveText('Waiting for confirmation');
  await pub.getByRole('link', { name: 'Choose another time' }).click();
  const target = pub.locator('.book-times a').nth(1);
  const newStart = await target.getAttribute('data-start');
  await target.click();
  await pub.getByRole('button', { name: 'Move to this time' }).click();
  await expect(pub.locator('.alert-success')).toContainText('still needs to be confirmed');
  const listed = (await api(page, 'GET', '/api/booking')).bookings.find((b) => b.name === who);
  expect(listed.start).toBe(newStart);
  expect(listed.status).toBe('requested');

  // Absagen
  await pub.locator('summary', { hasText: 'Cancel appointment' }).click();
  await pub.getByRole('button', { name: 'Yes, cancel' }).click();
  await expect(pub.locator('.alert-success')).toHaveText('The appointment has been cancelled.');
  await expect(pub.locator('.book-status')).toHaveText('Cancelled');
  expect((await api(page, 'GET', '/api/booking')).bookings.find((b) => b.name === who)).toBeUndefined();
  expect((await ctx.request.get(manage + '/termin.ics')).status()).toBe(404);
  await ctx.close();

  await api(page, 'POST', `/api/booking/pages/${p.id}/delete`);
  cleanup(who);
});
