<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Verschlüsselung gespeicherter Inhalte („im Ruhezustand“): ausgewählte Datenbankfelder und Dateien in storage/.
 *
 * - Schlüssel: aus dem App-Schlüssel in config/config.php abgeleitet (eigener Zweck, nicht derselbe wie für
 *   Passwörter). Ohne App-Schlüssel (z. B. während der Installation) wird nichts verschlüsselt.
 * - Felder: „~mmc1:“ + Base64 – XChaCha20-Poly1305 (libsodium) oder AES-256-GCM; vorher mit zlib gepackt,
 *   wenn das kleiner wird. Werte ohne diese Kennung sind Altbestand und werden unverändert gelesen.
 * - Dateien: Kopf „MMCF1“, dann Blöcke zu 64 KiB, jeder einzeln authentifiziert. Block-Nummer und
 *   „letzter Block“ stecken in den Zusatzdaten – so fällt Vertauschen oder Abschneiden auf. Große Dateien
 *   werden stückweise ver- und entschlüsselt, nie ganz in den Speicher geladen.
 *
 * Schutzziel: Ein Abzug der Datenbank oder des storage-Ordners (Sicherungen beim Hoster, phpMyAdmin,
 * Datenleck) zeigt keine Inhalte. Wer den Webspace samt config/config.php liest, kann entschlüsseln.
 */
final class Vault
{
    public const PREFIX = '~mmc1:';
    private const FILE_MAGIC = "MMCF1\0";
    private const CHUNK = 65536;
    private const TAG = 16;
    private const HEADER = 6 + 1 + 16; // Kennung, Verfahren, Datei-ID

    /**
     * Felder, die verschlüsselt gespeichert werden (Tabelle ohne Präfix => Spalten). Alles, wonach die
     * Datenbank suchen oder sortieren muss, bleibt lesbar.
     */
    public const FIELDS = [
        // Stufe 2 (1.19): auch Betreff, Namen, Vorschau und Empfänger – gesucht wird über den Blind-Index (BlindIndex)
        'messages' => ['subject', 'from_name', 'snippet', 'to_list', 'cc_list', 'reply_to'],
        'contacts' => ['name'],
        'drafts' => ['body_html', 'ai_note', 'subject', 'to_list', 'cc_list', 'bcc_list'],
        'signatures' => ['html', 'builder'],
        'snippets' => ['body_html'],
        'events' => ['description', 'summary', 'location'],
        'cal_objects' => ['data'],
        'address_cards' => ['vcard', 'fn', 'sort_key', 'org', 'emails', 'phones'],
        'mailings' => ['body_text', 'subject'],
        'mailing_recipients' => ['vars'],
        'audit_log' => ['details'],
        'auto_replies' => ['body'],
    ];

    /** Verzeichnisse in storage/, deren Dateien verschlüsselt werden */
    public const DIRS = ['mail', 'uploads', 'shared'];

    private static ?string $key = null;
    /** @var list<string> Frühere Schlüssel (config previous_keys) – nur zum Lesen. */
    private static array $old = [];
    private static bool $loaded = false;
    /** @var array<string, string> */
    private static array $subkeys = [];

    /** Nur für Tests: Schlüssel setzen (null = aus der Konfiguration, '' = aus). */
    public static function setKey(?string $raw, array $previousRaw = []): void
    {
        self::$subkeys = [];
        self::$key = $raw === null || $raw === '' ? null : self::derive($raw);
        self::$old = array_map([self::class, 'derive'], $previousRaw);
        self::$loaded = $raw !== null;
    }

    /** Schlüssel neu aus der Konfiguration lesen (nach dem Einspielen eines Schlüssels). */
    public static function reload(): void
    {
        self::$loaded = false;
        self::$subkeys = [];
        self::$key = null;
        self::$old = [];
    }

    public static function enabled(): bool
    {
        return self::key() !== null;
    }

    private static function key(): ?string
    {
        if (!self::$loaded) {
            self::$loaded = true;
            $raw = base64_decode((string) Config::get('app_key', ''), true);
            self::$key = $raw !== false && strlen($raw) >= 32 ? self::derive($raw) : null;
            self::$old = [];
            foreach ((array) Config::get('previous_keys', []) as $p) {
                $r = base64_decode((string) $p, true);
                if ($r !== false && strlen($r) >= 32) {
                    self::$old[] = self::derive($r);
                }
            }
        }
        return self::$key;
    }

