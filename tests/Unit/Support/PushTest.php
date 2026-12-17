<?php
declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Push;
use PHPUnit\Framework\TestCase;

final class PushTest extends TestCase
{
    /** Testvektor aus RFC 8291, Abschnitt 5. */
    public function testEncryptMatchesRfc8291Example(): void
    {
        $asPub = Push::b64uDecode('BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8');
        $asPriv = Push::pemFromRawPrivate(Push::b64uDecode('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw'), $asPub);
        $body = Push::encrypt(
            'When I grow up, I want to be a watermelon',
            'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4',
            'BTBZMqHH6r4Tts7J_aSIgg',
            $asPriv,
            Push::b64uDecode('DGv6ra1nlYgDCS1FRnbzlw'),
        );
        $this->assertSame(
            'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN',
            Push::b64u($body)
        );
    }

    public function testVapidJwtVerifies(): void
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        openssl_pkey_export($key, $pem);
        $jwt = Push::jwt('https://fcm.googleapis.com/fcm/send/abc', $pem, 1_800_000_000);
        [$h, $c, $sig] = explode('.', $jwt);
        $claims = json_decode(Push::b64uDecode($c), true);
        $this->assertSame('https://fcm.googleapis.com', $claims['aud']);
        $this->assertSame(1_800_000_000 + 12 * 3600, $claims['exp']);
        $raw = Push::b64uDecode($sig);
        $this->assertSame(64, strlen($raw));
        // r||s zurück nach DER und mit dem öffentlichen Schlüssel prüfen
        $int = static function (string $x): string {
            $x = ltrim($x, "\x00");
            if ($x === '' || (ord($x[0]) & 0x80)) {
                $x = "\x00" . $x;
            }
            return "\x02" . chr(strlen($x)) . $x;
        };
        $seq = $int(substr($raw, 0, 32)) . $int(substr($raw, 32));
        $der = "\x30" . chr(strlen($seq)) . $seq;
        $this->assertSame(1, openssl_verify($h . '.' . $c, $der, Push::pemFromRawPublic(Push::rawPublic($key)), OPENSSL_ALGO_SHA256));
    }

    public function testOnlyKnownPushServices(): void
    {
        Push::validateEndpoint('https://fcm.googleapis.com/fcm/send/x');
        Push::validateEndpoint('https://updates.push.services.mozilla.com/wpush/v2/x');
        Push::validateEndpoint('https://web.push.apple.com/QG');
        $this->expectException(\InvalidArgumentException::class);
        Push::validateEndpoint('https://evil.example/fcm.googleapis.com');
    }

    public function testRejectsLookalikeHost(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Push::validateEndpoint('https://evilgoogleapis.com/x');
    }

    public function testVapidSubjectIsARealDomainForApple(): void
    {
        $this->assertSame('https://mail.example.de', Push::vapidSubject('https://mail.example.de/mmc'));
        // mit http eingetragen: trotzdem die Domain als https-Adresse
        $this->assertSame('https://mail.example.de', Push::vapidSubject('http://mail.example.de'));
        $this->assertStringStartsWith('mailto:', Push::vapidSubject('http://localhost:8080'));
        $this->assertStringStartsWith('mailto:', Push::vapidSubject('http://127.0.0.1'));
        $this->assertStringStartsWith('mailto:', Push::vapidSubject(''));
    }

    public function testPushServiceErrorsAreReadable(): void
    {
        $this->assertSame('HTTP 403 – Push-Dienst lehnt die Anmeldung des Servers ab (BadJwtToken)', Push::describeError(403, '{"reason":"BadJwtToken"}'));
        $this->assertStringContainsString('Abo abgelaufen', Push::describeError(410, ''));
        $this->assertSame('HTTP 500 – Störung beim Push-Dienst', Push::describeError(500, '<html>oops</html>'));
    }
}
