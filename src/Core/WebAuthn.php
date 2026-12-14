<?php
declare(strict_types=1);

namespace App\Core;

use InvalidArgumentException;

/**
 * Passkeys (WebAuthn Level 2) ohne Fremdbibliothek: Registrierung und Anmeldung.
 *
 * Unterstützt die Algorithmen ES256 (-7), EdDSA/Ed25519 (-8) und RS256 (-257).
 * Attestierung wird nicht ausgewertet („none“) – es geht um den Besitz des Schlüssels, nicht um das Gerätemodell.
 */
final class WebAuthn
{
    public const ALGS = [-7, -8, -257];

    /** Daten aus clientDataJSON prüfen; liefert den rohen JSON-Text für den Hash. */
    public static function checkClientData(string $clientDataJson, string $type, string $challenge, string $origin): void
    {
        $c = json_decode($clientDataJson, true);
        if (!is_array($c)) {
            throw new InvalidArgumentException('Antwort des Passkeys ist ungültig.');
        }
        if (($c['type'] ?? '') !== $type) {
            throw new InvalidArgumentException('Antwort des Passkeys passt nicht zum Vorgang.');
        }
        if (!hash_equals(self::b64u($challenge), (string) ($c['challenge'] ?? ''))) {
            throw new InvalidArgumentException('Die Anfrage ist abgelaufen. Bitte erneut versuchen.');
        }
        if (rtrim((string) ($c['origin'] ?? ''), '/') !== rtrim($origin, '/')) {
            throw new InvalidArgumentException('Der Passkey wurde für eine andere Adresse verwendet.');
        }
        if (!empty($c['crossOrigin'])) {
            throw new InvalidArgumentException('Passkey-Anmeldung aus einem fremden Rahmen ist nicht erlaubt.');
        }
    }

    /**
     * Authenticator-Daten zerlegen.
     * @return array{rpIdHash: string, flags: int, signCount: int, credentialId: ?string, publicKey: ?array}
     */
    public static function parseAuthData(string $d): array
    {
        if (strlen($d) < 37) {
            throw new InvalidArgumentException('Authenticator-Daten sind zu kurz.');
        }
        $out = [
            'rpIdHash' => substr($d, 0, 32),
            'flags' => ord($d[32]),
            'signCount' => unpack('N', substr($d, 33, 4))[1],
            'credentialId' => null,
            'publicKey' => null,
        ];
        if ($out['flags'] & 0x40) { // AT: angehängte Zugangsdaten
            if (strlen($d) < 55) {
                throw new InvalidArgumentException('Authenticator-Daten sind unvollständig.');
            }
            $len = unpack('n', substr($d, 53, 2))[1];
            $out['credentialId'] = substr($d, 55, $len);
            if (strlen($out['credentialId']) !== $len) {
                throw new InvalidArgumentException('Authenticator-Daten sind unvollständig.');
            }
            $pos = 55 + $len;
            $key = Cbor::decode($d, $pos);
            if (!is_array($key)) {
                throw new InvalidArgumentException('Öffentlicher Schlüssel fehlt.');
            }
            $out['publicKey'] = $key;
        }
        return $out;
    }

    /**
     * Registrierung prüfen.
     * @return array{credential_id: string, public_key: string, alg: int, sign_count: int, uv: bool}
     */
    public static function verifyRegistration(string $clientDataJson, string $attestationObject, string $challenge, string $origin, string $rpId): array
    {
        self::checkClientData($clientDataJson, 'webauthn.create', $challenge, $origin);
        $pos = 0;
        $att = Cbor::decode($attestationObject, $pos);
        if (!is_array($att) || !isset($att['authData']) || !is_string($att['authData'])) {
            throw new InvalidArgumentException('Antwort des Passkeys ist ungültig.');
        }
        $a = self::parseAuthData($att['authData']);
        if (!hash_equals(hash('sha256', $rpId, true), $a['rpIdHash'])) {
            throw new InvalidArgumentException('Der Passkey gehört zu einer anderen Adresse.');
        }
        if (!($a['flags'] & 0x01)) {
            throw new InvalidArgumentException('Der Passkey wurde nicht bestätigt.');
        }
        if ($a['credentialId'] === null || $a['publicKey'] === null) {
            throw new InvalidArgumentException('Der Passkey hat keinen Schlüssel geliefert.');
        }
        [$pem, $alg] = self::coseToPem($a['publicKey']);
        return [
            'credential_id' => self::b64u($a['credentialId']),
            'public_key' => $pem,
            'alg' => $alg,
            'sign_count' => $a['signCount'],
            'uv' => (bool) ($a['flags'] & 0x04),
        ];
    }

