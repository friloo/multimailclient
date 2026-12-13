<?php
declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\Crypto;
use App\Core\Totp;
use App\Support\SafeHttp;
use PHPUnit\Framework\TestCase;

final class SecurityTest extends TestCase
{
    public function testCryptoRoundTrip(): void
    {
        $c = new Crypto(random_bytes(32));
        $enc = $c->encrypt('geheim äöü');
        $this->assertStringNotContainsString('geheim', $enc);
        $this->assertSame('geheim äöü', $c->decrypt($enc));
        $this->assertNotSame($enc, $c->encrypt('geheim äöü'), 'Zufällige Nonce');
    }

    public function testCryptoRejectsTampering(): void
    {
        $c = new Crypto(random_bytes(32));
        $enc = $c->encrypt('x');
        [$ver, $b64] = explode(':', $enc, 2);
        $raw = base64_decode($b64);
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);
        $this->expectException(\Throwable::class);
        $c->decrypt($ver . ':' . base64_encode($raw));
    }

    public function testCryptoWrongKey(): void
    {
        $enc = (new Crypto(random_bytes(32)))->encrypt('x');
        $this->expectException(\Throwable::class);
        (new Crypto(random_bytes(32)))->decrypt($enc);
    }

    public function testTotpRfc6238Vector(): void
    {
        // RFC 6238 Anhang B, SHA1, Secret "12345678901234567890"
        $secret = Totp::base32Encode('12345678901234567890');
        $this->assertSame('287082', Totp::code($secret, 59));
        $this->assertSame('081804', Totp::code($secret, 1111111109));
        $this->assertTrue(Totp::verify($secret, '287082', 1, 59));
        $this->assertTrue(Totp::verify($secret, '287082', 1, 89), 'Ein Fenster Toleranz');
        $this->assertFalse(Totp::verify($secret, '287082', 1, 200));
        $this->assertFalse(Totp::verify($secret, 'abc', 1, 59));
        $this->assertSame('12345678901234567890', Totp::base32Decode($secret));
    }

    public function testSafeHttpBlocksPrivateTargets(): void
    {
        foreach (['127.0.0.1', '10.1.2.3', '192.168.0.1', '172.16.5.5', '169.254.169.254', '::1', 'fd00::1', '0.0.0.0', '100.64.0.1'] as $ip) {
            $this->assertFalse(SafeHttp::isPublicIp($ip), $ip);
        }
        $this->assertTrue(SafeHttp::isPublicIp('93.184.216.34'));
        foreach (['http://example.org/', 'ftp://example.org/', 'https://127.0.0.1/', 'https://user:pw@example.org/', 'file:///etc/passwd'] as $url) {
            try {
                SafeHttp::validate($url);
                $this->fail('Nicht abgelehnt: ' . $url);
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
