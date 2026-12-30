// S/MIME (1.12): Zertifikat hochladen, verschlüsselt und signiert senden, die eigene Kopie in „Gesendet“ lesen.
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { test, expect, api, isMobile } from './helpers.mjs';

/** Selbst ausgestelltes Testzertifikat mit openssl (Schlüssel + Zertifikat, optional als .p12). */
function makeCert(dir, name, email, p12Password) {
  const base = path.join(dir, name);
  execFileSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', base + '.key', '-out', base + '.crt', '-days', '30',
    '-subj', `/CN=${name}/emailAddress=${email}`, '-addext', `subjectAltName=email:${email}`, '-addext', 'keyUsage=digitalSignature,keyEncipherment'], { stdio: 'ignore' });
  if (p12Password) {
    execFileSync('openssl', ['pkcs12', '-export', '-in', base + '.crt', '-inkey', base + '.key', '-out', base + '.p12', '-passout', 'pass:' + p12Password], { stdio: 'ignore' });
  }
  return base;
}

test('S/MIME: verschlüsselt senden, eigene Kopie bleibt lesbar – Inhalt nicht im Klartext auf dem Server', async ({ page }, testInfo) => {
  test.skip(isMobile(testInfo), 'Kontoweite Einstellung – einmal auf dem Desktop genügt');
  await page.goto('/');
  const account = (await api(page, 'GET', '/api/accounts')).items[0];
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'mmc-smime-'));
  const own = makeCert(dir, 'Ich', account.email, 'test-pw');
  const anna = makeCert(dir, 'Anna', 'anna.smime@kunde.example');

  try {
    // Eigenes Zertifikat und das von Anna in den Einstellungen hinterlegen
    await page.goto('/#/settings/security');
    const card = page.locator('.card', { hasText: 'S/MIME (Signieren und Verschlüsseln)' });
    await card.locator('.booking-item', { hasText: account.email }).getByRole('button', { name: /Zertifikat hochladen|Ersetzen/ }).click();
    const [chooser] = await Promise.all([page.waitForEvent('filechooser'), page.getByRole('button', { name: 'Datei wählen …' }).click()]);
    await chooser.setFiles(own + '.p12');
    await page.locator('.modal input[type=password]').fill('test-pw');
    await page.locator('.modal-foot .btn-primary').click();
    await expect(card.getByText('Neue Mails automatisch signieren')).toBeVisible();
    const [chooser2] = await Promise.all([page.waitForEvent('filechooser'), card.getByRole('button', { name: 'Zertifikat hinzufügen' }).click()]);
    await chooser2.setFiles(anna + '.crt');
    await expect(card.getByText('anna.smime@kunde.example')).toBeVisible();

    // Senden – verschlüsselt an Anna (und an das eigene Zertifikat)
    const subject = 'S/MIME-Test ' + Date.now();
    const { draft } = await api(page, 'POST', '/api/drafts', { account_id: account.id });
    expect(draft.smime_sign).toBe(true); // automatisch signieren ist nach dem Hochladen an
    await api(page, 'POST', `/api/drafts/${draft.id}/send`, { draft: {
      account_id: account.id, to: [{ name: 'Anna', email: 'anna.smime@kunde.example' }], cc: [], bcc: [], subject,
      body_html: '<p>Streng vertraulicher Inhalt 4711</p>', smime_sign: true, smime_encrypt: true,
    } });

    let found = null;
    await expect.poll(async () => {
      await api(page, 'POST', '/api/sync', { force: true }).catch(() => null);
      const list = await api(page, 'GET', '/api/messages?view=sent');
      found = (list.items || list.messages || []).find((m) => m.subject === subject);
      return !!found;
    }, { timeout: 30_000, intervals: [1000, 2000, 3000] }).toBe(true);

    // Auf dem IMAP-Server liegt nur der verschlüsselte Inhalt
    const raw = await page.evaluate(async (id) => (await fetch(`/message/${id}/source?view=raw`)).text(), found.id);
    expect(raw).toContain('pkcs7-mime');
    expect(raw).not.toContain('Streng vertraulicher Inhalt');

    // Hier wird sie mit dem eigenen Schlüssel lesbar; die Signatur darin ist unverändert
    await page.goto(`/#/v/sent/${found.id}`);
    await expect(page.locator('.crypto-banner')).toContainText('Verschlüsselt und');
    await expect(page.frameLocator('iframe.mail-frame').locator('body')).toContainText('Streng vertraulicher Inhalt 4711');

    // Verschlüsseln an jemanden ohne Zertifikat wird abgelehnt – nichts geht unverschlüsselt hinaus
    const { draft: d2 } = await api(page, 'POST', '/api/drafts', { account_id: account.id });
    const err = await api(page, 'POST', `/api/drafts/${d2.id}/send`, { draft: {
      account_id: account.id, to: [{ name: '', email: 'ohne.zertifikat@kunde.example' }], cc: [], bcc: [], subject: 'geht nicht', body_html: '<p>x</p>', smime_encrypt: true,
    } }).then(() => null, (e) => e);
    expect(String(err?.message || err)).toContain('ohne.zertifikat@kunde.example');
    await api(page, 'POST', `/api/drafts/${d2.id}/delete`);
  } finally {
    // Aufräumen, damit andere Tests unsignierte Mails senden
    await api(page, 'POST', `/api/smime/${account.id}/delete`).catch(() => {});
    const st = await api(page, 'GET', '/api/smime').catch(() => ({ certs: [] }));
    for (const c of st.certs) await api(page, 'POST', `/api/smime/certs/${c.id}/delete`).catch(() => {});
    fs.rmSync(dir, { recursive: true, force: true });
  }
});
