# Änderungsprotokoll

Neueste Version zuerst. Jede Version bekommt einen Abschnitt `## MAJOR.MINOR.PATCH` mit kurzen Stichpunkten.

## 1.19.0

- **Verschlüsselung Stufe 2:** Auch **Betreff, Absendername, Empfänger und Vorschau** jeder Mail liegen jetzt nur noch verschlüsselt in der Datenbank – ebenso Namen in Kontakten und im Adressbuch, Titel, Ort und Beschreibung von Terminen sowie Betreff und Empfänger von Entwürfen und Serienmails. Ein Datenbankabzug zeigt davon nichts mehr.
  - Der **Suchindex** speichert keine Wörter mehr, sondern nur Kennungen (HMAC mit eigenem Teilschlüssel). Gefunden wird wie gewohnt: Wortanfänge in Betreff, Namen, Adressen und Anhangnamen, ganze Wörter im Text; `von:`, `an:` und `betreff:` funktionieren weiter. Betreff und Absender sind sofort nach dem Abgleich suchbar, auch bei ausgeschaltetem Volltext.
  - Lesbar bleibt die **Absenderadresse** – Regeln, Spamfilter, Newsletter, Aufräumen und Ordnervorschläge sortieren danach –, dazu Datum, Größe, Ordner und Markierungen.
  - Bestehende Einträge werden nach dem Update im Hintergrund verschlüsselt, der vorhandene Suchindex wird ohne Mailserver umgewandelt. Ohne Schlüssel (ältere Installationen) bleibt alles wie bisher.
  - Kontaktvorschläge, Adressbuch und Befehlspalette filtern jetzt nach dem Entschlüsseln.

## 1.18.0

- **Schlüssel sichern und wieder einspielen:** *Einstellungen → Sicherung → Schlüssel sichern …* lädt den Schlüssel der verschlüsselten Inhalte als Datei herunter, geschützt durch ein eigenes Sicherungspasswort. Nach einem Serverumzug oder einer Neuinstallation spielt *Schlüssel einspielen …* ihn wieder ein – zusätzlich zum vorhandenen, sodass alte und neue Inhalte lesbar bleiben. Beides nur mit dem Anmeldepasswort.
  - Der Systemzustand erinnert, solange keine aktuelle Schlüsselsicherung heruntergeladen wurde, und meldet gespeicherte Einträge, die zu keinem Schlüssel passen.
- **Mails per Ziehen verschieben:** Am Computer eine Mail oder alle markierten aus der Liste auf einen Ordner desselben Kontos in der Seitenleiste ziehen. Eingeklappte Konten öffnen sich beim Darüberhalten; *Rückgängig* wie gewohnt.
- **Schnellantwort:** Unter jeder Mail ein Antwortfeld – kurz schreiben, <kbd>Strg</kbd>+<kbd>Enter</kbd>, fertig. Mit Signatur, Zitat und *Senden rückgängig*; bei mehreren Empfängern wahlweise an alle. *Im Editor öffnen* übernimmt den Text in den vollen Editor.
- **Konto automatisch einrichten:** Bei eigener Domain sucht das Programm die Serverdaten nach Eingabe der Adresse selbst – Autoconfig des Anbieters, Thunderbird-Verzeichnis, DNS-Einträge und zuletzt eine Verbindungsprobe (nur Server mit gültigem Zertifikat). Übermittelt wird nur die Domain. Der Knopf *Automatisch ermitteln* startet die Suche erneut.
- **Terminbuchung:** Eine angezeigte Zeit ließ sich nicht mehr buchen, wenn die Mindestvorlaufzeit genau während des Ausfüllens ablief – jetzt gelten fünf Minuten Nachsicht (nie für vergangene Zeiten).
- Alle Bilder in dieser Anleitung neu aufgenommen.

## 1.17.1

- **Neues App-Symbol passend zum Schriftzug:** ein weißes „m“ mit türkisem Punkt auf dem Indigo-Verlauf – als Browser-Symbol, auf dem Home-Bildschirm und in Push-Benachrichtigungen. Die Farbe der Browserleiste ist jetzt ebenfalls Indigo.
  - Auf dem iPhone übernimmt ein bereits angelegtes Home-Bildschirm-Symbol das neue Bild erst, wenn man es entfernt und neu hinzufügt.

## 1.17.0

- **Neuer Schriftzug:** „multimail“ in Kleinbuchstaben mit farbigen i-Punkten (Indigo und Türkis) – oben in der Seitenleiste, auf der Anmeldeseite, auf den einfachen Seiten und im README. Die Buchstaben sind als feste Formen eingebettet: Der Schriftzug sieht überall gleich aus, lädt keine Schrift nach und folgt dem hellen und dunklen Farbschema.

## 1.16.1

- **Behoben:** Im modernen Erscheinungsbild war die Schrift bei Farbschema „Wie System“ und dunkel eingestelltem Gerät (z. B. iPhone im Dunkelmodus) hell auf hellem Grund. Die Ansicht folgt jetzt auch dort dem dunklen Farbschema.

## 1.16.0

- **Modernes Erscheinungsbild:** Nachrichtenliste, Lesebereich und Seiten liegen als abgerundete, schwebende Karten auf einem leicht getönten Hintergrund. Die Liste hat luftige Zeilen ohne harte Trennlinien, die KI-Funktionen erscheinen als Pillen-Knöpfe. Dazu kommen ein kräftigerer Betreff, eine begrenzte Zeilenlänge beim Lesen, Indigo als Akzentfarbe und ein eigens abgestimmter Dunkelmodus.
  - Das neue Design ist Standard. Die bisherige Ansicht gibt es weiter unter *Einstellungen → Allgemein → Erscheinungsbild → Klassisch*.
  - Auf dem Smartphone bleibt die Ansicht randlos; es werden keine externen Schriften geladen.

