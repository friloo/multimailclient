// Knöpfe in Push-Meldungen (1.8.0): der Service Worker ruft /push/action ohne Sitzung auf, nur mit dem Token aus der Meldung.
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { request as pwRequest } from '@playwright/test';
import { test, expect, api } from './helpers.mjs';

const dir = path.dirname(fileURLToPath(import.meta.url));
const token = (id) => execFileSync('php', [path.join(dir, 'push-token.php'), String(id)], { encoding: 'utf8' }).trim();

test('„Gelesen“ aus der Meldung wirkt ohne Anmeldung, fremde Tokens nicht', async ({ page, baseURL }) => {
  await page.goto('/');
  const list = await api(page, 'GET', '/api/messages?view=inbox&limit=50');
  const msg = list.items.find((m) => m.subject === 'Lieferung Dienstag');
  const other = list.items.find((m) => m.subject === 'Angebot Gartenbau');
  expect(msg).toBeTruthy();

  // Ohne Cookies, wie der Service Worker
  const anon = await pwRequest.newContext({ baseURL });
  const tok = token(msg.id);
  const send = (id, action, t) => anon.post('/push/action', { data: { id, action, token: t } });

  expect((await send(msg.id, 'read', 'falsch')).status()).toBe(403);
  // Token einer anderen Nachricht gilt hier nicht
  expect((await send(other.id, 'read', tok)).status()).toBe(403);
  expect((await send(msg.id, 'loeschen', tok)).status()).toBe(422);

  const res = await send(msg.id, 'read', tok);
  expect(res.status()).toBe(200);
  expect((await res.json()).ok).toBe(true);
  await anon.dispose();

  const after = await api(page, 'GET', '/api/messages?view=inbox&limit=50');
  expect(after.items.find((m) => m.id === msg.id).seen).toBe(true);
});
