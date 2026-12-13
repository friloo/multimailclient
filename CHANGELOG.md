# Änderungsprotokoll

Neueste Version zuerst. Jede Version bekommt einen Abschnitt `## MAJOR.MINOR.PATCH` mit kurzen Stichpunkten.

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