## 1.15.0

- **Gespeicherte Inhalte verschlüsselt:** Mail-Zwischenspeicher, Anhänge von Entwürfen und Download-Links liegen nur noch verschlüsselt im Ordner `storage/`; in der Datenbank sind Entwurfstexte, Signaturen, Textbausteine, Kontakte (vCards), Termine (Beschreibung und Kalenderdaten), Serienmails, Texte der automatischen Antwort und Protokoll-Details verschlüsselt. Ein Abzug der Datenbank oder des Webspace zeigt diese Inhalte nicht mehr.
  - Lesbar bleiben Felder, nach denen gesucht und sortiert wird (Betreff, Absender, Suchindex, Kontaktnamen und -adressen, Termintitel und -zeiten).
  - Bestehende Inhalte werden nach dem Update im Hintergrund verschlüsselt; *Einstellungen → Systemzustand* zeigt den Stand.
  - Der Schlüssel steht in `config/config.php` – bitte eine Kopie dieser Datei sicher aufbewahren (Hinweis auch unter *Einstellungen → Sicherung*).

## 1.14.0

- **Serienmails:** eine Nachricht einzeln an viele Empfänger – aus den Kontakten oder als eingefügte Liste/CSV-Datei, mit Platzhaltern wie `{Vorname}` oder `{Vorname|zusammen}` (jede CSV-Spalte wird zum Platzhalter). Vorschau mit Warnungen, Start erst nach Bestätigung; gesendet wird gedrosselt (einstellbar, Standard 100 pro Stunde) über den Cronjob, mit Fortschritt, Anhalten, Fortsetzen und Abbrechen. Zu finden unter *Kontakte → Serienmail* und in der Befehlspalette.
- **Befehlspalette** (<kbd>Strg</kbd>+<kbd>K</kbd> bzw. <kbd>⌘</kbd>+<kbd>K</kbd>): Mails, Kontakte, Termine, Ordner, Einstellungen und Befehle mit einer Suche erreichen.
- **Nachfassen mit einem Klick:** Glocke über gesendeten Mails – eine freundliche Erinnerung an dieselben Empfänger als Entwurf, auf Wunsch von der KI formuliert. Gesendet wird erst auf Ihren Klick.
- **Rückgängig für Archivieren, Löschen und Verschieben** – auch für viele markierte Mails auf einmal.
- **Angemeldete Geräte** unter *Einstellungen → Sicherheit*: alle aktiven Anmeldungen mit Browser, System und letzter Aktivität; einzeln oder alle anderen abmelden.
- Englische Oberfläche: Der Abmelden-Knopf hieß dort fälschlich „Unsubscribe“. Bei Newslettern steht jetzt *Abbestellen*.
- Intern: Die Einstellungen sind in mehrere Module aufgeteilt; seltene Bereiche werden erst beim Öffnen geladen.
- Datenbank: neue Tabellen für angemeldete Geräte und Serienmails (werden beim Update automatisch angelegt).

## 1.13.1

- **Neue Anmeldeseite:** links eine Farbfläche mit den wichtigsten Funktionen, rechts das Formular mit Symbolen, Passwort-Auge, Hinweis auf die Feststelltaste und Ladeanzeige beim Anmelden. Auf dem Handy rückt das Formular als Karte unter einen farbigen Kopf; im dunklen Modus des Geräts erscheint es dunkel. Nach einem Tippfehler bleibt der Benutzername stehen.
- Mehrfachauswahl: In einer schmalen Liste wurden nicht alle Knöpfe angezeigt (z. B. Schlagwort und Löschen fehlten). Was nicht in die Leiste passt, steht jetzt im Menü **⋯ Weitere Aktionen**.

## 1.13.0

- **PGP verschlüsseln:** Öffentliche PGP-Schlüssel der Kontakte unter *Einstellungen → Sicherheit* einfügen oder im Web Key Directory der Domain suchen lassen (Proton, Posteo, mailbox.org …). Im Editor schaltet der Schlüssel-Knopf die Verschlüsselung ein; die Mail geht als PGP/MIME hinaus. RSA und Curve25519, gerechnet in PHP – ohne GnuPG auf dem Server. Schlüssel aus eingehenden Mails werden nicht automatisch übernommen.
- **Wartet auf andere:** neue Ansicht mit Ihren eigenen Mails der letzten 30 Tage, auf die seit einem Tag keine Antwort kam (neue Unterhaltungen, Antworten mit einer Frage, „Erinnern, falls keine Antwort kommt“). *Keine Antwort erwartet* (Taste <kbd>x</kbd>) nimmt eine Mail heraus.
- **Regeln mit Testlauf:** Der Regel-Editor zeigt vor dem Speichern, welche Mails im Posteingang die Regel treffen würde.
- **Terminbuchung für Gäste:** Nach der Buchung bekommen Gäste einen eigenen Link zum Absagen, Verschieben (bis zu dreimal) und als `.ics`-Datei; die Zeiten stehen auch in ihrer Ortszeit. Die Seite gibt es auf Englisch (oder nach Browser-Sprache).
- **Terminbuchung, neue Einstellungen je Seite:** Puffer zwischen Terminen, Mindestvorlauf, höchstens so viele Buchungen pro Tag, Sprache.
- **Systemzustand meldet Probleme:** Auf Wunsch kommt eine Push-Meldung, sobald ein Problem eine Viertelstunde besteht (einmal je Problem); die Morgen-Mail nennt alles, was nicht grün ist.
- **Sicherung:** enthält jetzt Buchungsseiten (der Link bleibt gleich), Zertifikate und PGP-Schlüssel der Kontakte und – mit eigenem Sicherungspasswort – die eigenen S/MIME-Schlüssel.

