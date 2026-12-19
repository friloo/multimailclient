<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Core\Config;
use App\Core\Settings;
use App\Mail\Drafts;
use App\Mail\SharedFiles;
use Tests\TestCase;

/** Große Anhänge als Download-Link. */
final class SharedFilesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->sqlite();
        $db->exec('CREATE TABLE t_settings ("key" TEXT PRIMARY KEY, "value" TEXT)');
        $db->exec("CREATE TABLE t_shared_files (id INTEGER PRIMARY KEY, token TEXT UNIQUE, filename TEXT, mime TEXT, size INTEGER, storage_name TEXT,
            subject TEXT DEFAULT '', recipients TEXT DEFAULT '', expires_at TEXT, downloads INTEGER DEFAULT 0, last_download_at TEXT, created_at TEXT)");
        $db->exec("CREATE TABLE t_draft_attachments (id INTEGER PRIMARY KEY, draft_id INTEGER, filename TEXT, mime TEXT, size INTEGER,
            storage_name TEXT, as_link INTEGER DEFAULT 0, created_at TEXT)");
        Settings::reset();
        Config::set(['base_url' => 'https://mail.example.org']);
    }

    protected function tearDown(): void
    {
        Settings::reset();
        Config::set([]);
        parent::tearDown();
    }

    private function file(int $bytes): string
    {
        $f = $this->tmp . '/src-' . bin2hex(random_bytes(4));
        file_put_contents($f, str_repeat('x', $bytes));
        return $f;
    }

    public function testShareLifecycle(): void
    {
        $s = SharedFiles::create($this->file(2048), 'Plan Q1.pdf', 'application/pdf', 'Projekt', ['a@example.com'], 7);
        self::assertMatchesRegularExpression('#^https://mail\.example\.org/d/[a-f0-9]{32}$#', $s['url']);
        $row = SharedFiles::findValid($s['token']);
        self::assertNotNull($row);
        self::assertSame(2048, (int) $row['size']);
        self::assertNull(SharedFiles::findValid('../../config'));
        self::assertNull(SharedFiles::findValid(str_repeat('0', 32)));

        $html = SharedFiles::linkBlockHtml([$s]);
        self::assertStringContainsString($s['url'], $html);
        self::assertStringContainsString('Plan Q1.pdf', $html);
        self::assertStringContainsString('gültig', $html);

        // Abgelaufen → ungültig, Cleanup löscht Datei und Eintrag
        $path = SharedFiles::path($row['storage_name']);
        self::assertFileExists($path);
        \App\Core\Database::get()->update('shared_files', ['expires_at' => gmdate('Y-m-d H:i:s', time() - 10)], 'id = :id', ['id' => $s['id']]);
        self::assertNull(SharedFiles::findValid($s['token']));
        self::assertSame(1, SharedFiles::cleanup());
        self::assertFileDoesNotExist($path);
    }

    public function testRevokeDeletesFile(): void
    {
        $s = SharedFiles::create($this->file(10), 'a.txt', 'text/plain');
        self::assertCount(1, SharedFiles::active());
        SharedFiles::revoke($s['id']);
        self::assertSame([], SharedFiles::active());
        self::assertNull(SharedFiles::findValid($s['token']));
    }

    public function testLargeUploadsBecomeLinks(): void
    {
        Settings::set('link_threshold_mb', 1);
        $small = Drafts::addAttachmentFile(5, 'klein.txt', 'text/plain', $this->file(1000));
        self::assertFalse($small['as_link']);
        $big = Drafts::addAttachmentFile(5, 'gross.bin', 'application/octet-stream', $this->file(1024 * 1024 + 1));
        self::assertTrue($big['as_link']);
        // erzwungen als Anhang geht, solange unter 25 MB
        $forced = Drafts::addAttachmentFile(5, 'gross2.bin', 'application/octet-stream', $this->file(1024 * 1024 + 1), false);
        self::assertFalse($forced['as_link']);
        // Umschalten
        $list = Drafts::setAttachmentLink(5, $small['id'], true);
        self::assertTrue($list[0]['as_link']);

        // Ohne Schwelle: nur über 25 MB automatisch als Link
        Settings::set('link_threshold_mb', 0);
        self::assertFalse(Drafts::addAttachmentFile(6, 'x.bin', 'application/octet-stream', $this->file(2 * 1024 * 1024))['as_link']);
    }

    public function testLinksNeedAKnownAddress(): void
    {
        Config::set([]);
        $this->expectException(\InvalidArgumentException::class);
        SharedFiles::create($this->file(10), 'a.txt', 'text/plain');
    }
}
