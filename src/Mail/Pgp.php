<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Database;
use App\Support\SafeHttp;

/**
 * OpenPGP-Verschlüsselung (PGP/MIME, RFC 3156) in reinem PHP – ohne GnuPG, damit es auf jedem
 * Shared Hosting läuft. Unterstützt öffentliche v4-Schlüssel mit RSA und Curve25519 (ECDH),
 * also das, was GnuPG, Thunderbird, Proton, Mailvelope und K-9/FairEmail erzeugen.
 *
 * Verschlüsselt wird wie bei S/MIME der Inhalt samt Anhängen; die Kopfzeilen bleiben lesbar.
 * Signieren und Entschlüsseln gehören nicht dazu: Private PGP-Schlüssel liegen nicht auf dem Server.
 *
 * Woher die Schlüssel der Empfänger kommen: von Hand hinzugefügt oder über das Web Key Directory (WKD)
 * der Empfänger-Domain gesucht. Schlüssel aus eingehenden Mails (Autocrypt) werden bewusst NICHT
 * übernommen – ein gefälschter Absender könnte sonst einen eigenen Schlüssel unterschieben.
 */
final class Pgp
{
    private const ALGO_RSA = [1, 2];
    private const ALGO_ECDH = 18;
    private const OID_CV25519 = "\x2B\x06\x01\x04\x01\x97\x55\x01\x05\x01";
    private const SYM_AES128 = 7;
    private const SYM_AES256 = 9;
    private const HASH_SHA256 = 8;
    private const HASH_SHA512 = 10;

    // ================================================================= Schlüssel lesen

    /**
     * Liest einen oder mehrere öffentliche Schlüssel (ASCII-Armor oder binär).
     * @return list<array{fingerprint: string, key_id: string, emails: list<string>, user_ids: list<string>, created: int, expires: ?int, revoked: bool, enc: ?array, algo: string}>
     */
    public static function parseKeys(string $data): array
    {
        $bin = str_contains($data, '-----BEGIN PGP') ? self::dearmor($data) : $data;
        if ($bin === '') {
            throw new \InvalidArgumentException('Das ist kein lesbarer PGP-Schlüssel.');
        }
        $keys = [];
        $cur = null;
        $sub = null;
        $lastUid = null;
        foreach (self::packets($bin) as [$tag, $body]) {
            if ($tag === 5 || $tag === 7) {
                throw new \InvalidArgumentException('Die Datei enthält einen privaten Schlüssel. Bitte nur den öffentlichen Schlüssel hinzufügen – der private gehört nicht auf einen Server.');
            }
            if ($tag === 6) {
                if ($cur !== null) {
                    $keys[] = self::finishKey($cur);
                }
                $pk = self::parsePublicKey($body);
                $cur = ['primary' => $pk, 'uids' => [], 'subs' => [], 'expires' => null, 'revoked' => false, 'flags' => null, 'uidsig_time' => -1];
                $sub = null;
                $lastUid = null;
                continue;
            }
            if ($cur === null) {
                continue;
            }
            if ($tag === 13) {
                $lastUid = $body;
                $cur['uids'][] = $body;
                $sub = null;
            } elseif ($tag === 14) {
                $sub = count($cur['subs']);
                $cur['subs'][] = self::parsePublicKey($body) + ['expires_after' => null, 'flags' => null, 'revoked' => false, 'sig_time' => -1];
                $lastUid = null;
            } elseif ($tag === 2) {
                $sig = self::parseSignature($body);
                if ($sig === null) {
                    continue;
                }
                $type = $sig['type'];
                if ($type === 0x20) {
                    $cur['revoked'] = true;
                } elseif ($type >= 0x10 && $type <= 0x13 && $lastUid !== null && $sig['created'] >= $cur['uidsig_time']) {
                    // jüngste Selbstbeglaubigung bestimmt Ablauf und Verwendung des Hauptschlüssels
                    $cur['uidsig_time'] = $sig['created'];
                    $cur['expires'] = $sig['key_expires'];
                    $cur['flags'] = $sig['flags'] ?? $cur['flags'];
                } elseif ($type === 0x18 && $sub !== null && $sig['created'] >= $cur['subs'][$sub]['sig_time']) {
                    $cur['subs'][$sub]['sig_time'] = $sig['created'];
                    $cur['subs'][$sub]['expires_after'] = $sig['key_expires'];
                    $cur['subs'][$sub]['flags'] = $sig['flags'];
                } elseif ($type === 0x28 && $sub !== null) {
                    $cur['subs'][$sub]['revoked'] = true;
                }
            }
        }
        if ($cur !== null) {
            $keys[] = self::finishKey($cur);
        }
        if (!$keys) {
            throw new \InvalidArgumentException('In der Datei steht kein öffentlicher PGP-Schlüssel.');
        }
        return $keys;
    }