## 1.12.1

- **Sicherheit (S/MIME):** Zertifikate anderer wurden in 1.12.0 aus jeder unverändert signierten Mail übernommen – auch aus einer Mail mit gefälschtem Absender und selbst ausgestelltem Zertifikat. So hätte jemand das gespeicherte Zertifikat eines Kontakts austauschen und an ihn verschlüsselte Mails lesen können. Jetzt gilt:
  - Automatisch übernommen wird ein Zertifikat nur, wenn eine bekannte Zertifizierungsstelle es für genau die Absenderadresse der Mail ausgestellt hat.
  - Selbst ausgestellte Zertifikate und solche, die ein von Ihnen bestätigtes ersetzen würden, erscheinen unter *Einstellungen → Sicherheit* als Vorschlag mit Fingerabdruck zum Vergleichen – erst nach „Übernehmen“ wird damit verschlüsselt.
  - Wechselt ein Zertifikat, steht das dabei. Zertifikate, die 1.12.0 ohne diese Prüfung übernommen hat, sind markiert – bitte dort den Fingerabdruck prüfen oder „Vergessen“ wählen.

## 1.12.0

- **Terminbuchungsseite** (*Einstellungen → Terminbuchung*): Andere wählen über einen Link einen freien Termin in Ihrem Kalender – ohne Anmeldung, auch ohne JavaScript. Die Anfrage blockiert die Zeit sofort; die Einladung geht erst hinaus, wenn Sie bestätigen (je Seite auf „sofort bestätigen“ umstellbar). Offene Anfragen zeigt der Kalender als Hinweis und Zahl in der Seitenleiste. Schutz gegen Formular-Roboter und Massenanfragen.
- **S/MIME signieren und verschlüsseln:** Zertifikat je Konto als `.p12`/`.pfx` hochladen (*Einstellungen → Sicherheit*), dann werden Mails signiert; im Editor schalten Schild und Schloss Signieren und Verschlüsseln je Mail um. Zertifikate der Empfänger werden aus gültig signierten Mails übernommen oder lassen sich hinzufügen. An Sie verschlüsselte Mails – auch die eigene Kopie in „Gesendet“ – werden lesbar angezeigt; ihr Inhalt kommt nicht in den Suchindex und nicht an die KI.
- **Systemzustand** (*Einstellungen → Systemzustand*, nur Admins): letzter Webcron-Lauf, Fehler beim Abruf, volle Postfächer, überfällige geplante Mails, PHP-Grenzen, ausstehende Datenbank-Aktualisierungen, freier Speicher, Fehler der letzten 24 Stunden und ablaufende Zertifikate – mit Hinweisen, was zu tun ist.
- **Quelltext anzeigen** ist jetzt eine lesbare Seite: Absenderprüfung (SPF, DKIM, DMARC), der Weg der Mail über die Server mit Uhrzeiten, die wichtigsten Kopfzeilen und darunter der Rohtext; Download als `.eml` bleibt.
- Freie-Zeiten-Suche: ganztägige Termine (Urlaub, Feiertage) blockieren auf Buchungsseiten den ganzen Tag.

## 1.11.4

- Neue Mails erscheinen jetzt nach wenigen Sekunden in der offenen Liste: Das Fenster fragt alle 15 Sekunden kurz den Stand des Postfachs ab (nur solange es sichtbar ist) und lädt Liste und Zähler bei einer Änderung nach. Das gilt auch für Entwürfe und KI-Freigaben.
- HTML-Mails auf dem Handy: Newsletter mit fester Breite (meist 600 Pixel) ragten seitlich über den Bildschirm hinaus. Feste Tabellenbreiten gelten jetzt als Obergrenze, die Mail passt sich der Bildschirmbreite an.
- Browser-Tests mit einer Sammlung typischer Newsletter-Bauarten, hell und dunkel, auf Rechner, Android und iPhone.

## 1.11.3

- Die Nachrichtenliste aktualisiert sich jetzt auch dann selbst, wenn neue Mails schon vom Abruf im Hintergrund (Webcron) oder von einem anderen Gerät geholt wurden. Bisher änderten sich dann nur die Zahlen in der Seitenleiste.

## 1.11.2

- HTML-Mails: Newsletter, die ihre Seite auf volle Fensterhöhe festlegen (`height:100%`, `overflow:hidden`, `100vh`), wurden nach wenigen Zeilen abgeschnitten – besonders auf dem Handy. Die Mail wird jetzt in voller Länge angezeigt, und die Höhe wächst nicht mehr schrittweise weiter.

## 1.11.1

- Editor deutlich breiter: im angedockten Fenster bis zu 980 Pixel (kompakte Ansicht 900 statt 600).
- Editor: Der Textbereich wird nicht mehr zusammengedrückt. Langer Text liegt nicht mehr über Signatur und Zitat, beides folgt direkt unter dem Text.
- Handy: Die Zurück-Geste bzw. Zurück-Taste schließt den Editor (der Entwurf bleibt gespeichert), statt die App zu verlassen. Bei eingeblendeter Tastatur bleibt der Kopf mit „Schließen“ sichtbar.
- Handy: Die Knöpfe unten im Editor brechen um, statt über den Bildschirmrand zu ragen (z. B. „Ablehnen“ bei KI-Freigaben).

