<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Mail\MailService;
use Tests\TestCase;

/** „Wartet auf mich“: unbeantwortete Mails von Menschen, älteste zuerst. */
final class WaitingViewTest extends TestCase
{
    public function testOnlyUnansweredMailsFromPeopleOldestFirst(): void
    {
        $db = $this->sqlite();
        $db->exec("CREATE TABLE t_accounts (id INTEGER PRIMARY KEY, enabled INTEGER, color TEXT, name TEXT, email TEXT, aliases TEXT, sort_order INTEGER DEFAULT 0)");
        $db->exec('CREATE TABLE t_folders (id INTEGER PRIMARY KEY, account_id INTEGER, role TEXT, name TEXT)');
        $db->exec("CREATE TABLE t_messages (id INTEGER PRIMARY KEY, account_id INTEGER, folder_id INTEGER, thread_key TEXT DEFAULT '',
            sort_at TEXT, snoozed_until TEXT, subject TEXT DEFAULT '', from_email TEXT DEFAULT '', answered INTEGER DEFAULT 0,
            is_newsletter INTEGER DEFAULT 0, auto_submitted INTEGER DEFAULT 0, list_id TEXT DEFAULT '', from_name TEXT DEFAULT '',
            to_list TEXT DEFAULT '[]', snippet TEXT DEFAULT '', sent_at TEXT, received_at TEXT, seen INTEGER DEFAULT 0, flagged INTEGER DEFAULT 0,
            has_attachments INTEGER DEFAULT 0, size INTEGER DEFAULT 0, resurfaced_at TEXT, keywords TEXT DEFAULT '', reply_dismissed INTEGER DEFAULT 0)");
        $db->exec("INSERT INTO t_accounts VALUES (1, 1, '#000', 'Konto', 'ich@example.org', '[{\"name\":\"\",\"email\":\"info@example.org\"}]', 0)");
        $db->exec("INSERT INTO t_folders VALUES (1, 1, 'inbox', 'INBOX'), (2, 1, 'sent', 'Gesendet'), (3, 1, 'trash', 'Papierkorb')");
        $d = static fn (int $days) => gmdate('Y-m-d H:i:s', time() - $days * 86400);
        $rows = [
            // id, folder, thread, tage alt, absender, answered, newsletter, auto, list_id
            [1, 1, 't1', 3, 'anna@example.com', 0, 0, 0, ''],       // wartet
            [2, 1, 't2', 5, 'bernd@example.com', 0, 0, 0, ''],      // wartet, älter → zuerst
            [3, 1, 't3', 2, 'carla@example.com', 1, 0, 0, ''],      // beantwortet
            [4, 1, 't4', 2, 'news@shop.example', 0, 1, 0, ''],      // Newsletter
            [5, 1, 't5', 2, 'robot@example.com', 0, 0, 1, ''],      // automatisch
            [6, 1, 't6', 2, 'noreply@example.com', 0, 0, 0, ''],    // noreply
            [7, 1, 't7', 2, 'liste@example.com', 0, 0, 0, 'liste'], // Verteiler
            [8, 1, 't8', 2, 'INFO@example.org', 0, 0, 0, ''],       // eigener Alias
            [9, 1, 't9', 40, 'alt@example.com', 0, 0, 0, ''],       // zu alt
            [10, 1, 't10', 4, 'dora@example.com', 0, 0, 0, ''],     // danach eigene Antwort im Gesendet-Ordner
            [11, 2, 't10', 3, 'ich@example.org', 0, 0, 0, ''],
            [12, 1, 't12', 6, 'emil@example.com', 0, 0, 0, ''],     // ältere Mail im Verlauf: nur die jüngste zählt
            [13, 1, 't12', 1, 'emil@example.com', 0, 0, 0, ''],
            [14, 1, 't14', 4, 'fritz@example.com', 0, 0, 0, ''],    // spätere Nachricht nur im Papierkorb → wartet weiter
            [15, 3, 't14', 3, 'ich@example.org', 0, 0, 0, ''],
            [16, 2, 't16', 2, 'ich@example.org', 0, 0, 0, ''],      // eigene gesendete Mail
        ];
        $cols = ['id', 'folder_id', 'thread_key', 'sort_at', 'from_email', 'answered', 'is_newsletter', 'auto_submitted', 'list_id'];
        foreach ($rows as $r) {
            $r[3] = $d($r[3]);
            $db->insert('messages', ['account_id' => 1] + array_combine($cols, $r));
        }

        $ms = new MailService();
        $items = $ms->list('waiting', '', 50, 0)['items'];
        self::assertSame([2, 14, 1, 13], array_column($items, 'id'));
        self::assertSame(4, $ms->countView('waiting'));
        self::assertSame(['ich@example.org', 'info@example.org'], MailService::ownAddresses());
    }

    public function testNoReplyNeededRemovesMailUntilANewMessageArrives(): void
    {
        $this->testOnlyUnansweredMailsFromPeopleOldestFirst();
        $ms = new MailService();
        // „Keine Antwort nötig“ für Bernd und Fritz – sie bleiben im Posteingang, aber nicht mehr in der Ansicht
        self::assertSame(2, $ms->setReplyDismissed([2, 14], true));
        self::assertSame([1, 13], array_column($ms->list('waiting', '', 50, 0)['items'], 'id'));
        self::assertSame(2, $ms->countView('waiting'));
        self::assertContains(2, array_column($ms->list('inbox', '', 50, 0)['items'], 'id'));
        $bernd = array_values(array_filter($ms->list('inbox', '', 50, 0)['items'], static fn ($m) => $m['id'] === 2))[0];
        self::assertTrue($bernd['reply_dismissed']);

        // Schreibt Bernd im selben Verlauf erneut, wartet die neue Nachricht wieder auf eine Antwort
        \App\Core\Database::get()->insert('messages', ['id' => 20, 'account_id' => 1, 'folder_id' => 1, 'thread_key' => 't2',
            'sort_at' => gmdate('Y-m-d H:i:s', time() - 3600), 'from_email' => 'bernd@example.com']);
        self::assertSame([1, 13, 20], array_column($ms->list('waiting', '', 50, 0)['items'], 'id'));

        // Rückgängig
        $ms->setReplyDismissed([14], false);
        self::assertSame([14, 1, 13, 20], array_column($ms->list('waiting', '', 50, 0)['items'], 'id'));
    }
}
