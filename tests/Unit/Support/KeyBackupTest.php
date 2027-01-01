<?php
declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Core\Config;
use App\Core\Crypto;
use App\Core\Vault;
use App\Support\KeyBackup;
use Tests\TestCase;

/** Schlüsselsicherung: Export, Einspielen nach Neuinstallation, falsches Passwort. */
final class KeyBackupTest extends TestCase
{
    private string $cfg;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cfg = sys_get_temp_dir() . '/mmc-keytest-' . bin2hex(random_bytes(4)) . '.php';
    }

    protected function tearDown(): void
    {
        @unlink($this->cfg);
        Config::set([]);
        Vault::setKey(null);
        parent::tearDown();
    }

    private function useConfig(array $c): void
    {
        Config::write($c, $this->cfg);
        Vault::reload();
    }

    public function testRestoreAfterReinstallKeepsOldAndNewReadable(): void
    {
        $a = random_bytes(32);
        $b = random_bytes(32);
        $db = $this->sqlite();
        $db->exec('CREATE TABLE #__snippets (id INTEGER PRIMARY KEY, name TEXT, body_html TEXT)');

        // Alter Server mit Schlüssel A
        $this->useConfig(['app_key' => base64_encode($a)]);
        $db->insert('snippets', ['name' => 'alt', 'body_html' => 'alter Inhalt']);
        $accountPw = Crypto::fromConfig()->encrypt('imap-geheim');
        $file = KeyBackup::export('richtig-langes-passwort');
        self::assertSame([KeyBackup::keyId($a)], $file['key_ids']);
        self::assertStringNotContainsString(base64_encode($a), (string) json_encode($file));
        self::assertSame(0, KeyBackup::unreadable());

        // Neuinstallation mit Schlüssel B: alter Eintrag unlesbar, neuer lesbar
        $this->useConfig(['app_key' => base64_encode($b)]);
        $db->insert('snippets', ['name' => 'neu', 'body_html' => 'neuer Inhalt']);
        self::assertSame(1, KeyBackup::unreadable());

        try {
            KeyBackup::import($file, 'falsches-passwort!!', $this->cfg);
            self::fail('falsches Passwort muss scheitern');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('falsch', $e->getMessage());
        }

        $r = KeyBackup::import($file, 'richtig-langes-passwort', $this->cfg);
        self::assertSame(1, $r['added']);
        self::assertSame(1, $r['unreadable_before']);
        self::assertSame(0, $r['unreadable_after']);
        self::assertSame(base64_encode($b), Config::get('app_key'), 'aktueller Schlüssel bleibt Hauptschlüssel');
        self::assertSame(['alter Inhalt', 'neuer Inhalt'], $db->query('SELECT body_html FROM #__snippets ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame('imap-geheim', Crypto::fromConfig()->decrypt($accountPw), 'Zugangsdaten mit altem Schlüssel wieder lesbar');
        self::assertSame(KeyBackup::ids(), [KeyBackup::keyId($b), KeyBackup::keyId($a)]);

        // Die Datei landet auch auf der Platte
        $written = require $this->cfg;
        self::assertSame([base64_encode($a)], $written['previous_keys']);

        // Zweites Einspielen ändert nichts
        self::assertSame(0, KeyBackup::import($file, 'richtig-langes-passwort', $this->cfg)['added']);

        // Neue Sicherung enthält beide Schlüssel
        $both = KeyBackup::decode(KeyBackup::export('noch-ein-passwort'), 'noch-ein-passwort');
        self::assertSame([$b, $a], $both);
    }

    public function testShortPasswordAndForeignFileRejected(): void
    {
        $this->useConfig(['app_key' => base64_encode(random_bytes(32))]);
        $this->expectException(\InvalidArgumentException::class);
        KeyBackup::export('kurz');
    }

    public function testForeignFileRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        KeyBackup::decode(['format' => 'etwas anderes'], 'egal-egal-egal');
    }
}
