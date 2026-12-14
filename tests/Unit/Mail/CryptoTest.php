<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Mail\Crypto;
use App\Mail\Imap\BodyStructure;
use App\Mail\Mime\ParsedMessage;
use PHPUnit\Framework\TestCase;

final class CryptoTest extends TestCase
{
    private static array $pki = [];

    /** Kleine Test-PKI: Stelle + Zertifikat für anna@example.org */
    private static function pki(): array
    {
        if (self::$pki) {
            return self::$pki;
        }
        $cfg = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'digest_alg' => 'sha256'];
        $caKey = openssl_pkey_new($cfg);
        $caCsr = openssl_csr_new(['commonName' => 'Test-Stelle', 'organizationName' => 'Test-Stelle'], $caKey, $cfg);
        $caCert = openssl_csr_sign($caCsr, null, $caKey, 30, $cfg + ['x509_extensions' => 'v3_ca'], 1);
        $key = openssl_pkey_new($cfg);
        $csr = openssl_csr_new(['commonName' => 'Anna Beispiel', 'emailAddress' => 'anna@example.org'], $key, $cfg);
        $cert = openssl_csr_sign($csr, $caCert, $caKey, 30, $cfg, 2);
        openssl_x509_export($caCert, $caPem);
        $caFile = tempnam(sys_get_temp_dir(), 'ca');
        file_put_contents($caFile, $caPem);
        return self::$pki = ['cert' => $cert, 'key' => $key, 'ca' => $caFile];
    }

    private static function signed(string $from = 'anna@example.org'): string
    {
        $pki = self::pki();
        $in = tempnam(sys_get_temp_dir(), 'in');
        $out = tempnam(sys_get_temp_dir(), 'out');
        file_put_contents($in, "Content-Type: text/plain; charset=utf-8\r\n\r\nHallo Lena,\r\ndas Angebot steht.\r\n");
        self::assertTrue(openssl_pkcs7_sign($in, $out, $pki['cert'], $pki['key'], ['From' => $from, 'To' => 'lena@example.org', 'Subject' => 'Angebot'], PKCS7_DETACHED));
        $raw = (string) file_get_contents($out);
        unlink($in);
        unlink($out);
        return $raw;
    }

    public function testValidSignatureFromKnownAuthority(): void
    {
        $raw = self::signed();
        $r = Crypto::analyze($raw, ParsedMessage::fromRaw($raw), self::pki()['ca']);
        self::assertSame('smime', $r['kind']);
        self::assertTrue($r['signed']);
        self::assertSame('valid', $r['status']);
        self::assertTrue($r['from_match']);
        self::assertSame(['anna@example.org'], $r['signer']['emails']);
        self::assertSame(1, Crypto::level($r));
        self::assertStringContainsString('Test-Stelle', $r['text']);
    }

    public function testUnknownAuthorityTamperingAndWrongSender(): void
    {
        $raw = self::signed();
        $other = tempnam(sys_get_temp_dir(), 'ca');
        $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $c = openssl_csr_sign(openssl_csr_new(['commonName' => 'Fremd'], $k), null, $k, 1);
        openssl_x509_export($c, $pem);
        file_put_contents($other, $pem);
        self::assertSame('untrusted', Crypto::analyze($raw, ParsedMessage::fromRaw($raw), $other)['status']);
        unlink($other);

        $tampered = str_replace('das Angebot steht.', 'das Angebot steht NICHT.', $raw);
        self::assertSame('invalid', Crypto::analyze($tampered, ParsedMessage::fromRaw($tampered), self::pki()['ca'])['status']);

        $raw = self::signed('chef@example.org');
        $r = Crypto::analyze($raw, ParsedMessage::fromRaw($raw), self::pki()['ca']);
        self::assertFalse($r['from_match']);
        self::assertStringContainsString('steht nicht im Zertifikat', $r['text']);
    }

    public function testEncryptedAndPgpAreRecognized(): void
    {
        $enc = "From: a@example.org\r\nContent-Type: application/pkcs7-mime; smime-type=enveloped-data; name=smime.p7m\r\nContent-Transfer-Encoding: base64\r\n\r\nMIAGCSqGSIb3DQEHA6CAMIACAQA=\r\n";
        $r = Crypto::analyze($enc, ParsedMessage::fromRaw($enc));
        self::assertTrue($r['encrypted']);
        self::assertSame(2, Crypto::level($r));

        $pgp = "From: a@example.org\r\nContent-Type: multipart/encrypted; protocol=\"application/pgp-encrypted\"; boundary=b\r\n\r\n--b\r\nContent-Type: application/pgp-encrypted\r\n\r\nVersion: 1\r\n--b\r\nContent-Type: application/octet-stream\r\n\r\n-----BEGIN PGP MESSAGE-----\r\nx\r\n-----END PGP MESSAGE-----\r\n--b--\r\n";
        self::assertSame('pgp', Crypto::analyze($pgp, ParsedMessage::fromRaw($pgp))['kind']);

        $inline = "From: a@example.org\r\nContent-Type: text/plain\r\n\r\n-----BEGIN PGP SIGNED MESSAGE-----\r\nHash: SHA256\r\n\r\nHallo\r\n";
        self::assertSame('unchecked', Crypto::analyze($inline, ParsedMessage::fromRaw($inline))['status']);

        $plain = "From: a@example.org\r\nContent-Type: text/plain\r\n\r\nHallo\r\n";
        self::assertNull(Crypto::analyze($plain, ParsedMessage::fromRaw($plain)));
    }

    public function testBodyStructureLevel(): void
    {
        $text = ['TEXT', 'PLAIN', ['CHARSET', 'utf-8'], null, null, '7BIT', 10, 1];
        $sig = ['APPLICATION', 'PKCS7-SIGNATURE', ['NAME', 'smime.p7s'], null, null, 'BASE64', 100];
        self::assertSame(1, BodyStructure::crypto([$text, $sig, 'SIGNED', ['PROTOCOL', 'application/pkcs7-signature']]));
        self::assertSame(2, BodyStructure::crypto(['APPLICATION', 'PKCS7-MIME', ['SMIME-TYPE', 'enveloped-data'], null, null, 'BASE64', 100]));
        self::assertSame(2, BodyStructure::crypto([$text, $text, 'ENCRYPTED', ['PROTOCOL', 'application/pgp-encrypted']]));
        self::assertSame(0, BodyStructure::crypto([$text, $sig, 'MIXED']));
        self::assertSame(0, BodyStructure::crypto($text));
    }
}
