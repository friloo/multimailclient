<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Mail\MessageBuilder;
use App\Mail\Pgp;
use Tests\TestCase;

/** PGP-Verschlüsselung in reinem PHP – gegengeprüft mit GnuPG, sofern installiert. */
final class PgpTest extends TestCase
{
    private static ?string $home = null;

    public function testAesKeyWrapRfc3394(): void
    {
        $kek = hex2bin('000102030405060708090A0B0C0D0E0F');
        $wrapped = Pgp::aesKeyWrap($kek, hex2bin('00112233445566778899AABBCCDDEEFF'));
        self::assertSame('1fa68b0a8112b447aef34bd8fb5a7b829d3e862371d2cfe5', bin2hex($wrapped));
    }

    public function testWkdHashAndUrls(): void
    {
        // Beispiel aus dem WKD-Entwurf (draft-koch-openpgp-webkey-service)
        self::assertSame('iy9q119eutrkn8s1mk4r39qejnbu3n5q', Pgp::wkdHash('Joe.Doe'));
        $urls = Pgp::wkdUrls('Joe.Doe@Example.ORG');
        self::assertSame('https://openpgpkey.example.org/.well-known/openpgpkey/example.org/hu/iy9q119eutrkn8s1mk4r39qejnbu3n5q?l=joe.doe', $urls[0]);
        self::assertSame('https://example.org/.well-known/openpgpkey/hu/iy9q119eutrkn8s1mk4r39qejnbu3n5q?l=joe.doe', $urls[1]);
    }

    public function testArmorRoundTrip(): void
    {
        $bin = random_bytes(500);
        $a = Pgp::armor($bin);
        self::assertStringStartsWith('-----BEGIN PGP MESSAGE-----', $a);
        self::assertSame($bin, Pgp::dearmor($a));
    }

    public function testRejectsGarbageAndPrivateKeys(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Pgp::parseKeys("-----BEGIN PGP PUBLIC KEY BLOCK-----\n\nAAAA\n-----END PGP PUBLIC KEY BLOCK-----\n");
    }

    public function testGpgDecryptsRsaAndCurve25519(): void
    {
        $gpg = $this->gpg();
        $rita = Pgp::parseKeys($this->export('rita@example.org'))[0];
        $eddi = Pgp::parseKeys($this->export('eddi@example.org'))[0];
        self::assertSame(['rita@example.org'], $rita['emails']);
        self::assertSame('Ed25519 / Curve25519', $eddi['algo']);
        self::assertNotNull($rita['enc']);
        self::assertSame(18, $eddi['enc']['algo']);

        $text = "Vertraulich: Grüße an alle!\n" . str_repeat('Zeile mit Inhalt äöüß ', 800);
        foreach ([[$rita], [$eddi], [$rita, $eddi]] as $keys) {
            $out = $this->decrypt($gpg, Pgp::armor(Pgp::encrypt($text, $keys)));
            self::assertSame($text, $out['plain']);
            self::assertStringNotContainsString('integrity', strtolower($out['err']), $out['err']);
        }
    }

    public function testSigningOnlyKeyCannotEncrypt(): void
    {
        $this->gpg();
        $k = Pgp::parseKeys($this->export('sign@example.org'))[0];
        self::assertNull($k['enc']);
    }

    public function testPgpMimeIsReadableByGpg(): void
    {
        $gpg = $this->gpg();
        $db = $this->sqlite();
        $db->exec('CREATE TABLE t_pgp_keys (id INTEGER PRIMARY KEY, email TEXT UNIQUE, fingerprint TEXT, key_data TEXT, algo TEXT, user_id TEXT, source TEXT, expires_at TEXT, updated_at TEXT)');
        $saved = Pgp::import($this->export('eddi@example.org'));
        self::assertSame('eddi@example.org', $saved[0]['email']);
        self::assertSame(['rita@example.org'], Pgp::missingKeys(['Eddi@example.org', 'rita@example.org']));

        $b = new MessageBuilder();
        $b->from = ['email' => 'ich@example.org', 'name' => 'Ich'];
        $b->to = [['email' => 'eddi@example.org', 'name' => 'Eddi']];
        $b->subject = 'Geheim';
        $b->html = '<p>Hallo <b>Eddi</b></p>';
        $b->text = 'Hallo Eddi';
        $b->attachments[] = ['filename' => 'plan.txt', 'mime' => 'text/plain', 'data' => 'Der Plan'];
        $raw = Pgp::protect($b->build(), ['eddi@example.org'], 'ich@example.org');
        self::assertStringContainsString('Subject: Geheim', $raw);
        self::assertStringContainsString('multipart/encrypted; protocol="application/pgp-encrypted"', $raw);
        self::assertStringNotContainsString('Der Plan', $raw);
        self::assertStringNotContainsString('Hallo', $raw);
        self::assertSame(1, preg_match('/-----BEGIN PGP MESSAGE-----.*?-----END PGP MESSAGE-----\r\n/s', $raw, $m));
        $inner = $this->decrypt($gpg, $m[0])['plain'];
        self::assertStringContainsString('Content-Type: multipart/', $inner);
        self::assertStringContainsString(base64_encode('Der Plan'), $inner);

        $this->expectException(\InvalidArgumentException::class);
        Pgp::protect($b->build(), ['rita@example.org'], 'ich@example.org');
    }

    // ------------------------------------------------------------------ GnuPG

    private function gpg(): string
    {
        $bin = trim((string) shell_exec('command -v gpg 2>/dev/null'));
        if ($bin === '') {
            $this->markTestSkipped('GnuPG ist nicht installiert');
        }
        if (self::$home === null) {
            self::$home = sys_get_temp_dir() . '/mmcpgp' . bin2hex(random_bytes(4));
            mkdir(self::$home, 0700);
            $run = static fn (string $args) => shell_exec('GNUPGHOME=' . escapeshellarg(self::$home) . " gpg --batch --pinentry-mode loopback --passphrase '' {$args} 2>&1");
            $run("--quick-gen-key 'Rita <rita@example.org>' rsa2048 sign never");
            $fp = trim((string) shell_exec('GNUPGHOME=' . escapeshellarg(self::$home) . " gpg --batch --with-colons --list-keys rita@example.org 2>/dev/null | awk -F: '/^fpr/{print \$10; exit}'"));
            $run("--quick-add-key {$fp} rsa2048 encr never");
            $run("--quick-gen-key 'Eddi <eddi@example.org>' future-default default never");
            $run("--quick-gen-key 'Nur Signatur <sign@example.org>' ed25519 sign never");
        }
        return $bin;
    }

    private function export(string $email): string
    {
        return (string) shell_exec('GNUPGHOME=' . escapeshellarg((string) self::$home) . ' gpg --batch --armor --export ' . escapeshellarg($email) . ' 2>/dev/null');
    }

    /** @return array{plain: string, err: string} */
    private function decrypt(string $gpg, string $armored): array
    {
        $p = proc_open([$gpg, '--batch', '--decrypt'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['GNUPGHOME' => self::$home]);
        fwrite($pipes[0], $armored);
        fclose($pipes[0]);
        $plain = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        proc_close($p);
        return ['plain' => (string) $plain, 'err' => (string) $err];
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$home !== null) {
            shell_exec('rm -rf ' . escapeshellarg(self::$home));
            self::$home = null;
        }
    }
}
