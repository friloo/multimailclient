# Browser-Tests

Prüfen die wichtigsten Abläufe in echten Browsern: Anmeldung, Posteingang, eigene Ordner, Senden mit Absätzen,
Einstellungen, Webcron. Jede Seite schlägt fehl, sobald darauf ein JavaScript-Fehler auftritt.

Auf GitHub laufen sie bei jedem Push automatisch (siehe `.github/workflows/tests.yml`) – in Chrome und Safari
(WebKit), jeweils als Desktop, Android-Handy und iPhone.

## Lokal ausführen

Voraussetzungen: PHP 8.1+, Node 20+, eine leere MySQL/MariaDB-Datenbank und ein IMAP-Postfach ohne TLS
(z. B. Dovecot mit `tests/e2e/ci/dovecot.conf`) sowie ein SMTP-Empfänger (`python3 tests/e2e/ci/smtpsink.py /tmp/out`).

```bash
npm ci
npx playwright install chromium webkit
E2E_DB_PASS=geheim npm run e2e
```

Die Tests legen eine eigene Installation an – eigene Tabellen (Präfix `e2e_`), eigene Konfiguration und eigenes
`storage/e2e-run/`. Die echte `config/config.php` wird nicht angefasst. Das Testpostfach wird vor jedem Lauf geleert.

| Variable | Standard | Bedeutung |
|---|---|---|
| `E2E_DB_HOST`, `E2E_DB_PORT` | `127.0.0.1`, `3306` | Datenbankserver |
| `E2E_DB_NAME`, `E2E_DB_USER`, `E2E_DB_PASS` | `mmc_e2e`, `mmc`, – | Datenbank für die Tests |
| `E2E_DB_PREFIX` | `e2e_` | Tabellenpräfix (wird vor jedem Lauf gelöscht) |
| `E2E_IMAP_HOST`, `E2E_IMAP_PORT` | `127.0.0.1`, `143` | IMAP ohne TLS |
| `E2E_SMTP_HOST`, `E2E_SMTP_PORT` | `127.0.0.1`, `2525` | SMTP ohne TLS |
| `E2E_MAIL_USER`, `E2E_MAIL_PASS` | `e2e@test.example`, `e2e-pass` | Testpostfach (wird geleert!) |
| `E2E_BROWSERS` | `chromium,webkit` | z. B. nur `chromium`, wenn WebKit fehlt |
| `E2E_PORT` | `8099` | Port des Test-Webservers |

## Newsletter-Sammlung

`tests/e2e/newsletters/*.html` sind typische Newsletter-Bauarten (volle Fensterhöhe, eigenes dunkles Design, feste Breite, lange Mails mit vielen Bildern, div-Layout). `seed.php` legt sie als gelesene Mails in den Ordner „E2E-Newsletter“, `newsletter.spec.mjs` öffnet jede auf allen Geräten hell und dunkel und prüft: bis zum letzten Absatz sichtbar, Rahmen nicht viel höher als der Inhalt, Höhe bleibt stehen, nichts ragt seitlich hinaus. Die Bildschirmfotos hängen im Testbericht.

Eine neue Bauart, die falsch angezeigt wurde, kommt als eigene Datei dazu: Inhalt gekürzt und ohne echte Adressen, mit einer Überschrift `class="nl-titel"` und dem letzten Absatz `class="nl-ende"`.

## Prüfregeln für JavaScript

```bash
npm run lint
```

Findet u. a. Variablen, die vor ihrer Definition benutzt werden, und lokale Namen, die einen Import verdecken –
so entstand „Cannot access 't' before initialization“ (1.6.5).