## 1.11.0

- „Wartet auf mich“: Neuer Knopf **Keine Antwort nötig** (Haken im Lesebereich, Taste x, Massenaktion oder Menü „Weitere Aktionen“). Die Mail bleibt im Posteingang, steht aber nicht mehr in der Liste – mit Rückgängig. Schreibt der Absender im selben Verlauf erneut, erscheint die neue Nachricht wieder.
- KI-Schnittstelle (MCP): `mark_messages` kennt `reply_needed`, damit ein Assistent die Liste ebenfalls aufräumen kann.

## 1.10.0

- KI Ihrer Wahl: Neben Claude lassen sich jetzt auch OpenAI (ChatGPT), Mistral AI, Google Gemini, OpenRouter, Ollama und jeder Dienst mit OpenAI-kompatibler Schnittstelle anbinden (Einstellungen → KI-Schnittstelle → KI im Postfach). Umformulieren, Zusammenfassen, Antwortvorschläge, Übersetzen, Termin aus Mail, Ordnervorschlag, Tagesüberblick und Morgen-Mail laufen über den gewählten Anbieter.
- Schlüssel und Modell werden je Anbieter getrennt und verschlüsselt gespeichert; „Modelle laden“ holt die verfügbaren Modelle vom Anbieter. Bei Ollama und eigener Adresse ist die Server-Adresse einstellbar.
- Der Datenschutzhinweis nennt den Server, an den die Texte gehen. Bestehende Claude-Schlüssel gelten unverändert weiter.

## 1.9.1

- Kontakte: Die Buchstaben in der Liste passen jetzt zur Sortierung nach Nachnamen (vorher stand z. B. „Ben Albrecht“ unter B).
- Geräte & Abgleich: Jedes Gerät zeigt übersichtlich, wann es zuletzt verbunden war und wann es erstellt wurde.
- Neue Anleitung: Startseite mit Überblick, Schaubild, eigenem Abschnitt „Kalender und Kontakte aufs iPhone“ und neuen Bildern; die ausführliche Bedienung ist nach Themen zum Aufklappen geordnet.

## 1.9.0

- Kontaktverwaltung: Kontakte mit mehreren E-Mail-Adressen und Telefonnummern, Anschrift, Firma, Position, Website, Geburtstag und Notizen – mit Suche, Alphabet und Filtern, auch auf dem Handy. Gespeichert als vCard; Felder, die ein Telefon zusätzlich mitschickt, bleiben erhalten. Die Adressvorschläge beim Schreiben kennen die Kontakte.
- Kalender und Kontakte auf dem Telefon: MultiMailClient ist jetzt CalDAV- und CardDAV-Server. iPhone, iPad, Mac, Android (DAVx⁵) und Thunderbird gleichen Termine und Kontakte in beide Richtungen ab – je Mailkonto ein Kalender, Serien, Ausnahmen und Erinnerungen inklusive. Bei Einladungen geht die Antwort vom Telefon wie gewohnt per Mail an den Organisator.
- Gerätepasswörter: Telefone melden sich mit eigenen, einzeln widerrufbaren Passwörtern an (Einstellungen → Geräte & Abgleich), nie mit dem Anmeldepasswort. Fürs iPhone gibt es ein Profil zum Herunterladen, das beide Konten auf einmal einrichtet.
- KI-Schnittstelle: `search_contacts` findet auch Kontakte mit Telefonnummer und Firma.

## 1.8.0

- Neue Ansicht „Wartet auf mich“: Mails von Menschen aus den letzten 30 Tagen, auf die Sie noch nicht geantwortet haben – älteste zuerst, ohne Newsletter, Verteiler, automatische Mails und eigene Adressen. Mit Zähler in der Seitenleiste; auch für KI-Assistenten über MCP abrufbar.
- Push-Meldungen mit Knöpfen: *Archivieren*, *Gelesen* und *Später* (bis morgen 8 Uhr) direkt aus der Meldung, ohne die App zu öffnen – auf Android sowie in Chrome und Edge am Computer. iPhone und Safari zeigen keine Knöpfe.
- Große Anhänge als Download-Link: Dateien ab einer einstellbaren Größe (Standard 10 MB, über 25 MB immer) gehen als Link mit Ablaufdatum vom eigenen Server statt als Anhang. Im Editor je Anhang umschaltbar; aktive Links mit Downloads in den Einstellungen, jederzeit zurückziehbar.
- Hochgeladene Anhänge werden nicht mehr komplett in den Arbeitsspeicher gelesen; zu große Dateien meldet der Editor schon vor dem Hochladen.

## 1.7.6

- Automatische Tests: Bei jedem Push prüft GitHub den Code – Unit-Tests unter PHP 8.1 bis 8.4, Prüfregeln für das JavaScript und Browser-Tests in Chrome und Safari (Desktop, Android, iPhone) für Anmeldung, Posteingang, eigene Ordner, Senden mit Absätzen, Einstellungen und Webcron.
- PHP 8.1: Die Anzeige des Änderungsprotokolls (Update-Seite) brach mit „Null byte in regex“ ab – gefunden von den neuen Tests.
- Safari: Die Push-Einstellungen blieben leer, wenn Safari auf die Frage nach dem Push-Abo nicht antwortet; jetzt mit Zeitlimit.
- Intern: Lokale Variablen, die die Übersetzungsfunktion verdeckten, umbenannt – dieselbe Fehlerquelle wie „Cannot access 't' before initialization“ (1.6.5). Keine sichtbare Änderung.

