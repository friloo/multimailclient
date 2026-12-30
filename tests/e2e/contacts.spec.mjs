// Kontakte (1.9.0): anlegen, suchen, bearbeiten, löschen – und Abgleich mit Telefonen über CalDAV/CardDAV.
import { request as pwRequest } from '@playwright/test';
import { test, expect, api, ADMIN, PASSWORD } from './helpers.mjs';

test('Kontakt anlegen, finden, bearbeiten und löschen', async ({ page }, testInfo) => {
  const last = `Testkontakt${testInfo.project.name.replace(/\W/g, '')}${Date.now() % 100000}`;
  await page.goto('/#/contacts/new');
  await page.getByLabel('Vorname').fill('Erika');
  await page.getByLabel('Nachname').fill(last);
  await page.getByLabel('Firma').fill('Beispiel GmbH');
  const emailSec = page.locator('.contact-sec', { hasText: 'E-Mail' });
  await emailSec.locator('.link-btn').click();
  await emailSec.locator('input').first().fill('erika@beispiel.example');
  await page.locator('.contact-form button[type=submit]').click();
  await expect(page.locator('.contact-card h2', { hasText: `Erika ${last}` })).toBeVisible();
  await expect(page.locator('.contact-card a', { hasText: 'erika@beispiel.example' })).toBeVisible();

  // Suchen
  await page.goto('/#/contacts');
  await page.getByLabel('Kontakte durchsuchen').fill(last);
  const item = page.locator('.contact-item', { hasText: last });
  await expect(item).toHaveCount(1);
  await item.click();

  // Bearbeiten: Telefonnummer ergänzen
  await page.locator('.contact-card .btn', { hasText: 'Bearbeiten' }).click();
  const telSec = page.locator('.contact-sec', { hasText: 'Telefon' });
  await telSec.locator('.link-btn').click();
  await telSec.locator('input').first().fill('+49 521 987654');
  await page.locator('.contact-form button[type=submit]').click();
  await expect(page.locator('.contact-card a[href^="tel:"]', { hasText: '+49 521 987654' })).toBeVisible();

  // Löschen
  await page.locator('.contact-card button[title="Löschen"]').click();
  await page.locator('.modal .btn-danger', { hasText: 'Löschen' }).click();
  await page.goto('/#/contacts');
  await page.getByLabel('Kontakte durchsuchen').fill(last);
  await expect(page.locator('.contact-item', { hasText: last })).toHaveCount(0);
});

