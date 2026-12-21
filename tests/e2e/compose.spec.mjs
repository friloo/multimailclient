// Senden: 1.6.5 („Cannot access 't' before initialization“ beim Rückgängig-Hinweis) und 1.6.6 (Absätze gingen verloren).
import { test, expect, api, isMobile } from './helpers.mjs';

test('Mail mit Absätzen senden – kommt vollständig im Ordner „Gesendet“ an', async ({ page }, testInfo) => {
  const subject = `Absatztest ${testInfo.project.name} ${Date.now()}`;
  await page.goto('/');
  // Desktop: Knopf in der Seitenleiste, Handy: runder Knopf unten rechts
  await page.locator(isMobile(testInfo) ? '.fab' : '.sidebar .btn-compose').click();
  const compose = page.locator('.compose');
  await expect(compose).toBeVisible();
  await compose.locator('.rcpt-input input, .recipients input').first().fill('empfaenger@test.example');
  await page.keyboard.press('Enter');
  await compose.locator('input[name=subject], .subject input, input[placeholder*="Betreff"]').first().fill(subject);
  await compose.locator('.ql-editor').click();
  await page.keyboard.press('Control+Home');
  for (const line of ['Guten Tag,', '', 'erster Absatz  mit  doppelten Leerzeichen.', '', 'zweiter Absatz.', '', 'Viele Grüße']) {
    if (line) await page.keyboard.type(line);
    await page.keyboard.press('Enter');
  }
  await compose.locator('.btn-primary', { hasText: 'Senden' }).click();

  // Hinweis „Wird gesendet … 3“ mit „Rückgängig“ – genau dort lag der Fehler aus 1.6.5
  await expect(page.locator('.toast-action', { hasText: 'Wird gesendet' })).toBeVisible();
  await expect(page.locator('.toast-action', { hasText: 'Wird gesendet' })).toHaveCount(0, { timeout: 30_000 });

  // In „Gesendet“ suchen (nach einem Abgleich) und den Inhalt prüfen
  let found = null;
  await expect.poll(async () => {
    await api(page, 'POST', '/api/sync', { force: true }).catch(() => null);
    const list = await api(page, 'GET', '/api/messages?view=sent');
    found = (list.items || list.messages || []).find((m) => m.subject === subject);
    return !!found;
  }, { timeout: 30_000, intervals: [1000, 2000, 3000] }).toBe(true);

  const html = await page.evaluate(async (id) => (await fetch(`/message/${id}/html`)).text(), found.id);
  expect(html).toContain('erster Absatz');
  expect(html).toContain('zweiter Absatz');
  // Leerzeilen müssen als eigene, sichtbare Absätze erhalten bleiben
  expect(html).toMatch(/<p[^>]*><br\s*\/?><\/p>/);
  expect(html).not.toMatch(/<p[^>]*><\/p>/);
});

test('Handy: Zurück-Geste schließt den Editor, die App bleibt offen', async ({ page }, testInfo) => {
  test.skip(!isMobile(testInfo), 'nur auf dem Handy');
  await page.goto('/#/v/inbox');
  await expect(page.locator('.msg-item').first()).toBeVisible();
  await page.locator('.fab').click();
  const compose = page.locator('.compose');
  await expect(compose.locator('.ql-editor')).toBeVisible();
  // Kopf mit Schließen liegt im sichtbaren Bereich
  const head = await compose.locator('.compose-head').boundingBox();
  expect(head.y).toBeGreaterThanOrEqual(0);
  await page.goBack();
  await expect(compose).toHaveCount(0);
  await expect(page).toHaveURL(/#\/v\/inbox/);
  await expect(page.locator('.msg-item').first()).toBeVisible();
  // Nach Schließen per X bleibt kein zusätzlicher Verlaufseintrag zurück
  await page.locator('.fab').click();
  await expect(compose.locator('.ql-editor')).toBeVisible();
  await compose.locator('.compose-head button[title^="Schließen"]').click();
  await expect(compose).toHaveCount(0);
  await expect.poll(() => page.evaluate(() => !!(history.state && history.state.mmcCompose))).toBe(false);
});
