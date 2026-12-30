// Sicherung (1.13): Buchungsseiten behalten ihren Link, Zertifikate der Kontakte und – mit Sicherungspasswort – der eigene S/MIME-Schlüssel kommen mit.
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { test, expect, api, isMobile } from './helpers.mjs';

test('Sicherung: Buchungsseiten, Zertifikate und S/MIME-Schlüssel wiederherstellen', async ({ page }, testInfo) => {
  test.skip(isMobile(testInfo), 'Serverseitige Sicherung – einmal auf dem Desktop genügt');
  await page.goto('/');
  const account = (await api(page, 'GET', '/api/accounts')).items[0];
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'mmc-backup-'));
  const base = path.join(dir, 'ich');
  execFileSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', base + '.key', '-out', base + '.crt', '-days', '30',
    '-subj', `/CN=Ich/emailAddress=${account.email}`, '-addext', `subjectAltName=email:${account.email}`, '-addext', 'keyUsage=digitalSignature,keyEncipherment'], { stdio: 'ignore' });
  execFileSync('openssl', ['pkcs12', '-export', '-in', base + '.crt', '-inkey', base + '.key', '-out', base + '.p12', '-passout', 'pass:p12-pw'], { stdio: 'ignore' });
  const title = 'Sicherungstest ' + Date.now();
  let pageId = null;

  try {
    // Ausgangslage: eine Buchungsseite und ein eigenes S/MIME-Zertifikat
    const created = (await api(page, 'POST', '/api/booking/pages', { title, duration_min: 45, weekdays: '135', account_id: account.id })).pages.find((p) => p.title === title);
    pageId = created.id;
    const token = created.token;
    await page.goto('/#/settings/security');
    const card = page.locator('.card', { hasText: 'S/MIME (Signieren und Verschlüsseln)' });
    await card.locator('.booking-item', { hasText: account.email }).getByRole('button', { name: /Zertifikat hochladen|Ersetzen/ }).click();
    const [chooser] = await Promise.all([page.waitForEvent('filechooser'), page.getByRole('button', { name: 'Datei wählen …' }).click()]);
    await chooser.setFiles(base + '.p12');
    await page.locator('.modal input[type=password]').fill('p12-pw');
    await page.locator('.modal-foot .btn-primary').click();
    await expect(card.getByText('Neue Mails automatisch signieren')).toBeVisible();

    // Ohne Sicherungspasswort: kein privater Schlüssel in der Datei
    const plain = await page.evaluate(async () => (await fetch('/api/backup')).json());
    expect(plain.smime_identities).toBeUndefined();
    expect(JSON.stringify(plain)).not.toContain('PRIVATE KEY');
    expect(plain.booking_pages.find((p) => p.title === title)).toMatchObject({ token, duration_min: 45, weekdays: '135' });

    // Zu kurzes Passwort wird abgelehnt
    await page.goto('/#/settings/backup');
    await page.getByText('Eigene S/MIME-Schlüssel einschließen').click();
    await page.locator('input[type=password]').fill('kurz');
    await page.getByRole('button', { name: 'Sicherung herunterladen' }).click();
    await expect(page.locator('.toast-error')).toContainText('mindestens 10 Zeichen');

    // Mit Sicherungspasswort herunterladen
    await page.locator('input[type=password]').fill('sicherung-2027');
    const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'Sicherung herunterladen' }).click()]);
    const file = path.join(dir, 'sicherung.json');
    await download.saveAs(file);
    const data = JSON.parse(fs.readFileSync(file, 'utf8'));
    expect(data.smime_identities).toHaveLength(1);
    expect(JSON.stringify(data)).not.toContain('PRIVATE KEY'); // nur als passwortgeschützte PKCS#12-Datei

    // Alles weg – wie auf einem neuen Server
    await api(page, 'POST', `/api/booking/pages/${pageId}/delete`);
    pageId = null;
    await api(page, 'POST', `/api/smime/${account.id}/delete`);

    // Einlesen: Passwort für die Schlüssel abfragen
    await page.reload();
    const [chooser2] = await Promise.all([page.waitForEvent('filechooser'), page.getByRole('button', { name: 'Sicherungsdatei wählen …' }).click()]);
    await chooser2.setFiles(file);
    await page.locator('.modal-foot .btn-primary').click(); // „Einlesen“
    await page.locator('.modal input[type=password]').fill('sicherung-2027');
    await page.locator('.modal-foot .btn-primary').click();
    await expect(page.locator('.banner-ok')).toContainText('1 eigene S/MIME-Schlüssel');

    // Buchungsseite mit gleichem Link zurück, S/MIME-Zertifikat wieder da
    const restored = (await api(page, 'GET', '/api/booking')).pages.find((p) => p.title === title);
    expect(restored.token).toBe(token);
    pageId = restored.id;
    expect((await page.goto(`/book/${token}`)).status()).toBe(200);
    const st = await api(page, 'GET', '/api/smime');
    expect(st.accounts.find((a) => a.account_id === account.id).identity).toBeTruthy();
  } finally {
    // Zurück in die App – auf der öffentlichen Buchungsseite fehlt der CSRF-Schlüssel fürs Aufräumen
    await page.goto('/').catch(() => {});
    if (pageId) await api(page, 'POST', `/api/booking/pages/${pageId}/delete`).catch(() => {});
    await api(page, 'POST', `/api/smime/${account.id}/delete`).catch(() => {});
    const st = await api(page, 'GET', '/api/smime').catch(() => ({ certs: [] }));
    for (const c of st.certs) await api(page, 'POST', `/api/smime/certs/${c.id}/delete`).catch(() => {});
    fs.rmSync(dir, { recursive: true, force: true });
  }
});