## 1.7.5

- Push aufs iPhone scheiterte mit „BadJwtToken“: Fehlte in config.php die Adresse der Installation (`base_url`, bei älteren Installationen der Fall), schickte der Server Apple eine Platzhalter-Absenderadresse. Jetzt merkt er sich seine https-Adresse beim ersten Aufruf und nutzt sie als Absender.
- Die Links in der Morgen-Mail nutzen dieselbe Adresse.

## 1.7.4

- Push: Fehler des Push-Dienstes (Apple, Google, Mozilla, Microsoft) werden je Gerät gespeichert und in den Einstellungen angezeigt; „Testnachricht senden“ nennt den Grund, wenn ein Gerät nicht erreicht wird.
- Push: Als Absender im VAPID-Token steht jetzt immer die Domain der Installation als https-Adresse – Apple lehnte die bisherige Ersatzadresse ab, wenn die Installation mit http eingetragen war.
- Push einschalten hängt nicht mehr: Statt endlos auf den Service Worker zu warten, gibt es nach kurzer Zeit eine klare Fehlermeldung; der Schalter bleibt nicht ausgegraut.
- Neue Befundzeile in den Push-Einstellungen: Erlaubnis des Browsers, Service Worker und Push-Abo auf einen Blick.

## 1.7.3

- Webcron-Adresse jetzt in der Form `…/cron/<schlüssel>` – ohne `?key=`, das manche Cron-Werkzeuge der Hoster verändern. Die alte Form funktioniert weiterhin.
- Falscher oder fehlender Schlüssel meldet jetzt „Webcron-Schlüssel fehlt oder stimmt nicht“ (403) statt „Nicht gefunden“, damit klar ist, woran es liegt.

## 1.7.2

- Home-Bildschirm-App blieb leer: Ohne Anmeldung zeigt die Startseite das Anmeldeformular jetzt direkt, statt auf /login umzuleiten – Safari zeigte die umgeleitete Antwort des Service Workers als weiße Seite.
- Der Service Worker gibt umgeleitete Seitenaufrufe korrekt weiter und speichert die Anmeldeseite nie als App-Oberfläche.
- Der Hinweis auf Push-Benachrichtigungen registriert keinen Service Worker mehr; das passiert erst beim Einschalten.

## 1.7.1

- Als App vom Home-Bildschirm (iPhone/Android): Kopfzeilen, Seitenleiste, Listenende, Knöpfe und Hinweise rutschen nicht mehr unter Uhrzeit/Notch oder den Home-Balken. Die Abstände gelten jetzt überall, nicht nur im Editor.
- Anmeldeseite kennt Web-App-Symbol und -Manifest, damit „Zum Home-Bildschirm“ auch von dort das richtige Symbol und den App-Modus bekommt.

## 1.7.0

- Push auf dem Handy: Beim ersten Öffnen auf dem Handy bietet MultiMailClient einmal an, Push-Benachrichtigungen einzuschalten. Auf dem iPhone im Browser erklärt es stattdessen den Weg über „Teilen → Zum Home-Bildschirm“, ohne den iOS kein Push erlaubt.
- Zahl ungelesener Mails am App-Symbol (Web-App auf iPhone und Android) – auch bei geschlossener App, über die Push-Meldungen aktualisiert.
- Einstellungen → Benachrichtigungen zeigt, ob der Abruf im Hintergrund läuft und wann zuletzt. Admins finden dort Webcron-Adresse und PHP-Befehl zum Kopieren – ohne diesen Abruf holt der Server keine Mails, solange MultiMailClient nirgends geöffnet ist, und es gibt keine Push-Meldungen.

## 1.6.6

- Behoben: Verschickte Mails verloren ihre Absätze und brachen beim Empfänger an seltsamen Stellen um. Der Editor lieferte jedes Leerzeichen als geschütztes Leerzeichen (kein Umbruch zwischen Wörtern möglich) und Leerzeilen als leere Absätze ohne Höhe. Beides wird jetzt vor dem Versand gerichtet – auch für geplante Mails und gespeicherte Entwürfe. Bereits verschickte Mails bleiben, wie sie sind.
- Textfassung der Mail (für Programme ohne HTML): nummerierte Listen behalten ihre Nummern statt „-“.

## 1.6.5

- Behoben: Senden brach mit „Cannot access 't' before initialization“ ab, sobald „Senden rückgängig“ eingeschaltet war (Standard). Fehler seit 1.6.0.
- Behoben: Speichern des Claude-API-Schlüssels unter *KI-Schnittstelle* konnte mit einem Skriptfehler abbrechen.

## 1.6.4

- Seitenleiste: Die Gruppierung nach Domain ist jetzt dezent – nur eine kleine graue Beschriftung über aufeinanderfolgenden Konten derselben Domain, ohne Einklappen und Einrückung. Alle Postfächer sind immer sichtbar.
- Reihenfolge der Postfächer direkt in der Seitenleiste ändern: Kontozeile ziehen oder im Kontomenü „Nach oben“/„Nach unten“ (auch per Tastatur und auf dem Handy). Die Seitenleiste hält sich jetzt genau an diese Reihenfolge.

## 1.6.3

- Seitenleiste: Ein Klick auf den Namen eines Postfachs öffnet direkt dessen Posteingang – auch wenn das Postfach eingeklappt ist, ohne es aufzuklappen. Das geöffnete Postfach ist im eingeklappten Zustand hervorgehoben.
- Eingeklappte Postfächer, Domain-Gruppen und „Suchen & Schlagworte“ werden jetzt in den Einstellungen gespeichert statt nur im Browser. Der Zustand bleibt nach dem Leeren des Browsers erhalten und gilt auf allen Geräten.

