# Änderungsprotokoll

Neueste Version zuerst. Jede Version bekommt einen Abschnitt `## MAJOR.MINOR.PATCH` mit kurzen Stichpunkten.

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
