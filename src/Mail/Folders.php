<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Database;

final class Folders
{
    public const ROLE_ORDER = ['inbox' => 0, 'drafts' => 1, 'sent' => 2, 'archive' => 3, 'junk' => 4, 'trash' => 5];

    private const NAMES = [
        'sent' => ['sent', 'sent items', 'sent messages', 'sent mail', 'gesendet', 'gesendete objekte', 'gesendete elemente', 'gesendete nachrichten'],
        'drafts' => ['drafts', 'draft', 'entwürfe', 'entwurf'],
        'trash' => ['trash', 'deleted', 'deleted items', 'deleted messages', 'papierkorb', 'gelöschte elemente', 'gelöschte objekte', 'bin'],
        'junk' => ['junk', 'spam', 'junk e-mail', 'junk-e-mail', 'junk email', 'werbung'],
        'archive' => ['archive', 'archiv', 'archives'],
    ];

    public static function detectRole(string $path, array $flags, ?string $delimiter): ?string
    {
        if (strtoupper($path) === 'INBOX') {
            return 'inbox';
        }
        foreach (['\\sent' => 'sent', '\\drafts' => 'drafts', '\\trash' => 'trash', '\\junk' => 'junk', '\\archive' => 'archive', '\\all' => 'all'] as $flag => $role) {
            if (in_array($flag, $flags, true)) {
                return $role;
            }
        }
        $name = \App\Mail\Imap\ImapClient::decodeName($path);
        $last = $delimiter !== null && $delimiter !== '' ? (string) substr((string) strrchr($delimiter . $name, $delimiter), 1) : $name;
        $last = mb_strtolower(trim($last));
        foreach (self::NAMES as $role => $names) {
            if (in_array($last, $names, true)) {
                return $role;
            }
        }
        return null;
    }

    public static function byRole(int $accountId, string $role): ?array
    {
        return Database::get()->one(
            'SELECT * FROM #__folders WHERE account_id = :a AND role = :r AND selectable = 1 ORDER BY id LIMIT 1',
            ['a' => $accountId, 'r' => $role]
        );
    }

    public static function find(int $id): ?array
    {
        return Database::get()->one('SELECT * FROM #__folders WHERE id = :id', ['id' => $id]);
    }

    public static function forAccount(int $accountId): array
    {
        $rows = Database::get()->all('SELECT * FROM #__folders WHERE account_id = :a ORDER BY path', ['a' => $accountId]);
        usort($rows, static function ($a, $b) {
            $ra = self::ROLE_ORDER[$a['role'] ?? ''] ?? 10;
            $rb = self::ROLE_ORDER[$b['role'] ?? ''] ?? 10;
            return $ra <=> $rb ?: strnatcasecmp($a['name'], $b['name']);
        });
        return $rows;
    }

    public static function toPublic(array $f): array
    {
        $delim = $f['delimiter'] ?? null;
        $depth = ($delim !== null && $delim !== '' && $f['role'] === null) ? substr_count($f['name'], $delim) : 0;
        $label = $f['name'];
        if ($delim !== null && $delim !== '' && str_contains($label, $delim)) {
            $label = (string) substr((string) strrchr($label, $delim), 1);
        }
        $labels = ['inbox' => 'Posteingang', 'sent' => 'Gesendet', 'drafts' => 'Entwürfe', 'trash' => 'Papierkorb', 'junk' => 'Spam', 'archive' => 'Archiv'];
        return [
            'id' => (int) $f['id'],
            'account_id' => (int) $f['account_id'],
            'path' => $f['path'],
            'name' => $f['name'],
            'label' => $labels[$f['role'] ?? ''] ?? $label,
            'depth' => $depth,
            'role' => $f['role'],
            'selectable' => (bool) $f['selectable'],
            'sync_enabled' => (bool) $f['sync_enabled'],
            'total' => (int) $f['total'],
            'unread' => (int) $f['unread'],
        ];
    }
}