## 1.6.2

- Behoben: Eigene Ordner (ohne Rolle wie Posteingang oder Papierkorb) wurden seit 1.6.0 leer angezeigt, obwohl die Anzahl stimmte und die Nachrichten abgerufen waren. Betraf auch Ordnerlisten über die MCP-Schnittstelle und Massenaktionen in diesen Ordnern.

## 1.6.1

- Aktualisierung: brach bei neuen Datenbank-Migrationen mit „Duplicate entry … for key 'PRIMARY'“ ab, weil die Fortschrittsanzeige während des Updates parallel dieselben Migrationen anstieß. Während der Wartung migriert jetzt nur noch der Updater, beide Wege teilen sich eine Sperre, und ein bereits eingetragener Stand gilt nicht mehr als Fehler

## 1.6.0

- Passkeys: Anmeldung per Fingerabdruck, Gesicht oder Geräte-PIN (WebAuthn), einrichten unter Einstellungen → Sicherheit; das Passwort mit Zwei-Faktor-Code bleibt als Weg erhalten
- Lernender Spamfilter: „Als Spam verschieben“ und „Kein Spam“ trainieren ihn; neue Post von bekannten Spam-Absendern oder mit sehr spamähnlichem Inhalt landet im Spam-Ordner, eigene Kontakte nie
- Morgen-Mail: jeden Morgen ein Tagesüberblick mit Terminen, wichtiger Post und offenen KI-Freigaben im eigenen Postfach (Cronjob), auf Wunsch mit Einleitung von Claude
- „Wohin damit?“: Ordnervorschlag im Lesebereich aus den bisherigen Ablagen oder von Claude, auch mit neuem Ordner – verschoben wird erst nach dem Klick
- Mails und Editor in eigenem Fenster (Doppelklick in der Liste bzw. Knopf im Editor); das Hauptfenster bleibt auf dem Laufenden
- Signierte und verschlüsselte Mails (S/MIME, PGP) werden erkannt; S/MIME-Signaturen werden geprüft und der Signaturanhang ausgeblendet
- Große Postfächer: mit 100 000 Mails getestet – Listen öffnen sich in Millisekunden statt in einer halben Sekunde, der erste Abgleich bricht nicht mehr ab
- Barrierefreiheit: Sprunglink zum Inhalt, Fokus bleibt in Dialogen, Menüs per Pfeiltasten, Ansagen für Screenreader, beschriftete Felder und Editoren, stärkere Kontraste (hell und dunkel)
- Englische Oberfläche: Einstellungen → Allgemein → Sprache / Language; Deutsch bleibt Standard. Datums- und Zahlenformate folgen der Sprache; einzelne Meldungen des Servers sind noch deutsch
- Neue Bilder im README

## 1.5.0

- Volltextsuche: findet jetzt auch Wörter im Nachrichtentext (MySQL-Volltextindex, Zitate ausgenommen), wird im Hintergrund aufgebaut; bei einer Suche Sortierung nach Relevanz wählbar; Ein- und Ausschalten sowie Neuaufbau unter Einstellungen → Allgemein → Suche
- Neue Suchfilter: älter_als:/neuer_als: (z. B. 6m, 2w), vor:/nach: (Datum), größer:/kleiner: (z. B. 5m, 100k), absender:, ist:unmarkiert – auch auf Englisch; Übersicht aller Filter über das Trichter-Symbol
- Postfach aufräumen: neue Seite mit alten Nachrichten, größten Absendern und größten Nachrichten – gesammelt archivieren oder in den Papierkorb legen
- Offline: je Gerät zuschaltbar, zuletzt geöffnete Listen, Nachrichten und Kalender auch ohne Netz lesen; offline geschriebene Mails warten im Ausgang und gehen automatisch raus, sobald wieder Verbindung besteht
- Serientermine: einzelne Termine einer Serie bearbeiten, verschieben oder absagen („Nur dieser Termin“ / „Die ganze Serie“), Teilnehmende bekommen die Ausnahme als Änderung bzw. Absage
- Freie Zeiten vorschlagen: im Editor über das Kalender-Symbol freie Termine der nächsten Tage auswählen und als Liste einfügen
- Regeln: neue Bedingungen „hat Anhang“ und „Größe“, neue Aktionen „Schlagwort setzen“ und „weiterleiten an“ – Weiterleiten erst nach einmaliger Freigabe mit dem Passwort, höchstens 60 pro Stunde, mit Liste der letzten Weiterleitungen
- Sicherung: übernimmt jetzt auch die Einstellungen für Volltextsuche, Kalender-Erinnerungen und Push per E-Mail
- Der Service-Worker liegt jetzt im Hauptverzeichnis der App (sw.js); bestehende Push-Anmeldungen werden beim nächsten Öffnen automatisch übernommen
- Neue Bilder im README

## 1.4.0

