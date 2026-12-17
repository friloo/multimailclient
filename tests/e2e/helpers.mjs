import { test as base, expect } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
export const runDir = process.env.MMC_E2E_DIR || path.join(root, 'storage/e2e-run');
export const ADMIN = 'admin';
export const PASSWORD = 'e2e-passwort-123';

/** Webcron-Schlüssel der Testinstallation (steht in deren config.php). */
export function cronKey() {
  const m = fs.readFileSync(path.join(runDir, 'config.php'), 'utf8').match(/'cron_key'\s*=>\s*'([0-9a-f]+)'/);
  return m ? m[1] : '';
}

/**
 * Jeder Test schlägt fehl, wenn auf der Seite ein JavaScript-Fehler auftritt – so fallen Fehler wie
 * „Cannot access 't' before initialization“ sofort auf, auch wenn die Oberfläche sonst „irgendwie“ weiterläuft.
 */
export const test = base.extend({
  storageState: async ({}, use) => use(path.join(runDir, 'auth.json')),
  page: async ({ page }, use) => {
    // Den einmaligen Push-Hinweis auf dem Handy überspringen – er läge sonst über den Knöpfen
    await page.addInitScript(() => localStorage.setItem('mmc.pushPrompt', '1'));
    await use(page);
  },
  pageErrors: [async ({ page }, use) => {
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await use(errors);
    expect(errors, 'JavaScript-Fehler auf der Seite').toEqual([]);
  }, { auto: true }],
});
export { expect };

/** API-Aufruf aus der angemeldeten Seite heraus (mit CSRF-Token der App). */
export function api(page, method, url, body) {
  return page.evaluate(async ([m, u, b]) => {
    const lib = await import('/assets/js/lib.js');
    return m === 'GET' ? lib.api(u) : lib.post(u, b);
  }, [method, url, body]);
}

export const isMobile = (testInfo) => /android|iphone/.test(testInfo.project.name);

/** Auf dem Handy liegt die Seitenleiste in einer Schublade. */
export async function openSidebar(page, testInfo) {
  if (!isMobile(testInfo) || (await page.locator('#app.drawer-open').count())) return;
  await page.locator('button[title="Menü"]:visible').first().click();
  await expect(page.locator('#app.drawer-open')).toHaveCount(1);
}
