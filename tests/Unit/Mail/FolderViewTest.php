<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Mail\MailService;
use Tests\TestCase;

/** Ordneransicht: auch Ordner ohne Rolle (eigene Ordner) zeigen ihre Nachrichten. */
final class FolderViewTest extends TestCase
{
    public function testFolderWithoutRoleListsItsMessages(): void
    {
        $db = $this->sqlite();
        $db->exec('CREATE TABLE t_accounts (id INTEGER PRIMARY KEY, enabled INTEGER, color TEXT, name TEXT)');
        $db->exec('CREATE TABLE t_folders (id INTEGER PRIMARY KEY, account_id INTEGER, role TEXT, name TEXT)');
        $db->exec("CREATE TABLE t_messages (id INTEGER PRIMARY KEY, account_id INTEGER, folder_id INTEGER, thread_key TEXT DEFAULT '',
            sort_at TEXT, snoozed_until TEXT, subject TEXT DEFAULT '')");
        $db->exec("INSERT INTO t_accounts VALUES (1, 1, '#000', 'Konto')");
        $db->exec("INSERT INTO t_folders VALUES (1, 1, 'inbox', 'INBOX'), (2, 1, NULL, 'Wohnung'), (3, 1, '', 'Privat')");
        $db->exec("INSERT INTO t_messages (id, account_id, folder_id, sort_at) VALUES
            (1, 1, 1, '2026-12-01 10:00:00'), (2, 1, 2, '2026-12-02 10:00:00'), (3, 1, 2, '2026-12-03 10:00:00'), (4, 1, 3, '2026-12-04 10:00:00')");

        $ms = new MailService();
        // Anzahl ohne Zeilen laden (Versatz hinter dem Ende)
        $count = static fn (string $view) => $ms->list($view, '', 50, 1000)['total'];
        self::assertSame(2, $count('folder:2'));
        self::assertSame(1, $count('folder:3'));
        self::assertSame(1, $count('folder:1'));
        self::assertSame(0, $count('folder:99'));
        $ids = $ms->ids('folder:2');
        sort($ids);
        self::assertSame([2, 3], $ids);
    }
}
