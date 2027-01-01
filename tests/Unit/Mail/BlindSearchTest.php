<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Core\BlindIndex;
use App\Core\Settings;
use App\Core\Vault;
use App\Mail\Contacts;
use App\Mail\MailService;
use App\Mail\SearchIndex;
use App\Mail\Sync;
use Tests\TestCase;

/** Verschlüsselung Stufe 2: Betreff & Co. verschlüsselt gespeichert, gesucht wird über den Blind-Index. */
final class BlindSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Vault::setKey(random_bytes(32));
        Settings::reset();
        SearchIndex::setAvailable(false); // SQLite: ohne FULLTEXT, per LIKE über die Kennungen
        $db = $this->sqlite();
        $db->exec('CREATE TABLE t_settings (`key` TEXT PRIMARY KEY, `value` TEXT)');
        $db->exec('CREATE TABLE t_accounts (id INTEGER PRIMARY KEY, enabled INTEGER, color TEXT, name TEXT)');
        $db->exec('CREATE TABLE t_folders (id INTEGER PRIMARY KEY, account_id INTEGER, role TEXT, name TEXT)');
        $db->exec("CREATE TABLE t_messages (id INTEGER PRIMARY KEY, account_id INTEGER, folder_id INTEGER, thread_key TEXT DEFAULT '',
            sort_at TEXT, received_at TEXT, snoozed_until TEXT, subject TEXT DEFAULT '', from_name TEXT DEFAULT '', from_email TEXT DEFAULT '',
            to_list TEXT, cc_list TEXT, snippet TEXT DEFAULT '', seen INTEGER DEFAULT 0, asks INTEGER DEFAULT 0)");
        $db->exec('CREATE TABLE t_message_text (message_id INTEGER PRIMARY KEY, content TEXT, indexed_at TEXT, kind INTEGER DEFAULT 0)');
        $db->exec('CREATE TABLE t_attachments (id INTEGER PRIMARY KEY, message_id INTEGER, filename TEXT)');
        $db->exec('CREATE TABLE t_contacts (id INTEGER PRIMARY KEY, email TEXT UNIQUE, name TEXT, name_locked INTEGER DEFAULT 0,
            sent_count INTEGER DEFAULT 0, received_count INTEGER DEFAULT 0, last_seen TEXT, hidden INTEGER DEFAULT 0, created_at TEXT, updated_at TEXT)');
        $db->exec("INSERT INTO t_accounts VALUES (1, 1, '#000', 'Konto')");
        $db->exec("INSERT INTO t_folders VALUES (1, 1, 'inbox', 'INBOX')");
    }

    protected function tearDown(): void
    {
        Vault::setKey(null);
        Settings::reset();
        SearchIndex::setAvailable(null);
        parent::tearDown();
    }

    private function add(int $id, string $subject, string $fromName, string $fromEmail, string $to, string $body = '', array $files = []): void
    {
        $db = \App\Core\Database::get();
        $row = [
            'id' => $id, 'account_id' => 1, 'folder_id' => 1, 'sort_at' => "2026-12-0{$id} 10:00:00", 'received_at' => "2026-12-0{$id} 10:00:00",
            'subject' => $subject, 'from_name' => $fromName, 'from_email' => $fromEmail,
            'to_list' => json_encode([['name' => '', 'email' => $to]]), 'cc_list' => '[]', 'snippet' => mb_substr($body, 0, 100),
        ];
        $db->insert('messages', $row);
        foreach ($files as $f) {
            $db->insert('attachments', ['message_id' => $id, 'filename' => $f]);
        }
        SearchIndex::storeHeaders($row);
        if ($body !== '') {
            Settings::set('search_fulltext', true);
            SearchIndex::store($row, null); // ohne geparste Nachricht: die Vorschau als Text
        }
    }

    private function subjects(string $q): array
    {
        [$where, $params] = MailService::searchFilter($q);
        return array_column(\App\Core\Database::get()->all("SELECT m.subject FROM t_messages m WHERE {$where} ORDER BY m.id DESC", $params), 'subject');
    }

    public function testContentIsSealedAndSearchableByWordBeginnings(): void
    {
        $this->add(1, 'Neue Entwürfe für die Brötchentüten', 'Jonas Petersen', 'jonas@hafen.example', 'lena@nordlicht.example', 'Bitte die Druckdaten bis Freitag', ['Entwurf B.pdf']);
        $this->add(2, 'Rechnung Nr. 2026-0815', 'Druckerei Wellenschlag', 'rechnung@wellen.example', 'lena@nordlicht.example');
        $this->add(3, 'Fotos vom Shooting', 'Mira Hoffmann', 'mira@nordlicht.example', 'team@nordlicht.example');

        $db = \App\Core\Database::get();
        // In der Datenbank steht nichts Lesbares mehr (die Abfrage selbst entschlüsselt beim Lesen – daher gezählt)
        self::assertSame(3, (int) $db->value("SELECT COUNT(*) FROM t_messages WHERE subject LIKE '~mmc1:%' AND from_name LIKE '~mmc1:%' AND to_list LIKE '~mmc1:%'"));
        $doc = (string) $db->value('SELECT content FROM t_message_text WHERE message_id = 1');
        self::assertStringNotContainsStringIgnoringCase('brötchen', $doc);
        self::assertStringNotContainsStringIgnoringCase('druckdaten', $doc);
        self::assertMatchesRegularExpression('/^(k[0-9a-f]{16} ?)+$/', $doc);

        // Gelesen wird wieder Klartext
        self::assertSame(['Neue Entwürfe für die Brötchentüten'], $this->subjects('Bröt'));
        self::assertSame(['Neue Entwürfe für die Brötchentüten'], $this->subjects('brötchentüten'));
        self::assertSame(['Neue Entwürfe für die Brötchentüten'], $this->subjects('Druckdaten'));      // ganzes Wort im Text
        self::assertSame([], $this->subjects('Druckd'));                                             // im Text keine Wortanfänge
        self::assertSame(['Neue Entwürfe für die Brötchentüten'], $this->subjects('entwurf pdf'));    // Anhangname
        self::assertSame(['Rechnung Nr. 2026-0815'], $this->subjects('wellenschlag 0815'));
        self::assertSame(['Rechnung Nr. 2026-0815'], $this->subjects('betreff:rechn'));
        self::assertSame([], $this->subjects('betreff:wellenschlag'));                               // nur im Betreff gesucht
        self::assertSame(['Fotos vom Shooting'], $this->subjects('von:Hoffmann'));
        self::assertSame(['Fotos vom Shooting'], $this->subjects('an:team'));
        self::assertSame(['Rechnung Nr. 2026-0815', 'Neue Entwürfe für die Brötchentüten'], $this->subjects('an:lena'));
        self::assertSame(['Neue Entwürfe für die Brötchentüten'], $this->subjects('von:jonas@hafen'));
        self::assertSame([], $this->subjects('gibtsnicht'));
    }

    public function testTokensDependOnKeyAndField(): void
    {
        $a = BlindIndex::token('s', 'angebot');
        self::assertNotSame($a, BlindIndex::token('f', 'angebot'));
        $id = BlindIndex::keyId();
        Vault::setKey(random_bytes(32));
        self::assertNotSame($a, BlindIndex::token('s', 'angebot'));
        self::assertNotSame($id, BlindIndex::keyId());
        self::assertSame([['k' . substr(hash_hmac('sha256', "s\0angebot", (string) Vault::subkey('blind index v1')), 0, 16)]], BlindIndex::queryGroups('Angebot', ['s'], false));
    }

    public function testKeyChangeDropsOldTokens(): void
    {
        $this->add(1, 'Angebot Gartenbau', 'Anna', 'anna@garten.example', 'lena@nordlicht.example');
        SearchIndex::checkKey();
        Vault::setKey(random_bytes(32));
        SearchIndex::checkKey();
        self::assertSame(0, (int) \App\Core\Database::get()->value('SELECT COUNT(*) FROM t_message_text'));
    }

    public function testAsksQuestionLooksBeforeTheQuote(): void
    {
        self::assertTrue(Sync::asksQuestion('Passt dir Dienstag?'));
        self::assertFalse(Sync::asksQuestion('Danke, erledigt. Am Mo schrieb Max: Passt Dienstag?'));
        self::assertFalse(Sync::asksQuestion('Thanks. On Mon Max wrote: ok?'));
        self::assertFalse(Sync::asksQuestion('Alles klar.'));
    }

    public function testContactSuggestionsWithSealedNames(): void
    {
        $db = \App\Core\Database::get();
        $db->insert('contacts', ['email' => 'jonas@hafen.example', 'name' => 'Jonas Petersen', 'received_count' => 3]);
        $db->insert('contacts', ['email' => 'mira@nordlicht.example', 'name' => 'Mira Hoffmann', 'sent_count' => 1]);
        self::assertSame(2, (int) $db->value("SELECT COUNT(*) FROM t_contacts WHERE name LIKE '~mmc1:%'"));
        self::assertSame([['email' => 'mira@nordlicht.example', 'name' => 'Mira Hoffmann']], Contacts::suggest('hoff'));
        self::assertSame('jonas@hafen.example', Contacts::suggest('Pet')[0]['email']);
        self::assertSame(2, Contacts::list('')['total']);
    }
}