- Kalender: eigene, einmalige Termine in Woche und Tag per Ziehen verschieben (auch auf einen anderen Tag) oder am unteren Rand in der Länge ändern; mit Teilnehmenden auf Wunsch mit Änderungsmail
- Kalender: Erinnerungen – Standard über das Zahnrad, abweichend je Termin; erinnert im geöffneten Programm, per Push und auf Wunsch per Mail an sich selbst, auch bei geschlossenem Browser (Cronjob)
- Kalender: Kalender abonnieren (.ics über https oder webcal), z. B. Feiertage oder Vereinskalender – eigene Farbe, ein- und ausblendbar, nur lesbar, Aktualisierung im Hintergrund
- Termin aus Mail: Claude liest Datum, Uhrzeit, Ort und Thema aus einer Mail und füllt den Termin-Dialog vor; gespeichert wird erst nach Bestätigung
- Web-Push: neue Mails (alle oder nur von bekannten Absendern) und Terminerinnerungen auch bei geschlossenem Browser, Ende-zu-Ende verschlüsselt; Geräteliste und Testnachricht unter Einstellungen → Allgemein
- „Immer so behandeln …“ im Mail-Menü: Regel für Adresse, Domain, Verteiler oder Betreff mit wenigen Klicks, auf Wunsch gleich auf die Posteingänge angewendet
- Postfach-Umzug: ein altes Postfach samt Ordnern, Gelesen-Status, Markierungen und Datum im Hintergrund in ein neues kopieren – unterbrechbar und fortsetzbar
- Adressbuch: vCard-Import und -Export (.vcf)
- Beim Löschen eines Kontos werden jetzt auch seine Termine, automatischen Antworten und laufende Umzüge entfernt

## 1.3.0

- Neu: automatische Antworten je Postfach (Einstellungen → Konten → Automatische Antwort). MultiMailClient verschickt sie selbst beim Abruf per Cronjob – auch bei geschlossener Oberfläche und bei Anbietern ohne Sieve. Mit Betreff-Vorlage ({betreff}), optionalem Zeitraum, Sperrfrist je Absender und den Optionen „nur direkt adressiert“ und „nur bekannte Absender“
- Schutz vor Antwortschleifen: nur neue Post seit dem Einschalten; keine Antworten an Newsletter, Mailinglisten, automatisch erzeugte Mails, noreply-Adressen, Spam oder eigene Adressen; höchstens 30 Antworten pro Stunde; Antworten tragen „Auto-Submitted: auto-replied“
- Die Karte zeigt, wem zuletzt geantwortet wurde, und warnt, wenn zusätzlich die Sieve-Abwesenheitsnotiz eingeschaltet ist
- Datums- und Uhrzeitfelder sehen jetzt aus wie die übrigen Eingabefelder

## 1.2.4

- Kalender überarbeitet: neue Wochen- und Tagesansicht mit Stundenraster, Ganztagszeile, Linie für die aktuelle Uhrzeit und gestaffelten Terminen bei Überschneidungen; Klick in einen freien Bereich legt dort einen Termin an
- Monatsansicht aufgeräumt: Kalenderwochen, Termine mit Farbpunkt und Uhrzeit, Klick auf die Tageszahl öffnet den Tag
- Auf dem Handy: kompakter Monat mit Punkten und Terminliste des gewählten Tags, Blättern per Wischgeste
- Listenansicht mit Datumsspalte, „Heute“/„Morgen“ und Ort bzw. Konto je Termin
- Tastenkürzel im Kalender: ←/→ blättern, h heute, m/w/t/l wechseln die Ansicht

## 1.2.3

- Zum Aktualisieren nach unten ziehen (Smartphone/Tablet): in allen Mail-Listen wird beim Server neu abgerufen und die Liste neu geladen; ebenso in Entwürfen, KI-Freigaben, Anhängen und im Kalender. Greift nur ganz oben in der Liste und stört weder Scrollen noch Wischgesten

## 1.2.2

- Verfassen-Fenster neu gestaltet: Formatierungsleiste als abgerundete Leiste, ruhigere Felder, Betreff als Fenstertitel
- Im Dunkelmodus war ein heller Rahmen um das Textfeld – entfernt
- Am PC: angedockt etwas breiter (720 px), „Groß in der Mitte“ bis 1280 px breit mit abgedunkeltem Hintergrund; die Wahl wird gemerkt
- Auf dem Handy: Formatierung über den Knopf „T“ ein- und ausblenden (als eine waagerecht scrollbare Zeile), Verwerfen oben neben Schließen

## 1.2.1

- Wischgesten auf dem Smartphone überarbeitet: nach links löschen, nach rechts markieren (bzw. Markierung entfernen). Die Richtung steht nach den ersten Millimetern fest, Scrollen löst nichts mehr aus; hinter der Nachricht zeigt eine Farbfläche, was passiert, und ein kurzer schneller Wisch genügt
- Im Papierkorb löscht der Wisch nach links endgültig – mit Rückfrage
- Einstellungen auf dem Handy: Bereich über eine Auswahlliste statt versteckter Reiter, Tabellen (Protokoll, Ordner, Tokens …) als untereinanderstehende Einträge, Knopfzeilen und Listen brechen sauber um
- Eingabefelder im Kontoformular hatten keine Gestaltung

## 1.2.0

- Kalender: Termine aus allen Postfächern in Monats- und Listenansicht, jedes Konto einzeln ausblendbar
- Termineinladungen (Outlook, Google, Apple …) werden erkannt und im Lesebereich als Karte gezeigt; Zusagen, Absagen und „Vielleicht“ gehen als Antwort an den Organisator
- Eigene Termine anlegen und Einladungen verschicken – auch wiederkehrend; Änderungen und Absagen gehen automatisch an die Teilnehmer, Antworten werden eingetragen
- Phishing-Warnung: gefälschte Absender (DMARC/SPF), irreführende Namen, Doppelgänger-Domains und Links, die woanders hinführen als angezeigt
- Absender blockieren: Nachrichten landen künftig direkt im Spam-Ordner (wird bei Bedarf angelegt)
- Schlagworte mit Farben (Taste „t“), werden auf dem Mailserver gespeichert und sind in anderen Programmen sichtbar
- Gespeicherte Suchen in der Seitenleiste, mit Zähler für Ungelesenes
- Anhänge-Übersicht: alle Dateien aus allen Postfächern, durchsuchbar und nach Art gefiltert
- Mail-Vorlagen: Textbausteine mit Betreff und Empfängern
- Speicherplatz des Postfachs (falls vom Server gemeldet), mit Warnung ab 90 %
- Claude: Tagesüberblick über ungelesene Post und anstehende Termine, Mails übersetzen, Antwortvorschläge kennen den Verlauf
- KI-Schnittstelle (MCP): zurückstellen, Schlagworte vergeben, Kontakte suchen, Textbausteine und Termine lesen; einen Versandzeitpunkt darf die KI nur vorschlagen
- Tastenkürzel „g k“ (Kalender) und „g i“ (Posteingang)

