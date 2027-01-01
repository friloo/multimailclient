<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Symmetrische Verschlüsselung der Kontozugangsdaten mit dem App-Schlüssel aus
 * config/config.php. Libsodium (XSalsa20-Poly1305) wenn vorhanden, sonst AES-256-GCM.
 */
final class Crypto
{
    /** @var list<string> Frühere Schlüssel – nur zum Entschlüsseln. */
    private array $old = [];

    /** @param list<string> $previous Frühere Rohschlüssel (config previous_keys) */
    public function __construct(private string $key, array $previous = [])
    {
        if (strlen($this->key) < 32) {
            throw new \InvalidArgumentException('App-Schlüssel zu kurz.');
        }
        $this->key = substr(hash('sha256', $this->key, true), 0, 32);
        foreach ($previous as $p) {
            if (strlen($p) >= 32) {
                $this->old[] = substr(hash('sha256', $p, true), 0, 32);
            }
        }
    }

    public static function fromConfig(): self
    {
        $raw = base64_decode((string) Config::get('app_key', ''), true);
        if ($raw === false || strlen($raw) < 32) {
            throw new \RuntimeException('Kein gültiger App-Schlüssel in config/config.php.');
        }
        $prev = [];
        foreach ((array) Config::get('previous_keys', []) as $p) {
            $r = base64_decode((string) $p, true);
            if ($r !== false) {
                $prev[] = $r;
            }
        }
        return new self($raw, $prev);
    }

    public static function generateKey(): string
    {
        return base64_encode(random_bytes(32));
    }

    public function encrypt(string $plain): string
    {
        if (function_exists('sodium_crypto_secretbox')) {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            return 's1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key));
        }
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($ct === false) {
            throw new \RuntimeException('Verschlüsselung fehlgeschlagen.');
        }
        return 'o1:' . base64_encode($iv . $tag . $ct);
    }

    public function decrypt(string $cipher): string
    {
        if ($cipher === '') {
            return '';
        }
        [$ver, $payload] = array_pad(explode(':', $cipher, 2), 2, '');
        $raw = base64_decode($payload, true);
        if ($raw === false) {
            throw new \RuntimeException('Verschlüsselter Wert ist beschädigt.');
        }
        if ($ver !== 's1' && $ver !== 'o1') {
            throw new \RuntimeException('Unbekanntes Verschlüsselungsformat.');
        }
        $plain = false;
        foreach (array_merge([$this->key], $this->old) as $key) {
            $plain = $ver === 's1'
                ? sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key)
                : openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
            if ($plain !== false) {
                break;
            }
        }
        if ($plain === false) {
            throw new \RuntimeException('Entschlüsselung fehlgeschlagen – wurde der App-Schlüssel geändert?');
        }
        return $plain;
    }
}