    /**
     * Anmeldung prüfen. Liefert den neuen Signaturzähler.
     */
    public static function verifyAssertion(string $clientDataJson, string $authData, string $signature, string $challenge, string $origin, string $rpId, string $pem, int $alg, int $storedCount, bool $requireUv = true): int
    {
        self::checkClientData($clientDataJson, 'webauthn.get', $challenge, $origin);
        $a = self::parseAuthData($authData);
        if (!hash_equals(hash('sha256', $rpId, true), $a['rpIdHash'])) {
            throw new InvalidArgumentException('Der Passkey gehört zu einer anderen Adresse.');
        }
        if (!($a['flags'] & 0x01)) {
            throw new InvalidArgumentException('Der Passkey wurde nicht bestätigt.');
        }
        if ($requireUv && !($a['flags'] & 0x04)) {
            throw new InvalidArgumentException('Der Passkey hat Sie nicht bestätigt (PIN, Fingerabdruck oder Gesicht).');
        }
        $signed = $authData . hash('sha256', $clientDataJson, true);
        if (!self::verifySignature($signed, $signature, $pem, $alg)) {
            throw new InvalidArgumentException('Die Signatur des Passkeys ist ungültig.');
        }
        // Zähler: 0 bedeutet „unterstützt keinen Zähler“ (z. B. synchronisierte Passkeys)
        if ($a['signCount'] > 0 || $storedCount > 0) {
            if ($a['signCount'] <= $storedCount) {
                throw new InvalidArgumentException('Dieser Passkey wurde möglicherweise kopiert. Anmeldung abgelehnt.');
            }
        }
        return $a['signCount'];
    }

    public static function verifySignature(string $data, string $sig, string $pem, int $alg): bool
    {
        if ($alg === -8) {
            $raw = self::ed25519FromPem($pem);
            return $raw !== null && strlen($sig) === SODIUM_CRYPTO_SIGN_BYTES
                && sodium_crypto_sign_verify_detached($sig, $data, $raw);
        }
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            return false;
        }
        return openssl_verify($data, $sig, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * COSE-Schlüssel in PEM (SubjectPublicKeyInfo) umwandeln.
     * @return array{0: string, 1: int}
     */
    public static function coseToPem(array $k): array
    {
        $kty = $k[1] ?? null;
        $alg = $k[3] ?? null;
        if ($kty === 2 && $alg === -7) { // EC2, P-256
            $x = $k[-2] ?? '';
            $y = $k[-3] ?? '';
            if (($k[-1] ?? null) !== 1 || !is_string($x) || !is_string($y) || strlen($x) !== 32 || strlen($y) !== 32) {
                throw new InvalidArgumentException('Nicht unterstützter Schlüssel.');
            }
            $algId = self::seq(self::oid('1.2.840.10045.2.1') . self::oid('1.2.840.10045.3.1.7'));
            return [self::pem(self::seq($algId . self::bitString("\x04" . $x . $y))), -7];
        }
        if ($kty === 1 && $alg === -8) { // OKP, Ed25519
            $x = $k[-2] ?? '';
            if (($k[-1] ?? null) !== 6 || !is_string($x) || strlen($x) !== 32) {
                throw new InvalidArgumentException('Nicht unterstützter Schlüssel.');
            }
            return [self::pem(self::seq(self::seq(self::oid('1.3.101.112')) . self::bitString($x))), -8];
        }
        if ($kty === 3 && $alg === -257) { // RSA
            $n = $k[-1] ?? '';
            $e = $k[-2] ?? '';
            if (!is_string($n) || !is_string($e) || strlen($n) < 256) {
                throw new InvalidArgumentException('Nicht unterstützter Schlüssel.');
            }
            $rsa = self::seq(self::int($n) . self::int($e));
            $algId = self::seq(self::oid('1.2.840.113549.1.1.1') . "\x05\x00");
            return [self::pem(self::seq($algId . self::bitString($rsa))), -257];
        }
        throw new InvalidArgumentException('Dieser Passkey-Typ wird nicht unterstützt.');
    }

    private static function ed25519FromPem(string $pem): ?string
    {
        $der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem) ?? '', true);
        return $der !== false && strlen($der) === 44 ? substr($der, 12) : null;
    }

    public static function b64u(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function fromB64u(string $s): string
    {
        $r = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
        if ($r === false) {
            throw new InvalidArgumentException('Antwort des Passkeys ist ungültig.');
        }
        return $r;
    }

    // ---- DER-Hilfen
    private static function len(int $n): string
    {
        if ($n < 128) {
            return chr($n);
        }
        $b = ltrim(pack('N', $n), "\0");
        return chr(0x80 | strlen($b)) . $b;
    }

    private static function seq(string $c): string
    {
        return "\x30" . self::len(strlen($c)) . $c;
    }

    private static function bitString(string $c): string
    {
        return "\x03" . self::len(strlen($c) + 1) . "\x00" . $c;
    }

    private static function int(string $bin): string
    {
        $bin = ltrim($bin, "\0");
        if ($bin === '' || ord($bin[0]) & 0x80) {
            $bin = "\0" . $bin;
        }
        return "\x02" . self::len(strlen($bin)) . $bin;
    }

    private static function oid(string $dotted): string
    {
        $p = array_map('intval', explode('.', $dotted));
        $out = chr(40 * $p[0] + $p[1]);
        for ($i = 2, $n = count($p); $i < $n; $i++) {
            $v = $p[$i];
            $enc = chr($v & 0x7f);
            while ($v >>= 7) {
                $enc = chr(0x80 | ($v & 0x7f)) . $enc;
            }
            $out .= $enc;
        }
        return "\x06" . self::len(strlen($out)) . $out;
    }

    private static function pem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }
}
