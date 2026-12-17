// Browser-Tests für MultiMailClient: npm run e2e (Anleitung in tests/e2e/README.md).
import { defineConfig, devices } from '@playwright/test';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const port = Number(process.env.E2E_PORT || 8099);
// Lokal ohne WebKit: E2E_BROWSERS=chromium
const browsers = (process.env.E2E_BROWSERS || 'chromium,webkit').split(',').map((s) => s.trim());

const projects = [
  { name: 'desktop-chromium', browser: 'chromium', use: { ...devices['Desktop Chrome'], viewport: { width: 1400, height: 900 } } },
  // Service Worker aus: Im WebKit-Build von Playwright für Linux lädt sich die Seite nach der Registrierung endlos neu
  // (CI-Spur, Dezember 2026). Im iPhone-Projekt (ebenfalls WebKit), in Chrome und im echten Safari tritt das nicht auf;
  // Push und Service Worker werden dort weiter geprüft.
  { name: 'desktop-safari', browser: 'webkit', use: { ...devices['Desktop Safari'], viewport: { width: 1400, height: 900 }, serviceWorkers: 'block' } },
  { name: 'android', browser: 'chromium', use: { ...devices['Pixel 7'] } },
  { name: 'iphone', browser: 'webkit', use: { ...devices['iPhone 13'] } },
].filter((p) => browsers.includes(p.browser)).map(({ browser, ...p }) => p);

export default defineConfig({
  testDir: '.',
  testMatch: '*.spec.mjs',
  // Alle Tests teilen sich eine Installation und ein Postfach – nacheinander statt gleichzeitig
  workers: 1,
  fullyParallel: false,
  timeout: 60_000,
  expect: { timeout: 10_000 },
  retries: process.env.CI ? 1 : 0,
  reporter: process.env.CI ? [['list'], ['html', { open: 'never', outputFolder: path.join(root, 'storage/e2e-report') }]] : 'list',
  outputDir: path.join(root, 'storage/e2e-results'),
  globalSetup: './global-setup.mjs',
  use: {
    baseURL: `http://127.0.0.1:${port}`,
    locale: 'de-DE',
    timezoneId: 'Europe/Berlin',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },
  projects,
  webServer: {
    command: `php -S 127.0.0.1:${port} -t ${JSON.stringify(root)} ${JSON.stringify(path.join(root, 'tests/e2e/router.php'))}`,
    url: `http://127.0.0.1:${port}/login`,
    reuseExistingServer: !process.env.CI,
    timeout: 30_000,
    stdout: 'ignore',
    stderr: 'pipe',
  },
});
