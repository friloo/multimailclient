<?php
declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\Vault;
use App\Mail\MessageCache;
use Tests\TestCase;

/** Verschlüsselung gespeicherter Inhalte: Felder, Dateien, Datenbankschicht. */
final class VaultTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Vault::setKey(random_bytes(32));
    }

    protected function tearDown(): void
    {
        Vault::setKey(null);
        parent::tearDown();
    }

    public function testFieldRoundTripAndLegacy(): void
    {
        $text = 'Hallo Anna – <b>Grüße</b> ' . str_repeat('Lorem ipsum ', 50);
        $sealed = Vault::seal($text);
        self::assertStringStartsWith(Vault::PREFIX, $sealed);
        self::assertStringNotContainsString('Anna', $sealed);
        self::assertLessThan(strlen($text), strlen($sealed), 'lange Texte werden gepackt');
        self::assertSame($text, Vault::open($sealed));
        self::assertNotSame($sealed, Vault::seal($text), 'jedes Mal eine neue Nonce');
        // Unverschlüsseltes, Leeres und null bleiben unverändert
        self::assertSame('alt', Vault::open('alt'));
        self::assertSame('', Vault::seal(''));
        self::assertNull(Vault::seal(null));
        self::assertSame($sealed, Vault::seal($sealed), 'nicht doppelt verschlüsseln');
        self::assertSame('kurz', Vault::open(Vault::seal('kurz')));
    }

    public function testWrongKeyFails(): void
    {
        $sealed = Vault::seal('geheim');
        Vault::setKey(random_bytes(32));
        $this->expectException(\RuntimeException::class);
        Vault::open($sealed);
    }

    public function testFilesOfVariousSizes(): void
    {
        foreach ([0, 1, 1000, 65536, 65537, 200000] as $size) {
            $data = $size > 0 ? random_bytes($size) : '';
            $p = $this->tmp . "/f{$size}.bin";
            self::assertTrue(Vault::writeFile($p, $data));
            self::assertTrue(Vault::isEncryptedFile($p));
            self::assertSame($size, Vault::plainSize($p), "Größe bei {$size}");
            self::assertSame($data, Vault::readFile($p), "Inhalt bei {$size}");
            ob_start();
            Vault::output($p);
            self::assertSame($data, ob_get_clean());
        }
    }

    public function testTamperingAndTruncationAreDetected(): void
    {
        $p = $this->tmp . '/t.bin';
        Vault::writeFile($p, str_repeat('A', 150000));
        $raw = file_get_contents($p);
        // letzten Block abschneiden → der vorletzte ist nicht als letzter markiert
        file_put_contents($p, substr($raw, 0, 23 + 2 * (65536 + 16)));
        try {
            Vault::readFile($p);
            self::fail('Abschneiden nicht bemerkt');
        } catch (\RuntimeException) {
        }
        // ein Byte ändern
        $raw[100] = $raw[100] === 'x' ? 'y' : 'x';
        file_put_contents($p, $raw);
        $this->expectException(\RuntimeException::class);
        Vault::readFile($p);
    }

    public function testEncryptExistingFileInPlace(): void
    {
        $p = $this->tmp . '/alt.eml';
        file_put_contents($p, "Subject: Hallo\r\n\r\nText");
        touch($p, time() - 3600);
        self::assertSame("Subject: Hallo\r\n\r\nText", Vault::readFile($p));
        self::assertTrue(Vault::encryptFileInPlace($p));
        self::assertFalse(Vault::encryptFileInPlace($p), 'nur einmal');
        self::assertStringNotContainsString('Hallo', (string) file_get_contents($p));
        self::assertSame("Subject: Hallo\r\n\r\nText", Vault::readFile($p));
        self::assertLessThan(time() - 3000, filemtime($p), 'Alter bleibt für das Aufräumen erhalten');
    }

    public function testMessageCacheIsEncrypted(): void
    {
        MessageCache::put(42, "Subject: Vertraulich\r\n\r\nInhalt");
        self::assertStringNotContainsString('Vertraulich', (string) file_get_contents(MessageCache::path(42)));
        self::assertSame("Subject: Vertraulich\r\n\r\nInhalt", MessageCache::get(42));
    }

    public function testDatabaseEncryptsConfiguredColumnsTransparently(): void
    {
        $db = $this->sqlite();
        $db->exec('CREATE TABLE #__snippets (id INTEGER PRIMARY KEY, name TEXT, body_html TEXT)');
        $id = $db->insert('snippets', ['name' => 'Gruß', 'body_html' => '<p>Viele Grüße</p>']);
        $raw = $db->one('SELECT name, hex(body_html) AS h FROM #__snippets');
        self::assertSame('Gruß', $raw['name'], 'nicht aufgeführte Spalten bleiben lesbar');
        self::assertStringStartsWith(Vault::PREFIX, (string) hex2bin($raw['h']));
        self::assertSame('<p>Viele Grüße</p>', $db->one('SELECT * FROM #__snippets WHERE id = :i', ['i' => $id])['body_html']);
        self::assertSame('<p>Viele Grüße</p>', $db->value('SELECT body_html FROM #__snippets'));
        self::assertSame(['<p>Viele Grüße</p>'], $db->query('SELECT body_html FROM #__snippets')->fetchAll(\PDO::FETCH_COLUMN));
        $db->update('snippets', ['body_html' => 'neu'], 'id = :i', ['i' => $id]);
        self::assertSame('neu', $db->value('SELECT body_html FROM #__snippets'));
    }
}