    private static function finishKey(array $k): array
    {
        $p = $k['primary'];
        $emails = [];
        foreach ($k['uids'] as $uid) {
            if (preg_match('/<([^<>\s]+@[^<>\s]+)>/', $uid, $m) || preg_match('/^([^<>\s]+@[^<>\s]+)$/', trim($uid), $m)) {
                $emails[] = strtolower($m[1]);
            }
        }
        $now = time();
        // Verschlüsselungsschlüssel: jüngster gültiger Unterschlüssel mit passender Verwendung, sonst der Hauptschlüssel
        $enc = null;
        foreach ($k['subs'] as $s) {
            $expires = $s['expires_after'] ? $s['created'] + $s['expires_after'] : null;
            if ($s['revoked'] || ($expires !== null && $expires < $now) || !self::canEncrypt($s)) {
                continue;
            }
            if ($s['flags'] !== null && !($s['flags'] & 0x0C)) {
                continue;
            }
            if ($enc === null || $s['created'] > $enc['created']) {
                $enc = $s;
            }
        }
        if ($enc === null && self::canEncrypt($p) && ($k['flags'] === null || ($k['flags'] & 0x0C))) {
            $enc = $p;
        }
        $expires = $k['expires'] ? $p['created'] + $k['expires'] : null;
        return [
            'fingerprint' => $p['fingerprint'],
            'key_id' => substr($p['fingerprint'], -16),
            'emails' => array_values(array_unique($emails)),
            'user_ids' => array_map(static fn ($u) => mb_substr(self::utf8($u), 0, 300), $k['uids']),
            'created' => $p['created'],
            'expires' => $expires,
            'revoked' => $k['revoked'],
            'enc' => $enc === null ? null : array_diff_key($enc, ['flags' => 1, 'sig_time' => 1, 'expires_after' => 1, 'revoked' => 1]),
            // z. B. „Ed25519 / Curve25519“: Signaturschlüssel und Verschlüsselungs-Unterschlüssel
            'algo' => self::algoName($p) . ($enc !== null && self::algoName($enc) !== self::algoName($p) ? ' / ' . self::algoName($enc) : ''),
        ];
    }

    private static function canEncrypt(array $k): bool
    {
        return in_array($k['algo'], self::ALGO_RSA, true) || ($k['algo'] === self::ALGO_ECDH && $k['curve'] === self::OID_CV25519);
    }

    private static function algoName(array $k): string
    {
        return match (true) {
            in_array($k['algo'], self::ALGO_RSA, true) => 'RSA ' . (strlen($k['n']) * 8),
            $k['algo'] === 22 => 'Ed25519',
            $k['algo'] === self::ALGO_ECDH => $k['curve'] === self::OID_CV25519 ? 'Curve25519' : 'ECDH',
            $k['algo'] === 19 => 'ECDSA',
            $k['algo'] === 17 => 'DSA',
            default => 'Algorithmus ' . $k['algo'],
        };
    }

    /** Öffentlicher Schlüssel (v4): Version, Zeit, Algorithmus, Werte. */
    private static function parsePublicKey(string $body): array
    {
        $ver = ord($body[0] ?? "\0");
        if ($ver !== 4) {
            throw new \InvalidArgumentException($ver === 6
                ? 'Dieser Schlüssel hat das neue Format v6 (RFC 9580). Unterstützt werden v4-Schlüssel mit RSA oder Curve25519.'
                : 'Unbekanntes Schlüsselformat (Version ' . $ver . ').');
        }
        $created = unpack('N', substr($body, 1, 4))[1];
        $algo = ord($body[5]);
        $pos = 6;
        $k = ['algo' => $algo, 'created' => $created, 'fingerprint' => strtoupper(sha1("\x99" . pack('n', strlen($body)) . $body)), 'curve' => null];
        if (in_array($algo, self::ALGO_RSA, true)) {
            $k['n'] = self::mpi($body, $pos);
            $k['e'] = self::mpi($body, $pos);
        } elseif ($algo === self::ALGO_ECDH || $algo === 22 || $algo === 19) {
            $len = ord($body[$pos]);
            $k['curve'] = substr($body, $pos + 1, $len);
            $pos += 1 + $len;
            $k['point'] = self::mpi($body, $pos);
            if ($algo === self::ALGO_ECDH) {
                $kdfLen = ord($body[$pos]);
                $kdf = substr($body, $pos + 1, $kdfLen);
                $k['kdf_hash'] = ord($kdf[1] ?? "\x08");
                $k['kdf_sym'] = ord($kdf[2] ?? "\x09");
            }
        }
        $k['fp_bin'] = hex2bin(strtolower($k['fingerprint']));
        return $k;
    }

