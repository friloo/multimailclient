<?php
declare(strict_types=1);

namespace App\Support;

use App\Core\Config;
use App\Core\Database;
use App\Core\Vault;

/**
 * Sicherung des App-Schlüssels (config/config.php: app_key und previous_keys).
 *
 * Die Datei enthält die Schlüssel verschlüsselt mit einem frei gewählten Sicherungspasswort
 * (PBKDF2-SHA256, 600 000 Runden; AES-256-GCM oder – ohne OpenSSL – XSalsa20-Poly1305).
 * Beim Einspielen bleibt der aktuelle Schlüssel der Hauptschlüssel; eingespielte Schlüssel
 * kommen als frühere Schlüssel dazu. So bleiben alte und neue Daten lesbar, nichts wird ersetzt.
 */
final class KeyBackup
{
    public const FORMAT = 'multimailclient-schluessel';
    public const MIN_PASSWORD = 10;
    private const ITER = 600000;

    /** Kennung eines Rohschlüssels zum Vergleichen (verrät den Schlüssel nicht). */
    public static function keyId(string $raw): string
    {
        return implode('-', str_split(strtoupper(substr(hash('sha256', 'multimailclient key id|' . $raw), 0, 12)), 4));
    }

    /** @return list<string> Alle Rohschlüssel aus der Konfiguration, Hauptschlüssel zuerst. */
    public static function currentKeys(): array
    {
        $out = [];
        foreach (array_merge([(string) Config::get('app_key', '')], (array) Config::get('previous_keys', [])) as $b64) {
            $raw = base64_decode((string) $b64, true);
            if ($raw !== false && strlen($raw) >= 32 && !in_array($raw, $out, true)) {
                $out[] = $raw;
            }
        }
        return $out;
    }

    /** @return list<string> Kennungen der eingetragenen Schlüssel. */
    public static function ids(): array
    {
        return array_map([self::class, 'keyId'], self::currentKeys());
    }

    /** Wurde eine Sicherung heruntergeladen, die alle eingetragenen Schlüssel enthält? */
    public static function backedUp(): bool
    {
        $last = \App\Core\Settings::get('key_backup');
        return is_array($last) && array_diff(self::ids(), (array) ($last['ids'] ?? [])) === [];
    }

    public static function export(string $password): array
    {
        if (mb_strlen($password) < self::MIN_PASSWORD) {
            throw new \InvalidArgumentException('Das Sicherungspasswort braucht mindestens ' . self::MIN_PASSWORD . ' Zeichen.');
        }
        $keys = self::currentKeys();
        if ($keys === []) {
            throw new \RuntimeException('In config/config.php ist kein gültiger Schlüssel eingetragen.');
        }
        $plain = json_encode(['keys' => array_map('base64_encode', $keys)]);
        $salt = random_bytes(16);
        $k = hash_pbkdf2('sha256', $password, $salt, self::ITER, 32, true);
        if (function_exists('openssl_encrypt')) {
            $iv = random_bytes(12);
            $tag = '';
            $ct = openssl_encrypt((string) $plain, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, $iv, $tag, self::FORMAT);
            $cipher = ['alg' => 'aes-256-gcm', 'iv' => base64_encode($iv), 'data' => base64_encode($ct . $tag)];
        } else {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $cipher = ['alg' => 'xsalsa20-poly1305', 'iv' => base64_encode($nonce), 'data' => base64_encode(sodium_crypto_secretbox((string) $plain, $nonce, $k))];
        }
        return [
            'format' => self::FORMAT,
            'version' => 1,
            'hinweis' => 'Schlüssel für die gespeicherten Inhalte von MultiMailClient. Einspielen unter Einstellungen → Sicherung. Ohne das Sicherungspasswort nicht lesbar.',
            'created' => gmdate('c'),
            'key_ids' => array_map([self::class, 'keyId'], $keys),
            'kdf' => ['alg' => 'pbkdf2-sha256', 'iterations' => self::ITER, 'salt' => base64_encode($salt)],
            'cipher' => $cipher,
        ];
    }

