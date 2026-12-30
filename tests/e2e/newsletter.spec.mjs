// Darstellung echter Newsletter-Bauarten (tests/e2e/newsletters/*.html), hell und dunkel, auf jedem Gerät.
// 1.11.2: Newsletter mit height:100 %/overflow:hidden/100vh wurden nach wenigen Zeilen abgeschnitten.
// Geprüft wird: Die Mail ist bis zum letzten Absatz sichtbar, der Rahmen ist nicht viel höher als der
// Inhalt, die Höhe bleibt stehen (wächst nicht von selbst weiter) und nichts ragt seitlich hinaus.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { test, expect, openSidebar } from './helpers.mjs';

const dir = path.join(path.dirname(fileURLToPath(import.meta.url)), 'newsletters');
const fixtures = fs.readdirSync(dir).filter((f) => f.endsWith('.html')).map((f) => f.slice(0, -5)).sort();

const measure = (page) => page.evaluate(() => {
  const f = document.querySelector('.mail-frame');
  const d = f?.contentDocument;
  const end = d?.querySelector('.nl-ende');
  const box = d?.getElementById('mmc-mail');
  if (!end || !box) return null;
  return {
    frame: f.clientHeight,
    content: Math.ceil(box.getBoundingClientRect().height),
    endBottom: Math.ceil(end.getBoundingClientRect().bottom + d.defaultView.scrollY),
    overflowX: d.documentElement.scrollWidth - d.documentElement.clientWidth,
    dark: f.src.includes('dark=1'),
  };
});

for (const name of fixtures) {
  test(`Newsletter „${name}“ wird vollständig angezeigt (hell und dunkel)`, async ({ page }, testInfo) => {
    for (const scheme of ['light', 'dark']) {
      await page.emulateMedia({ colorScheme: scheme });
      await page.goto('/');
      await openSidebar(page, testInfo);
      await page.locator('.sidebar').getByText('E2E-Newsletter', { exact: true }).click();
      await page.locator('.msg-item', { hasText: `Darstellung ${name}` }).click();
      await expect(page.frameLocator('.mail-frame').locator('.nl-titel')).toBeVisible();

      // Warten, bis die Höhe steht – sie darf danach nicht weiter wachsen
      let m = null;
      await expect.poll(async () => { m = await measure(page); return m && m.frame >= m.endBottom; }, { timeout: 10_000 }).toBe(true);
      await page.waitForTimeout(1500);
      const later = await measure(page);
      await testInfo.attach(`${name}-${scheme}.png`, { body: await page.screenshot(), contentType: 'image/png' });

      expect(later.dark, 'Dunkle Darstellung passt zum Farbschema').toBe(scheme === 'dark');
      expect(later.frame, 'Letzter Absatz liegt im sichtbaren Rahmen').toBeGreaterThanOrEqual(later.endBottom);
      expect(later.frame, 'Rahmen nicht viel höher als der Inhalt').toBeLessThanOrEqual(later.content + 80);
      expect(Math.abs(later.frame - m.frame), 'Höhe bleibt stehen').toBeLessThanOrEqual(2);
      expect(later.overflowX, 'Nichts ragt seitlich hinaus').toBeLessThanOrEqual(1);
    }
  });
}