## 1.1.0

- Senden rückgängig: einstellbare Wartezeit (Standard 10 Sekunden), in der sich eine gesendete Nachricht zurückholen lässt
- Später senden: „In 1 Stunde“, „Morgen früh“, „Nächste Woche“ oder eigener Zeitpunkt – auch bei geschlossenem Browser (Cronjob)
- Erinnern, falls keine Antwort kommt: die gesendete Nachricht erscheint zum gewählten Zeitpunkt wieder im Posteingang
- Zurückstellen (Snooze): Nachrichten verschwinden bis zu einem Zeitpunkt aus dem Posteingang, auf Wunsch nur, falls bis dahin keine Antwort kommt; neue Ansicht „Zurückgestellt“
- Verlauf: alle Nachrichten einer Unterhaltung über Konten und Ordner hinweg im Lesebereich, Anzahl in der Liste
- Adressbuch, das sich aus gesendeten und empfangenen Mails selbst füllt; Vorschläge nach Häufigkeit, bearbeiten, ergänzen, ausblenden
- Textbausteine mit Kürzel („#kürzel“ + Tab) und Platzhaltern für Vorname, Name und Datum
- Mehrere Signaturen je Konto mit eigener Standard-Signatur für neue Nachrichten und für Antworten, Auswahl beim Schreiben
- Signatur-Baukasten: Felder ausfüllen, das Tabellen-Layout (Logo links, Logo oben, nur Text) entsteht automatisch und bleibt bearbeitbar
- Trennzeile „-- “ je Signatur abschaltbar
- Abwesenheitsnotiz direkt auf dem Mailserver (Sieve), mit Zeitraum; vorhandene Serverfilter bleiben aktiv
- „Anhang vergessen?“-Rückfrage, wenn im Text von einem Anhang die Rede ist
- Drucken und Speichern als PDF aus dem Lesebereich
- Massenaktionen über alle Treffer einer Suche oder Ansicht, nicht nur die geladenen
- Tastenkürzel-Hilfe mit „?“, neue Kürzel „b“ (zurückstellen) und „p“ (drucken)
- Sicherung: Einrichtung ohne Passwörter als Datei herunterladen und auf einem anderen Server einlesen
- Empfängerfeld wandelt Adressen nicht mehr mitten im Tippen um
- Einstellungsseiten nutzen die volle Breite, auch in der kompakten Ansicht

## 1.0.0

- Erste Fassung: mehrere Mailkonten mit eigenen Ordnern und gemeinsamem Posteingang
- Sichere Anzeige von HTML-Mails (Bereinigung, abgeschotteter Rahmen, strenge CSP, externe Bilder blockiert)
- Editor mit Formatierung, Signaturen, Anhängen, Antworten und Weiterleiten
- Mobile Ansicht mit Wischgesten, Dunkelmodus, kompakte Ansicht, Tastenkürzel
- KI-Schnittstelle (MCP): Lesen, Ordnen, Entwürfe – Senden nur nach Freigabe
- Newsletter-Abmeldung per Klick oder durch die KI
- Umformulieren mit Claude im Editor (eigener API-Schlüssel, ganzer Text oder Markierung, rückgängig machbar)
- Zusammenfassen und Antwortvorschläge mit Claude im Lesebereich
- Filterregeln für eingehende Mails (verschieben, als gelesen markieren, markieren), auch nachträglich anwendbar
- Benachrichtigungen bei neuen Mails im Browser, ungelesene Mails im Tab-Titel
- Weitere Absenderadressen (Aliase) je Konto; Antworten gehen von der angeschriebenen Adresse aus
- Farbschema „Wie System“ folgt jetzt überall dem Betriebssystem (vorher war nur die Mail im Lesebereich dunkel)
- Konten mit derselben Domain (info@firma.de, lena@firma.de …) stehen in der Seitenleiste gruppiert, gemeinsam einklappbar mit Summe der ungelesenen Mails
- Signatur-Editor: visuell oder als HTML, mit Logo-Upload (wird eingebettet verschickt); Signatur wechselt mit dem Absenderkonto
- Absätze im Mailtext erscheinen beim Empfänger ohne zusätzliche Leerzeilen
- PDF- und Bildanhänge öffnen sich in einer Vorschau über dem Postfach, mit Blättern, Herunterladen und neuem Tab
- Logos der Absender: das Website-Symbol der Absender-Domain statt Initialen, vom eigenen Server geladen und zwischengespeichert, abschaltbar
- Knopf für die kompakte Ansicht in der Nachrichtenliste, ruhiger Platzhalter für blockierte Bilder
- Zwei-Faktor-Anmeldung, Protokoll, Installationsassistent
- Selbst-Aktualisierung mit Kanalwahl, Wartungsmodus und automatischen Migrationen