    /** Signatur v4: Typ, Erstellzeit, Ablauf des Schlüssels, Verwendungszweck. */
    private static function parseSignature(string $body): ?array
    {
        if (ord($body[0] ?? "\0") !== 4) {
            return null;
        }
        $type = ord($body[1]);
        $hlen = unpack('n', substr($body, 4, 2))[1];
        $sig = ['type' => $type, 'created' => 0, 'key_expires' => null, 'flags' => null];
        $sp = substr($body, 6, $hlen);
        $i = 0;
        while ($i < strlen($sp)) {
            $o = ord($sp[$i]);
            if ($o < 192) {
                $len = $o;
                $i += 1;
            } elseif ($o < 255) {
                $len = (($o - 192) << 8) + ord($sp[$i + 1]) + 192;
                $i += 2;
            } else {
                $len = unpack('N', substr($sp, $i + 1, 4))[1];
                $i += 5;
            }
            if ($len < 1) {
                break;
            }
            $st = ord($sp[$i]) & 0x7F;
            $data = substr($sp, $i + 1, $len - 1);
            if ($st === 2 && strlen($data) === 4) {
                $sig['created'] = unpack('N', $data)[1];
            } elseif ($st === 9 && strlen($data) === 4) {
                $sig['key_expires'] = unpack('N', $data)[1] ?: null;
            } elseif ($st === 27 && $data !== '') {
                $sig['flags'] = ord($data[0]);
            }
            $i += $len;
        }
        return $sig;
    }

    /** @return \Generator<array{0: int, 1: string}> Pakete als [Tag, Inhalt] */
    private static function packets(string $bin): \Generator
    {
        $i = 0;
        $n = strlen($bin);
        while ($i < $n) {
            $h = ord($bin[$i]);
            if (!($h & 0x80)) {
                throw new \InvalidArgumentException('Der PGP-Schlüssel ist beschädigt.');
            }
            $i++;
            if ($h & 0x40) {
                $tag = $h & 0x3F;
                $body = '';
                while (true) {
                    $o = ord($bin[$i] ?? "\0");
                    if ($o < 192) {
                        $len = $o;
                        $i += 1;
                        $partial = false;
                    } elseif ($o < 224) {
                        $len = (($o - 192) << 8) + ord($bin[$i + 1]) + 192;
                        $i += 2;
                        $partial = false;
                    } elseif ($o === 255) {
                        $len = unpack('N', substr($bin, $i + 1, 4))[1];
                        $i += 5;
                        $partial = false;
                    } else {
                        $len = 1 << ($o & 0x1F);
                        $i += 1;
                        $partial = true;
                    }
                    $body .= substr($bin, $i, $len);
                    $i += $len;
                    if (!$partial) {
                        break;
                    }
                }
            } else {
                $tag = ($h >> 2) & 0x0F;
                $lt = $h & 3;
                if ($lt === 3) {
                    $len = $n - $i;
                } else {
                    $bytes = [1, 2, 4][$lt];
                    $len = (int) hexdec(bin2hex(substr($bin, $i, $bytes)));
                    $i += $bytes;
                }
                $body = substr($bin, $i, $len);
                $i += $len;
            }
            yield [$tag, $body];
        }
    }

    private static function mpi(string $s, int &$pos): string
    {
        $bits = unpack('n', substr($s, $pos, 2))[1];
        $len = intdiv($bits + 7, 8);
        $v = substr($s, $pos + 2, $len);
        $pos += 2 + $len;
        return $v;
    }

