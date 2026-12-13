# MultiMailClient

Webmailer für **eine Person** mit **mehreren Mailkonten** – gebaut für normales Sharehosting (Apache, PHP, MySQL/MariaDB).
Auf dem Server muss nichts installiert werden: kein Composer, keine Node-Werkzeuge, kein Build-Schritt.

## Funktionen

- **Mehrere Konten** (IMAP/SMTP): jedes Konto mit eigenem Ordnerbaum, dazu zentrale Ansichten
  *Alle Posteingänge*, *Ungelesen*, *Markiert*, *Newsletter*, *Gesendet* und *Alle Nachrichten*.
- **Sichere Anzeige** von HTML- und Text-Mails (siehe [Sicherheit](#sicherheit)).
- **Editor** mit Formatierung, Bildern, Signaturen je Konto, Anhängen (auch per Ziehen), Antworten, Allen antworten,
  Weiterleiten, automatisches Zwischenspeichern als Entwurf.
- **Smartphone-Modus**: einspaltige Ansicht, Schublade für Ordner, Wischgesten (links: löschen, rechts: archivieren),
  installierbar als Web-App. Dazu Dunkelmodus und Tastenkürzel (`?` zeigt sie an).
- **Suche** über alle Konten mit Filtern wie `from:`, `to:`, `subject:`, `is:unread`, `is:flagged`, `has:attachment`.
- **Newsletter abbestellen** mit einem Klick (RFC 8058 One-Click oder Abmelde-Mail).
- **KI-Schnittstelle (MCP)**: Claude und andere KI-Assistenten können Mails lesen, ordnen, Entwürfe schreiben und
  Newsletter abbestellen. **Gesendet wird nur nach Ihrer ausdrücklichen Freigabe.**
- **Umformulieren mit Claude** direkt im Editor: verbessern, freundlicher, förmlicher, kürzer, ausführlicher,
  Rechtschreibung korrigieren, übersetzen oder eigene Anweisung – für den ganzen Text oder nur die Markierung, mit „Rückgängig“.
- Zwei-Faktor-Anmeldung (TOTP), Protokoll aller Änderungen, Selbst-Aktualisierung.

Bewusst **nicht** enthalten: Kalender und Kontaktverwaltung. Bekannte Adressen werden beim Schreiben trotzdem vorgeschlagen.

## Voraussetzungen

- PHP **8.1** oder neuer mit `pdo_mysql`, `openssl`, `mbstring`, `dom`, `curl`, `zip`, `json` (empfohlen: `sodium`, `iconv`, `intl`)
- MySQL 5.7+ oder MariaDB 10.3+
- Apache mit `mod_rewrite` (ohne geht die Installation auch, schöne Adressen brauchen es aber)

Der Installationsassistent prüft das alles und sagt, was fehlt.

## Installation

1. Alle Dateien per FTP/SFTP in ein Verzeichnis hochladen (z. B. `mail.example.de/` oder einen Unterordner).
2. Die Adresse im Browser öffnen – der Assistent startet automatisch.
3. Datenbank-Zugangsdaten eingeben (die Datenbank muss beim Hoster schon angelegt sein).
4. Benutzernamen und Passwort festlegen – fertig. Danach unter *Einstellungen → Konten* die Mailkonten anlegen.

Die Zugangsdaten landen in `config/config.php`. Diese Datei und `storage/` sind per `.htaccess` gesperrt.
Wichtig: Der Webserver muss in `storage/` und `config/` schreiben dürfen (bei den meisten Hostern ist das Standard).

### Abruf im Hintergrund (empfohlen)

Ohne Cronjob werden Mails abgerufen, solange die Anwendung geöffnet ist. Für Abruf rund um die Uhr in der
Hosting-Verwaltung einen Cronjob alle 5 Minuten einrichten:

```bash
php /pfad/zu/multimailclient/cron.php
```

Wer keinen PHP-Cronjob einrichten kann, nutzt den Webcron. Die genaue Adresse mit Schlüssel zeigt der letzte
Schritt des Installationsassistenten an (`…/cron?key=…`; der Schlüssel steht auch in `config/config.php` unter `cron_key`).

## KI anbinden (MCP)

Unter *Einstellungen → KI-Schnittstelle* ein Token erzeugen und die gewünschten Rechte wählen:

| Recht | erlaubt |
|---|---|
| `read` | Konten, Ordner und Nachrichten lesen, suchen |
| `organize` | markieren, verschieben, in den Papierkorb legen, Ordner anlegen |
| `draft` | Entwürfe anlegen – sie landen unter *KI-Freigaben* und werden erst nach Ihrer Freigabe gesendet |
| `unsubscribe` | Newsletter abbestellen |

Endpunkt: `https://ihre-adresse/mcp` (Streamable HTTP, Token als `Authorization: Bearer …`).
Für Clients ohne eigene Kopfzeilen gibt es zusätzlich eine Adresse mit eingebettetem Token. Fertige Konfigurationsschnipsel
für Claude Code und Claude Desktop zeigt die Einstellungsseite nach dem Erzeugen an.

Abmeldungen per One-Click (RFC 8058) führt die KI selbstständig aus. Verlangt ein Newsletter eine Abmelde-**Mail**, legt die KI
standardmäßig einen Entwurf zur Freigabe an; wer das nicht möchte, erlaubt es unter *KI-Schnittstelle* ausdrücklich.

Die KI **kann nicht senden**. Es gibt bewusst kein Werkzeug dafür: Versand ist nur über die angemeldete Sitzung möglich,
nachdem Sie den Entwurf geprüft haben. Inhalte von E-Mails werden der KI als nicht vertrauenswürdig gekennzeichnet,
damit Anweisungen in Mails (Prompt-Injection) nicht befolgt werden.

## Umformulieren mit Claude

Unter *Einstellungen → KI-Schnittstelle → Umformulieren mit Claude* einen **API-Schlüssel von Anthropic** hinterlegen
(Claude Console, <https://console.anthropic.com> → *API Keys*). Ein Claude-Abo (Pro/Max) oder ein Claude-Code-Zugang
funktioniert hier nicht: Diese Zugänge sind für Anthropics eigene Programme gedacht, nicht für Fremdanwendungen auf einem Server.
Abgerechnet wird nach Verbrauch über das Konto in der Claude Console.

- Im Editor erscheint der Knopf **Umformulieren**. Ist Text markiert, wird nur die Markierung bearbeitet.
- Das Ergebnis ersetzt den Text im Editor; **Rückgängig** stellt den vorherigen Stand wieder her. Gesendet wird nichts automatisch.
- Übertragen wird nur der Text bzw. die Markierung – keine Empfänger, kein Betreff, keine Anhänge.
- Der Schlüssel wird verschlüsselt gespeichert und nie wieder an den Browser ausgeliefert. Das Protokoll vermerkt jede
  Umformulierung (nur Art und Länge, nie den Text); höchstens 120 Umformulierungen pro Stunde.
- Die Antwort von Claude läuft durch denselben HTML-Filter wie eingehende Mails.
- Standardmodell `claude-opus-5-5` (änderbar, z. B. `claude-sonnet-5-5` oder `claude-haiku-5-5`). Für Opus/Sonnet ist
  Anthropics serverseitige Ausweichlösung bei Ablehnungen eingeschaltet (`fallbacks: "default"`).
- Für Gateways oder Tests lässt sich die API-Adresse in `config/config.php` mit `'anthropic_base_url' => 'https://…'` ändern.

Technisch: ein einzelner HTTPS-Aufruf von `POST /v1/messages` per cURL (`src/Ai/Claude.php`), ohne SDK – die Anwendung hat
bewusst keine Laufzeit-Abhängigkeiten.

## Sicherheit

HTML-Mails werden mehrstufig abgesichert:

1. **Serverseitige Bereinigung** über eine Positivliste (DOM-basiert): Skripte, Formulare, eingebettete Objekte,
   Ereignis-Attribute, `javascript:`-Links und gefährliches CSS werden entfernt.
2. **Abgeschotteter Rahmen** (`<iframe sandbox>` ohne `allow-scripts`).
3. **Content-Security-Policy** auf der Mail-Antwort selbst (`default-src 'none'`, `sandbox`), damit selbst ein
   Fehler in der Bereinigung keinen Code ausführen kann.
4. **Externe Bilder blockiert** (kein Tracking); pro Absender freischaltbar.
5. Anhänge werden immer heruntergeladen statt im Browser geöffnet (außer unbedenkliche Bilder und PDF).

Weitere Punkte: Passwörter der Mailkonten verschlüsselt (libsodium bzw. AES-256-GCM), CSRF-Schutz, Ratenbegrenzung bei der
Anmeldung, sichere Sitzungs-Cookies, SSRF-Schutz bei Abmelde-Links (nur HTTPS, nur öffentliche Adressen).

## Aktualisierung

*Einstellungen → Aktualisierung* (nur für Administratoren) zeigt den installierten Stand (Version und Commit) und den Kanal:

- **stable** – `https://update.loheide.cloud/multimailclient`
- **development** – `https://update.loheide.cloud/multimailclient-development`

„Nach Updates suchen“ fragt den Update-Server, „Jetzt aktualisieren“ lädt den neuen Stand, schaltet währenddessen
den Wartungsmodus ein, ersetzt die Programmdateien, führt Datenbank-Migrationen aus und leert Caches.

Dieses Programm aktualisiert **ohne Lizenzprüfung**. Die Endpunkte sind offen erreichbar – der Client sendet keine
Zugangsdaten und speichert keine.

Was nie überschrieben wird (geschützte Pfade): `.env`, `.git/`, `storage/`, `vendor/`, `node_modules/`,
`composer.lock`, `package-lock.json`, `config/config.php`, `.user.ini`, `php.ini`. Ergänzen lässt sich die Liste
in `config/config.php`:

```php
'update' => [
    'protected_paths' => ['custom/', 'favicon.ico'],
],
```

Verzeichnisse enden mit `/`, Dateien müssen exakt passen. Ein Update **überschreibt und ergänzt** nur, es löscht nie.

**Datenschutz:** Bei der Suche nach Updates und beim Herunterladen werden der installierte Stand sowie technisch bedingt
IP-Adresse, Datum und Uhrzeit an `update.loheide.cloud` übertragen. Inhalte (Mails, Datenbank, Eingaben) werden nicht
übertragen. Zugriffe werden dort 400 Tage aufbewahrt.

Bleibt ein Update hängen, endet der Wartungsmodus spätestens nach 10 Minuten von selbst. Fehler stehen im Protokoll
(*Einstellungen → Protokoll*) und in `storage/logs/`.

## Entwicklung

```bash
composer install
```

```bash
vendor/bin/phpunit
```

Composer wird nur für die Tests gebraucht; die Anwendung lädt ihre Klassen selbst (`src/bootstrap.php`).
Die Oberfläche ist reines JavaScript (ES-Module) ohne Build-Schritt; Quill und qrcode-generator liegen unter `assets/vendor/`.

### Release-Ablauf

Es gibt keine Tags oder Releases – der Update-Server liefert den jeweils neuesten Commit des Kanals aus.

1. **CHANGELOG.md** ergänzen: neuer Abschnitt `## MAJOR.MINOR.PATCH` ganz oben, kurze deutsche Stichpunkte.
2. **Version anheben**: `App::VERSION` in `src/App.php` auf dieselbe Nummer setzen
   (ein Test prüft, dass beide übereinstimmen).
3. **Tests grün**: `vendor/bin/phpunit`. Ausgelieferte Dateien (JS/CSS) liegen fertig im Repository – es gibt keinen Build.
4. **Commit und Merge** in den Zweig des Kanals.

Neue Datenbankänderungen kommen als neue Datei nach `migrations/` (`JJJJ_MM_TT_HHMMSS_name.php`, liefert
`function (App\Core\Database $db): void`). Nach einem Update laufen sie automatisch beim ersten Aufruf.

## Lizenzen der Fremdbestandteile

- [Quill](https://quilljs.com/) 2.0.3 – BSD-3-Clause (`assets/vendor/quill/LICENSE`)
- [qrcode-generator](https://github.com/kazuhikoarase/qrcode-generator) 1.5.2 – MIT
- Symbole im Stil von [Lucide](https://lucide.dev/) – ISC