    /** @return list<string> Rohschlüssel aus einer Sicherungsdatei. */
    public static function decode(array $file, string $password): array
    {
        if (($file['format'] ?? '') !== self::FORMAT || !is_array($file['kdf'] ?? null) || !is_array($file['cipher'] ?? null)) {
            throw new \InvalidArgumentException('Das ist keine Schlüsselsicherung von MultiMailClient.');
        }
        $salt = base64_decode((string) ($file['kdf']['salt'] ?? ''), true);
        $iter = (int) ($file['kdf']['iterations'] ?? 0);
        $iv = base64_decode((string) ($file['cipher']['iv'] ?? ''), true);
        $data = base64_decode((string) ($file['cipher']['data'] ?? ''), true);
        if ($salt === false || $iv === false || $data === false || $iter < 100000 || $iter > 10000000) {
            throw new \InvalidArgumentException('Die Schlüsselsicherung ist beschädigt.');
        }
        $k = hash_pbkdf2('sha256', $password, $salt, $iter, 32, true);
        $plain = false;
        if (($file['cipher']['alg'] ?? '') === 'aes-256-gcm' && strlen($data) > 16) {
            $plain = openssl_decrypt(substr($data, 0, -16), 'aes-256-gcm', $k, OPENSSL_RAW_DATA, $iv, substr($data, -16), self::FORMAT);
        } elseif (($file['cipher']['alg'] ?? '') === 'xsalsa20-poly1305' && function_exists('sodium_crypto_secretbox_open')) {
            $plain = sodium_crypto_secretbox_open($data, $iv, $k);
        }
        $json = $plain === false ? null : json_decode($plain, true);
        if (!is_array($json) || !is_array($json['keys'] ?? null)) {
            throw new \InvalidArgumentException('Das Sicherungspasswort ist falsch oder die Datei ist beschädigt.');
        }
        $keys = [];
        foreach ($json['keys'] as $b64) {
            $raw = base64_decode((string) $b64, true);
            if ($raw !== false && strlen($raw) >= 32) {
                $keys[] = $raw;
            }
        }
        if ($keys === []) {
            throw new \InvalidArgumentException('Die Schlüsselsicherung enthält keinen Schlüssel.');
        }
        return $keys;
    }

    /**
     * Schlüssel aus einer Sicherung als frühere Schlüssel eintragen.
     * @return array{added:int, known:int, unreadable_before:int, unreadable_after:int}
     */
    public static function import(array $file, string $password, ?string $configFile = null): array
    {
        $restored = self::decode($file, $password);
        $have = self::currentKeys();
        $new = array_values(array_filter($restored, static fn (string $k): bool => !in_array($k, $have, true)));
        $added = count($new);
        $before = self::unreadable();
        if ($new !== []) {
            $config = Config::load();
            if ($have === []) {
                // Kein gültiger Schlüssel eingetragen: erster eingespielter wird Hauptschlüssel
                $config['app_key'] = base64_encode(array_shift($new));
            }
            $config['previous_keys'] = array_values(array_unique(array_merge(
                array_map('strval', (array) ($config['previous_keys'] ?? [])),
                array_map('base64_encode', $new)
            )));
            Config::write($config, $configFile);
            Vault::reload();
        }
        return [
            'added' => $added,
            'known' => count($restored) - $added,
            'unreadable_before' => $before,
            'unreadable_after' => $added === 0 ? $before : self::unreadable(),
        ];
    }

    /** Anzahl gespeicherter Einträge, die sich mit den eingetragenen Schlüsseln nicht öffnen lassen (höchstens $limit je Feld). */
    public static function unreadable(int $limit = 2000): int
    {
        $db = Database::get();
        $n = 0;
        foreach (Vault::FIELDS as $table => $cols) {
            foreach ($cols as $col) {
                try {
                    // Die Datenbankschicht entschlüsselt beim Lesen; was verschlüsselt bleibt, passt zu keinem Schlüssel.
                    $rows = $db->all('SELECT ' . $col . ' AS v FROM #__' . $table . ' WHERE ' . $col . " LIKE '~mmc1:%' LIMIT " . $limit);
                } catch (\Throwable) {
                    continue;
                }
                foreach ($rows as $r) {
                    if (Vault::isSealed($r['v'] ?? null)) {
                        $n++;
                    }
                }
            }
        }
        return $n;
    }
}
