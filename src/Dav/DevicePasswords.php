<?php
declare(strict_types=1);

namespace App\Dav;

use App\Core\Audit;
use App\Core\Database;
use App\Core\RateLimiter;
use App\Core\Request;

/**
 * Eigene Passwörter für Telefone und andere Geräte (CalDAV/CardDAV).
 * Das Anmeldepasswort taugt dafür nicht: Geräte können keine Zwei-Faktor-Anmeldung, und ein
 * verlorenes Telefon soll sich einzeln sperren lassen.
 */
final class DevicePasswords
{
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';
    public const MAX = 20;

    /** @return list<array{id: int, name: string, last_used_at: ?string, last_ip: ?string, created_at: string}> */
    public static function list(int $userId): array
    {
        $rows = Database::get()->all('SELECT id, name, last_used_at, last_ip, created_at FROM #__dav_passwords WHERE user_id = :u ORDER BY created_at DESC, id DESC', ['u' => $userId]);
        return array_map(static fn ($r) => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'last_used_at' => $r['last_used_at'] !== null ? gmdate('c', strtotime($r['last_used_at'] . ' UTC')) : null,
            'last_ip' => $r['last_ip'],
            'created_at' => gmdate('c', strtotime($r['created_at'] . ' UTC')),
        ], $rows);
    }

    /**
     * Neues Gerätepasswort. Es wird nur dieses eine Mal im Klartext zurückgegeben.
     * @return array{id: int, name: string, password: string}
     */
    public static function create(int $userId, string $name): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '') {
            throw new \InvalidArgumentException('Bitte einen Namen für das Gerät angeben, z. B. „iPhone“.');
        }
        $db = Database::get();
        if ((int) $db->value('SELECT COUNT(*) FROM #__dav_passwords WHERE user_id = :u', ['u' => $userId]) >= self::MAX) {
            throw new \InvalidArgumentException('Höchstens ' . self::MAX . ' Gerätepasswörter. Bitte zuerst ein altes widerrufen.');
        }
        $password = self::generate();
        $id = $db->insert('dav_passwords', [
            'user_id' => $userId,
            'name' => mb_substr($name, 0, 100),
            'hash' => password_hash($password, PASSWORD_DEFAULT),
            'created_at' => $db->now(),
        ]);
        Audit::log('dav.password_created', ['id' => $id, 'name' => $name]);
        return ['id' => $id, 'name' => mb_substr($name, 0, 100), 'password' => $password];
    }

    public static function revoke(int $userId, int $id): void
    {
        $db = Database::get();
        $name = $db->value('SELECT name FROM #__dav_passwords WHERE id = :id AND user_id = :u', ['id' => $id, 'u' => $userId]);
        if ($name === null || $name === false) {
            throw new \InvalidArgumentException('Gerätepasswort nicht gefunden.');
        }
        $db->delete('dav_passwords', 'id = :id AND user_id = :u', ['id' => $id, 'u' => $userId]);
        Audit::log('dav.password_revoked', ['id' => $id, 'name' => (string) $name]);
    }

    /** Vier Vierergruppen aus gut lesbaren Zeichen (≈ 79 Bit), z. B. „k7mq-2xpa-…“ */
    public static function generate(): string
    {
        $groups = [];
        for ($g = 0; $g < 4; $g++) {
            $s = '';
            for ($i = 0; $i < 4; $i++) {
                $s .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $groups[] = $s;
        }
        return implode('-', $groups);
    }

    /**
     * HTTP-Basic-Anmeldung eines Geräts prüfen.
     * @return array{0: string, 1: ?array} ['ok', Benutzer] | ['missing'|'invalid'|'limited', null]
     */
    public static function authenticate(Request $req): array
    {
        $h = (string) $req->header('authorization', '');
        if (!preg_match('/^Basic\s+([A-Za-z0-9+\/=]+)\s*$/i', $h, $m)) {
            return ['missing', null];
        }
        $plain = base64_decode($m[1], true);
        if ($plain === false || !str_contains($plain, ':')) {
            return ['invalid', null];
        }
        [$username, $password] = explode(':', $plain, 2);
        $ip = $req->ip();
        if (RateLimiter::tooManyAttempts($ip)) {
            return ['limited', null];
        }
        $db = Database::get();
        $user = $db->one('SELECT id, username, is_admin FROM #__users WHERE LOWER(username) = LOWER(:n)', ['n' => trim($username)]);
        // Gruppierung und Groß-/Kleinschreibung beim Abtippen verzeihen
        $normalized = strtolower(preg_replace('/[\s-]+/', '', $password) ?? '');
        if ($user !== null && $normalized !== '') {
            $formatted = strlen($normalized) === 16 ? implode('-', str_split($normalized, 4)) : $password;
            foreach ($db->all('SELECT id, hash, last_used_at FROM #__dav_passwords WHERE user_id = :u', ['u' => (int) $user['id']]) as $row) {
                if (password_verify($formatted, $row['hash'])) {
                    // Zuletzt benutzt: höchstens einmal pro Minute schreiben
                    if ($row['last_used_at'] === null || strtotime($row['last_used_at'] . ' UTC') < time() - 60) {
                        $db->update('dav_passwords', ['last_used_at' => $db->now(), 'last_ip' => mb_substr($ip, 0, 64)], 'id = :id', ['id' => (int) $row['id']]);
                    }
                    // Wie bei der normalen Anmeldung: Erfolg löscht frühere Fehlversuche dieser Adresse
                    if ((int) $db->value('SELECT COUNT(*) FROM #__login_attempts WHERE ip = :ip AND success = 0', ['ip' => $ip]) > 0) {
                        RateLimiter::hit($ip, true);
                    }
                    $user['device'] = (int) $row['id'];
                    return ['ok', $user];
                }
            }
        }
        RateLimiter::hit($ip, false);
        return ['invalid', null];
    }
}