test('Telefon gleicht Kontakte und Termine über CardDAV/CalDAV ab', async ({ page, baseURL }, testInfo) => {
  const tag = `${testInfo.project.name.replace(/\W/g, '')}${Date.now() % 100000}`;
  await page.goto('/#/settings/devices');
  await page.getByRole('button', { name: 'Gerätepasswort erstellen' }).click();
  await page.getByLabel('Name des Geräts').fill(`Telefon ${tag}`);
  await page.getByLabel('Ihr Anmeldepasswort (zur Bestätigung)').fill(PASSWORD);
  await page.getByRole('button', { name: 'Erstellen', exact: true }).click();
  const password = (await page.locator('.device-password').textContent()).trim();
  expect(password).toMatch(/^[a-z0-9]{4}(-[a-z0-9]{4}){3}$/);
  await page.getByRole('button', { name: 'Fertig' }).click();

  const phone = await pwRequest.newContext({ baseURL, httpCredentials: { username: ADMIN, password, send: 'always' } });
  try {
    // Einstieg wie ein iPhone: /.well-known → /dav/ → Principal
    const wk = await phone.fetch('/.well-known/carddav', { method: 'PROPFIND', maxRedirects: 0 });
    expect(wk.status()).toBe(301);
    const pr = await phone.fetch('/dav/principal/', {
      method: 'PROPFIND', headers: { Depth: '0', 'Content-Type': 'application/xml' },
      data: '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav" xmlns:card="urn:ietf:params:xml:ns:carddav"><d:prop><c:calendar-home-set/><card:addressbook-home-set/></d:prop></d:propfind>',
    });
    expect(pr.status()).toBe(207);
    expect(await pr.text()).toContain('/dav/addressbooks/');

    // Kontakt vom Telefon
    const uid = `e2e-${tag}`;
    const vcard = `BEGIN:VCARD\r\nVERSION:3.0\r\nN:Vom Telefon ${tag};Paul;;;\r\nFN:Paul Vom Telefon ${tag}\r\nTEL;type=CELL:+49 170 5550000\r\nUID:${uid}\r\nEND:VCARD\r\n`;
    const put = await phone.fetch(`/dav/addressbooks/contacts/${uid}.vcf`, { method: 'PUT', headers: { 'Content-Type': 'text/vcard', 'If-None-Match': '*' }, data: vcard });
    expect(put.status()).toBe(201);
    await page.goto('/#/contacts');
    await page.getByLabel('Kontakte durchsuchen').fill(tag);
    await expect(page.locator('.contact-item', { hasText: `Paul Vom Telefon ${tag}` })).toHaveCount(1);

    // Termin vom Telefon in den ersten Kalender
    const home = await phone.fetch('/dav/calendars/', { method: 'PROPFIND', headers: { Depth: '1' } });
    const cal = (await home.text()).match(/<d:href>([^<]*\/dav\/calendars\/\d+\/)<\/d:href>/);
    expect(cal, 'mindestens ein Kalender').toBeTruthy();
    const day = new Date(Date.now() + 3 * 86400000).toISOString().slice(0, 10).replace(/-/g, '');
    const ics = `BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//E2E//DE\r\nBEGIN:VEVENT\r\nUID:${uid}\r\nDTSTAMP:20261201T000000Z\r\nDTSTART;TZID=Europe/Berlin:${day}T100000\r\nDTEND;TZID=Europe/Berlin:${day}T110000\r\nSUMMARY:Termin vom Telefon ${tag}\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n`;
    const putEv = await phone.fetch(`${cal[1]}${uid}.ics`, { method: 'PUT', headers: { 'Content-Type': 'text/calendar' }, data: ics });
    expect(putEv.status()).toBe(201);
    const from = new Date(Date.now() - 86400000).toISOString();
    const to = new Date(Date.now() + 7 * 86400000).toISOString();
    const range = await api(page, 'GET', `/api/calendar?from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}`);
    expect(range.items.some((e) => e.summary === `Termin vom Telefon ${tag}`)).toBe(true);
    expect((await phone.fetch(`${cal[1]}${uid}.ics`, { method: 'DELETE' })).status()).toBe(204);
    expect((await phone.fetch(`/dav/addressbooks/contacts/${uid}.vcf`, { method: 'DELETE' })).status()).toBe(204);

    // Widerrufen sperrt das Gerät aus
    await page.goto('/#/settings/devices');
    const row = page.locator('.passkey-list li', { hasText: `Telefon ${tag}` });
    await row.getByRole('button', { name: 'Widerrufen' }).click();
    await page.locator('.modal .btn-danger', { hasText: 'Widerrufen' }).click();
    await expect(row).toHaveCount(0);
    expect((await phone.fetch('/dav/', { method: 'PROPFIND', headers: { Depth: '0' } })).status()).toBe(401);
  } finally {
    await phone.dispose();
  }
});

test('Serienmail: Vorschau mit Platzhaltern, Start, Fortschritt, Abbrechen', async ({ page }) => {
  await page.goto('/#/mailings/new');
  const subject = `Serie ${Date.now()}`;
  await page.locator('summary', { hasText: 'Liste einfügen' }).click();
  await page.locator('.mailing-paste textarea').fill('E-Mail;Vorname;Firma\nanna@test.example;Anna;Gartenbau GmbH\nbernd@test.example;;\nkaputt\nanna@test.example;Anna;');
  await page.getByPlaceholder('z. B. Einladung zum Sommerfest').fill(`${subject} für {Firma|Sie}`);
  await page.locator('textarea.mailing-body').fill('Hallo {Vorname|zusammen},\n\nwir laden ein.');
  await page.getByRole('button', { name: 'Vorschau' }).click();
  const prev = page.locator('.mailing-preview');
  await expect(prev).toContainText('Vorschau – 2 Empfänger');
  await expect(prev).toContainText('1 doppelte Adresse');
  await expect(prev).toContainText(`${subject} für Gartenbau GmbH`);
  await expect(prev).toContainText('Hallo Anna,');
  await expect(prev).toContainText('Hallo zusammen,');
  await page.getByRole('button', { name: 'Senden starten' }).click();
  await page.locator('.modal').getByRole('button', { name: 'Senden starten' }).click();
  await expect(page).toHaveURL(/#\/mailings\/\d+/);
  await expect(page.locator('.mailing-page')).toContainText(/[12] von 2 gesendet/);
  await expect(page.locator('.mailing-rcpts')).toContainText('anna@test.example');
  const cancel = page.locator('.mailing-page').getByRole('button', { name: 'Abbrechen', exact: true });
  if (await cancel.isVisible()) {
    await cancel.click();
    await page.locator('.modal').getByRole('button', { name: 'Serienmail abbrechen' }).click();
    await expect(page.locator('.mailing-page')).toContainText('Abgebrochen');
  }
  await page.goto('/#/mailings');
  await expect(page.locator('.mailing-list')).toContainText(subject);
});
