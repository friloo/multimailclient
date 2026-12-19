// Große Anhänge als Download-Link (1.8.0): Anhang auf „Link“ umschalten, senden, Link ohne Anmeldung laden, zurückziehen.
import { request as pwRequest } from '@playwright/test';
import { test, expect, api, isMobile } from './helpers.mjs';

test('Anhang als Download-Link senden und zurückziehen', async ({ page, baseURL }, testInfo) => {
  const subject = `Linktest ${testInfo.project.name} ${Date.now()}`;
  const content = `Inhalt der Datei ${Date.now()}`;
  await page.goto('/');
  await page.locator(isMobile(testInfo) ? '.fab' : '.sidebar .btn-compose').click();
  const compose = page.locator('.compose');
  await expect(compose).toBeVisible();
  await compose.locator('.rcpt-input input, .recipients input').first().fill('empfaenger@test.example');
  await page.keyboard.press('Enter');
  await compose.locator('input[name=subject], .subject input, input[placeholder*="Betreff"]').first().fill(subject);
  await compose.locator('.ql-editor').click();
  await page.keyboard.type('Die Datei liegt als Link bei.');

  await compose.locator('input[type=file]').setInputFiles({ name: 'plan.txt', mimeType: 'text/plain', buffer: Buffer.from(content) });
  const chip = compose.locator('.att-chip', { hasText: 'plan.txt' });
  await expect(chip).toBeVisible();
  await expect(chip).not.toHaveClass(/as-link/);
  await chip.locator('.att-link-toggle').click();
  await expect(chip).toHaveClass(/as-link/);

  await compose.locator('.btn-primary', { hasText: 'Senden' }).click();
  await expect(page.locator('.toast-action', { hasText: 'Wird gesendet' })).toHaveCount(0, { timeout: 30_000 });

  let found = null;
  await expect.poll(async () => {
    await api(page, 'POST', '/api/sync', { force: true }).catch(() => null);
    const list = await api(page, 'GET', '/api/messages?view=sent');
    found = (list.items || []).find((m) => m.subject === subject);
    return !!found;
  }, { timeout: 30_000, intervals: [1000, 2000, 3000] }).toBe(true);
  // Kein echter Anhang, sondern ein Link in der Mail
  expect(found.has_attachments).toBe(false);
  const html = await page.evaluate(async (id) => (await fetch(`/message/${id}/html`)).text(), found.id);
  const m = html.match(/https?:\/\/[^"'<\s]+\/d\/([a-f0-9]{32})/);
  expect(m, 'Download-Link in der gesendeten Mail').toBeTruthy();

  // Empfänger: ohne Anmeldung laden
  const anon = await pwRequest.newContext({ baseURL });
  const res = await anon.get('/d/' + m[1]);
  expect(res.status()).toBe(200);
  expect(await res.text()).toBe(content);
  expect(res.headers()['content-disposition']).toContain('attachment');

  // In den Einstellungen zurückziehen → Link ist weg
  await page.goto('/#/settings/general');
  const row = page.locator('.shared-files tr', { hasText: subject });
  await expect(row).toBeVisible();
  await expect(row).toContainText('plan.txt');
  await row.getByRole('button', { name: 'Zurückziehen' }).click();
  await page.locator('.modal').getByRole('button', { name: 'Zurückziehen' }).click();
  await expect(row).toHaveCount(0);
  expect((await anon.get('/d/' + m[1])).status()).toBe(410);
  await anon.dispose();
});
