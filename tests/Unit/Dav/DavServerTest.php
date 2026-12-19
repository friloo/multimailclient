<?php
declare(strict_types=1);

namespace Tests\Unit\Dav;

use App\Contacts\AddressBook;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Dav\CalendarStore;
use App\Dav\DevicePasswords;
use App\Dav\Server;
use App\Dav\Xml;
use Tests\TestCase;

/** CalDAV/CardDAV: Anmeldung, Abfragen, Ablegen vom Telefon, Einladungen, Adressbuch. */
final class DavServerTest extends TestCase
{
    private string $pw = '';

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->sqlite();
        $db->exec('CREATE TABLE t_settings ("key" TEXT PRIMARY KEY, "value" TEXT)');
        $db->exec("CREATE TABLE t_users (id INTEGER PRIMARY KEY, username TEXT, password_hash TEXT DEFAULT '', is_admin INTEGER DEFAULT 1)");
        $db->exec("CREATE TABLE t_accounts (id INTEGER PRIMARY KEY, enabled INTEGER, color TEXT, name TEXT, email TEXT, display_name TEXT DEFAULT '', aliases TEXT,
            sort_order INTEGER DEFAULT 0, smtp_host TEXT DEFAULT '', smtp_port INTEGER DEFAULT 1, smtp_security TEXT DEFAULT 'none', smtp_user TEXT DEFAULT '',
            smtp_pass_enc TEXT DEFAULT '', verify_cert INTEGER DEFAULT 1, save_sent INTEGER DEFAULT 0)");
        $db->exec("CREATE TABLE t_events (id INTEGER PRIMARY KEY, account_id INTEGER, uid TEXT, recurrence_id TEXT DEFAULT '', source TEXT DEFAULT 'invite',
            message_id INTEGER, summary TEXT DEFAULT '', location TEXT DEFAULT '', description TEXT, url TEXT DEFAULT '', start_at TEXT, end_at TEXT,
            all_day INTEGER DEFAULT 0, tzid TEXT DEFAULT '', rrule TEXT DEFAULT '', exdates TEXT, organizer_email TEXT DEFAULT '', organizer_name TEXT DEFAULT '',
            attendees TEXT, status TEXT DEFAULT 'CONFIRMED', my_partstat TEXT DEFAULT '', sequence INTEGER DEFAULT 0, hidden INTEGER DEFAULT 0,
            created_at TEXT, updated_at TEXT, reminder_min INTEGER, sub_id INTEGER, UNIQUE (account_id, uid, recurrence_id))");
        $db->exec("CREATE TABLE t_cal_objects (id INTEGER PRIMARY KEY, account_id INTEGER, uri TEXT, uid TEXT, data TEXT, fingerprint TEXT DEFAULT '',
            etag TEXT DEFAULT '', updated_at TEXT, UNIQUE (account_id, uri))");
        $db->exec("CREATE TABLE t_address_cards (id INTEGER PRIMARY KEY, uid TEXT, uri TEXT UNIQUE, vcard TEXT, fn TEXT DEFAULT '', sort_key TEXT DEFAULT '',
            org TEXT DEFAULT '', emails TEXT DEFAULT '', phones TEXT DEFAULT '', birthday TEXT DEFAULT '', has_photo INTEGER DEFAULT 0, etag TEXT,
            created_at TEXT, updated_at TEXT)");
        $db->exec('CREATE TABLE t_dav_passwords (id INTEGER PRIMARY KEY, user_id INTEGER, name TEXT, hash TEXT, last_used_at TEXT, last_ip TEXT, created_at TEXT)');
        $db->exec('CREATE TABLE t_login_attempts (id INTEGER PRIMARY KEY, ip TEXT, success INTEGER, created_at TEXT)');
        $db->exec('CREATE TABLE t_audit_log (id INTEGER PRIMARY KEY, created_at TEXT, actor TEXT, action TEXT, details TEXT, ip TEXT)');
        Settings::reset();
        Settings::set('timezone', 'Europe/Berlin');
        $db->insert('users', ['id' => 1, 'username' => 'lena']);
        $db->insert('accounts', ['id' => 1, 'enabled' => 1, 'color' => '#22c55e', 'name' => 'Büro', 'email' => 'lena@firma.example',
            'aliases' => json_encode([['name' => '', 'email' => 'info@firma.example']])]);
        $db->insert('accounts', ['id' => 2, 'enabled' => 1, 'color' => '#3b82f6', 'name' => 'Privat', 'email' => 'lena@privat.example', 'sort_order' => 1]);
        $db->insert('accounts', ['id' => 3, 'enabled' => 0, 'color' => '#000000', 'name' => 'Alt', 'email' => 'alt@example.org', 'sort_order' => 2]);
        $this->pw = DevicePasswords::create(1, 'iPhone')['password'];
        CalendarStore::forget();
    }

    protected function tearDown(): void
    {
        Settings::reset();
        CalendarStore::forget();
        parent::tearDown();
    }

    private function dav(string $method, string $path, string $body = '', array $headers = [], ?string $password = null, string $base = ''): Response
    {
        $h = ['authorization' => 'Basic ' . base64_encode('lena:' . ($password ?? $this->pw))];
        foreach ($headers as $k => $v) {
            $h[strtolower($k)] = $v;
        }
        $req = new Request($method, '/' . trim($path, '/'), $base, [], [], $h, ['REMOTE_ADDR' => '203.0.113.5'], [], $body);
        CalendarStore::forget();
        return (new Server($req))->handle();
    }

    private function propfind(string $path, array $props, string $depth = '0'): \DOMXPath
    {
        $p = '';
        foreach ($props as $x) {
            [$ns, $name] = Xml::split($x);
            $p .= '<x:' . $name . ' xmlns:x="' . $ns . '"/>';
        }
        $r = $this->dav('PROPFIND', $path, '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop>' . $p . '</d:prop></d:propfind>', ['Depth' => $depth]);
        self::assertSame(207, $r->status(), $r->body());
        return $this->xpath($r->body());
    }

    private function xpath(string $xml): \DOMXPath
    {
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($xml), $xml);
        $x = new \DOMXPath($doc);
        $x->registerNamespace('d', 'DAV:');
        $x->registerNamespace('c', 'urn:ietf:params:xml:ns:caldav');
        $x->registerNamespace('card', 'urn:ietf:params:xml:ns:carddav');
        $x->registerNamespace('cs', 'http://calendarserver.org/ns/');
        $x->registerNamespace('ical', 'http://apple.com/ns/ical/');
        return $x;
    }

    private static function iphoneEvent(string $uid, string $summary = 'Zahnarzt', string $alarm = "BEGIN:VALARM\r\nTRIGGER:-PT30M\r\nACTION:DISPLAY\r\nDESCRIPTION:Reminder\r\nEND:VALARM\r\n"): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Apple Inc.//iPhone OS 18.1//EN\r\nBEGIN:VEVENT\r\nUID:{$uid}\r\n"
            . "DTSTART;TZID=Europe/Berlin:20260706T100000\r\nDTEND;TZID=Europe/Berlin:20260706T110000\r\nSUMMARY:{$summary}\r\n"
            . "X-APPLE-TRAVEL-ADVISORY-BEHAVIOR:AUTOMATIC\r\nDTSTAMP:20261219T100000Z\r\nSEQUENCE:0\r\n{$alarm}END:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    public function testAuthenticationNeedsDevicePassword(): void
    {
        $r = $this->dav('PROPFIND', '/dav', '', ['Depth' => '0'], 'falsch');
        self::assertSame(401, $r->status());
        self::assertStringContainsString('Basic realm=', (string) $r->getHeader('WWW-Authenticate'));
        $req = new Request('PROPFIND', '/dav', '', [], [], [], ['REMOTE_ADDR' => '203.0.113.5']);
        self::assertSame(401, (new Server($req))->handle()->status());
        // Gruppierung und Großschreibung beim Abtippen sind egal
        self::assertSame(207, $this->dav('PROPFIND', '/dav', '', ['Depth' => '0'], strtoupper(str_replace('-', ' ', $this->pw)))->status());
        self::assertNotNull(Database::get()->value('SELECT last_used_at FROM t_dav_passwords'));
        // OPTIONS ohne Anmeldung, mit DAV-Fähigkeiten
        $o = (new Server(new Request('OPTIONS', '/dav', '', [], [], [], [])))->handle();
        self::assertStringContainsString('calendar-access', (string) $o->getHeader('DAV'));
        self::assertStringContainsString('addressbook', (string) $o->getHeader('DAV'));
    }

    public function testRevokedPasswordStopsWorking(): void
    {
        $id = (int) Database::get()->value('SELECT id FROM t_dav_passwords');
        DevicePasswords::revoke(1, $id);
        self::assertSame(401, $this->dav('PROPFIND', '/dav', '', ['Depth' => '0'])->status());
        self::assertSame(19, strlen(DevicePasswords::generate()));
    }

    public function testDiscoveryFromRootToCollections(): void
    {
        $x = $this->propfind('/', [Xml::D . 'current-user-principal']);
        self::assertSame('/dav/principal/', $x->evaluate('string(//d:current-user-principal/d:href)'));

        $x = $this->propfind('/dav/principal', [Xml::C . 'calendar-home-set', Xml::CARD . 'addressbook-home-set', Xml::C . 'calendar-user-address-set', Xml::D . 'displayname']);
        self::assertSame('/dav/calendars/', $x->evaluate('string(//c:calendar-home-set/d:href)'));
        self::assertSame('/dav/addressbooks/', $x->evaluate('string(//card:addressbook-home-set/d:href)'));
        $addr = array_map(static fn ($n) => $n->textContent, iterator_to_array($x->query('//c:calendar-user-address-set/d:href')));
        self::assertContains('mailto:lena@firma.example', $addr);
        self::assertContains('mailto:info@firma.example', $addr, 'Aliase zählen als eigene Adressen');
        self::assertNotContains('mailto:alt@example.org', $addr, 'abgeschaltete Postfächer nicht');

        // Ein Kalender je eingeschaltetem Postfach, mit Farbe
        $x = $this->propfind('/dav/calendars', [Xml::D . 'resourcetype', Xml::D . 'displayname', Xml::ICAL . 'calendar-color', Xml::C . 'supported-calendar-component-set'], '1');
        self::assertSame(2, (int) $x->evaluate('count(//d:response[.//c:calendar])'));
        self::assertSame('#22C55EFF', $x->evaluate('string(//d:response[d:href="/dav/calendars/1/"]//ical:calendar-color)'));
        self::assertSame('Büro', $x->evaluate('string(//d:response[d:href="/dav/calendars/1/"]//d:displayname)'));
        self::assertSame('VEVENT', $x->evaluate('string(//d:response[d:href="/dav/calendars/1/"]//c:comp/@name)'));

        // Unterverzeichnis-Installation: hrefs mit Basis-Pfad
        $r = $this->dav('PROPFIND', '/dav/addressbooks', '', ['Depth' => '1'], null, '/mail');
        self::assertStringContainsString('<d:href>/mail/dav/addressbooks/contacts/</d:href>', $r->body());
        self::assertSame(404, $this->dav('PROPFIND', '/dav/calendars/3', '', ['Depth' => '0'])->status());
        self::assertSame(301, Server::wellKnown(new Request('PROPFIND', '/.well-known/caldav', '/mail', [], [], [], []))->status());
    }

    public function testPhoneCreatesEventAndKeepsItsOriginal(): void
    {
        $ics = self::iphoneEvent('A1B2-C3');
        $r = $this->dav('PUT', '/dav/calendars/1/A1B2-C3.ics', $ics, ['If-None-Match' => '*']);
        self::assertSame(201, $r->status(), $r->body());
        self::assertSame('"' . md5($ics) . '"', $r->getHeader('ETag'));
        $row = Database::get()->one('SELECT * FROM t_events WHERE uid = :u', ['u' => 'A1B2-C3']);
        self::assertSame('own', $row['source']);
        self::assertSame('2026-07-06 08:00:00', $row['start_at'], 'Sommerzeit: 10 Uhr Berlin = 8 Uhr UTC');
        self::assertSame('Europe/Berlin', $row['tzid']);
        self::assertSame(30, (int) $row['reminder_min']);

        // Unverändert zurück (Zusatzfelder des Telefons bleiben)
        $g = $this->dav('GET', '/dav/calendars/1/A1B2-C3.ics');
        self::assertSame($ics, $g->body());
        // Zweites Anlegen mit derselben Adresse → 412, falsches If-Match → 412
        self::assertSame(412, $this->dav('PUT', '/dav/calendars/1/A1B2-C3.ics', $ics, ['If-None-Match' => '*'])->status());
        self::assertSame(412, $this->dav('PUT', '/dav/calendars/1/A1B2-C3.ics', $ics, ['If-Match' => '"nope"'])->status());
        // Gleiche UID unter anderer Adresse → no-uid-conflict
        $c = $this->dav('PUT', '/dav/calendars/1/anders.ics', $ics);
        self::assertSame(403, $c->status());
        self::assertStringContainsString('no-uid-conflict', $c->body());

        // Änderung in MultiMailClient → Gerät bekommt den neuen Stand (neues ETag, erzeugte Daten)
        $ctag = $this->propfind('/dav/calendars/1', [Xml::CS . 'getctag'])->evaluate('string(//cs:getctag)');
        Database::get()->update('events', ['summary' => 'Zahnarzt (verlegt)', 'updated_at' => '2026-12-19 12:00:00'], 'uid = :u', ['u' => 'A1B2-C3']);
        $g2 = $this->dav('GET', '/dav/calendars/1/A1B2-C3.ics');
        self::assertStringContainsString('SUMMARY:Zahnarzt (verlegt)', $g2->body());
        self::assertStringContainsString('DTSTART;TZID=Europe/Berlin:20260706T100000', $g2->body());
        self::assertStringContainsString('TRIGGER:-PT30M', $g2->body());
        self::assertNotSame($g->getHeader('ETag'), $g2->getHeader('ETag'));
        self::assertNotSame($ctag, $this->propfind('/dav/calendars/1', [Xml::CS . 'getctag'])->evaluate('string(//cs:getctag)'));

        // Telefon schickt Änderung ohne Erinnerung → keine Erinnerung
        $u = $this->dav('PUT', '/dav/calendars/1/A1B2-C3.ics', self::iphoneEvent('A1B2-C3', 'Zahnarzt', ''), ['If-Match' => (string) $g2->getHeader('ETag')]);
        self::assertSame(204, $u->status(), $u->body());
        self::assertSame(-1, (int) Database::get()->value('SELECT reminder_min FROM t_events WHERE uid = :u', ['u' => 'A1B2-C3']));

        // Löschen
        self::assertSame(204, $this->dav('DELETE', '/dav/calendars/1/A1B2-C3.ics')->status());
        self::assertSame(0, (int) Database::get()->value('SELECT COUNT(*) FROM t_events'));
        self::assertSame(0, (int) Database::get()->value('SELECT COUNT(*) FROM t_cal_objects'));
        self::assertSame(404, $this->dav('GET', '/dav/calendars/1/A1B2-C3.ics')->status());
    }

    public function testReportsMultigetAndTimeRange(): void
    {
        $this->dav('PUT', '/dav/calendars/1/a.ics', self::iphoneEvent('a'));
        $db = Database::get();
        $db->insert('events', ['account_id' => 1, 'uid' => 'serie@x', 'source' => 'own', 'summary' => 'Jour fixe', 'start_at' => '2026-01-05 08:00:00',
            'end_at' => '2026-01-05 09:00:00', 'tzid' => 'Europe/Berlin', 'rrule' => 'FREQ=WEEKLY;UNTIL=20261231', 'exdates' => json_encode(['2026-01-12 08:00:00']),
            'attendees' => '[]', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $db->insert('events', ['account_id' => 1, 'uid' => 'alt@x', 'source' => 'own', 'summary' => 'Vorbei', 'start_at' => '2025-03-01 00:00:00',
            'end_at' => '2025-03-02 00:00:00', 'all_day' => 1, 'attendees' => '[]', 'reminder_min' => 1440, 'created_at' => '2025-01-01 00:00:00', 'updated_at' => '2025-01-01 00:00:00']);

        $q = '<?xml version="1.0"?><c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><d:getetag/></d:prop>'
            . '<c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT"><c:time-range start="20260601T000000Z" end="20260801T000000Z"/></c:comp-filter></c:comp-filter></c:filter></c:calendar-query>';
        $x = $this->xpath($this->dav('REPORT', '/dav/calendars/1', $q, ['Depth' => '1'])->body());
        $hrefs = array_map(static fn ($n) => $n->textContent, iterator_to_array($x->query('//d:response/d:href')));
        sort($hrefs);
        self::assertSame(['/dav/calendars/1/a.ics', '/dav/calendars/1/serie@x.ics'], $hrefs, 'Serie immer, vergangener Termin nicht');

        // Aufgaben gibt es nicht
        $todo = str_replace('name="VEVENT"', 'name="VTODO"', $q);
        self::assertSame(0, (int) $this->xpath($this->dav('REPORT', '/dav/calendars/1', $todo)->body())->evaluate('count(//d:response)'));

        $m = '<?xml version="1.0"?><c:calendar-multiget xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop><d:getetag/><c:calendar-data/></d:prop>'
            . '<d:href>/dav/calendars/1/serie@x.ics</d:href><d:href>/dav/calendars/1/alt@x.ics</d:href><d:href>/dav/calendars/1/gibtsnicht.ics</d:href></c:calendar-multiget>';
        $x = $this->xpath($this->dav('REPORT', '/dav/calendars/1', $m)->body());
        $serie = $x->evaluate('string(//d:response[d:href="/dav/calendars/1/serie@x.ics"]//c:calendar-data)');
        self::assertStringContainsString("DTSTART;TZID=Europe/Berlin:20260105T090000", $serie);
        self::assertStringContainsString('RRULE:FREQ=WEEKLY;UNTIL=20261231T225959Z', $serie, 'UNTIL als UTC passend zur Zeitzone');
        self::assertStringContainsString('EXDATE;TZID=Europe/Berlin:20260112T090000', $serie);
        self::assertStringContainsString('BEGIN:VTIMEZONE', $serie);
        self::assertStringContainsString('BYDAY=-1SU', $serie);
        $alt = $x->evaluate('string(//d:response[d:href="/dav/calendars/1/alt@x.ics"]//c:calendar-data)');
        self::assertStringContainsString('DTSTART;VALUE=DATE:20250301', $alt);
        self::assertStringContainsString('TRIGGER:-PT960M', $alt, 'ganztägig, einen Tag vorher um 8 Uhr');
        self::assertSame('HTTP/1.1 404 Not Found', $x->evaluate('string(//d:response[d:href="/dav/calendars/1/gibtsnicht.ics"]/d:status)'));
    }

    public function testInvitationsCanBeAnsweredAndHidden(): void
    {
        $db = Database::get();
        $db->insert('events', ['account_id' => 1, 'uid' => 'einladung@extern', 'source' => 'invite', 'summary' => 'Abstimmung',
            'start_at' => '2026-12-28 09:00:00', 'end_at' => '2026-12-28 10:00:00', 'tzid' => 'Europe/Berlin', 'organizer_email' => 'chef@extern.example',
            'attendees' => json_encode([['email' => 'info@firma.example', 'name' => 'Lena', 'partstat' => 'NEEDS-ACTION', 'role' => 'REQ-PARTICIPANT']]),
            'created_at' => '2026-12-19 08:00:00', 'updated_at' => '2026-12-19 08:00:00']);
        $g = $this->dav('GET', '/dav/calendars/1/einladung@extern.ics');
        self::assertSame(200, $g->status());
        self::assertStringContainsString('ORGANIZER:mailto:chef@extern.example', $g->body());
        // Telefon sagt zu: Inhalt bleibt, nur die Antwort wird übernommen (Versand scheitert hier ohne SMTP, wird aber gemerkt)
        $unfolded = (string) preg_replace("/\r\n[ \t]/", '', $g->body());
        $answer = str_replace(['PARTSTAT=NEEDS-ACTION', 'SUMMARY:Abstimmung'], ['PARTSTAT=ACCEPTED', 'SUMMARY:Umbenannt'], $unfolded);
        self::assertStringContainsString('PARTSTAT=ACCEPTED', $answer);
        $p = $this->dav('PUT', '/dav/calendars/1/einladung@extern.ics', $answer, ['If-Match' => (string) $g->getHeader('ETag')]);
        self::assertSame(204, $p->status(), $p->body());
        self::assertNull($p->getHeader('ETag'), 'geändert gespeichert → kein ETag, Gerät lädt neu');
        $row = $db->one('SELECT * FROM t_events WHERE uid = :u', ['u' => 'einladung@extern']);
        self::assertSame('ACCEPTED', $row['my_partstat']);
        self::assertSame('Abstimmung', $row['summary']);
        self::assertStringContainsString('PARTSTAT=ACCEPTED:mailto:info@firma.example', (string) preg_replace("/\r\n[ \t]/", '', $this->dav('GET', '/dav/calendars/1/einladung@extern.ics')->body()));

        // Löschen blendet nur aus
        self::assertSame(204, $this->dav('DELETE', '/dav/calendars/1/einladung@extern.ics')->status());
        self::assertSame(1, (int) $db->value('SELECT hidden FROM t_events WHERE uid = :u', ['u' => 'einladung@extern']));
        self::assertSame(404, $this->dav('GET', '/dav/calendars/1/einladung@extern.ics')->status());
    }

    public function testMoveBetweenCalendars(): void
    {
        $this->dav('PUT', '/dav/calendars/1/m.ics', self::iphoneEvent('m'));
        $r = $this->dav('MOVE', '/dav/calendars/1/m.ics', '', ['Destination' => 'https://mail.example.org/dav/calendars/2/m.ics']);
        self::assertSame(201, $r->status(), $r->body());
        self::assertSame(2, (int) Database::get()->value('SELECT account_id FROM t_events WHERE uid = :u', ['u' => 'm']));
        self::assertSame(404, $this->dav('GET', '/dav/calendars/1/m.ics')->status());
        self::assertSame(self::iphoneEvent('m'), $this->dav('GET', '/dav/calendars/2/m.ics')->body());
    }

    public function testAddressBookRoundTrip(): void
    {
        $card = "BEGIN:VCARD\r\nVERSION:3.0\r\nPRODID:-//Apple Inc.//iPhone OS 18.1//EN\r\nN:Krüger;Tobias;;;\r\nFN:Tobias Krüger\r\n"
            . "item1.EMAIL;type=INTERNET;type=pref:t.krueger@fahrradwerk.example\r\nitem1.X-ABLabel:Werkstatt\r\nTEL;type=CELL:+49 170 1111111\r\n"
            . "X-SOCIALPROFILE;type=twitter:https://example.org/tk\r\nUID:card-1\r\nEND:VCARD\r\n";
        $ctag = $this->propfind('/dav/addressbooks/contacts', [Xml::CS . 'getctag'])->evaluate('string(//cs:getctag)');
        $r = $this->dav('PUT', '/dav/addressbooks/contacts/card-1.vcf', $card, ['If-None-Match' => '*']);
        self::assertSame(201, $r->status(), $r->body());
        self::assertSame('"' . md5($card) . '"', $r->getHeader('ETag'));
        self::assertNotSame($ctag, $this->propfind('/dav/addressbooks/contacts', [Xml::CS . 'getctag'])->evaluate('string(//cs:getctag)'));

        $row = AddressBook::findByUri('card-1.vcf');
        self::assertSame('Tobias Krüger', $row['fn']);
        self::assertSame('t.krueger@fahrradwerk.example', $row['emails']);
        self::assertSame($card, $this->dav('GET', '/dav/addressbooks/contacts/card-1.vcf')->body());
        // Suche (auch für die KI-Schnittstelle): Nummern mit Leerzeichen bleiben ganz
        self::assertSame('+49 170 1111111', AddressBook::list('1111')['items'][0]['phone']);
        $hit = AddressBook::search('krüger')[0];
        self::assertSame(['t.krueger@fahrradwerk.example'], $hit['emails']);
        self::assertSame(['+49 170 1111111'], $hit['telefon']);

        // In der Oberfläche bearbeitet → das Gerät bekommt die neue Fassung, Unbekanntes bleibt
        $pub = AddressBook::toPublic($row);
        $pub['phones'][] = ['label' => 'work', 'value' => '0521 123'];
        AddressBook::update((int) $row['id'], $pub);
        $m = '<?xml version="1.0"?><card:addressbook-multiget xmlns:d="DAV:" xmlns:card="urn:ietf:params:xml:ns:carddav"><d:prop><d:getetag/><card:address-data/></d:prop>'
            . '<d:href>/dav/addressbooks/contacts/card-1.vcf</d:href></card:addressbook-multiget>';
        $data = $this->xpath($this->dav('REPORT', '/dav/addressbooks/contacts', $m)->body())->evaluate('string(//card:address-data)');
        self::assertStringContainsString('0521 123', $data);
        self::assertStringContainsString('X-SOCIALPROFILE', $data);
        self::assertStringContainsString('X-ABLabel:Werkstatt', $data);

        $x = $this->propfind('/dav/addressbooks/contacts', [Xml::D . 'getetag'], '1');
        self::assertSame(2, (int) $x->evaluate('count(//d:response)'));
        self::assertSame(415, $this->dav('PUT', '/dav/addressbooks/contacts/x.vcf', 'kein vcard')->status());
        self::assertSame(204, $this->dav('DELETE', '/dav/addressbooks/contacts/card-1.vcf')->status());
        self::assertNull(AddressBook::findByUri('card-1.vcf'));
    }

    public function testAlarmMapping(): void
    {
        $a = CalendarStore::alarms("BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:x\r\nBEGIN:VALARM\r\nACTION:NONE\r\nTRIGGER;VALUE=DATE-TIME:19760401T005545Z\r\nEND:VALARM\r\n"
            . "BEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER:-P1DT15H\r\nEND:VALARM\r\nEND:VEVENT\r\nBEGIN:VEVENT\r\nUID:x\r\nRECURRENCE-ID:20260105T080000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n", 'Europe/Berlin');
        self::assertSame(['' => -2340], $a, 'ACTION:NONE (Apple „keine“) zählt nicht');
        self::assertSame(2880, CalendarStore::reminderFromAlarm($a, '', true));
        self::assertSame(2340, CalendarStore::reminderFromAlarm($a, '', false));
        self::assertSame(-1, CalendarStore::reminderFromAlarm($a, '2026-01-05 08:00:00', false));
        self::assertSame(0, CalendarStore::reminderFromAlarm(['' => 540], '', true), 'am Tag selbst');
        self::assertNull(CalendarStore::reminderFromAlarm(['' => null], '', false));
    }

    public function testRejectsEntitiesAndUnsupportedRequests(): void
    {
        $evil = '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><d:propfind xmlns:d="DAV:"><d:prop><d:displayname/></d:prop></d:propfind>';
        self::assertSame(400, $this->dav('PROPFIND', '/dav', $evil)->status());
        self::assertSame(403, $this->dav('MKCALENDAR', '/dav/calendars/neu')->status());
        $sync = '<?xml version="1.0"?><d:sync-collection xmlns:d="DAV:"><d:sync-token/><d:prop><d:getetag/></d:prop></d:sync-collection>';
        self::assertSame(403, $this->dav('REPORT', '/dav/calendars/1', $sync)->status());
        self::assertSame(400, $this->dav('PUT', '/dav/calendars/1/.hidden.ics', self::iphoneEvent('h'))->status());
        self::assertSame(415, $this->dav('PUT', '/dav/calendars/1/k.ics', 'hallo')->status());
    }
}