    /** @return list<string> Aktueller und frühere Schlüssel – zum Entschlüsseln. */
    private static function keys(): array
    {
        $k = self::key();
        return $k === null ? [] : array_merge([$k], self::$old);
    }

    private static function derive(string $raw): string
    {
        return hash_hkdf('sha256', $raw, 32, 'multimailclient data at rest v1');
    }

    /**
     * Eigener Teilschlüssel für einen Zweck (z. B. den Blind-Index der Suche), abgeleitet vom aktuellen Schlüssel.
     * null ohne Schlüssel.
     */
    public static function subkey(string $purpose): ?string
    {
        $key = self::key();
        if ($key === null) {
            return null;
        }
        return self::$subkeys[$purpose] ??= hash_hkdf('sha256', $key, 32, 'multimailclient ' . $purpose);
    }

    private static function sodium(): bool
    {
        return function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt');
    }

    // ------------------------------------------------------------------ Felder

    public static function isSealed(mixed $v): bool
    {
        return is_string($v) && str_starts_with($v, self::PREFIX);
    }

    /** Wert verschlüsseln. Leere Werte (auch leere Listen „[]“), null und bereits Verschlüsseltes bleiben, wie sie sind. */
    public static function seal(mixed $v): mixed
    {
        if (!is_string($v) || $v === '' || $v === '[]' || self::isSealed($v) || ($key = self::key()) === null) {
            return $v;
        }
        $packed = function_exists('gzdeflate') && strlen($v) > 200 ? gzdeflate($v, 6) : false;
        $plain = $packed !== false && strlen($packed) < strlen($v) ? 'z' . $packed : 'r' . $v;
        if (self::sodium()) {
            $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
            $out = 's' . $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, 'f', $nonce, $key);
        } else {
            $iv = random_bytes(12);
            $tag = '';
            $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'f');
            if ($ct === false) {
                throw new \RuntimeException('Verschlüsselung fehlgeschlagen.');
            }
            $out = 'o' . $iv . $tag . $ct;
        }
        return self::PREFIX . base64_encode($out);
    }

    /** Wert entschlüsseln; nicht Verschlüsseltes kommt unverändert zurück. */
    public static function open(mixed $v): mixed
    {
        if (!self::isSealed($v)) {
            return $v;
        }
        $keys = self::keys();
        $raw = base64_decode(substr($v, strlen(self::PREFIX)), true);
        if ($keys === [] || $raw === false || $raw === '') {
            throw new \RuntimeException('Gespeicherter Inhalt kann nicht entschlüsselt werden – fehlt der App-Schlüssel in config/config.php?');
        }
        $plain = false;
        foreach ($keys as $key) {
            if ($raw[0] === 's' && self::sodium()) {
                $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
                $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw, 1 + $n), 'f', substr($raw, 1, $n), $key);
            } elseif ($raw[0] === 'o') {
                $plain = openssl_decrypt(substr($raw, 29), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 1, 12), substr($raw, 13, 16), 'f');
            }
            if ($plain !== false && $plain !== '') {
                break;
            }
        }
        if ($plain === false || $plain === '') {
            throw new \RuntimeException('Gespeicherter Inhalt kann nicht entschlüsselt werden – wurde der App-Schlüssel geändert?');
        }
        if ($plain[0] === 'z') {
            $out = gzinflate(substr($plain, 1));
            if ($out === false) {
                throw new \RuntimeException('Gespeicherter Inhalt ist beschädigt.');
            }
            return $out;
        }
        return substr($plain, 1);
    }

    /** Eine Ergebniszeile entschlüsseln (alle Spalten mit Kennung). */
    public static function openRow(mixed $row): mixed
    {
        if (!is_array($row)) {
            return self::isSealed($row) ? self::tryOpen($row) : $row;
        }
        foreach ($row as $k => $v) {
            if (is_string($v) && str_starts_with($v, self::PREFIX)) {
                $row[$k] = self::tryOpen($v);
            }
        }
        return $row;
    }

    /** Beim Lesen aus der Datenbank: Was sich nicht entschlüsseln lässt, bleibt stehen (und wird protokolliert). */
    private static function tryOpen(string $v): string
    {
        try {
            return (string) self::open($v);
        } catch (\RuntimeException $e) {
            static $logged = false;
            if (!$logged) {
                $logged = true;
                Log::error('Entschlüsseln fehlgeschlagen: ' . $e->getMessage());
            }
            return $v;
        }
    }

    /** Spalten für insert/update verschlüsseln, falls die Tabelle verschlüsselte Felder hat. */
    public static function sealData(string $table, array $data): array
    {
        $cols = self::FIELDS[$table] ?? null;
        if ($cols === null) {
            return $data;
        }
        foreach ($cols as $c) {
            if (array_key_exists($c, $data)) {
                $data[$c] = self::seal($data[$c]);
            }
        }
        return $data;
    }

    // ------------------------------------------------------------------ Dateien

    public static function isEncryptedFile(string $path): bool
    {
        $h = @fopen($path, 'rb');
        if ($h === false) {
            return false;
        }
        $magic = fread($h, 6);
        fclose($h);
        return $magic === self::FILE_MAGIC;
    }

    /** Größe des Inhalts (bei verschlüsselten Dateien ohne Kopf und Prüfsummen). */
    public static function plainSize(string $path): int
    {
        $size = (int) @filesize($path);
        if (!self::isEncryptedFile($path)) {
            return $size;
        }
        $body = $size - self::HEADER;
        $chunks = max(1, (int) ceil($body / (self::CHUNK + self::TAG)));
        return max(0, $body - $chunks * self::TAG);
    }

    /** Inhalt verschlüsselt schreiben (ohne Schlüssel: unverschlüsselt). */
    public static function writeFile(string $path, string $data, bool $lock = false): bool
    {
        if (self::key() === null) {
            return @file_put_contents($path, $data, $lock ? LOCK_EX : 0) !== false;
        }
        $tmp = $path . '.tmp' . bin2hex(random_bytes(4));
        $out = @fopen($tmp, 'wb');
        if ($out === false) {
            return false;
        }
        try {
            $in = fopen('php://memory', 'w+b');
            fwrite($in, $data);
            rewind($in);
            self::encryptStream($in, $out);
            fclose($in);
        } finally {
            fclose($out);
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    /** Ganze Datei lesen (verschlüsselt oder nicht). */
    public static function readFile(string $path): ?string
    {
        if (!self::isEncryptedFile($path)) {
            $data = @file_get_contents($path);
            return $data === false ? null : $data;
        }
        $out = fopen('php://memory', 'w+b');
        self::decryptTo($path, static function (string $chunk) use ($out): void {
            fwrite($out, $chunk);
        });
        rewind($out);
        $data = stream_get_contents($out);
        fclose($out);
        return $data === false ? null : $data;
    }

    /** Vorhandene Datei an Ort und Stelle verschlüsseln (stückweise). Gibt true zurück, wenn verschlüsselt wurde. */
    public static function encryptFileInPlace(string $path): bool
    {
        if (self::key() === null || !is_file($path) || self::isEncryptedFile($path)) {
            return false;
        }
        $mtime = @filemtime($path);
        $tmp = $path . '.tmp' . bin2hex(random_bytes(4));
        $in = @fopen($path, 'rb');
        $out = @fopen($tmp, 'wb');
        if ($in === false || $out === false) {
            if ($in) {
                fclose($in);
            }
            if ($out) {
                fclose($out);
                @unlink($tmp);
            }
            return false;
        }
        try {
            self::encryptStream($in, $out);
        } finally {
            fclose($in);
            fclose($out);
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            return false;
        }
        if ($mtime) {
            @touch($path, $mtime); // Alter für das Aufräumen des Zwischenspeichers erhalten
        }
        return true;
    }

    /** Datei stückweise ausgeben (Downloads), verschlüsselt oder nicht. */
    public static function output(string $path): void
    {
        if (!self::isEncryptedFile($path)) {
            readfile($path);
            return;
        }
        self::decryptTo($path, static function (string $chunk): void {
            echo $chunk;
            if (ob_get_level() === 0) {
                flush();
            }
        });
    }

    /** @param resource $in @param resource $out */
    private static function encryptStream($in, $out): void
    {
        $key = self::key() ?? throw new \RuntimeException('Kein App-Schlüssel.');
        $sodium = self::sodium();
        $fileId = random_bytes(16);
        $fileKey = hash_hkdf('sha256', $key, 32, 'file', $fileId);
        fwrite($out, self::FILE_MAGIC . ($sodium ? 's' : 'o') . $fileId);
        $i = 0;
        $cur = self::readChunk2($in, self::CHUNK);
        while (true) {
            $next = $cur === '' ? '' : self::readChunk2($in, self::CHUNK);
            $final = $next === '';
            fwrite($out, self::sealChunk($cur, $i, $final, $fileKey, $sodium));
            if ($final) {
                break;
            }
            $cur = $next;
            $i++;
        }
    }

    private static function sealChunk(string $plain, int $i, bool $final, string $fileKey, bool $sodium): string
    {
        $ad = pack('J', $i) . ($final ? "\1" : "\0");
        if ($sodium) {
            return sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, $ad, str_repeat("\0", 16) . pack('J', $i), $fileKey);
        }
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', $fileKey, OPENSSL_RAW_DATA, "\0\0\0\0" . pack('J', $i), $tag, $ad);
        if ($ct === false) {
            throw new \RuntimeException('Verschlüsselung fehlgeschlagen.');
        }
        return $ct . $tag;
    }

    /** @param callable(string): void $sink */
    private static function decryptTo(string $path, callable $sink): void
    {
        $keys = self::keys();
        if ($keys === []) {
            throw new \RuntimeException('Datei ist verschlüsselt, aber in config/config.php fehlt der App-Schlüssel.');
        }
        $in = fopen($path, 'rb');
        if ($in === false) {
            throw new \RuntimeException('Datei kann nicht gelesen werden.');
        }
        try {
            $head = fread($in, self::HEADER);
            if (!is_string($head) || strlen($head) !== self::HEADER || !str_starts_with($head, self::FILE_MAGIC)) {
                throw new \RuntimeException('Verschlüsselte Datei ist beschädigt.');
            }
            $sodium = $head[6] === 's';
            if ($sodium && !self::sodium()) {
                throw new \RuntimeException('Zum Entschlüsseln fehlt libsodium in PHP.');
            }
            $fileKeys = array_map(static fn (string $k): string => hash_hkdf('sha256', $k, 32, 'file', substr($head, 7, 16)), $keys);
            $fileKey = null;
            $size = self::CHUNK + self::TAG;
            $i = 0;
            $cur = self::readChunk2($in, $size);
            while (true) {
                $next = self::readChunk2($in, $size);
                $final = $next === '';
                if (strlen($cur) < self::TAG) {
                    throw new \RuntimeException('Verschlüsselte Datei ist unvollständig.');
                }
                $ad = pack('J', $i) . ($final ? "\1" : "\0");
                $plain = false;
                // Beim ersten Stück alle bekannten Schlüssel probieren, danach beim passenden bleiben
                foreach ($fileKey === null ? $fileKeys : [$fileKey] as $fk) {
                    $plain = $sodium
                        ? sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($cur, $ad, str_repeat("\0", 16) . pack('J', $i), $fk)
                        : openssl_decrypt(substr($cur, 0, -self::TAG), 'aes-256-gcm', $fk, OPENSSL_RAW_DATA, "\0\0\0\0" . pack('J', $i), substr($cur, -self::TAG), $ad);
                    if ($plain !== false) {
                        $fileKey = $fk;
                        break;
                    }
                }
                if ($plain === false) {
                    throw new \RuntimeException('Verschlüsselte Datei ist beschädigt oder der App-Schlüssel stimmt nicht.');
                }
                $sink($plain);
                if ($final) {
                    break;
                }
                $cur = $next;
                $i++;
            }
        } finally {
            fclose($in);
        }
    }

    /** @param resource $in */
    private static function readChunk2($in, int $size): string
    {
        $buf = '';
        while (strlen($buf) < $size && !feof($in)) {
            $part = fread($in, $size - strlen($buf));
            if ($part === false || $part === '') {
                break;
            }
            $buf .= $part;
        }
        return $buf;
    }
}
