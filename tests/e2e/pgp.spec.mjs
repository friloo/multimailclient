// PGP (1.13): öffentlichen Schlüssel hinzufügen, im Editor einschalten, als PGP/MIME senden – GnuPG kann es lesen.
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { test, expect, api, isMobile } from './helpers.mjs';

test('PGP: Schlüssel hinzufügen, verschlüsselt senden – nur GnuPG mit dem privaten Schlüssel kann es lesen', async ({ page }, testInfo) => {
  test.skip(isMobile(testInfo), 'Einmal auf dem Desktop genügt');
  const home = fs.mkdtempSync(path.join(os.tmpdir(), 'mmc-pgp-'));
  const gpg = (...args) => execFileSync('gpg', ['--batch', '--pinentry-mode', 'loopback', '--passphrase', '', ...args], { env: { ...process.env, GNUPGHOME: home }, stdio: ['pipe', 'pipe', 'ignore'] });
  try {
    try { gpg('--version'); } catch { test.skip(true, 'GnuPG fehlt'); }
    gpg('--quick-gen-key', 'Pia PGP <pia.pgp@kunde.example>', 'future-default', 'default', 'never');
    const pub = gpg('--armor', '--export', 'pia.pgp@kunde.example').toString();

    await page.goto('/');
    const account = (await api(page, 'GET', '/api/accounts')).items[0];

    // In den Einstellungen einfügen
    await page.goto('/#/settings/security');
    const card = page.locator('.card', { hasText: 'PGP (Verschlüsseln)' });
    await card.getByRole('button', { name: 'Schlüssel hinzufügen' }).click();
    await page.locator('.modal textarea').fill(pub);
    await page.locator('.modal-foot .btn-primary').click();
    await expect(card.getByText('pia.pgp@kunde.example', { exact: true })).toBeVisible();
    await expect(card).toContainText('Curve25519');

    // Im Editor: Schlüssel-Knopf erscheint; ohne Schlüssel für einen Empfänger gibt es einen Hinweis
    await page.goto('/');
    await page.locator('.sidebar .btn-compose').click();
    const compose = page.locator('.compose');
    await compose.locator('.rcpt-input input, .recipients input').first().fill('pia.pgp@kunde.example');
    await compose.locator('.rcpt-input input, .recipients input').first().press('Enter');
    const pgpBtn = compose.getByRole('button', { name: 'Mit PGP verschlüsseln' });
    await expect(pgpBtn).toBeVisible();
    await pgpBtn.click();
    await expect(compose.locator('button[aria-pressed=true][title^="Wird mit PGP"]')).toBeVisible();
    await compose.locator('.rcpt-input input, .recipients input').first().fill('ohne.schluessel@kunde.example');
    await compose.locator('.rcpt-input input, .recipients input').first().press('Enter');
    await expect(compose.locator('.smime-chip', { hasText: 'Kein PGP-Schlüssel für ohne.schluessel@kunde.example' })).toBeVisible();
    await compose.locator('.compose-head button[title^="Schließen"]').click();

    // Senden (über die Schnittstelle, wie der Knopf)
    const subject = 'PGP-Test ' + Date.now();
    const { draft } = await api(page, 'POST', '/api/drafts', { account_id: account.id });
    await api(page, 'POST', `/api/drafts/${draft.id}/send`, { draft: {
      account_id: account.id, to: [{ name: 'Pia', email: 'pia.pgp@kunde.example' }], cc: [], bcc: [], subject,
      body_html: '<p>Geheimer PGP-Inhalt 0815</p>', pgp_encrypt: true, smime_sign: false, smime_encrypt: false,
    } });
    let found = null;
    await expect.poll(async () => {
      await api(page, 'POST', '/api/sync', { force: true }).catch(() => null);
      const list = await api(page, 'GET', '/api/messages?view=sent');
      found = (list.items || list.messages || []).find((m) => m.subject === subject);
      return !!found;
    }, { timeout: 30_000, intervals: [1000, 2000, 3000] }).toBe(true);
    const raw = await page.evaluate(async (id) => (await fetch(`/message/${id}/source?view=raw`)).text(), found.id);
    expect(raw).toContain('multipart/encrypted');
    expect(raw).toContain('application/pgp-encrypted');
    expect(raw).not.toContain('Geheimer PGP-Inhalt');
    const armored = raw.match(/-----BEGIN PGP MESSAGE-----[\s\S]*?-----END PGP MESSAGE-----/)[0];
    const plain = execFileSync('gpg', ['--batch', '--decrypt'], { input: armored, env: { ...process.env, GNUPGHOME: home }, stdio: ['pipe', 'pipe', 'ignore'] }).toString();
    expect(plain).toContain('Content-Type: multipart/');
    expect(plain).toMatch(/Geheimer PGP-Inhalt 0815|R2VoZWltZXIgUEdQLUluaGFsdCAwODE1/);

    // Ohne Schlüssel wird abgelehnt – nichts geht unverschlüsselt hinaus
    const { draft: d2 } = await api(page, 'POST', '/api/drafts', { account_id: account.id });
    const err = await api(page, 'POST', `/api/drafts/${d2.id}/send`, { draft: {
      account_id: account.id, to: [{ name: '', email: 'ohne.schluessel@kunde.example' }], cc: [], bcc: [], subject: 'geht nicht', body_html: '<p>x</p>', pgp_encrypt: true, smime_sign: false,
    } }).then(() => null, (e) => e);
    expect(String(err?.message || err)).toContain('ohne.schluessel@kunde.example');
    await api(page, 'POST', `/api/drafts/${d2.id}/delete`);
  } finally {
    const st = await api(page, 'GET', '/api/pgp').catch(() => ({ keys: [] }));
    for (const k of st.keys) await api(page, 'POST', `/api/pgp/${k.id}/delete`).catch(() => {});
    fs.rmSync(home, { recursive: true, force: true });
  }
});
