<?php
declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Push;
use Tests\TestCase;

/** Zahl am App-Symbol: Ungelesene in den Posteingängen aktiver Konten. */
final class PushBadgeTest extends TestCase
{
    public function testInboxUnreadCountsOnlyEnabledInboxes(): void
    {
        $db = $this->sqlite();
        $db->exec('CREATE TABLE t_accounts (id INTEGER PRIMARY KEY, enabled INTEGER)');
        $db->exec('CREATE TABLE t_folders (id INTEGER PRIMARY KEY, account_id INTEGER, role TEXT, unread INTEGER)');
        $db->exec('INSERT INTO t_accounts VALUES (1, 1), (2, 1), (3, 0)');
        $db->exec("INSERT INTO t_folders VALUES (1, 1, 'inbox', 4), (2, 1, 'junk', 9), (3, 2, 'inbox', 2), (4, 3, 'inbox', 7), (5, 2, NULL, 5)");
        self::assertSame(6, Push::inboxUnread());
    }
}
