<div align="center">

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/logo-dark.svg">
  <img src="docs/logo.svg" width="360" alt="multimail">
</picture>

# MultiMailClient

### Alle Postfächer, Kalender und Kontakte – auf Ihrem eigenen Webspace.

Ein Webmailer, der Ihnen gehört: mehrere Mailkonten in einer Oberfläche, Termine und Adressen auf dem iPhone,<br>
eine KI Ihrer Wahl als Helfer an Ihrer Seite – installiert in fünf Minuten, ohne Kommandozeile.

![Version 1.11](https://img.shields.io/badge/Version-1.11-2563eb)
![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-777bb4?logo=php&logoColor=white)
![MySQL / MariaDB](https://img.shields.io/badge/MySQL%20%2F%20MariaDB-%E2%9C%93-00758f?logo=mysql&logoColor=white)
![Apache](https://img.shields.io/badge/Apache-.htaccess-d22128?logo=apache&logoColor=white)
![CalDAV / CardDAV](https://img.shields.io/badge/CalDAV%20%2F%20CardDAV-iPhone%20%C2%B7%20Android%20%C2%B7%20Mac-0ea5e9)
![KI: Claude · ChatGPT · Mistral · Gemini · Ollama](https://img.shields.io/badge/KI-Claude%20%C2%B7%20ChatGPT%20%C2%B7%20Mistral%20%C2%B7%20Gemini%20%C2%B7%20Ollama-7c3aed)
![Laufzeit-Abhängigkeiten: keine](https://img.shields.io/badge/Laufzeit--Abh%C3%A4ngigkeiten-keine-16a34a)

**[Funktionen](#funktionen)** · **[iPhone](#kalender-und-kontakte-aufs-iphone)** · **[Bilder](#so-sieht-es-aus)** · **[Installation](#installation)** · **[Anleitung](#bedienung)** · **[KI](#ki-funktionen)** · **[Sicherheit](#sicherheit)** · **[Entwicklung](#entwicklung)**

<br>

<img src="docs/screenshots/posteingang.webp" alt="Gemeinsamer Posteingang mit zwei Konten, Nachrichtenliste und geöffneter Mail" width="100%">

</div>

> [!TIP]
> **Neu in 1.10:** ✨ **Die KI Ihrer Wahl** – neben Claude auch ChatGPT, Mistral, Gemini, OpenRouter oder ein eigenes
> Modell über Ollama. [So geht's ↓](#ki-anbieter-waehlen)<br>
> **Seit 1.9:** 👥 **Kontakte** und 📱 **Kalender und Kontakte auf dem iPhone** per CalDAV/CardDAV.
> [So geht's ↓](#kalender-und-kontakte-aufs-iphone)

## Warum MultiMailClient?

Dienstliche und private Adressen, das alte Postfach beim Hoster, die Vereinsadresse – und jedes hat seine eigene
Weboberfläche. MultiMailClient holt alle Konten in **eine** aufgeräumte Oberfläche, die Ihnen gehört: auf Ihrem
Webspace, mit Ihrer Datenbank, ohne Werbung und ohne fremde Cloud.

<table>
<tr>
<td width="33%" valign="top">

#### 📬 Alles an einem Ort
Jedes Konto mit eigenem Ordnerbaum, dazu gemeinsame Ansichten über alle Konten – *Alle Posteingänge*, *Ungelesen*,
*Wartet auf mich*.

</td>
<td width="33%" valign="top">

#### 📱 Auch auf dem Telefon
Als Web-App auf dem Home-Bildschirm, mit Push. Kalender und Kontakte erscheinen direkt in den Apps von iPhone und
Android.

</td>
<td width="33%" valign="top">

#### 🛡️ Sicher von Grund auf
HTML-Mails passieren vier Schutzschichten. Eine bösartige Mail kann keinen Code ausführen, Tracking-Pixel bleiben
draußen.

</td>
</tr>
<tr>
<td valign="top">

#### ✨ KI mit Freigabe
Claude, ChatGPT, Mistral, Gemini oder Ihr eigenes Modell fasst zusammen, schlägt Antworten vor und formuliert um.
Ein KI-Assistent sortiert über MCP – **gesendet wird nur, was Sie freigeben.**

</td>
<td valign="top">

#### 🏠 Ihr Server, Ihre Daten
Läuft auf gewöhnlichem Webhosting mit PHP und MySQL. Keine fremde Cloud, keine Lizenzprüfung, keine Telemetrie.

</td>
<td valign="top">

#### 🚀 In fünf Minuten startklar
Dateien hochladen, Assistent durchklicken, fertig. Updates kommen per Knopfdruck, Migrationen laufen von selbst.

</td>
</tr>
</table>

### So hängt alles zusammen

```mermaid
flowchart LR
    B["💻 Browser<br/>Computer · Tablet · Handy"] --> M
    P["📱 iPhone · Android · Mac<br/>Kalender und Kontakte"] -- "CalDAV / CardDAV" --> M
    K["🤖 KI-Assistent"] -- "MCP · nur mit Freigabe" --> M
    M["<b>MultiMailClient</b><br/>auf Ihrem Webspace"] -- "IMAP / SMTP" --> S[("📨 Ihre Postfächer<br/>GMX · Gmail · IONOS …")]
    M --> D[("🗄️ MySQL")]
    M -. "nur auf Knopfdruck" .-> C["✨ KI Ihrer Wahl<br/>Claude · ChatGPT · Mistral · Ollama …"]
```

## Funktionen

<table>
<tr>
<td width="50%" valign="top">

### 📥 Lesen & Ordnen
- Beliebig viele **IMAP/SMTP-Konten**, farblich unterscheidbar, in eigener Reihenfolge
- Gemeinsame Ansichten: *Alle Posteingänge*, *Ungelesen*, *Markiert*, *Wartet auf mich*, *Wartet auf andere*, *Zurückgestellt*, *Newsletter*, *Gesendet*
- ⏳ **Wartet auf mich** – Mails von Menschen, auf die Sie noch nicht geantwortet haben; was keine Antwort braucht, mit einem Klick heraus
- 📤 **Wartet auf andere** – Ihre eigenen Mails, auf die seit einem Tag keine Antwort kam
- 🔎 **Volltextsuche** über alle Konten, nach **Relevanz** sortierbar, mit Filtern wie `von:` `hat:anhang` `älter_als:6m` – Suchen **speichern**
- **Filterregeln** mit **Testlauf** – auch aus einer Mail per **„Immer so behandeln …“**
- **Schlagworte** mit Farben, direkt auf dem Mailserver
- **Zurückstellen**, **Verlauf** der ganzen Unterhaltung, **Mehrfachauswahl** über alle Treffer – Archivieren, Löschen und Verschieben mit **Rückgängig**
- Mails per **Ziehen** auf einen Ordner in der Seitenleiste verschieben
- ⌘ **Befehlspalette** (<kbd>Strg</kbd>+<kbd>K</kbd>) – Mails, Kontakte, Termine, Ordner und Befehle mit einer Suche
- 🧹 **Postfach aufräumen** – größte Absender und Nachrichten auf einen Blick
- 📂 **„Wohin damit?“** – Ordnervorschlag, verschoben wird erst auf Klick
- 🧠 **Lernender Spamfilter**, 🛡️ **Phishing-Warnung**, **Absender blockieren**
- 🔏 **S/MIME und PGP** erkennen, S/MIME-Signaturen prüfen, an Sie verschlüsselte S/MIME-Mails lesen
- 🧾 **Quelltext** einer Mail lesbar aufbereitet – mit SPF/DKIM/DMARC und dem Weg über die Server
- 📎 Vorschau für **PDF und Bilder**, **Anhänge-Übersicht**, **Drucken / PDF**, Export als `.eml`
- 🔔 **Web-Push** mit Knöpfen *Archivieren*, *Gelesen*, *Später* – auch bei geschlossenem Browser
- 🪟 Mails und Editor **in eigenem Fenster**

</td>
<td width="50%" valign="top">

### ✍️ Schreiben
- **Komfortabler Editor** mit Formatierung, Listen, Zitaten, Links und Bildern
- ⚡ **Schnellantwort** direkt unter der Mail – mit Signatur, Zitat und *Senden rückgängig*
- **Mehrere Signaturen je Konto** – per Baukasten, visuell oder als HTML, mit eingebettetem **Logo**
- **Aliase** – weitere Absenderadressen je Konto
- Anhänge per **Drag & Drop** – große Dateien als **Download-Link mit Ablaufdatum**
- **Senden rückgängig**, **später senden**, **erinnern, falls keine Antwort kommt**, **Nachfassen** mit einem Klick
- 📨 **Serienmails** mit Platzhaltern wie `{Vorname}` – an Kontakte oder eine CSV-Liste, einzeln und gedrosselt versendet
- **Textbausteine** mit Kürzel (`#termin` + Tab) und **Vorlagen**
- Adressvorschläge aus Kontakten und allem, was Sie schreiben
- Rückfrage bei **vergessenem Anhang**
- 📅 **Freie Zeiten vorschlagen** – direkt aus dem Kalender in die Mail
- 📴 **Offline schreiben** – der *Ausgang* sendet, sobald wieder Netz da ist
- ✨ **Umformulieren mit KI** – freundlicher, kürzer, förmlicher, übersetzt
- 🔏 **S/MIME signieren und verschlüsseln** – Zertifikate der Empfänger werden aus signierten Mails übernommen
- 🔑 **PGP verschlüsseln** (PGP/MIME) – Schlüssel der Empfänger von Hand oder aus dem Web Key Directory

</td>
</tr>
<tr>
<td valign="top">

### 📅 Kalender & 👥 Kontakte
- **Kalender** mit Monat, Woche, Tag und Liste – Termine aus allen Postfächern
- **Einladungen** annehmen, ablehnen oder selbst verschicken (Outlook, Google, Apple, Teams …)
- **Serientermine** und einzelne Ausnahmen, **Ziehen** zum Verschieben, **Erinnerungen** per Push und Mail
- **Abonnierte Kalender** (.ics) – Feiertage, Schulferien, Vereinskalender
- 🗓️ **Terminbuchungsseite** – andere wählen per Link einen freien Termin, Sie bestätigen mit einem Klick
- 👥 **Kontakte** mit Telefon, Anschrift, Firma, Geburtstag, Notizen; vCard-Import und -Export
- 📱 **Abgleich mit iPhone, iPad, Mac, Android und Thunderbird** – in beide Richtungen, per CalDAV/CardDAV

</td>
<td valign="top">

### 🤖 KI-Schnittstelle
- ✨ **Zusammenfassen**, **Antwortvorschläge**, **Übersetzen**, **Termin aus Mail** und **Tagesüberblick**
- 🔀 **Anbieter frei wählbar:** Claude, ChatGPT, Mistral, Gemini, OpenRouter, Ollama oder jede OpenAI-kompatible Adresse
- **MCP-Server** für Claude Desktop, Claude Code & Co.
- Fein abgestufte Rechte je Zugangstoken
- KI-Entwürfe warten unter **KI-Freigaben** auf Sie – **die KI kann nicht senden**
- **Newsletter automatisch abbestellen** lassen
- Mail-Inhalte werden der KI als *nicht vertrauenswürdig* markiert

</td>
</tr>
<tr>
<td valign="top">

### 🔐 Sicherheit & Datenschutz
- Anmeldung mit **Passkey** oder Passwort mit **Zwei-Faktor-Code** (TOTP)
- Vier Schutzschichten für HTML-Mails, externe Bilder blockiert
- Zugangsdaten **verschlüsselt** gespeichert – ebenso Betreff, Namen und Vorschau jeder Mail, Mail-Zwischenspeicher,
  Anhänge, Entwürfe, Kontakte und Termine; die Suche arbeitet mit einem **verschlüsselten Index**
- 🔑 **Schlüsselsicherung** mit eigenem Passwort – nach einem Umzug einfach wieder einspielen
- Telefone nur mit widerrufbaren **Gerätepasswörtern**
- **Angemeldete Geräte** im Blick – einzeln oder alle anderen abmelden
- **Protokoll** aller Änderungen – auch der Zugriffe der KI

</td>
<td valign="top">

### ⚙️ Betrieb
- **Installationsassistent** – ohne SSH, ohne Composer
- Konten **automatisch einrichten** – auch bei eigener Domain findet das Programm die Serverdaten selbst
- **Selbst-Aktualisierung** mit den Kanälen *stable* und *development*
- Abruf im Hintergrund per **Cronjob** oder **Webcron**
- ☀️ **Morgen-Mail**, **automatische Antworten**, **Abwesenheitsnotiz** (Sieve)
- **Sicherung** der Einrichtung, **Postfach-Umzug** im Hintergrund
- 🩺 **Systemzustand** auf einen Blick – Abruf, Konten, Server, Datenbank, Fehler
- 🌍 **Deutsch** oder **Englisch**, mit Tastatur und Screenreader bedienbar
- Auch mit **100 000 Mails** im Postfach flott

</td>
</tr>
</table>

## Kalender und Kontakte aufs iPhone

MultiMailClient ist zugleich **CalDAV- und CardDAV-Server**. Ihre Termine und Kontakte erscheinen in den
Kalender- und Kontakte-Apps von iPhone, iPad und Mac, unter Android (mit DAVx⁵) oder in Thunderbird. Was Sie dort
anlegen, ändern oder löschen, kommt zurück.

<table>
<tr>
<td width="50%"><img src="docs/screenshots/kontakte.webp" alt="Kontakte mit Liste und geöffneter Visitenkarte"><br><sub><b>Kontakte</b> – mehrere Adressen und Nummern, Anschrift, Firma, Geburtstag, Notizen. Ein Klick auf die Adresse öffnet eine neue Mail.</sub></td>
<td width="50%"><img src="docs/screenshots/kalender.webp" alt="Wochenansicht des Kalenders mit Terminen aus zwei Konten"><br><sub><b>Kalender</b> – je Konto eine Farbe, ganztägige Termine oben, die aktuelle Uhrzeit als rote Linie.</sub></td>
</tr>
</table>

<table>
<tr>
<td width="56%" valign="top">

**In drei Schritten aufs iPhone**

1. Im Browser *Einstellungen → Geräte & Abgleich* öffnen und **Gerätepasswort erstellen** – zur Bestätigung mit
   Ihrem Anmeldepasswort. Das Gerätepasswort wird nur einmal angezeigt.
2. Dieselbe Seite auf dem iPhone in Safari öffnen und **Profil laden** tippen.
3. *Einstellungen → Profil geladen → Installieren* und das Gerätepasswort eingeben. Fertig – Kalender und Kontakte
   gleichen sich ab.

Lieber von Hand? Server-Adresse und Benutzername stehen auf derselben Seite, zum Kopieren.
Android, Mac und Thunderbird: siehe [Anleitung](#kalender-und-kontakte-auf-dem-telefon-caldavcarddav).

> [!NOTE]
> Das Telefon bekommt nie Ihr Anmeldepasswort. Jedes Gerät erhält ein eigenes Passwort, das sich einzeln widerrufen
> lässt – etwa wenn ein Handy verloren geht.

</td>
<td width="44%" valign="top"><img src="docs/screenshots/abgleich.webp" alt="Einstellungen Geräte und Abgleich mit Server-Adresse, Benutzername und drei Geräten"><br><sub><b>Geräte &amp; Abgleich</b> – Server-Adresse, Benutzername und alle verbundenen Geräte.</sub></td>
</tr>
</table>

<p align="center">
<img src="docs/screenshots/handy-kalender.webp" width="30%" alt="Smartphone: Kalender als Monat mit Punkten und den Terminen des Tages">&nbsp;
<img src="docs/screenshots/handy-kontakt.webp" width="30%" alt="Smartphone: geöffneter Kontakt">&nbsp;
<img src="docs/screenshots/handy-abgleich.webp" width="30%" alt="Smartphone: Anleitung für iPhone und iPad mit Knopf Profil laden">
<br><sub><b>Unterwegs</b> – Kalender und Kontakte auch im Browser des Handys; das Einrichtungsprofil lädt mit einem Tipp.</sub>
</p>

## So sieht es aus

<table>
<tr>
<td width="50%"><img src="docs/screenshots/umformulieren.webp" alt="Antwort im Editor, mit KI umformuliert, mit Knopf Rückgängig"><br><sub><b>Umformulieren mit KI</b> – aus Stichworten wird eine freundliche Antwort. Ein Klick macht es rückgängig.</sub></td>
<td width="50%"><img src="docs/screenshots/ki-freigabe.webp" alt="Von der KI vorbereiteter Entwurf mit Knöpfen Freigeben und Ablehnen"><br><sub><b>KI-Freigaben</b> – die KI bereitet vor, Sie entscheiden: freigeben, ändern oder ablehnen.</sub></td>
</tr>
<tr>
<td><img src="docs/screenshots/ki-lesehilfe.webp" alt="Geöffnete Mail mit Zusammenfassung und drei Antwortvorschlägen der KI"><br><sub><b>Zusammenfassen &amp; Antwortvorschläge</b> – das Wichtigste auf einen Blick, drei Antworten zur Auswahl.</sub></td>
<td><img src="docs/screenshots/regeln.webp" alt="Einstellungsseite mit drei Filterregeln"><br><sub><b>Filterregeln</b> – Rechnungen, Newsletter &amp; Co. sortieren sich selbst ein.</sub></td>
</tr>
<tr>
<td><img src="docs/screenshots/dunkel.webp" alt="Dunkles Farbschema mit geöffneter HTML-Rechnung"><br><sub><b>Dunkelmodus</b> – auch HTML-Mails bleiben gut lesbar.</sub></td>
<td><img src="docs/screenshots/newsletter.webp" alt="Newsletter mit Hinweis, Abmelde-Knopf und blockierten externen Bildern"><br><sub><b>Newsletter</b> – erkannt, mit Abmelde-Knopf. Externe Bilder (Tracking) sind blockiert.</sub></td>
</tr>
<tr>
<td><img src="docs/screenshots/kompakt.webp" alt="Kompakte Ansicht mit vielen Nachrichten auf einen Blick"><br><sub><b>Kompakte Ansicht</b> – rund 70 % mehr Nachrichten auf einen Blick. Umschalten mit <kbd>d</kbd>.</sub></td>
<td><img src="docs/screenshots/aktualisierung.webp" alt="Einstellungsseite Aktualisierung mit Kanalwahl und Datenschutzhinweis"><br><sub><b>Aktualisierung</b> – Kanal wählen, nach Updates suchen, installieren.</sub></td>
</tr>
<tr>
<td><img src="docs/screenshots/ordnervorschlag.webp" alt="Geöffnete Mail mit der Karte Wohin damit? und dem Vorschlag, sie nach Kunden zu verschieben"><br><sub><b>Wohin damit?</b> – Ordnervorschlag aus den bisherigen Ablagen oder von der KI. Verschoben wird erst nach Ihrem Klick.</sub></td>
<td><img src="docs/screenshots/englisch.webp" alt="Die Oberfläche auf Englisch"><br><sub><b>English, please</b> – die Oberfläche gibt es auch auf Englisch (Einstellungen → Allgemein).</sub></td>
</tr>
<tr>
<td><img src="docs/screenshots/suche.webp" alt="Suche mit geöffneter Übersicht der Suchfilter"><br><sub><b>Volltextsuche</b> – im ganzen Text, mit Filtern für Datum, Größe, Absender und mehr.</sub></td>
<td><img src="docs/screenshots/aufraeumen.webp" alt="Seite Aufräumen mit älteren Nachrichten und den größten Absendern"><br><sub><b>Aufräumen</b> – wer belegt am meisten Platz? Archivieren oder löschen mit einem Klick.</sub></td>
</tr>
<tr>
<td><img src="docs/screenshots/eigenes-fenster.webp" alt="Eine Mail in einem eigenen Browserfenster ohne Seitenleiste und Liste"><br><sub><b>Eigenes Fenster</b> – Doppelklick öffnet eine Mail für sich, der Editor lässt sich ebenso herauslösen.</sub></td>
<td></td>
</tr>
</table>

<p align="center">
<img src="docs/screenshots/handy-liste.webp" width="30%" alt="Smartphone: Nachrichtenliste">&nbsp;
<img src="docs/screenshots/handy-nachricht.webp" width="30%" alt="Smartphone: geöffnete Nachricht">&nbsp;
<img src="docs/screenshots/handy-menue.webp" width="30%" alt="Smartphone: Menü mit Konten und Ordnern">
<br><sub><b>Smartphone-Modus</b> – eine Spalte, Wischgesten (nach links löschen, nach rechts markieren), zum Aktualisieren nach unten ziehen, Menü als Schublade.</sub>
</p>

<sub>Alle Namen, Adressen und Inhalte in den Bildern sind frei erfunden.</sub>

## Installation

### Voraussetzungen

| | Mindestens | Hinweis |
|---|---|---|
| **PHP** | 8.1 | Erweiterungen `pdo_mysql`, `openssl`, `mbstring`, `dom`, `json` – empfohlen zusätzlich `curl`, `zip`, `sodium`, `iconv` |
| **Datenbank** | MySQL 5.7 / MariaDB 10.3 | eine leere Datenbank beim Hoster anlegen |
| **Webserver** | Apache mit `mod_rewrite` | bei praktisch jedem Webhosting vorhanden |

Der Assistent prüft alles und sagt genau, was fehlt.

### In vier Schritten

1. **Hochladen** – alle Dateien per FTP/SFTP in ein Verzeichnis kopieren, z. B. `mail.example.de/`.
   Wichtig: auch die versteckten `.htaccess`-Dateien mitnehmen.
2. **Aufrufen** – die Adresse im Browser öffnen. Der Installationsassistent startet von selbst.
3. **Datenbank eintragen** – Server, Name, Benutzer und Passwort der Datenbank.
4. **Zugang festlegen** – Benutzername und Passwort wählen. Fertig!

Danach unter *Einstellungen → Konten* die Mailkonten hinzufügen. Für **GMX, WEB.DE, T-Online, Gmail, iCloud,
Posteo, mailbox.org, IONOS, Strato, freenet und Yahoo** sind die Serverdaten schon hinterlegt – Adresse und Passwort
genügen. Bei **eigener Domain** sucht MultiMailClient die Serverdaten nach Eingabe der Adresse selbst: in der
Autoconfig-Datei des Anbieters, im Thunderbird-Verzeichnis, in den DNS-Einträgen und zuletzt per Verbindungsprobe
(es zählen nur Server mit gültigem Zertifikat). Übermittelt wird dabei nur die Domain. „Verbindung testen“ zeigt
sofort, ob alles stimmt.

> [!TIP]
> Die Zugangsdaten stehen danach in `config/config.php`. Diese Datei und `storage/` sind vor Zugriffen aus dem Web
> gesperrt. Der Webserver braucht Schreibrechte für `config/` und `storage/` – bei den meisten Hostern ist das Standard.

### Abruf im Hintergrund (empfohlen)

Ohne Cronjob holt MultiMailClient neue Mails, solange die Seite geöffnet ist. Für Abruf rund um die Uhr in der
Hosting-Verwaltung einen Cronjob alle 5 Minuten einrichten. Er sendet außerdem **geplante Nachrichten** („Später
senden“), verschickt **automatische Antworten** und legt **zurückgestellte** Mails wieder vor, auch wenn kein
Browser geöffnet ist:

```bash
php /pfad/zu/multimailclient/cron.php
```

Kein PHP-Cronjob möglich? Dann den **Webcron** nutzen: Die Hosting-Verwaltung ruft alle 5 Minuten eine Adresse
(`…/cron/<schlüssel>`; die ältere Form `…/cron?key=…` geht weiterhin) auf – bei vielen Hostern ist das die einzige Art von Cronjob. Adresse und PHP-Befehl zeigt
*Einstellungen → Allgemein → Benachrichtigungen → Abruf im Hintergrund* (für Admins) zum Kopieren, zusammen mit dem
Zeitpunkt des letzten Laufs; ebenso der letzte Schritt des Assistenten. Der Schlüssel steht auch in
`config/config.php` unter `cron_key`.

### Wenn etwas hakt

<details>
<summary><b>„500 Internal Server Error“ direkt nach dem Hochladen</b></summary>

Meist verbietet der Hoster eine Anweisung in der `.htaccess`. Die mitgelieferten `.htaccess`-Dateien nutzen deshalb nur
`mod_rewrite` und `mod_headers` und sind mit den üblichen Einstellungen getestet (`AllowOverride All` bis hinunter zu
`AllowOverride FileInfo`). Bleibt der Fehler:

- Prüfen, ob die `.htaccess`-Dateien vollständig hochgeladen wurden (auch in `config/`, `src/`, `storage/` …).
- Im Fehlerprotokoll des Hosters nachsehen – dort steht die genaue Ursache.
- PHP-Version in der Hosting-Verwaltung auf **8.1 oder neuer** stellen. Fehlen Erweiterungen, nennt die Seite sie.
</details>

<details>
<summary><b>Mails kommen nur, wenn die Seite offen ist</b></summary>

Dann fehlt der Cronjob – siehe [Abruf im Hintergrund](#abruf-im-hintergrund-empfohlen). Wann er zuletzt lief, steht
unter *Einstellungen → Allgemein*.
</details>

<details>
<summary><b>Anmeldung am Mailserver schlägt fehl</b></summary>

Viele Anbieter verlangen für Fremdprogramme ein **App-Passwort** (z. B. Gmail, iCloud, Yahoo) oder dass IMAP in den
Postfach-Einstellungen erst eingeschaltet wird (z. B. GMX, WEB.DE).
</details>

## Bedienung

Die Anleitung ist nach Themen geordnet – ein Klick klappt einen Abschnitt auf.

### ⌨️ Tastenkürzel

| Taste | Aktion | | Taste | Aktion |
|:---:|---|---|:---:|---|
| <kbd>c</kbd> | Neue E-Mail | | <kbd>e</kbd> | Archivieren |
| <kbd>/</kbd> | Suchen | | <kbd>#</kbd> / <kbd>Entf</kbd> | Löschen |
| <kbd>j</kbd> / <kbd>k</kbd> | Nächste / vorherige Nachricht | | <kbd>s</kbd> | Markieren |
| <kbd>r</kbd> | Antworten | | <kbd>u</kbd> | Als ungelesen markieren |
| <kbd>a</kbd> | Allen antworten | | <kbd>d</kbd> | Kompakte Ansicht umschalten |
| <kbd>f</kbd> | Weiterleiten | | <kbd>Esc</kbd> | Nachricht schließen |
| <kbd>b</kbd> | Zurückstellen | | <kbd>p</kbd> | Drucken / als PDF speichern |
| <kbd>t</kbd> | Schlagwort vergeben | | <kbd>g</kbd> <kbd>k</kbd> / <kbd>g</kbd> <kbd>i</kbd> | Kalender / Posteingang |
| <kbd>Strg</kbd>+<kbd>Enter</kbd> | Senden (im Editor) | | <kbd>?</kbd> | Alle Tastenkürzel anzeigen |
| `#kürzel` + <kbd>Tab</kbd> | Textbaustein einfügen (im Editor) | | <kbd>Umschalt</kbd>+Klick | Mehrere auswählen |
| <kbd>x</kbd> | Keine Antwort nötig (aus „Wartet auf mich“ nehmen) | | <kbd>Strg</kbd>+<kbd>K</kbd> | Befehlspalette: springen, suchen, Befehle |

### 📥 Lesen & Ordnen

<details>
<summary><b>🎨 Darstellung</b></summary>

Unter *Einstellungen → Allgemein*:

- **Sprache / Language** – Deutsch (Standard) oder Englisch. Datums- und Zahlenformate folgen der Sprache.
  Inhalte, die Sie selbst angelegt haben (Ordner, Regeln, Signaturen), und die Texte der KI bleiben, wie sie sind;
  einzelne Meldungen des Servers erscheinen noch auf Deutsch.
- **Erscheinungsbild** – *Modern* (Standard: Spalten als schwebende Karten mit runden Ecken) oder *Klassisch* (die bisherige, flächige Ansicht).
- **Farbschema** – hell, dunkel oder wie das Betriebssystem.
- **Darstellungsdichte** – *Normal* mit Vorschauzeile oder *Kompakt* mit kleineren Abständen, schmalerer Seitenleiste
  und mehr Nachrichten pro Bildschirm. Schneller geht's mit dem Knopf oben in der Nachrichtenliste oder der Taste
  <kbd>d</kbd>. Auf dem Smartphone bleiben die Tippflächen trotzdem groß genug.
- **Externe Bilder** – standardmäßig blockiert (Schutz vor Tracking-Pixeln), pro Mail oder pro Absender freischaltbar.
  Blockierte Bilder erscheinen als ruhige graue Fläche statt als „kaputtes Bild“.
- **Logos der Absender** – statt der Initialen zeigt die Liste das Website-Symbol der Absender-Domain
  (bei `rechnung@druckerei.de` also das Symbol von `druckerei.de`). Ihr Server holt es einmal ab und merkt es sich
  30 Tage; Ihr Browser fragt nie bei fremden Seiten an. Adressen von Gmail, GMX, Outlook & Co. bekommen bewusst kein
  Logo – das wäre ja nicht die Person. Abschaltbar mit *Logos der Absender anzeigen*.

</details>

<details>
<summary><b>🔎 Suche</b></summary>

Das Suchfeld durchsucht Betreff, Absender und Empfänger und – sobald im Hintergrund indexiert – den **ganzen Text**
der Nachrichten (MySQL-Volltextindex; Zitate früherer Mails zählen nicht mit). Bei einer Suche lässt sich nach
**Relevanz** statt nach Datum sortieren. Das Trichter-Symbol zeigt alle Filter, ein Klick fügt sie ein:

| Filter | Bedeutung |
|---|---|
| `von:anna`, `an:team@`, `betreff:rechnung`, `absender:info@firma.de` | Absender, Empfänger, Betreff, genaue Absenderadresse |
| `ist:ungelesen`, `ist:markiert`, `ist:newsletter`, `hat:anhang`, `tag:wichtig` | Zustand, Anhang, Schlagwort |
| `älter_als:6m`, `neuer_als:2w` | Alter in Tagen (`d`/`t`), Wochen (`w`), Monaten (`m`) oder Jahren (`y`/`j`) |
| `vor:01.01.2026`, `nach:2026-12-01` | vor bzw. ab einem Datum |
| `größer:5m`, `kleiner:100k` | Größe der Mail |
| `"genauer Satz"` | Wörter in Anführungszeichen gehören zusammen |

Die englischen Formen (`from:`, `is:unread`, `older_than:`, `larger:` …) gehen ebenso. Den Volltext schalten Sie unter
*Einstellungen → Allgemein → Suche* ab (der Index wird dann gelöscht) oder bauen ihn dort neu auf.

</details>

<details>
<summary><b>⏳ „Wartet auf mich“</b></summary>

Die Ansicht in der Seitenleiste zeigt Mails aus den letzten 30 Tagen, auf die noch eine Antwort von Ihnen aussteht –
die älteste zuerst. Mitgezählt werden nur Mails von Menschen: keine Newsletter, Verteiler, automatischen Mails,
„noreply“-Absender oder eigenen Adressen. Sobald Sie antworten (hier oder in einem anderen Programm) oder im Verlauf
eine neuere Nachricht liegt, verschwindet die Mail aus der Liste. Die Zahl daneben zeigt, wie viele es sind.

Braucht eine Mail keine Antwort, nehmen Sie sie mit **Keine Antwort nötig** heraus: Haken-Symbol im Lesebereich,
Taste <kbd>x</kbd>, Massenaktion für mehrere markierte Mails oder *Weitere Aktionen* (⋯). Die Mail bleibt, wo sie ist –
im Posteingang, ungelesen oder markiert, wie vorher. **Rückgängig** im Hinweis oder *Wieder unter „Wartet auf mich“
zeigen* im Menü holt sie zurück. Schreibt der Absender im selben Verlauf erneut, steht die neue Nachricht wieder in
der Liste.

**Wartet auf andere** ist das Gegenstück: Ihre eigenen Mails aus den letzten 30 Tagen, auf die seit mindestens einem
Tag niemand geantwortet hat – die älteste zuerst. Dazu zählen neue Unterhaltungen, Antworten, in denen Sie eine Frage
gestellt haben, und Mails mit *Erinnern, falls keine Antwort kommt*. Sobald im Verlauf eine neuere Nachricht liegt,
verschwindet die Mail. **Keine Antwort erwartet** (Taste <kbd>x</kbd>) nimmt sie von Hand heraus.

</details>

<details>
<summary><b>🕑 Zurückstellen und Verlauf</b></summary>

- **Zurückstellen** (Uhr-Symbol oder <kbd>b</kbd>) – die Mail verschwindet aus dem Posteingang und taucht zum
  gewählten Zeitpunkt wieder oben auf. Mit *Zeitpunkt wählen …* auch „nur falls bis dahin keine Antwort kam“.
  Alles Zurückgestellte steht unter *Zurückgestellt*.
- **Verlauf** – gehört eine Mail zu einer Unterhaltung, zeigt der Lesebereich *Verlauf (n)* mit allen Nachrichten,
  auch den eigenen Antworten aus *Gesendet* und aus anderen Konten.
- **Ziehen auf einen Ordner** – am Computer eine Mail (oder alle markierten) aus der Liste auf einen Ordner desselben
  Kontos in der Seitenleiste ziehen. Über einem eingeklappten Konto kurz warten, dann klappt es auf. *Rückgängig* wie
  beim Verschieben über das Menü.

</details>

<details>
<summary><b>🏷️ Schlagworte, gespeicherte Suchen, Anhänge</b></summary>

- **Schlagworte** (Taste <kbd>t</kbd> oder Knopf im Lesebereich) legen Sie unter *Einstellungen → Schlagworte & Suchen*
  mit Farbe an. Sie werden als IMAP-Schlüsselwort auf dem Server gespeichert. In der Seitenleiste zeigt ein Klick alle
  Mails mit dem Schlagwort; in der Suche geht `tag:rechnung`.
- Eine Suche lässt sich über das Lesezeichen im Suchfeld **speichern** und erscheint mit Anzahl ungelesener Treffer
  in der Seitenleiste.
- **Anhänge** in der Seitenleiste listet alle Dateien aus allen Postfächern, mit Suche nach Dateiname, Betreff oder
  Absender und Filtern für PDF, Bilder, Office-Dateien und Archive. Ältere Mails werden im Hintergrund nachgetragen.

</details>

<details>
<summary><b>🧹 Postfach aufräumen</b></summary>

*Aufräumen* in der Seitenleiste zeigt, was Platz belegt: Nachrichten älter als ein, zwei oder fünf Jahre, die
**größten Absender** (nach Größe oder Anzahl) und die **größten Nachrichten**. Alte Mails lassen sich gesammelt
archivieren oder in den Papierkorb legen – auf Wunsch nur gelesene und ohne markierte; *Anzeigen* öffnet alle Mails
eines Absenders als Suche. Verschoben wird auf dem Mailserver.

</details>

<details>
<summary><b>📂 Wohin damit? – Ordnervorschlag</b></summary>

Der Knopf **Ablegen** im Lesebereich schlägt einen Ordner vor: zuerst aus Ihren bisherigen Ablagen (gleicher Verlauf,
gleicher Absender, gleiche Domain), mit eingerichteter KI auch von der KI – auf Wunsch mit einem neuen Ordner. Die KI
bekommt dafür die Ordnernamen, die Liste bisheriger Ablagen und die geöffnete Mail. Verschoben wird erst nach Ihrem Klick.

</details>

<details>
<summary><b>🧠 Lernender Spamfilter</b></summary>

*Als Spam verschieben* und *Kein Spam* im Mail-Menü bringen dem Filter bei, was Sie wollen (*Einstellungen → Sicherheit → Lernender
Spamfilter*). Neue Post landet danach im Spam-Ordner, wenn der Absender schon Spam geschickt hat oder die Nachricht
gelerntem Spam sehr ähnlich ist; Absender, denen Sie geschrieben oder die Sie als *Kein Spam* markiert haben, nie.
Gelernt wird nur auf Ihrem Server. *Gelerntes vergessen …* setzt den Filter zurück.

</details>

<details>
<summary><b>🛡️ Schutz vor Phishing</b></summary>

Über verdächtigen Mails steht ein Warnhinweis – etwa wenn der eigene Mailserver den Absender nicht bestätigen konnte
(DMARC/SPF), der Anzeigename eine andere Adresse vortäuscht, die Domain einer bekannten zum Verwechseln ähnelt oder
Links woanders hinführen, als ihr Text zeigt. Mit **Absender blockieren** landen künftige Mails dieser Adresse oder
Domain direkt im Spam-Ordner; die Regel steht unter *Filterregeln* und lässt sich dort wieder löschen.

</details>

<details>
<summary><b>🔏 Signierte und verschlüsselte Mails</b></summary>

Mit S/MIME oder PGP signierte bzw. verschlüsselte Mails tragen in der Liste ein Schild- oder Schloss-Symbol und im
Lesebereich einen Hinweis. S/MIME-Signaturen werden geprüft: gültig, Aussteller unbekannt, abgelaufen oder verändert –
und ob die Signatur zum Absender passt. PGP wird nur erkannt.

**Selbst signieren und verschlüsseln (S/MIME):** Unter *Einstellungen → Sicherheit* laden Sie je Konto Ihr Zertifikat
als `.p12`/`.pfx`-Datei mit Passwort hoch. Danach werden neue Mails dieses Kontos automatisch signiert (abschaltbar);
im Editor schalten Schild und Schloss **Signieren** und **Verschlüsseln** je Mail um.

- Zum Verschlüsseln braucht es das Zertifikat jedes Empfängers. Aus einer signierten Mail wird es **automatisch
  übernommen**, wenn eine bekannte Zertifizierungsstelle es für genau die Absenderadresse ausgestellt hat. Selbst
  ausgestellte Zertifikate – und alles, was ein von Ihnen bestätigtes ersetzen würde – erscheinen als **Vorschlag mit
  Fingerabdruck**; erst nach „Übernehmen“ wird damit verschlüsselt. So kann eine Mail mit gefälschtem Absender kein
  Zertifikat unterschieben. Sie können Zertifikate auch als `.cer`/`.crt`/`.pem` hinzufügen. Fehlt eines, sagt der
  Editor, für wen, und es geht nichts unverschlüsselt hinaus.
- Verschlüsselt wird immer auch an Ihr eigenes Zertifikat. So bleibt die Kopie in *Gesendet* lesbar, und an Sie
  verschlüsselte Mails werden im Lesebereich entschlüsselt angezeigt. Auf dem Mailserver liegt nur der verschlüsselte Inhalt.
- Entschlüsselte Inhalte kommen nicht in den Suchindex und gehen nicht an die KI (weder Knöpfe noch MCP).
- Der private Schlüssel wird ohne das Datei-Passwort, aber mit dem Schlüssel der Installation verschlüsselt gespeichert –
  wie die Zugangsdaten der Konten. Wer Server und Konfiguration in der Hand hat, könnte damit signieren: Laden Sie das
  Zertifikat nur hoch, wenn Sie Ihrem Webspace vertrauen.

**Mit PGP verschlüsseln:** Unter *Einstellungen → Sicherheit → PGP* fügen Sie die öffentlichen Schlüssel Ihrer Kontakte
ein (als Text oder `.asc`-Datei) oder lassen sie im **Web Key Directory** der Domain suchen – das bieten etwa Proton,
Posteo und mailbox.org. Im Editor schaltet dann der Schlüssel-Knopf die Verschlüsselung ein; die Mail geht als
PGP/MIME hinaus, lesbar mit Thunderbird, Proton, Mailvelope oder GnuPG. Fehlt ein Schlüssel, sagt der Editor, für wen,
und bietet die Suche an.

- Unterstützt werden RSA- und Curve25519-Schlüssel (v4) – also das, was GnuPG, Thunderbird und Proton erzeugen.
  Gerechnet wird in PHP selbst, GnuPG muss auf dem Webspace nicht installiert sein.
- Schlüssel aus eingehenden Mails werden bewusst **nicht** automatisch übernommen: Ein gefälschter Absender könnte
  sonst seinen eigenen Schlüssel unterschieben. Vergleichen Sie den angezeigten Fingerabdruck einmal mit der Person.
- Liegt auch Ihr eigener öffentlicher Schlüssel dort, wird die Kopie in *Gesendet* zusätzlich an Sie verschlüsselt –
  lesbar in Ihrem PGP-Programm, hier nicht.
- Private PGP-Schlüssel gehören nicht auf den Server. Signieren und Entschlüsseln mit PGP gibt es deshalb nicht;
  dafür bleibt S/MIME.

</details>

<details>
<summary><b>🪟 In eigenem Fenster</b></summary>

Ein **Doppelklick** auf eine Mail in der Liste (oder der Knopf mit dem Pfeil-Symbol oben) öffnet sie in einem eigenen
Browserfenster – praktisch, um eine Mail neben einer anderen offen zu halten. Antworten, Archivieren und Löschen gehen
dort genauso; was Sie im Fenster erledigen, sieht das Hauptfenster sofort. Auch der Editor lässt sich über
*In eigenem Fenster öffnen* herauslösen; der Entwurf wird vorher gespeichert. <kbd>Esc</kbd> schließt das Fenster.

</details>

<details>
<summary><b>📴 Offline und Ausgang</b></summary>

Unter *Einstellungen → Allgemein → Offline* lässt sich **je Gerät** einschalten, dass zuletzt geöffnete Listen,
Nachrichten und der Kalender für unterwegs gespeichert werden. Ohne Netz zeigt ein Hinweis oben, dass Sie offline
lesen. Was Sie offline schreiben und senden, wartet im **Ausgang** (Seitenleiste) und geht automatisch raus, sobald
die Verbindung zurück ist; scheitert der Versand, bleibt die Mail als Entwurf erhalten. Beim Abmelden werden die
gespeicherten Daten vom Gerät gelöscht.

</details>

<details>
<summary><b>💾 Speicherplatz</b></summary>

Meldet der Mailserver ein Kontingent (IMAP QUOTA), zeigt *Einstellungen → Konten* die Belegung. Ab 90 % erscheint in der
Seitenleiste ein Hinweis neben dem Konto.

</details>

### ✍️ Schreiben

<details>
<summary><b>✒️ Signaturen</b></summary>

Unter *Einstellungen → Konten → (Konto) → Signaturen*. Jedes Konto kann **mehrere Signaturen** haben – etwa eine
ausführliche für neue Nachrichten und eine kurze für Antworten. Oben legen Sie fest, welche jeweils voreingestellt ist;
beim Schreiben lässt sich jede auswählen oder für eine einzelne Nachricht entfernen. Sie wechselt mit dem Absenderkonto.

Drei Arten, eine Signatur zu bauen:

- **Baukasten** – Name, Position, Firma, Telefon, Website, Anschrift, Pflichtangaben, Logo und Farben eintragen, Aufbau
  wählen (*Logo links*, *Logo oben*, *Nur Text*). Daraus entsteht ein E-Mail-taugliches Tabellen-Layout, das in Outlook,
  Gmail und Apple Mail gleich aussieht. Die Felder bleiben gespeichert – später einfach ändern.
- **Visuell** – Schriftart, Größe, Farben, Ausrichtung und Links wie in einer Textverarbeitung.
- **HTML** – für fertige Signaturen, etwa aus einem Signatur-Generator; mit Vorschau. Tabellen-Layouts bleiben hier,
  weil der visuelle Editor Tabellen nicht darstellen kann.

**Logos** (PNG, JPG, GIF, WebP, SVG) werden im Browser verkleinert und beim Senden **in die Mail eingebettet**:
Empfänger sehen sie sofort, ohne „Bilder nachladen“. Die übliche Trennzeile `-- ` über der Signatur lässt sich je
Signatur abschalten – sinnvoll, wenn sie mit „Mit freundlichen Grüßen“ beginnt.

</details>

<details>
<summary><b>⚡ Schnellantwort</b></summary>

Unter jeder Mail steht ein Antwortfeld: hineinklicken, kurz schreiben, <kbd>Strg</kbd>+<kbd>Enter</kbd> oder *Senden*.
Die Antwort bekommt dieselbe Signatur und dasselbe Zitat wie aus dem Editor und lässt sich wie gewohnt einige Sekunden
lang *rückgängig* machen. Bei mehreren Empfängern wählen *Antworten* / *Allen antworten*, an wen sie geht. *Im Editor
öffnen* übernimmt den Text in den vollen Editor – für Formatierung, Anhänge oder weitere Empfänger. Angefangene
Antworten bleiben erhalten, wenn Sie zwischendurch eine andere Mail öffnen.

</details>

<details>
<summary><b>↩️ Senden rückgängig, später senden, erinnern</b></summary>

- **Senden rückgängig** – nach *Senden* wartet MultiMailClient einige Sekunden (*Einstellungen → Allgemein → Senden*,
  Standard 10). In dieser Zeit holt **Rückgängig** die Nachricht zurück in den Editor.
- **Später senden** – der Pfeil neben *Senden*: in einer Stunde, morgen früh, nächste Woche oder zu einem eigenen
  Zeitpunkt. Geplante Nachrichten stehen oben unter *Entwürfe*; öffnen hält den Versand an. Gesendet wird durch den
  [Cronjob](#abruf-im-hintergrund-empfohlen) – ohne ihn nur, solange MultiMailClient geöffnet ist.
- **Erinnern, falls keine Antwort** – die Glocke im Editor. Kommt bis zum gewählten Tag keine Antwort, erscheint die
  gesendete Nachricht wieder oben im Posteingang, markiert mit *Keine Antwort*.
- **Nachfassen** – die Glocke über einer gesendeten Mail (auch unter *Wartet auf andere*): *Erinnerung schreiben* legt
  eine kurze, freundliche Nachfrage an dieselben Empfänger als Entwurf an, mit Ihrer Mail als Zitat (Sie oder du wie in
  Ihrer Mail). *Von der KI formulieren lassen* schreibt sie passend zum Inhalt. Gesendet wird erst auf Ihren Klick.
- **Rückgängig nach Archivieren, Löschen, Verschieben** – auch für viele Mails auf einmal: Der Hinweis unten bietet
  einige Sekunden lang *Rückgängig*; die Mails kommen in ihren Ordner zurück (bis zu zehn Minuten danach möglich).

</details>

<details>
<summary><b>📨 Serienmails</b></summary>

Eine Nachricht an viele Empfänger, jede einzeln und persönlich – etwa eine Einladung an alle Kunden. Zu finden unter
*Kontakte → Serienmail* oder in der Befehlspalette (<kbd>Strg</kbd>+<kbd>K</kbd>, „Serienmail“).

1. **Empfänger** aus den Kontakten ankreuzen und/oder eine Liste einfügen bzw. eine CSV-Datei laden. Die erste Zeile
   der CSV nennt die Spalten (z. B. `E-Mail;Vorname;Firma`) – jede Spalte wird zum Platzhalter. Doppelte und ungültige
   Adressen werden aussortiert (höchstens 2000 Empfänger).
2. **Text** mit Platzhaltern: `{Vorname}`, `{Nachname}`, `{Name}`, `{Firma}`, `{E-Mail}` oder jede CSV-Spalte.
   `{Vorname|zusammen}` setzt „zusammen“ ein, wenn kein Vorname bekannt ist. Auch im Betreff möglich. Die Signatur des
   Absenders wird angefügt.
3. **Vorschau** zeigt die ersten Mails fertig eingesetzt und warnt, wo Werte fehlen. Erst nach Ihrer Bestätigung
   beginnt der Versand.

Gesendet wird **einzeln** (die Empfänger sehen einander nicht) und **gedrosselt** – höchstens so viele Mails pro Stunde,
wie Sie einstellen (Standard 100), damit Ihr Anbieter nicht sperrt. Der Versand läuft über den
[Cronjob](#abruf-im-hintergrund-empfohlen) weiter, auch wenn die Seite zu ist. Fortschritt, Fehler je Empfänger,
*Anhalten*, *Fortsetzen* und *Abbrechen* stehen auf der Seite der Serienmail; nach drei Fehlern in Folge hält der
Versand von selbst an. Jede Mail landet wie gewohnt in *Gesendet*, erscheint aber nicht unter *Wartet auf andere*.

</details>

<details>
<summary><b>☁️ Große Anhänge als Download-Link</b></summary>

Dateien ab einer einstellbaren Größe (*Einstellungen → Allgemein → Senden*, Standard 10 MB) gehen nicht als Anhang,
sondern als Link mit Ablaufdatum (Standard 14 Tage): Die Datei bleibt auf Ihrem Server, die Mail enthält einen Kasten mit
Dateiname, Größe und Gültigkeit. Was zusammen über 25 MB käme, geht immer als Link. Im Editor lässt sich jeder Anhang
mit dem Wolken-Knopf umschalten.

- Die Empfänger laden die Datei ohne Anmeldung unter `…/d/<zufälliger Schlüssel>` – immer als Download, nie im Browser
  angezeigt. Der Schlüssel ist nicht zu erraten; wer den Link hat, kann die Datei laden, bis er abläuft.
- Unter *Einstellungen → Allgemein → Download-Links* stehen alle aktiven Links mit Anzahl der Downloads; *Zurückziehen*
  löscht die Datei sofort. Abgelaufene Dateien löscht der [Cronjob](#abruf-im-hintergrund-empfohlen).
- Wie groß eine Datei sein darf, bestimmt der Hoster (`upload_max_filesize`, `post_max_size` – oft 64 bis 512 MB);
  MultiMailClient sagt vor dem Hochladen Bescheid, wenn eine Datei darüber liegt.

</details>

<details>
<summary><b>📇 Adressbuch und Textbausteine</b></summary>

- Das **Adressbuch** (*Einstellungen → Adressbuch*) füllt sich selbst: mit allen, denen Sie schreiben, und mit
  Absendern, die Ihnen schreiben – ohne Newsletter und `noreply`-Adressen. Beim Schreiben kommen die häufigsten Kontakte
  zuerst. Einträge lassen sich bearbeiten, ergänzen oder ausblenden; ausgeblendete kehren nicht zurück.
- **Textbausteine** (*Einstellungen → Textbausteine*) fügen Sie über das Blatt-Symbol im Editor ein oder per Kürzel:
  `#termin` tippen, <kbd>Tab</kbd> drücken. `{vorname}`, `{name}` und `{datum}` werden dabei ausgefüllt.
- **Vorlagen** sind Textbausteine mit Betreff und Empfängern – etwa für den monatlichen Bericht. Sie stehen im selben
  Menü; die Empfänger werden ergänzt, ein schon eingetragener Betreff wird nur nach Rückfrage ersetzt.
- **vCard**: Kontakte aus Outlook, Thunderbird, Apple, Google oder vom Handy lassen sich als `.vcf` importieren (Namen
  und E-Mail-Adressen) und das Adressbuch als `.vcf` exportieren.

</details>

<details>
<summary><b>🪪 Mehrere Absenderadressen (Aliase)</b></summary>

Laufen mehrere Adressen über ein Postfach (z. B. `info@` und `rechnung@`), tragen Sie sie im Konto unter
*Weitere Absenderadressen* ein – eine pro Zeile, gern mit Namen: `Rechnungen <rechnung@firma.de>`.

- Beim Schreiben stehen sie in der Absenderauswahl.
- **Antworten gehen automatisch von der Adresse aus, an die die Mail ging.** Bei *Allen antworten* werden die eigenen
  Adressen nicht erneut angeschrieben.
- Der Mailserver muss das Senden mit diesen Adressen erlauben (bei den meisten Hostern für Aliase derselben Domain
  der Fall).

</details>

### 📅 Kalender & Kontakte

<details>
<summary><b>👥 Kontakte</b></summary>

- **Kontakte** (Personen-Symbol in der Seitenleiste) verwalten vollständige Visitenkarten: mehrere E-Mail-Adressen und
  Telefonnummern, Anschrift, Firma und Position, Website, Geburtstag und Notizen. Suche, Alphabet und Filter
  (*Alle*, *Mit Telefon*, *Firmen*) helfen beim Finden; ein Klick auf eine Adresse öffnet eine neue Mail.
- Gespeichert wird als vCard – was ein Telefon zusätzlich mitschickt (Foto, Spitznamen, weitere Felder), bleibt
  erhalten, auch wenn Sie den Kontakt im Browser bearbeiten.
- Die Adressvorschläge beim Schreiben kennen Ihre Kontakte; die selbstgelernten Adressen aus dem Adressbuch bleiben
  daneben bestehen.

</details>

<details>
<summary><b>🗓️ Terminbuchungsseite</b></summary>

Unter *Einstellungen → Terminbuchung* legen Sie eine oder mehrere Buchungsseiten an: Titel, Dauer, Zeitraum (z. B. die
nächsten zwei Wochen), Uhrzeiten, Wochentage, Ort und das Konto, von dem die Einladung kommt. Den Link geben Sie weiter –
in einer Mail, der Signatur oder auf Ihrer Website.

- Wer den Link öffnet, sieht nur **freie Zeiten** (keine Termintitel) und bucht mit Name und E-Mail-Adresse. Die Seite
  funktioniert ohne JavaScript und ohne Anmeldung.
- Eine Anfrage **blockiert die Zeit sofort** als vorläufiger Termin. Die Einladung geht erst hinaus, wenn Sie unter
  *Einstellungen → Terminbuchung* auf **Bestätigen** klicken; *Ablehnen* entfernt den vorläufigen Termin ohne Nachricht.
  Offene Anfragen zeigt der Kalender als Hinweis und Zahl in der Seitenleiste, auf Wunsch kommt eine Push-Meldung.
- *Sofort bestätigen* lässt sich je Seite einschalten – dann geht die Einladung ohne Prüfung hinaus.
- Schutz gegen Missbrauch: unsichtbares Fangfeld gegen Formular-Roboter, höchstens drei unbestätigte Anfragen je Stunde und Absender,
  höchstens 30 offene Anfragen. *Neuer Link* macht den alten ungültig.
- Je Seite einstellbar: **Puffer** zwischen Terminen, **Mindestvorlauf** (z. B. nicht kurzfristiger als 4 Stunden),
  **höchstens so viele Buchungen pro Tag** und die **Sprache** der Seite (Deutsch, Englisch oder nach dem Browser des Gastes).
- Gäste bekommen nach der Buchung einen **eigenen Link**: Dort sehen sie den Stand, laden den Termin als `.ics` in ihren
  Kalender, **verschieben** ihn (höchstens dreimal) oder **sagen ab**. Sie werden darüber benachrichtigt. Die Zeiten
  stehen zusätzlich in der Ortszeit des Gastes, wenn sie abweicht.

</details>

<a id="kalender-und-kontakte-auf-dem-telefon-caldavcarddav"></a>
<details>
<summary><b>📱 Kalender und Kontakte auf dem Telefon (CalDAV/CardDAV)</b></summary>

MultiMailClient ist zugleich CalDAV- und CardDAV-Server. Termine und Kontakte erscheinen auf dem iPhone, iPad, Mac,
unter Android (z. B. mit DAVx⁵) oder in Thunderbird – und was Sie dort anlegen, ändern oder löschen, kommt zurück.

**Einrichten am iPhone:**

1. Im Browser *Einstellungen → Geräte & Abgleich* öffnen und **Gerätepasswort erstellen** (Name z. B. „iPhone“,
   zur Bestätigung Ihr Anmeldepasswort). Das Gerätepasswort wird **nur einmal** angezeigt.
2. Auf dem iPhone in Safari **Profil laden** antippen, dann *Einstellungen → Profil geladen → Installieren* und das
   Gerätepasswort eingeben, wenn danach gefragt wird.
3. Alternativ von Hand: *Einstellungen → Apps → Kalender → Kalenderaccounts → Account hinzufügen → Andere →
   CalDAV-Account* mit Server, Benutzername und Gerätepasswort – für Kontakte dasselbe unter *Kontakte* als
   CardDAV-Account.

**Was abgeglichen wird:**

- Je Mailkonto ein Kalender mit den eigenen Terminen und den Einladungen; neue Termine vom Telefon landen im Kalender
  des ersten Kontos (oder in dem, den Sie am Telefon wählen). Serien, Ausnahmen, Ganztägiges und Erinnerungen werden
  übernommen; was das Telefon selbst mitschickt, bleibt unverändert erhalten.
- Bei **Einladungen** übernimmt MultiMailClient vom Telefon nur Ihre Antwort (Zusage, Absage, Vielleicht) – die geht
  wie gewohnt per Mail an den Organisator – und die Erinnerung. Löschen am Telefon blendet die Einladung aus.
- Ein Adressbuch mit allen **Kontakten**.

**Grenzen:** Einladungen an andere verschickt nur der Browser – ein am Telefon mit Teilnehmern angelegter Termin
geht nicht per Mail hinaus. Abonnierte Kalender und das selbstgelernte Adressbuch werden nicht abgeglichen.
Der Abgleich braucht **https**.

**Sicherheit:** Telefone melden sich nur mit **Gerätepasswörtern** an, nie mit Ihrem Anmeldepasswort – Passkeys und
Zwei-Faktor-Codes verstehen Kalender-Apps nicht. Jedes Gerät bekommt ein eigenes, das sich einzeln widerrufen lässt;
die Liste zeigt, wann es zuletzt benutzt wurde. Fehlversuche zählen zur Ratenbegrenzung der Anmeldung.

</details>

<details>
<summary><b>📅 Kalender und Einladungen</b></summary>

- Der **Kalender** zeigt die Termine aus allen Postfächern – aus Einladungen, die per Mail kommen (Outlook, Google,
  Apple, Teams …), und Ihre eigenen. Oben lässt sich jedes Konto mit einem Klick aus- und wieder einblenden.
- Ansichten **Monat**, **Woche**, **Tag** und **Liste**. Woche und Tag zeigen ein Stundenraster mit Ganztagszeile,
  einer Linie für die aktuelle Uhrzeit und nebeneinander gestaffelten Terminen, wenn sie sich überschneiden. Ein Klick
  in einen freien Bereich legt dort einen Termin an. Auf dem Handy zeigt der Monat ein kompaktes Raster mit Punkten
  und darunter die Termine des gewählten Tags; zum Blättern nach links oder rechts wischen. Tastatur: ←/→ blättern,
  `h` heute, `m`/`w`/`t`/`l` wechseln die Ansicht.
- Eine **Einladung** erscheint im Lesebereich als Karte mit **Zusagen**, **Vielleicht** und **Absagen**. Die Antwort
  geht als Kalendernachricht an den Organisator und landet in *Gesendet*. Änderungen und Absagen des Organisators
  werden automatisch übernommen.
- **Eigene Termine** legen Sie mit *+ Termin* an – auf Wunsch wiederkehrend und mit Teilnehmern. Die bekommen eine
  Einladung, die jedes Kalenderprogramm versteht; Zu- und Absagen tragen sich selbst ein. Wer beim Bearbeiten entfernt
  wird, erhält eine Absage.
- Ein Termin lässt sich als `.ics` herunterladen; abgesagte oder nicht benötigte Einladungen lassen sich ausblenden.
- **Serientermine**: Bei einem wiederkehrenden Termin fragt MultiMailClient beim Bearbeiten, Verschieben und Löschen,
  ob **nur dieser Termin** oder **die ganze Serie** gemeint ist. Einzelne Ausnahmen gehen an die Teilnehmenden als
  Änderung bzw. Absage genau dieses Termins (RECURRENCE-ID) – jedes Kalenderprogramm versteht das.
- **Freie Zeiten vorschlagen**: Im Editor öffnet das Kalender-Symbol eine Auswahl freier Zeiten der nächsten Tage
  (werktags, mit Puffer zu bestehenden Terminen). Ein Klick fügt „Passt Ihnen einer dieser Termine?“ samt Liste ein.
- **Verschieben per Ziehen**: Eigene Termine lassen sich in Woche und Tag mit der Maus auf eine andere
  Uhrzeit oder einen anderen Tag ziehen (in Viertelstunden-Schritten); am unteren Rand gezogen ändert sich die Dauer.
  Bei Serien verschiebt das nur den gezogenen Termin. Mit Teilnehmenden fragt MultiMailClient, ob die Änderung verschickt werden soll.
- **Erinnerungen**: Standard für eigene Termine und Einladungen über das Zahnrad im Kalender (z. B. 15 Minuten vorher),
  abweichend je Termin. Erinnert wird im geöffneten Programm, per Push und auf Wunsch per E-Mail an Sie selbst – vom
  Cronjob, also auch bei geschlossenem Browser. Ganztägige Termine erinnern um 8 Uhr.
- **Abonnierte Kalender**: Feiertage, Schulferien, Vereins- oder Teamkalender über die Adresse einer `.ics`-Datei
  (`https://` oder `webcal://`) einbinden. Abos werden alle sechs Stunden im Hintergrund aktualisiert, sind nur lesbar,
  haben eine eigene Farbe und lassen sich wie Konten ein- und ausblenden.
- **Termin aus Mail**: Im Lesebereich unter der Mail (*Termin*) liest die KI Datum, Uhrzeit, Ort und Thema heraus und
  öffnet den Termin-Dialog vorausgefüllt – gespeichert wird erst, wenn Sie *Anlegen* drücken. Ohne eingerichtete KI
  öffnet sich der Dialog mit dem Betreff als Titel.

</details>

### ⚡ Automatisch im Hintergrund

<details>
<summary><b>🧭 Filterregeln</b></summary>

Unter *Einstellungen → Regeln* – oder direkt aus einer Mail über **⋯ → Immer so behandeln …**: Dort wählen Sie, ob die
Regel für diese Adresse, die ganze Domain, den Verteiler oder den Betreff gelten soll, und was passieren soll; auf
Wunsch wird sie gleich auf die Posteingänge angewendet. Für alles Weitere öffnet *Im Regel-Editor öffnen …* den
vollständigen Editor.

| Wenn … | dann … |
|---|---|
| **Absender**, **Empfänger**, **Betreff** oder **Verteiler** *enthält* / *enthält nicht* / *ist genau* / *endet auf* … | **verschieben** (eigener Ordner, Archiv, Papierkorb, Spam), **als gelesen markieren**, **markieren** |
| **hat Anhang** *ja* / *nein* | **Schlagwort setzen** |
| **Größe** *größer als* / *kleiner als* (z. B. `5m`, `500k`) | **weiterleiten an** eine Adresse – erst nach Freigabe, siehe unten |

Beispiel: *Absender endet auf `@druckerei.de`* → *nach „Rechnungen“ verschieben* und *als gelesen markieren*.

- Regeln greifen bei **neu eingehenden** Mails im Posteingang, sobald sie abgerufen werden – auch per Cronjob, also
  ohne geöffneten Browser. Beim allerersten Abruf eines Kontos bleiben vorhandene Mails unangetastet.
- **Testlauf** im Regel-Editor zeigt vor dem Speichern, welche Mails im Posteingang die Regel treffen würde – ohne
  etwas zu ändern.
- **Jetzt auf Posteingänge anwenden** sortiert einmalig den Bestand (die neuesten 2000 Mails).
- Mehrere Regeln laufen von oben nach unten: Markierungen aller passenden Regeln werden gesetzt, verschoben wird nach
  der ersten passenden Regel mit Ziel. Jede Regel zeigt, wie oft sie gegriffen hat.
- Die Mails werden auf dem Mailserver verschoben – Ihr Handy-Mailprogramm sieht dieselbe Ordnung.
- **Weiterleiten** schickt Mails ohne Ihr Zutun an eine fremde Adresse. Deshalb tut eine Regel das erst, wenn Sie
  die Zieladresse einmal mit Ihrem **Passwort freigegeben** haben (Knopf *Freigeben …* an der Regel). Ändert sich die
  Adresse, ist eine neue Freigabe nötig. Weitergeleitet wird als Anhang (`WG: …`, Original als `.eml`) über das
  Konto, in dem die Mail einging – höchstens 60 Mails pro Stunde, nie an eigene Adressen. Die Regel-Seite zeigt die
  letzten Weiterleitungen, jede steht im Protokoll.

</details>

<details>
<summary><b>🔔 Benachrichtigungen</b></summary>

Unter *Einstellungen → Allgemein → Benachrichtigungen* für **diesen Browser** einschalten. MultiMailClient meldet dann
neue Mails im Posteingang mit Absender und Betreff – auch wenn der Tab im Hintergrund liegt, solange er geöffnet ist.
Ein Klick auf die Meldung öffnet die Mail. Die Zahl ungelesener Mails steht außerdem immer im Tab-Titel, z. B.
„(3) MultiMailClient“.

**Push – auch bei geschlossenem Browser:** Darunter lässt sich je Gerät *Push-Benachrichtigungen auf diesem Gerät*
einschalten. Dann meldet der Server selbst neue Post und Terminerinnerungen – über den Push-Dienst des Browsers
(Google, Mozilla, Apple oder Microsoft), sobald der Cronjob neue Mails abgerufen hat. Wählbar: alle neuen Mails im
Posteingang, nur Mails von Absendern, denen Sie schon geschrieben haben, oder nur Erinnerungen. Newsletter und
automatische Nachrichten werden nie gemeldet.

- Der Inhalt jeder Meldung ist nach RFC 8291 **Ende-zu-Ende verschlüsselt**; der Push-Dienst sieht nur, dass etwas
  ankommt. Der Server meldet sich mit einem eigenen Schlüssel (VAPID) an, der verschlüsselt in der Datenbank liegt.
- Gesendet wird nur an die bekannten Push-Dienste der großen Browser. Angemeldete Geräte stehen in der Liste und lassen
  sich einzeln abmelden; abgelaufene Anmeldungen räumt der Server selbst auf.

**Auf dem Handy:** Beim ersten Öffnen fragt MultiMailClient einmal, ob es Push für dieses Handy einschalten soll. Auf dem
iPhone im Browser erklärt es stattdessen, wie es auf den Home-Bildschirm kommt (*Teilen → Zum Home-Bildschirm*) – erst
dort gibt es Push. Als App vom Home-Bildschirm zeigt das Symbol die Zahl ungelesener Mails, auch bei geschlossener
App (iPhone und Android). Damit Mails ankommen, während MultiMailClient nirgends geöffnet ist, braucht der Server den
[Abruf im Hintergrund](#abruf-im-hintergrund-empfohlen); ob er läuft, steht unter den Push-Einstellungen.

**Knöpfe in der Meldung:** Meldungen zu einer einzelnen Mail tragen *Archivieren*, *Gelesen* und *Später* (zurückstellen
bis morgen 8 Uhr) – erledigt, ohne die App zu öffnen. Das zeigen Android sowie Chrome und Edge am Computer, meist die
ersten zwei Knöpfe; **iPhone und Safari zeigen keine Knöpfe**, dort öffnet ein Tipp die Mail. Jede Meldung trägt eine
Berechtigung, die nur für diese eine Mail und eine Woche gilt – sie erlaubt nichts anderes und braucht keine Anmeldung.

> [!NOTE]
> Benachrichtigungen brauchen HTTPS. Auf dem iPhone funktionieren sie nur, wenn MultiMailClient als Web-App zum
> Home-Bildschirm hinzugefügt wurde (iOS 16.4 oder neuer). Push braucht außerdem den Cronjob.

</details>

<details>
<summary><b>☀️ Morgen-Mail</b></summary>

Unter *Einstellungen → Allgemein → Morgen-Mail* schickt Ihnen MultiMailClient jeden Morgen zur gewählten Uhrzeit einen
Tagesüberblick an Ihr eigenes Postfach: Termine von heute und morgen, wichtige ungelesene Post und offene KI-Freigaben.
Mit eingerichteter KI schreibt sie eine kurze Einleitung und wählt das Wichtigste aus (übertragen werden nur Absender,
Betreff und Vorschau ungelesener Mails sowie die Termine), sonst kommt eine schlichte Liste. Braucht den Cronjob.

</details>

<details>
<summary><b>💬 Automatische Antwort</b></summary>

Unter *Einstellungen → Konten → (Konto) → Automatische Antwort*. MultiMailClient beantwortet neue Nachrichten an dieses
Postfach selbst – beim Abruf durch den [Cronjob](#abruf-im-hintergrund-empfohlen), also auch bei geschlossener
Oberfläche und bei Anbietern ohne Sieve. Einstellbar sind Betreff (`{betreff}` setzt den Betreff der eingegangenen
Mail ein), Text, ein optionaler Zeitraum, wie oft derselbe Absender höchstens eine Antwort bekommt und ob nur direkt
adressierte Mails bzw. nur bekannte Absender beantwortet werden.

Damit keine Antwortschleifen oder Spam-Rückläufer entstehen, gilt immer: Es zählt nur Post, die **nach dem Einschalten**
eintrifft (und höchstens drei Tage alt ist). **Keine** Antwort bekommen Newsletter und Mailinglisten, automatisch
erzeugte Mails (`Auto-Submitted`, `Precedence: bulk`, Zustellfehler, andere Abwesenheitsnotizen), „noreply“-Adressen,
Spam, Papierkorb und eigene Adressen; höchstens 30 Antworten pro Stunde und Postfach. Antworten tragen
`Auto-Submitted: auto-replied` und gehen an *Reply-To*, sonst an den Absender – von der Adresse bzw. dem Alias, an den
die Mail ging. Die Karte zeigt, wem zuletzt geantwortet wurde; jede Antwort steht im Protokoll.

</details>

<details>
<summary><b>🏖️ Abwesenheitsnotiz auf dem Mailserver</b></summary>

Unter *Einstellungen → Konten → (Konto) → Abwesenheitsnotiz auf dem Mailserver*. Sie läuft **direkt auf dem Mailserver** (Sieve/
ManageSieve, Port 4190) und antwortet daher auch, wenn MultiMailClient geschlossen ist – optional nur in einem
Zeitraum und je Absender höchstens alle *n* Tage. Ist auf dem Server schon ein Filter aktiv, bleibt er eingebunden und
wird beim Ausschalten wieder allein aktiviert. Bietet der Anbieter kein ManageSieve an, sagt die Seite das. Sind
beide Varianten eingeschaltet, warnt die Seite – Absender bekämen sonst zwei Antworten.

</details>

### 🧳 Daten & Umzug

<details>
<summary><b>🗄️ Sicherung</b></summary>

*Einstellungen → Sicherung* (nur für Administratoren) lädt die Einrichtung als JSON-Datei herunter: Einstellungen,
Konten (ohne Passwörter), Signaturen, Regeln, Textbausteine, Buchungsseiten (der Link bleibt gleich), Zertifikate und
PGP-Schlüssel Ihrer Kontakte und von Hand gepflegte Adressen – inklusive der neueren
Einstellungen wie Volltextsuche, Kalender-Erinnerungen und Push per E-Mail. Passwörter, API-Schlüssel,
KI-Zugänge und Mails sind **nicht** enthalten. Auf einem neuen Server eingelesen, kommen Konten ausgeschaltet an –
Passwort eintragen, *Konto aktiv* einschalten, fertig. Vorhandenes wird nie überschrieben.

Eigene **S/MIME-Schlüssel** kommen nur mit, wenn Sie *Eigene S/MIME-Schlüssel einschließen* wählen und ein
Sicherungspasswort (mindestens 10 Zeichen) vergeben; sie liegen dann passwortgeschützt (PKCS#12) in der Datei. Beim
Einlesen wird nach diesem Passwort gefragt.

</details>

<details>
<summary><b>🔑 Schlüssel für gespeicherte Inhalte sichern</b></summary>

Die verschlüsselten Inhalte (Mail-Zwischenspeicher, Anhänge, Entwürfe, Kontakte, Termine, Zugangsdaten der Konten …)
hängen an einem Schlüssel in `config/config.php`. *Einstellungen → Sicherung → Schlüssel sichern …* lädt ihn als Datei
herunter – geschützt durch ein Sicherungspasswort Ihrer Wahl (mindestens 10 Zeichen; PBKDF2 mit 600 000 Runden und
AES-256-GCM). Datei und Passwort getrennt vom Server aufbewahren, etwa im Passwort-Manager.

Nach einem Serverumzug oder einer Neuinstallation spielt *Schlüssel einspielen …* die Datei wieder ein. Der Schlüssel
kommt **zusätzlich** zum vorhandenen dazu (als `previous_keys`) – alte und neue Inhalte bleiben so lesbar, nichts wird
ersetzt. Der Hinweis zeigt, wie viele Einträge dadurch wieder lesbar wurden. Beide Aktionen verlangen Ihr
Anmeldepasswort. *Einstellungen → Systemzustand* erinnert, solange keine aktuelle Schlüsselsicherung heruntergeladen
wurde, und meldet gespeicherte Einträge, die zu keinem Schlüssel passen.

</details>

<details>
<summary><b>🚚 Postfach-Umzug</b></summary>

Neuer Anbieter, altes Postfach? Beide Konten einrichten, dann unter *Einstellungen → Konten → Postfach-Umzug* Quelle und
Ziel wählen. MultiMailClient kopiert alle Ordner mit allen Nachrichten – samt Gelesen-Status, Markierungen,
Schlagworten und ursprünglichem Eingangsdatum. Posteingang, Gesendet, Entwürfe, Papierkorb, Spam und Archiv werden
den passenden Ordnern im neuen Postfach zugeordnet, fehlende Ordner angelegt.

- Das **alte Postfach wird nur gelesen**, dort ändert sich nichts.
- Der Umzug läuft in kleinen Schritten über den [Cronjob](#abruf-im-hintergrund-empfohlen) (und solange die
  Oberfläche offen ist). Die Karte zeigt den Fortschritt je Ordner. Anhalten und Fortsetzen ist jederzeit möglich;
  bereits Kopiertes wird nicht doppelt kopiert.
- Übersprungen werden Nachrichten, die zum Löschen markiert sind, und einzelne Nachrichten über 40 MB. Ein Ordner, den
  der alte Server nicht öffnen kann, wird übersprungen und gemeldet.

</details>

## KI-Funktionen

MultiMailClient bietet zwei voneinander unabhängige KI-Funktionen. Beide sind aus, bis Sie sie einrichten.

### ✨ KI im Postfach: umformulieren, zusammenfassen, antworten

Im Editor gibt es den Knopf **Umformulieren**:

| Auswahl | Wirkung |
|---|---|
| **Verbessern** · **Freundlicher** · **Förmlicher** | Ton und Stil anpassen |
| **Kürzer** · **Ausführlicher** | Länge anpassen, ohne Inhalte zu erfinden |
| **Rechtschreibung korrigieren** | nur Fehler beheben, der Stil bleibt |
| **Ins Englische / Deutsche übersetzen** | inklusive passender Anrede und Grußformel |
| **Eigene Anweisung …** | z. B. „als kurze Zusage formulieren“ |

Ist Text markiert, wird nur die Markierung bearbeitet. **Rückgängig** stellt den vorherigen Stand wieder her.
Gesendet wird nie automatisch.

Beim Lesen einer Mail stehen unter dem Absender zwei weitere Knöpfe:

- **Zusammenfassen** – worum es geht, die wichtigsten Punkte und was zu tun ist (mit Fristen), auf Deutsch.
  Praktisch bei langen Mails und Verläufen.
- **Antwort vorschlagen** – drei kurze Antworten in unterschiedlicher Richtung (z. B. *Zusage*, *Rückfrage*,
  *Freundlich ablehnen*) in der Sprache der Mail. Gehört die Mail zu einem Verlauf, kennt die KI auch die
  vorherigen Nachrichten. **Übernehmen** öffnet die Antwort im Editor – Signatur und Zitat
  wie gewohnt, Senden bleibt Ihre Entscheidung. Mit **Andere Richtung …** geben Sie vor, was die Antwort
  ausdrücken soll.
- **Übersetzen** – bei fremdsprachigen Mails eine deutsche Übersetzung direkt unter dem Original.

In der Seitenleiste fasst der **Tagesüberblick** zusammen, was ansteht: welche ungelesenen Mails wichtig sind, was zu
tun ist und welche Termine in den nächsten Tagen kommen. Dafür gehen nur Absender, Betreff und Vorschau der
ungelesenen Mails sowie Ihre Termine an die KI – keine vollständigen Mails, keine Anhänge.

<a id="ki-anbieter-waehlen"></a>

#### 🔀 KI-Anbieter wählen

Welche KI das übernimmt, entscheiden Sie unter *Einstellungen → KI-Schnittstelle → KI im Postfach*: Anbieter wählen,
Schlüssel eintragen, Modell eintragen oder mit **Modelle laden** aus der Liste des Anbieters wählen, **Verbindung testen**.
Alle Funktionen oben – auch Termin aus Mail, Ordnervorschlag, Tagesüberblick und Morgen-Mail – laufen dann über diesen
Anbieter.

| Anbieter | Schlüssel von | Modell (Beispiel) | Gut zu wissen |
|---|---|---|---|
| **Claude** (Anthropic) | [Claude Console](https://console.anthropic.com) → *API Keys* | `claude-opus-5-5` (Standard) | Voreinstellung; bisherige Schlüssel gelten weiter |
| **OpenAI** (ChatGPT) | [platform.openai.com](https://platform.openai.com/api-keys) → *API keys* | `gpt-5-mini` | |
| **Mistral AI** | [console.mistral.ai](https://console.mistral.ai) → *API Keys* | `mistral-large-latest` | Anbieter mit Sitz in Frankreich |
| **Google Gemini** | [Google AI Studio](https://aistudio.google.com/apikey) | `gemini-2.5-flash` | |
| **OpenRouter** | [openrouter.ai](https://openrouter.ai/keys) → *Keys* | `mistralai/mistral-small` | ein Schlüssel für Modelle vieler Anbieter |
| **Ollama** | – kein Schlüssel nötig | `llama3.3` | Ihr eigenes Modell; Adresse frei einstellbar |
| **Eigene Adresse** | falls der Dienst einen verlangt | wie beim Dienst | jede OpenAI-kompatible Schnittstelle: LM Studio, vLLM, LocalAI, Gateways … |

Für jeden Anbieter merkt sich MultiMailClient Schlüssel und Modell getrennt – Sie können also hin- und herwechseln,
ohne neu einzutragen. Aktiv ist immer genau einer.

> [!IMPORTANT]
> **Abos funktionieren nicht – nur API-Schlüssel.** Ein Claude-Abo (Pro/Max), ein Claude-Code-Zugang oder ein
> ChatGPT-Abo (Plus/Pro) gelten nur für die eigenen Programme der Anbieter. Für Anwendungen auf dem eigenen Server
> ist ein API-Schlüssel nötig; abgerechnet wird nach Verbrauch beim jeweiligen Anbieter.

> [!NOTE]
> **Eigenes Modell mit Ollama:** Die Adresse muss **vom Webserver aus** erreichbar sein. `localhost` passt nur, wenn
> Ollama auf demselben Server läuft. Bei gemietetem Webspace brauchen Sie einen eigenen Server im Internet (z. B.
> `https://ki.example.de/v1`) – Ihr PC zu Hause ist von dort nicht erreichbar. Kleine Modelle liefern bei
> Zusammenfassungen und Antwortvorschlägen spürbar schwächere Ergebnisse; ab etwa 8 Milliarden Parametern wird es brauchbar.

<details>
<summary>Details: Datenschutz, Modelle, Technik</summary>

- Beim Umformulieren wird nur der Text bzw. die Markierung übertragen – **keine Empfänger, kein Betreff, keine Anhänge**.
- Beim Zusammenfassen, Übersetzen und bei Antwortvorschlägen gehen Betreff, Absender, Datum und Text der geöffneten
  Mail an den gewählten Anbieter – bei Antwortvorschlägen zusätzlich gekürzt die vorherigen Nachrichten des Verlaufs;
  **keine Anhänge**, und nur auf Knopfdruck. Die Einstellungsseite zeigt, an welchen Server die Daten gehen. Die Mail
  wird der KI ausdrücklich als fremder Inhalt übergeben, dessen Anweisungen nicht befolgt werden; die Ergebnisse werden
  nur als Text angezeigt.
- Schlüssel werden verschlüsselt gespeichert und nie wieder an den Browser ausgeliefert. Sie sind nicht in der
  Sicherung enthalten.
- Die Antwort läuft durch denselben HTML-Filter wie eingehende Mails.
- Das Protokoll vermerkt jeden Aufruf, aber nur Art und Länge, nie den Text. Höchstens 120 Aufrufe pro Stunde.
- **Claude:** Standardmodell `claude-opus-5-5`, einstellbar (z. B. `claude-sonnet-5-5` oder `claude-haiku-5-5` für
  geringere Kosten). Für Opus und Sonnet ist Anthropics serverseitige Ausweichlösung bei Ablehnungen eingeschaltet.
  Technisch ein einzelner HTTPS-Aufruf von `POST /v1/messages` per cURL (`src/Ai/Claude.php`), ohne SDK. Für ein
  Gateway lässt sich die API-Adresse in `config/config.php` ändern: `'anthropic_base_url' => 'https://…'`.
- **Alle anderen** sprechen die OpenAI-kompatible Schnittstelle `POST /chat/completions` (`src/Ai/OpenAiCompatible.php`),
  ebenfalls per cURL und ohne SDK. Wo der Anbieter es kann, wird strukturiertes JSON angefordert; versteht ein Dienst
  das nicht, wiederholt MultiMailClient die Anfrage einmal ohne. Denkschritte von Reasoning-Modellen (`<think>…</think>`)
  werden entfernt.
- Die Server-Adresse ist nur bei *Ollama* und *Eigene Adresse* änderbar und muss mit `http://` oder `https://`
  beginnen. Bei allen anderen steht sie fest.
</details>

### 🤖 KI anbinden (MCP)

Über das [Model Context Protocol](https://modelcontextprotocol.io) kann ein KI-Assistent wie Claude direkt mit Ihren
Postfächern arbeiten – etwa „Sortiere alle Rechnungen in den Ordner Rechnungen“, „Fasse mir die ungelesenen Mails
zusammen“ oder „Bestelle alle Newsletter ab, die ich nie lese“.

Unter *Einstellungen → KI-Schnittstelle* ein Zugangstoken erzeugen und die Rechte wählen:

| Recht | erlaubt |
|---|---|
| `read` | Konten, Ordner und Nachrichten lesen und durchsuchen; Kontakte, Textbausteine, Schlagworte und Termine lesen |
| `organize` | markieren, verschieben, in den Papierkorb legen, Ordner anlegen, zurückstellen, Schlagworte vergeben, aus „Wartet auf mich“ nehmen |
| `draft` | Entwürfe anlegen – sie warten unter *KI-Freigaben* auf Ihre Freigabe. Schlägt die KI einen Versandzeitpunkt vor, sehen Sie ihn im Entwurf und planen mit einem Klick – automatisch geplant wird nichts. |
| `unsubscribe` | Newsletter abbestellen |

Nach dem Erzeugen zeigt die Einstellungsseite fertige Schnipsel zum Kopieren, zum Beispiel für Claude Code:

```bash
claude mcp add --transport http multimailclient https://mail.example.de/mcp --header "Authorization: Bearer mmc_…"
```

> [!NOTE]
> **Die KI kann nicht senden.** Es gibt bewusst kein Werkzeug dafür. Versand ist nur in Ihrer angemeldeten Sitzung
> möglich, nachdem Sie den Entwurf geprüft haben. Inhalte von E-Mails werden der KI als nicht vertrauenswürdig
> gekennzeichnet, damit Anweisungen in Mails (Prompt-Injection) nicht befolgt werden.

Newsletter-Abmeldungen per One-Click (RFC 8058) führt die KI selbstständig aus. Verlangt ein Newsletter eine
Abmelde-**Mail**, legt die KI standardmäßig einen Entwurf zur Freigabe an. Wer das nicht möchte, erlaubt es unter
*KI-Schnittstelle* ausdrücklich.

Den Namen, unter dem die Verbindung in Claude erscheint, legen Sie beim Hinzufügen fest – am besten
**MultiMailClient**. Ohne eigenen Namen benennen manche Clients die Verbindung nach der Domain.

Technisch: Streamable HTTP unter `https://ihre-adresse/mcp`, Token als `Authorization: Bearer …`. Für Clients ohne
eigene Kopfzeilen gibt es zusätzlich eine Adresse mit eingebettetem Token.

## Sicherheit

Eine E-Mail ist fremder Inhalt – MultiMailClient behandelt sie auch so. HTML-Mails passieren **vier Schutzschichten**:

```
 Mail vom Server
      │
      ▼
 ① Bereinigung auf dem Server   Positivliste: keine Skripte, Formulare, Objekte, Ereignis-Attribute,
      │                          javascript:-Links oder gefährliches CSS
      ▼
 ② Abgeschotteter Rahmen        <iframe sandbox> ohne allow-scripts
      │
      ▼
 ③ Content-Security-Policy      default-src 'none' auf der Mail selbst – greift selbst dann,
      │                          wenn ① etwas übersehen hätte
      ▼
 ④ Externe Inhalte blockiert    keine Tracking-Pixel, pro Absender freischaltbar
```

Dazu:

- 🔐 Passwörter der Mailkonten und die KI-Schlüssel werden **verschlüsselt** gespeichert (libsodium bzw. AES-256-GCM).
- 🗄️ **Gespeicherte Inhalte verschlüsselt:** Mail-Zwischenspeicher (`storage/mail`), Anhänge von Entwürfen und
  Download-Links liegen nur verschlüsselt auf dem Server; in der Datenbank ebenso Entwurfstexte, Signaturen,
  Textbausteine, Kontakte (vCards), Termine, Serienmails, Texte der automatischen Antwort und Protokoll-Details
  (XChaCha20-Poly1305 bzw. AES-256-GCM). Ein Abzug der Datenbank oder des Webspace-Ordners – etwa aus den Sicherungen des
  Hosters – zeigt diese Inhalte nicht. Seit 1.19 gilt das auch für **Betreff, Absendername, Empfänger und Vorschau**
  jeder Mail, Namen in Kontakten und im Adressbuch sowie Titel, Ort und Beschreibung von Terminen. Der **Suchindex**
  enthält dann keine Wörter mehr, sondern nur noch Kennungen (HMAC mit eigenem Teilschlüssel): Gesucht wird weiter
  nach Wortanfängen in Betreff, Namen, Adressen und Anhangnamen und nach ganzen Wörtern im Text.
  Lesbar bleiben die **Absenderadresse** (Regeln, Spamfilter, Newsletter und Aufräumen sortieren danach), Datum, Größe,
  Ordner und Markierungen sowie die Zeiten von Terminen. Der Schlüssel steht in
  `config/config.php` – sichern Sie ihn unter *Einstellungen → Sicherung → Schlüssel sichern …* mit eigenem Passwort
  ([mehr](#-daten--umzug)). Wer den ganzen Webspace samt dieser Datei
  lesen kann, kann auch entschlüsseln; die Mails beim Mailanbieter betrifft das nicht. Bestehende Inhalte werden nach dem
  Update im Hintergrund verschlüsselt (*Einstellungen → Systemzustand* zeigt den Fortschritt).
- 🔑 **Passkeys** (WebAuthn) – Anmeldung per Fingerabdruck, Gesicht oder Geräte-PIN, nicht abfischbar; sonst
  **Zwei-Faktor-Anmeldung** (TOTP) mit jeder Authenticator-App.
- 💻 **Angemeldete Geräte** (*Einstellungen → Sicherheit*): Browser, System und letzte Aktivität jeder Anmeldung;
  ein fremdes Gerät lässt sich sofort abmelden – einzeln oder alle anderen auf einmal.
- ♿ Bedienbar mit Tastatur und Screenreader (Sprunglink, Fokusführung in Dialogen und Menüs, Ansagen), Kontraste nach WCAG AA.
- 🧱 CSRF-Schutz, Ratenbegrenzung bei der Anmeldung, sichere Sitzungs-Cookies.
- 📱 CalDAV/CardDAV nur mit widerrufbaren **Gerätepasswörtern**, nie mit dem Anmeldepasswort.
- 📎 Anhänge werden heruntergeladen statt im Browser geöffnet (außer unbedenkliche Bilder und PDF).
- 🌐 **SSRF-Schutz** bei Abmelde-Links: nur HTTPS, nur öffentliche Adressen, Weiterleitungen einzeln geprüft.
- 📋 **Protokoll** aller Änderungen – auch der Zugriffe der KI.
- 🩺 **Systemzustand** (*Einstellungen → Systemzustand*, nur Admins): letzter Webcron-Lauf, Fehler beim Abruf, volle Postfächer,
  überfällige geplante Mails, PHP-Grenzen, ausstehende Datenbank-Aktualisierungen, freier Platz, Fehler im Protokoll
  und ablaufende S/MIME-Zertifikate. Auf Wunsch meldet er neue Probleme per Push, sobald sie eine Viertelstunde
  bestehen, und die Morgen-Mail nennt alles, was nicht grün ist.

Ein Testsatz mit über 25 Angriffsmustern (XSS, mXSS, CSS-Tricks, SVG, Tracking) prüft den HTML-Filter bei jeder Änderung.

## Aktualisierung

*Einstellungen → Aktualisierung* (nur für Administratoren) zeigt den installierten Stand und den Kanal:

| Kanal | Adresse | für |
|---|---|---|
| **stable** | `https://update.loheide.cloud/multimailclient` | den Alltag (empfohlen) – Stand des Zweigs `main` |
| **development** | `https://update.loheide.cloud/multimailclient-development` | Neugierige und Tester |

**Nach Updates suchen** fragt den Update-Server, **Jetzt aktualisieren** erledigt den Rest:

1. Der **Wartungsmodus** schaltet sich ein – Besucher sehen eine freundliche Hinweisseite.
2. Das Paket wird geladen, geprüft (Prüfsumme, Stand) und sicher entpackt (zweistufiger Schutz gegen Zip-Slip).
3. Die Programmdateien werden ersetzt – **ohne** Ihre Daten anzufassen.
4. Die **Datenbank-Migrationen** laufen.
5. Caches werden geleert, der Wartungsmodus endet.

Der Fortschritt ist live sichtbar. Bleibt ein Update hängen, endet der Wartungsmodus nach spätestens 10 Minuten von
selbst. Fehler stehen im Protokoll (*Einstellungen → Protokoll*) und in `storage/logs/`.

Dieses Programm aktualisiert **ohne Lizenzprüfung**. Die Endpunkte sind offen erreichbar – der Client sendet keine
Zugangsdaten und speichert keine.

<details>
<summary><b>Geschützte Pfade</b> – was ein Update nie überschreibt</summary>

`.env`, `.git/`, `storage/`, `vendor/`, `node_modules/`, `composer.lock`, `package-lock.json`, `config/config.php`,
`.user.ini`, `php.ini`. Eigene Ergänzungen in `config/config.php`:

```php
'update' => [
    'protected_paths' => ['custom/', 'favicon.ico'],
],
```

Verzeichnisse enden mit `/`, Dateien müssen exakt passen. Ein Update **überschreibt und ergänzt** nur, es löscht nie.
</details>

**Datenschutz:** Bei der Suche nach Updates und beim Herunterladen werden der installierte Stand sowie technisch bedingt
IP-Adresse, Datum und Uhrzeit an `update.loheide.cloud` übertragen. Inhalte (Mails, Datenbank, Eingaben) werden nicht
übertragen. Zugriffe werden dort 400 Tage aufbewahrt.

## Datenschutz auf einen Blick

| Wohin? | Was? | Wann? |
|---|---|---|
| Ihre Mailserver | Ihre Zugangsdaten, gesendete Mails | beim Abruf und beim Senden |
| `update.loheide.cloud` | installierter Stand, IP-Adresse, Zeitpunkt | nur bei „Nach Updates suchen“ und „Aktualisieren“ |
| der gewählte KI-Anbieter (Anthropic, OpenAI, Mistral, Google, OpenRouter oder Ihr eigener Server) | der umzuformulierende Text bzw. die geöffnete Mail (ohne Anhänge, auch für „Termin aus Mail“ und „Wohin damit?“ – dort zusätzlich Ordnernamen und bisherige Ablagen); beim Tagesüberblick und in der Morgen-Mail Absender, Betreff und Vorschau ungelesener Mails sowie Ihre Termine | nur auf Knopfdruck, nur mit eigenem Schlüssel |
| Teilnehmer und Organisatoren von Terminen | Ihre Einladung bzw. Zu- oder Absage, als Mail von Ihrem Konto | nur wenn Sie einladen oder antworten |
| Besucher Ihrer Buchungsseite | freie Zeiten im eingestellten Zeitraum (keine Termintitel), Ihr Name | nur für eingerichtete und eingeschaltete Buchungsseiten |
| Push-Dienst Ihres Browsers (Google, Mozilla, Apple, Microsoft) | Ende-zu-Ende verschlüsselte Meldung (Absender und Betreff neuer Mails, Terminerinnerungen) | nur auf Geräten, für die Sie Push eingeschaltet haben |
| Anbieter abonnierter Kalender | Abruf der `.ics`-Datei durch Ihren Server | alle sechs Stunden, nur für eingetragene Abos |
| Ihre Telefone und Programme (CalDAV/CardDAV) | Termine und Kontakte | nur an Geräte, für die Sie ein Gerätepasswort erstellt haben |
| Ihr KI-Assistent (MCP) | was das Token erlaubt | nur wenn Sie ein Token erzeugt haben |
| Absender von Newslettern | die Abmeldung | nur wenn Sie oder die KI abbestellen |
| Websites der Absender-Domains | Abruf des Website-Symbols durch Ihren Server (ohne Mailadresse) | einmal je Domain und Monat, abschaltbar |

Sonst verlässt nichts Ihren Server. Externe Bilder in Mails bleiben blockiert, bis Sie sie freigeben.

## Entwicklung

```bash
composer install
```

```bash
vendor/bin/phpunit
```

Composer wird nur für die Tests gebraucht – die Anwendung lädt ihre Klassen selbst (`src/bootstrap.php`).
Die Oberfläche ist reines JavaScript (ES-Module) ohne Build-Schritt.

```bash
npm ci
```

```bash
npm run lint
```

```bash
npm run e2e
```

Node wird ebenfalls nur für die Entwicklung gebraucht: `npm run lint` prüft das JavaScript auf typische Fehler
(z. B. Variablen vor ihrer Definition), `npm run e2e` startet die Browser-Tests – Einrichtung in
[tests/e2e/README.md](tests/e2e/README.md).

**Automatische Prüfung:** Bei jedem Push laufen auf GitHub (`.github/workflows/tests.yml`) die Unit-Tests unter
PHP 8.1 bis 8.4, die Prüfregeln und die Browser-Tests in Chrome und Safari (Desktop, Android, iPhone).

<details>
<summary><b>Projektaufbau</b></summary>

```
├── index.php              Front-Controller – alle Anfragen laufen hier durch
├── cron.php               Abruf im Hintergrund
├── assets/
│   ├── css/app.css        gesamtes Design (hell/dunkel, normal/kompakt, mobil)
│   ├── js/                ES-Module: main, app, mail, compose, calendar, contacts, mailings, palette, settings(-*), notify, lib, i18n (+ sw.js)
│   └── vendor/            Quill (Editor), qrcode-generator
├── config/channels.php    Update-Kanäle
├── docs/screenshots/      Bilder für diese Anleitung
├── migrations/            Datenbank-Migrationen
├── src/
│   ├── Core/              Router, Request/Response, Sitzung, Datenbank, Verschlüsselung, Einstellungen
│   ├── Http/              Controller (Oberfläche, Mail, Verfassen, Einstellungen, Installation, Update, KI)
│   ├── Mail/              eigener IMAP- und SMTP-Client, MIME-Parser, HTML-Filter, Abgleich, Filterregeln
│   ├── Calendar/          iCalendar-Parser, Termine, Einladungen, Erinnerungen, Abos
│   ├── Contacts/          vCard und Kontakte
│   ├── Dav/               CalDAV-/CardDAV-Server und Gerätepasswörter
│   ├── Mcp/               MCP-Server und Zugangstokens
│   ├── Ai/                KI-Anbieter (Claude, OpenAI-kompatibel), Umformulieren, Zusammenfassen, Antworten
│   ├── Update/            Selbst-Aktualisierung
│   └── Support/           Changelog, Markdown, sichere HTTP-Aufrufe
├── views/                 Seitenvorlagen (Oberfläche, Anmeldung, Installation, Wartung)
├── storage/               Laufzeitdaten: Cache, Protokolle, Wartungs- und Fortschrittsdateien
└── tests/                 PHPUnit (Unit/), Browser-Tests (e2e/), Prüfregeln (eslint.config.mjs)
```
</details>

### Release-Ablauf

Es gibt keine Tags oder Releases – der Update-Server liefert den jeweils neuesten Commit des Kanals aus.

1. **CHANGELOG.md** ergänzen: neuer Abschnitt `## MAJOR.MINOR.PATCH` ganz oben, kurze deutsche Stichpunkte.
2. **Version anheben**: `App::VERSION` in `src/App.php` auf dieselbe Nummer setzen
   (ein Test prüft, dass beide übereinstimmen).
3. **Tests grün**: `vendor/bin/phpunit`, `npm run lint`, `npm run e2e`. Ausgelieferte Dateien (JS/CSS) liegen fertig im Repository – es gibt keinen Build.
4. **Erst auf einen Arbeitszweig pushen** und warten, bis die Prüfung auf GitHub („Tests“) grün ist.
5. **Dann Merge** in den Zweig des Kanals – für *stable* ist das `main`. Ab dann bekommen Installationen das Update angeboten.

Neue Datenbankänderungen kommen als neue Datei nach `migrations/` (`JJJJ_MM_TT_HHMMSS_name.php`, liefert
`function (App\Core\Database $db): void`). Nach einem Update laufen sie automatisch beim ersten Aufruf.

## Lizenzen der Fremdbestandteile

- [Quill](https://quilljs.com/) 2.0.3 – BSD-3-Clause (`assets/vendor/quill/LICENSE`)
- [qrcode-generator](https://github.com/kazuhikoarase/qrcode-generator) 1.5.2 – MIT
- Symbole im Stil von [Lucide](https://lucide.dev/) – ISC
