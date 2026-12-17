// Vor allen Tests: frische Installation über den echten Installer, Testkonto mit Testmails, Anmeldung merken.
import { chromium } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { ADMIN, PASSWORD, runDir } from './helpers.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const php = (script) => execFileSync('php', [path.join(here, script)], { encoding: 'utf8', env: process.env });

export default async function globalSetup(config) {
  const baseURL = config.projects[0].use.baseURL;
  console.log(php('reset.php').trim());

  const browser = await chromium.launch();
  const page = await browser.newPage();
  await page.goto(baseURL + '/');
  await page.getByText('Weiter zur Datenbank').click();
  await page.fill('input[name=host]', process.env.E2E_DB_HOST || '127.0.0.1');
  await page.fill('input[name=port]', String(process.env.E2E_DB_PORT || 3306));
  await page.fill('input[name=name]', process.env.E2E_DB_NAME || 'mmc_e2e');
  await page.fill('input[name=user]', process.env.E2E_DB_USER || 'mmc');
  await page.fill('input[name=pass]', process.env.E2E_DB_PASS || '');
  await page.fill('input[name=prefix]', process.env.E2E_DB_PREFIX || 'e2e_');
  await page.click('button[type=submit]');
  await page.fill('input[name=username]', ADMIN);
  await page.fill('input[name=password]', PASSWORD);
  await page.fill('input[name=password2]', PASSWORD);
  await page.click('button[type=submit]');
  await page.waitForLoadState('networkidle');
  if (!fs.existsSync(path.join(runDir, 'config.php'))) {
    throw new Error('Installation fehlgeschlagen:\n' + (await page.locator('body').innerText()).slice(0, 1500));
  }

  console.log(php('seed.php').trim().slice(0, 300));

  // Anmeldung einmal durchführen und für alle Tests merken; „Senden rückgängig“ kurz halten
  await page.goto(baseURL + '/login');
  await page.fill('input[name=username]', ADMIN);
  await page.fill('input[name=password]', PASSWORD);
  await page.click('button[type=submit]');
  await page.waitForSelector('.sidebar .acc');
  await page.evaluate(async () => {
    const { post } = await import('/assets/js/lib.js');
    await post('/api/settings', { undo_send_seconds: 3 });
  });
  await page.context().storageState({ path: path.join(runDir, 'auth.json') });
  await browser.close();
}
