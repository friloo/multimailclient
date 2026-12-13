<?php
declare(strict_types=1);

namespace App\Core;

/** Bremst Anmeldeversuche: pro IP und insgesamt (es gibt nur ein Konto). */
final class RateLimiter
{
    private const WINDOW = 900;     // 15 Minuten
    private const PER_IP = 8;
    private const GLOBAL = 30;

    public static function tooManyAttempts(string $ip): bool
    {
        $db = Database::get();
        $since = gmdate('Y-m-d H:i:s', time() - self::WINDOW);
        $ipCount = (int) $db->value('SELECT COUNT(*) FROM #__login_attempts WHERE ip = :ip AND success = 0 AND created_at > :s', ['ip' => $ip, 's' => $since]);
        if ($ipCount >= self::PER_IP) {
            return true;
        }
        $all = (int) $db->value('SELECT COUNT(*) FROM #__login_attempts WHERE success = 0 AND created_at > :s', ['s' => $since]);
        return $all >= self::GLOBAL;
    }

    public static function hit(string $ip, bool $success): void
    {
        $db = Database::get();
        $db->insert('login_attempts', ['ip' => $ip, 'success' => $success ? 1 : 0, 'created_at' => $db->now()]);
        if ($success) {
            $db->delete('login_attempts', 'ip = :ip AND success = 0', ['ip' => $ip]);
        }
        if (random_int(1, 50) === 1) {
            $db->delete('login_attempts', 'created_at < :d', ['d' => gmdate('Y-m-d H:i:s', time() - 86400 * 7)]);
        }
    }
}
