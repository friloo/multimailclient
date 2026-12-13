<?php
declare(strict_types=1);

namespace App\Mcp;

use App\Core\Database;

/** Zugangstoken für die MCP-Schnittstelle. Gespeichert wird nur der SHA-256-Hash. */
final class Tokens
{
    public const SCOPES = [
        'read' => 'Lesen: Konten, Ordner, Nachrichten durchsuchen und lesen',
        'organize' => 'Ordnen: markieren, verschieben, in den Papierkorb legen, Ordner anlegen',
        'draft' => 'Entwürfe: E-Mails vorbereiten – Versand nur nach Ihrer Freigabe',
        'unsubscribe' => 'Newsletter-Abmeldung automatisch durchführen',
    ];

    /** @return array{id: int, token: string} Klartext-Token wird nur einmal angezeigt */
    public static function create(string $name, array $scopes): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new \InvalidArgumentException('Bitte einen Namen (max. 100 Zeichen) angeben.');
        }
        $scopes = array_values(array_intersect(array_keys(self::SCOPES), $scopes));
        if (!$scopes) {
            throw new \InvalidArgumentException('Bitte mindestens eine Berechtigung wählen.');
        }
        $token = 'mmc_' . bin2hex(random_bytes(24));
        $db = Database::get();
        $id = $db->insert('api_tokens', [
            'name' => $name,
            'token_hash' => hash('sha256', $token),
            'token_prefix' => substr($token, 0, 12),
            'scopes' => implode(',', $scopes),
            'created_at' => $db->now(),
        ]);
        return ['id' => $id, 'token' => $token];
    }

    public static function verify(string $token): ?array
    {
        $token = trim($token);
        if (!preg_match('/^mmc_[0-9a-f]{48}$/', $token)) {
            return null;
        }
        $db = Database::get();
        $row = $db->one('SELECT * FROM #__api_tokens WHERE token_hash = :h AND revoked = 0', ['h' => hash('sha256', $token)]);
        if ($row === null) {
            return null;
        }
        if ($row['last_used_at'] === null || strtotime($row['last_used_at'] . ' UTC') < time() - 60) {
            $db->update('api_tokens', ['last_used_at' => $db->now()], 'id = :id', ['id' => (int) $row['id']]);
        }
        $row['scopes'] = array_filter(explode(',', (string) $row['scopes']));
        return $row;
    }

    public static function list(): array
    {
        return array_map(static fn ($r) => [
            'id' => (int) $r['id'],
            'name' => $r['name'],
            'prefix' => $r['token_prefix'],
            'scopes' => array_filter(explode(',', (string) $r['scopes'])),
            'created_at' => $r['created_at'],
            'last_used_at' => $r['last_used_at'],
        ], Database::get()->all('SELECT * FROM #__api_tokens WHERE revoked = 0 ORDER BY id DESC'));
    }

    public static function revoke(int $id): void
    {
        Database::get()->update('api_tokens', ['revoked' => 1], 'id = :id', ['id' => $id]);
    }
}
