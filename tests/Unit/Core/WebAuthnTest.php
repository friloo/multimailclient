<?php
declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\Cbor;
use App\Core\WebAuthn;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class WebAuthnTest extends TestCase
{
    private const ORIGIN = 'https://mail.example.org';
    private const RP = 'mail.example.org';

    // ---- kleiner CBOR-Encoder nur für den Test
    private static function cbor(mixed $v): string
    {
        $head = static function (int $major, int $n): string {
            if ($n < 24) {
                return chr(($major << 5) | $n);
            }
            if ($n < 256) {
                return chr(($major << 5) | 24) . chr($n);
            }
            if ($n < 65536) {
                return chr(($major << 5) | 25) . pack('n', $n);
            }
            return chr(($major << 5) | 26) . pack('N', $n);
        };
        if (is_int($v)) {
            return $v >= 0 ? $head(0, $v) : $head(1, -1 - $v);
        }
        if ($v instanceof \stdClass) { // Textkette
            return $head(3, strlen($v->s)) . $v->s;
        }
        if (is_string($v)) {
            return $head(2, strlen($v)) . $v;
        }
        if (is_array($v)) {
            $out = $head(5, count($v));
            foreach ($v as $k => $x) {
                $out .= self::cbor(is_int($k) ? $k : self::t($k)) . self::cbor($x);
            }
            return $out;
        }
        throw new \LogicException('unsupported');
    }

    private static function t(string $s): \stdClass
    {
        $o = new \stdClass();
        $o->s = $s;
        return $o;
    }

    /** @return array{0: \OpenSSLAsymmetricKey, 1: array} */
    private static function ecKey(): array
    {
        $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $d = openssl_pkey_get_details($k)['ec'];
        $cose = [1 => 2, 3 => -7, -1 => 1, -2 => str_pad($d['x'], 32, "\0", STR_PAD_LEFT), -3 => str_pad($d['y'], 32, "\0", STR_PAD_LEFT)];
        return [$k, $cose];
    }

    private static function authData(int $flags, int $count, ?string $credId = null, ?array $cose = null, string $rp = self::RP): string
    {
        $d = hash('sha256', $rp, true) . chr($flags) . pack('N', $count);
        if ($credId !== null) {
            $d .= str_repeat("\0", 16) . pack('n', strlen($credId)) . $credId . self::cbor($cose);
        }
        return $d;
    }

    private static function clientData(string $type, string $challenge, string $origin = self::ORIGIN): string
    {
        return json_encode(['type' => $type, 'challenge' => WebAuthn::b64u($challenge), 'origin' => $origin, 'crossOrigin' => false]);
    }

    private function register(array $cose, string $challenge, int $flags = 0x45): array
    {
        $att = self::cbor(['fmt' => self::t('none'), 'attStmt' => [], 'authData' => self::authData($flags, 0, 'cred-1', $cose)]);
        return WebAuthn::verifyRegistration(self::clientData('webauthn.create', $challenge), $att, $challenge, self::ORIGIN, self::RP);
    }

    public function testCborDecodesMapsAndNegativeInts(): void
    {
        $pos = 0;
        $v = Cbor::decode(self::cbor([1 => 2, -1 => -7, 'a' => 'xy']), $pos);
        $this->assertSame([1 => 2, -1 => -7, 'a' => 'xy'], $v);
    }

    public function testCborRejectsTruncatedData(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $pos = 0;
        Cbor::decode("\x58\x20abc", $pos);
    }

    public function testRegisterAndLoginWithEs256(): void
    {
        [$key, $cose] = self::ecKey();
        $ch = random_bytes(32);
        $reg = $this->register($cose, $ch);
        $this->assertSame(WebAuthn::b64u('cred-1'), $reg['credential_id']);
        $this->assertSame(-7, $reg['alg']);
        $this->assertTrue($reg['uv']);

        $ch2 = random_bytes(32);
        $ad = self::authData(0x05, 7);
        $cd = self::clientData('webauthn.get', $ch2);
        openssl_sign($ad . hash('sha256', $cd, true), $sig, $key, OPENSSL_ALGO_SHA256);
        $n = WebAuthn::verifyAssertion($cd, $ad, $sig, $ch2, self::ORIGIN, self::RP, $reg['public_key'], -7, 3);
        $this->assertSame(7, $n);
    }

    public function testLoginRejectsWrongSignatureOriginChallengeAndCounter(): void
    {
        [$key, $cose] = self::ecKey();
        $ch = random_bytes(32);
        $reg = $this->register($cose, $ch);
        $ch2 = random_bytes(32);
        $ad = self::authData(0x05, 5);
        $cd = self::clientData('webauthn.get', $ch2);
        openssl_sign($ad . hash('sha256', $cd, true), $sig, $key, OPENSSL_ALGO_SHA256);

        $cases = [
            'signatur' => fn () => WebAuthn::verifyAssertion($cd, $ad, strrev($sig), $ch2, self::ORIGIN, self::RP, $reg['public_key'], -7, 0),
            'origin' => fn () => WebAuthn::verifyAssertion($cd, $ad, $sig, $ch2, 'https://evil.example', self::RP, $reg['public_key'], -7, 0),
            'challenge' => fn () => WebAuthn::verifyAssertion($cd, $ad, $sig, random_bytes(32), self::ORIGIN, self::RP, $reg['public_key'], -7, 0),
            'zähler' => fn () => WebAuthn::verifyAssertion($cd, $ad, $sig, $ch2, self::ORIGIN, self::RP, $reg['public_key'], -7, 5),
            'rpid' => fn () => WebAuthn::verifyAssertion($cd, $ad, $sig, $ch2, self::ORIGIN, 'other.example', $reg['public_key'], -7, 0),
            'typ' => fn () => WebAuthn::verifyAssertion(self::clientData('webauthn.create', $ch2), $ad, $sig, $ch2, self::ORIGIN, self::RP, $reg['public_key'], -7, 0),
        ];
        foreach ($cases as $name => $fn) {
            try {
                $fn();
                $this->fail('nicht abgelehnt: ' . $name);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testLoginRequiresUserVerification(): void
    {
        [$key, $cose] = self::ecKey();
        $reg = $this->register($cose, $ch = random_bytes(32));
        $ch2 = random_bytes(32);
        $ad = self::authData(0x01, 0); // nur UP
        $cd = self::clientData('webauthn.get', $ch2);
        openssl_sign($ad . hash('sha256', $cd, true), $sig, $key, OPENSSL_ALGO_SHA256);
        $this->expectException(InvalidArgumentException::class);
        WebAuthn::verifyAssertion($cd, $ad, $sig, $ch2, self::ORIGIN, self::RP, $reg['public_key'], -7, 0);
    }

    public function testEd25519AndRsaKeys(): void
    {
        $kp = sodium_crypto_sign_keypair();
        $reg = $this->register([1 => 1, 3 => -8, -1 => 6, -2 => sodium_crypto_sign_publickey($kp)], $ch = random_bytes(32));
        $data = 'hallo';
        $this->assertTrue(WebAuthn::verifySignature($data, sodium_crypto_sign_detached($data, sodium_crypto_sign_secretkey($kp)), $reg['public_key'], -8));
        $this->assertFalse(WebAuthn::verifySignature($data . 'x', sodium_crypto_sign_detached($data, sodium_crypto_sign_secretkey($kp)), $reg['public_key'], -8));

        $rsa = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $d = openssl_pkey_get_details($rsa)['rsa'];
        $reg = $this->register([1 => 3, 3 => -257, -1 => $d['n'], -2 => $d['e']], random_bytes(32));
        openssl_sign($data, $sig, $rsa, OPENSSL_ALGO_SHA256);
        $this->assertTrue(WebAuthn::verifySignature($data, $sig, $reg['public_key'], -257));
    }

    public function testRegistrationRejectsForeignRpAndUnsupportedKey(): void
    {
        [, $cose] = self::ecKey();
        $ch = random_bytes(32);
        $att = self::cbor(['fmt' => self::t('none'), 'attStmt' => [], 'authData' => self::authData(0x45, 0, 'c', $cose, 'evil.example')]);
        try {
            WebAuthn::verifyRegistration(self::clientData('webauthn.create', $ch), $att, $ch, self::ORIGIN, self::RP);
            $this->fail('fremde rpId angenommen');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(InvalidArgumentException::class);
        $this->register([1 => 2, 3 => -35, -1 => 2, -2 => str_repeat('a', 48), -3 => str_repeat('b', 48)], random_bytes(32));
    }
}