    private static function toMpi(string $bytes): string
    {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '') {
            return "\0\0";
        }
        $bits = (strlen($bytes) - 1) * 8 + (int) floor(log(ord($bytes[0]), 2)) + 1;
        return pack('n', $bits) . $bytes;
    }

    // ================================================================= Verschlüsseln

    /** Verschlüsselt Daten an die angegebenen Schlüssel (aus parseKeys). @return string binäre OpenPGP-Nachricht */
    public static function encrypt(string $data, array $keys, ?int $now = null): string
    {
        if (!$keys) {
            throw new \InvalidArgumentException('Kein Schlüssel zum Verschlüsseln.');
        }
        $sessionKey = random_bytes(32);
        $out = '';
        foreach ($keys as $key) {
            if (empty($key['enc'])) {
                throw new \InvalidArgumentException('Der Schlüssel ' . self::pretty($key['fingerprint']) . ' kann nicht verschlüsseln.');
            }
            $out .= self::packet(1, self::pkesk($key['enc'], $sessionKey));
        }
        $literal = self::packet(11, 'b' . "\0" . pack('N', $now ?? time()) . $data);
        $prefix = random_bytes(16);
        $prefix .= substr($prefix, -2);
        $plain = $prefix . $literal . "\xD3\x14";
        $plain .= sha1($plain, true);
        $enc = openssl_encrypt($plain, 'aes-256-cfb', $sessionKey, OPENSSL_RAW_DATA, str_repeat("\0", 16));
        if ($enc === false) {
            throw new \RuntimeException('Verschlüsseln fehlgeschlagen.');
        }
        return $out . self::packet(18, "\x01" . $enc);
    }

    /** Public-Key Encrypted Session Key (v3). */
    private static function pkesk(array $k, string $sessionKey): string
    {
        $m = chr(self::SYM_AES256) . $sessionKey . pack('n', array_sum(array_map('ord', str_split($sessionKey))) % 65536);
        $head = "\x03" . substr($k['fp_bin'], -8) . chr($k['algo']);
        if (in_array($k['algo'], self::ALGO_RSA, true)) {
            $pem = self::rsaPem($k['n'], $k['e']);
            if (!openssl_public_encrypt($m, $c, $pem, OPENSSL_PKCS1_PADDING)) {
                throw new \RuntimeException('RSA-Verschlüsselung fehlgeschlagen.');
            }
            return $head . self::toMpi($c);
        }
        // ECDH mit Curve25519 (RFC 6637, „draft-ietf-openpgp-rfc4880bis“ für cv25519)
        $point = $k['point'];
        if (strlen($point) !== 33 || $point[0] !== "\x40") {
            throw new \InvalidArgumentException('Unerwartetes Format des Curve25519-Schlüssels.');
        }
        $eph = random_bytes(32);
        $ephPub = sodium_crypto_scalarmult_base($eph);
        $shared = sodium_crypto_scalarmult($eph, substr($point, 1));
        $hash = $k['kdf_hash'] ?? self::HASH_SHA256;
        $kek = $k['kdf_sym'] ?? self::SYM_AES256;
        $param = chr(strlen(self::OID_CV25519)) . self::OID_CV25519 . chr(self::ALGO_ECDH)
            . "\x03\x01" . chr($hash) . chr($kek) . 'Anonymous Sender    ' . $k['fp_bin'];
        $algo = match ($hash) { self::HASH_SHA512 => 'sha512', 9 => 'sha384', default => 'sha256' };
        $z = hash($algo, "\x00\x00\x00\x01" . $shared . $param, true);
        $kekLen = match ($kek) { self::SYM_AES128 => 16, 8 => 24, default => 32 };
        $pad = 8 - (strlen($m) % 8);
        $wrapped = self::aesKeyWrap(substr($z, 0, $kekLen), $m . str_repeat(chr($pad), $pad));
        return $head . self::toMpi("\x40" . $ephPub) . chr(strlen($wrapped)) . $wrapped;
    }

    /** AES Key Wrap (RFC 3394) mit AES-ECB. */
    public static function aesKeyWrap(string $kek, string $plain): string
    {
        $cipher = 'aes-' . (strlen($kek) * 8) . '-ecb';
        $n = intdiv(strlen($plain), 8);
        $a = "\xA6\xA6\xA6\xA6\xA6\xA6\xA6\xA6";
        $r = str_split($plain, 8);
        for ($j = 0; $j <= 5; $j++) {
            for ($i = 0; $i < $n; $i++) {
                $b = (string) openssl_encrypt($a . $r[$i], $cipher, $kek, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
                $t = $n * $j + $i + 1;
                $a = substr($b, 0, 8) ^ pack('J', $t);
                $r[$i] = substr($b, 8, 8);
            }
        }
        return $a . implode('', $r);
    }

    private static function rsaPem(string $n, string $e): string
    {
        $int = static fn (string $v) => "\x02" . self::derLen(strlen($v = (ord($v[0]) & 0x80 ? "\0" . $v : $v))) . $v;
        $seq = static fn (string $v) => "\x30" . self::derLen(strlen($v)) . $v;
        $rsa = $seq($int(ltrim($n, "\0")) . $int(ltrim($e, "\0")));
        $spki = $seq($seq("\x06\x09\x2A\x86\x48\x86\xF7\x0D\x01\x01\x01\x05\x00") . "\x03" . self::derLen(strlen($rsa) + 1) . "\0" . $rsa);
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function derLen(int $len): string
    {
        if ($len < 128) {
            return chr($len);
        }
        $b = ltrim(pack('N', $len), "\0");
        return chr(0x80 | strlen($b)) . $b;
    }

    /** Paket im neuen Format mit fester Länge. */
    private static function packet(int $tag, string $body): string
    {
        $len = strlen($body);
        $l = $len < 192 ? chr($len) : ($len < 8384 ? chr((($len - 192) >> 8) + 192) . chr(($len - 192) & 0xFF) : "\xFF" . pack('N', $len));
        return chr(0xC0 | $tag) . $l . $body;
    }

    // ================================================================= ASCII-Armor

    public static function armor(string $bin, string $type = 'MESSAGE'): string
    {
        $crc = self::crc24($bin);
        return "-----BEGIN PGP {$type}-----\r\n\r\n" . rtrim(chunk_split(base64_encode($bin), 64, "\r\n"))
            . "\r\n=" . base64_encode(substr(pack('N', $crc), 1)) . "\r\n-----END PGP {$type}-----\r\n";
    }

    public static function dearmor(string $text): string
    {
        if (!preg_match('/-----BEGIN PGP [A-Z ,0-9\/]+-----\r?\n(.*?)-----END PGP/s', $text, $m)) {
            return '';
        }
        $body = $m[1];
        // Kopfzeilen (Version: …, Comment: …) bis zur ersten Leerzeile überspringen
        $parts = preg_split('/\r?\n\r?\n/', $body, 2);
        $data = count($parts) === 2 && preg_match('/^[A-Za-z-]+: /', $parts[0]) ? $parts[1] : (count($parts) === 2 && trim($parts[0]) === '' ? $parts[1] : $body);
        $lines = array_filter(array_map('trim', preg_split('/\r?\n/', $data) ?: []), static fn ($l) => $l !== '' && $l[0] !== '=');
        return (string) base64_decode(implode('', $lines), true);
    }

    private static function crc24(string $data): int
    {
        $crc = 0xB704CE;
        for ($i = 0, $n = strlen($data); $i < $n; $i++) {
            $crc ^= ord($data[$i]) << 16;
            for ($j = 0; $j < 8; $j++) {
                $crc <<= 1;
                if ($crc & 0x1000000) {
                    $crc ^= 0x1864CFB;
                }
            }
        }
        return $crc & 0xFFFFFF;
    }

    // ================================================================= PGP/MIME

    /**
     * Verschlüsselt eine fertig gebaute Mail als PGP/MIME. Kopfzeilen bleiben lesbar,
     * der Inhalt samt Anhängen geht verschlüsselt hinaus – auch an den eigenen Schlüssel, falls hinterlegt.
     * @param list<string> $recipients
     */
    public static function protect(string $raw, array $recipients, string $ownEmail): string
    {
        $missing = self::missingKeys($recipients);
        if ($missing) {
            throw new \InvalidArgumentException('PGP-Verschlüsseln geht nicht: Für ' . implode(', ', $missing) . ' liegt kein PGP-Schlüssel vor. '
                . 'Unter Einstellungen → Sicherheit hinzufügen oder im Editor „Schlüssel suchen“ wählen.');
        }
        $keys = [];
        foreach (array_unique(array_map('strtolower', $recipients)) as $r) {
            $keys[$r] = self::keyFor($r);
        }
        $own = self::keyFor($ownEmail);
        if ($own !== null) {
            $keys[strtolower($ownEmail)] = $own;
        }
        $raw = preg_replace("/\r?\n/", "\r\n", $raw) ?? $raw;
        $pos = strpos($raw, "\r\n\r\n");
        $head = $pos === false ? $raw : substr($raw, 0, $pos);
        $body = $pos === false ? '' : substr($raw, $pos + 4);
        $outer = [];
        $content = [];
        foreach (preg_split('/\r\n(?![ \t])/', $head) ?: [] as $line) {
            if (preg_match('/^Content-[A-Za-z-]+:/i', $line)) {
                $content[] = $line;
            } elseif (!preg_match('/^MIME-Version:/i', $line)) {
                $outer[] = $line;
            }
        }
        $entity = implode("\r\n", $content) . "\r\n\r\n" . $body;
        $armored = self::armor(self::encrypt($entity, array_values($keys)));
        $boundary = '=_pgp_' . bin2hex(random_bytes(12));
        return implode("\r\n", $outer) . "\r\nMIME-Version: 1.0\r\n"
            . "Content-Type: multipart/encrypted; protocol=\"application/pgp-encrypted\";\r\n boundary=\"{$boundary}\"\r\n\r\n"
            . "This is an OpenPGP/MIME encrypted message (RFC 4880 and 3156)\r\n"
            . "--{$boundary}\r\nContent-Type: application/pgp-encrypted\r\nContent-Description: PGP/MIME version identification\r\n\r\nVersion: 1\r\n\r\n"
            . "--{$boundary}\r\nContent-Type: application/octet-stream; name=\"encrypted.asc\"\r\nContent-Description: OpenPGP encrypted message\r\n"
            . "Content-Disposition: inline; filename=\"encrypted.asc\"\r\n\r\n{$armored}\r\n--{$boundary}--\r\n";
    }

    // ================================================================= Gespeicherte Schlüssel

    /** Schlüssel hinzufügen (Datei oder eingefügter Text). @return list<array> gespeicherte Einträge */
    public static function import(string $data, string $source = 'manual'): array
    {
        $saved = [];
        foreach (self::parseKeys($data) as $k) {
            if ($k['enc'] === null) {
                throw new \InvalidArgumentException('Der Schlüssel ' . self::pretty($k['fingerprint']) . ' (' . $k['algo'] . ') kann nicht zum Verschlüsseln dienen. '
                    . 'Unterstützt werden RSA und Curve25519.');
            }
            if ($k['revoked']) {
                throw new \InvalidArgumentException('Der Schlüssel ' . self::pretty($k['fingerprint']) . ' wurde widerrufen.');
            }
            if (!$k['emails']) {
                throw new \InvalidArgumentException('Der Schlüssel ' . self::pretty($k['fingerprint']) . ' nennt keine E-Mail-Adresse.');
            }
            $db = Database::get();
            $bin = str_contains($data, '-----BEGIN PGP') ? self::dearmor($data) : $data;
            foreach ($k['emails'] as $email) {
                $row = ['fingerprint' => $k['fingerprint'], 'key_data' => base64_encode($bin), 'algo' => $k['algo'],
                    'user_id' => mb_substr($k['user_ids'][0] ?? '', 0, 300),
                    'expires_at' => $k['expires'] ? gmdate('Y-m-d H:i:s', $k['expires']) : null, 'source' => $source, 'updated_at' => $db->now()];
                $old = $db->one('SELECT id FROM #__pgp_keys WHERE email = :e', ['e' => $email]);
                if ($old === null) {
                    $db->insert('pgp_keys', ['email' => mb_substr($email, 0, 320)] + $row);
                } else {
                    $db->update('pgp_keys', $row, 'id = :id', ['id' => $old['id']]);
                }
                $saved[] = ['email' => $email, 'fingerprint' => self::pretty($k['fingerprint']), 'algo' => $k['algo']];
            }
        }
        return $saved;
    }

    /** Gültiger Schlüssel einer Adresse oder null. */
    public static function keyFor(string $email): ?array
    {
        try {
            $row = Database::get()->one('SELECT * FROM #__pgp_keys WHERE email = :e', ['e' => strtolower(trim($email))]);
        } catch (\Throwable) {
            return null;
        }
        if ($row === null || ($row['expires_at'] !== null && strtotime($row['expires_at'] . ' UTC') < time())) {
            return null;
        }
        foreach (self::parseKeys((string) base64_decode((string) $row['key_data'])) as $k) {
            if ($k['fingerprint'] === $row['fingerprint'] && $k['enc'] !== null && !$k['revoked']) {
                return $k;
            }
        }
        return null;
    }

    /** @param string[] $emails @return string[] */
    public static function missingKeys(array $emails): array
    {
        return array_values(array_filter(array_unique(array_map('strtolower', $emails)), static fn ($e) => self::keyFor($e) === null));
    }

    public static function keys(): array
    {
        return array_map(static fn ($r) => [
            'id' => (int) $r['id'], 'email' => (string) $r['email'], 'fingerprint' => self::pretty((string) $r['fingerprint']),
            'algo' => (string) $r['algo'], 'user_id' => (string) $r['user_id'], 'source' => (string) $r['source'],
            'expires' => $r['expires_at'] ? substr((string) $r['expires_at'], 0, 10) : null,
            'expired' => $r['expires_at'] !== null && strtotime($r['expires_at'] . ' UTC') < time(),
        ], Database::get()->all('SELECT * FROM #__pgp_keys ORDER BY email'));
    }

    public static function forget(int $id): void
    {
        Database::get()->delete('pgp_keys', 'id = :id', ['id' => $id]);
    }

    public static function pretty(string $fp): string
    {
        return strtoupper(implode(' ', str_split(strtoupper($fp), 4)));
    }

    // ================================================================= Web Key Directory

    /** WKD-Hash: z-base-32 von SHA-1 des klein geschriebenen lokalen Teils. */
    public static function wkdHash(string $local): string
    {
        $alphabet = 'ybndrfg8ejkmcpqxot1uwisza345h769';
        $bits = '';
        foreach (str_split(sha1(strtolower($local), true)) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= $alphabet[bindec(str_pad($chunk, 5, '0'))];
        }
        return $out;
    }

    /** @return list<string> Adressen, unter denen der Schlüssel liegen kann (erweitert, dann direkt). */
    public static function wkdUrls(string $email): array
    {
        [$local, $domain] = explode('@', strtolower(trim($email)), 2) + [1 => ''];
        if ($local === '' || !preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $domain)) {
            throw new \InvalidArgumentException('Ungültige Adresse.');
        }
        $hu = self::wkdHash($local);
        $l = rawurlencode($local);
        return [
            "https://openpgpkey.{$domain}/.well-known/openpgpkey/{$domain}/hu/{$hu}?l={$l}",
            "https://{$domain}/.well-known/openpgpkey/hu/{$hu}?l={$l}",
        ];
    }

    /** Schlüssel im Web Key Directory der Domain suchen und übernehmen. @return array|null gespeicherter Eintrag */
    public static function lookupWkd(string $email, ?callable $fetch = null): ?array
    {
        $email = strtolower(trim($email));
        $fetch ??= static function (string $url): ?string {
            try {
                $r = SafeHttp::fetch($url, 512 * 1024, 6);
            } catch (\Throwable) {
                return null;
            }
            return ($r['status'] ?? 0) === 200 && ($r['body'] ?? '') !== '' ? (string) $r['body'] : null;
        };
        foreach (self::wkdUrls($email) as $url) {
            $data = $fetch($url);
            if ($data === null) {
                continue;
            }
            try {
                $keys = self::parseKeys($data);
            } catch (\InvalidArgumentException) {
                continue;
            }
            // Nur Schlüssel, die genau diese Adresse tragen
            foreach ($keys as $k) {
                if (in_array($email, $k['emails'], true) && $k['enc'] !== null && !$k['revoked']) {
                    $db = Database::get();
                    $row = ['fingerprint' => $k['fingerprint'], 'key_data' => base64_encode(str_contains($data, '-----BEGIN PGP') ? self::dearmor($data) : $data),
                        'algo' => $k['algo'], 'user_id' => mb_substr($k['user_ids'][0] ?? '', 0, 300),
                        'expires_at' => $k['expires'] ? gmdate('Y-m-d H:i:s', $k['expires']) : null, 'source' => 'wkd', 'updated_at' => $db->now()];
                    $old = $db->one('SELECT id FROM #__pgp_keys WHERE email = :e', ['e' => $email]);
                    if ($old === null) {
                        $db->insert('pgp_keys', ['email' => $email] + $row);
                    } else {
                        $db->update('pgp_keys', $row, 'id = :id', ['id' => $old['id']]);
                    }
                    return ['email' => $email, 'fingerprint' => self::pretty($k['fingerprint']), 'algo' => $k['algo']];
                }
            }
        }
        return null;
    }

    private static function utf8(string $s): string
    {
        return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
    }
}
