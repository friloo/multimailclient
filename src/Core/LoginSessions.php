<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Angemeldete Geräte. Jede Browsersitzung trägt ein Zufallsmerkmal (in der Sitzung, nicht im Cookie);
 * in der Datenbank liegt nur dessen Hash. Wird ein Eintrag abgemeldet, gilt die Sitzung beim nächsten Aufruf nicht mehr.
 */
final class LoginSessions
{
    private const TOUCH_EVERY = 300;

    /** Prüft die aktuelle Sitzung und legt bei Bedarf ihren Eintrag an. false = abgemeldet. */
    public static function check(int $userId): bool
    {
        $db = Database::get();
        $token = Session::get('_ls');
        if (!is_string($token) || $token === '') {
            self::create($userId);
            return true;
        }
        $row = $db->one('SELECT id, user_id, revoked_at, last_seen_at, ip FROM #__login_sessions WHERE token_hash = :h', ['h' => hash('sha256', $token)]);
        if ($row === null || $row['revoked_at'] !== null || (int) $row['user_id'] !== $userId) {
            return false;
        }
        $ip = self::ip();
        if (time() - (int) strtotime($row['last_seen_at'] . ' UTC') > self::TOUCH_EVERY || $row['ip'] !== $ip) {
            $db->update('login_sessions', ['last_seen_at' => $db->now(), 'ip' => $ip, 'user_agent' => self::ua()], 'id = :id', ['id' => (int) $row['id']]);
        }
        return true;
    }

    public static function create(int $userId): void
    {
        $db = Database::get();
        $token = bin2hex(random_bytes(32));
        $db->insert('login_sessions', [
            'user_id' => $userId,
            'token_hash' => hash('sha256', $token),
            'user_agent' => self::ua(),
            'ip' => self::ip(),
            'created_at' => $db->now(),
            'last_seen_at' => $db->now(),
        ]);
        Session::set('_ls', $token);
    }

    /** Abmelden der aktuellen Sitzung (Logout). */
    public static function endCurrent(): void
    {
        $token = Session::get('_ls');
        if (is_string($token) && $token !== '') {
            $db = Database::get();
            $db->update('login_sessions', ['revoked_at' => $db->now()], 'token_hash = :h AND revoked_at IS NULL', ['h' => hash('sha256', $token)]);
        }
        Session::forget('_ls');
    }

    /** @return list<array{id: int, device: string, browser: string, os: string, ip: string, created_at: string, last_seen_at: string, current: bool}> */
    public static function list(int $userId): array
    {
        $db = Database::get();
        // Alte Einträge aufräumen: abgelaufen oder seit 30 Tagen abgemeldet
        $db->query('DELETE FROM #__login_sessions WHERE last_seen_at < :old OR (revoked_at IS NOT NULL AND revoked_at < :old2)', [
            'old' => gmdate('Y-m-d H:i:s', time() - Session::LIFETIME),
            'old2' => gmdate('Y-m-d H:i:s', time() - 30 * 86400),
        ]);
        $mine = hash('sha256', (string) Session::get('_ls', ''));
        $out = [];
        foreach ($db->all('SELECT * FROM #__login_sessions WHERE user_id = :u AND revoked_at IS NULL ORDER BY last_seen_at DESC LIMIT 100', ['u' => $userId]) as $r) {
            $d = self::describe((string) $r['user_agent']);
            $out[] = [
                'id' => (int) $r['id'],
                'browser' => $d['browser'],
                'os' => $d['os'],
                'mobile' => $d['mobile'],
                'ip' => (string) $r['ip'],
                'created_at' => \App\Mail\MailService::iso($r['created_at']),
                'last_seen_at' => \App\Mail\MailService::iso($r['last_seen_at']),
                'current' => hash_equals((string) $r['token_hash'], $mine),
            ];
        }
        return $out;
    }

    /** Einzelne Sitzung abmelden (nicht die eigene – dafür gibt es „Abmelden“). */
    public static function revoke(int $userId, int $id): bool
    {
        $db = Database::get();
        $mine = hash('sha256', (string) Session::get('_ls', ''));
        return $db->query('UPDATE #__login_sessions SET revoked_at = :n WHERE id = :id AND user_id = :u AND revoked_at IS NULL AND token_hash <> :mine', [
            'n' => $db->now(), 'id' => $id, 'u' => $userId, 'mine' => $mine,
        ])->rowCount() > 0;
    }

    /** Alle anderen Sitzungen abmelden. */
    public static function revokeOthers(int $userId): int
    {
        $db = Database::get();
        $mine = hash('sha256', (string) Session::get('_ls', ''));
        return $db->query('UPDATE #__login_sessions SET revoked_at = :n WHERE user_id = :u AND revoked_at IS NULL AND token_hash <> :mine', [
            'n' => $db->now(), 'u' => $userId, 'mine' => $mine,
        ])->rowCount();
    }

    /** Grobe Beschreibung aus dem User-Agent: „Firefox“, „Windows“. */
    public static function describe(string $ua): array
    {
        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($ua, 'Firefox/') || str_contains($ua, 'FxiOS') => 'Firefox',
            str_contains($ua, 'CriOS') || (str_contains($ua, 'Chrome/') && !str_contains($ua, 'Chromium')) => 'Chrome',
            str_contains($ua, 'Chromium') => 'Chromium',
            str_contains($ua, 'Safari/') => 'Safari',
            default => 'Browser',
        };
        $os = match (true) {
            str_contains($ua, 'iPhone') => 'iPhone',
            str_contains($ua, 'iPad') => 'iPad',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh') => 'Mac',
            str_contains($ua, 'CrOS') => 'ChromeOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => '',
        };
        return ['browser' => $browser, 'os' => $os, 'mobile' => in_array($os, ['iPhone', 'Android'], true) || str_contains($ua, 'Mobile')];
    }

    private static function ua(): string
    {
        return mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 400);
    }

    private static function ip(): string
    {
        return mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
    }
}
