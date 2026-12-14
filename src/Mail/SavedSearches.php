<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Database;

/** Gespeicherte Suchen – erscheinen in der Seitenleiste mit der Zahl ungelesener Treffer. */
final class SavedSearches
{
    private const MAX = 30;

    public static function all(bool $withCounts = false): array
    {
        $rows = Database::get()->all('SELECT * FROM #__saved_searches ORDER BY position, id');
        $svc = $withCounts ? new MailService() : null;
        return array_map(static function ($r) use ($svc) {
            $out = ['id' => (int) $r['id'], 'name' => $r['name'], 'query' => $r['query']];
            if ($svc !== null) {
                try {
                    $out['unread'] = $svc->countMatching('all', $r['query'] . ' ist:ungelesen');
                } catch (\Throwable) {
                    $out['unread'] = 0;
                }
            }
            return $out;
        }, $rows);
    }

    public static function save(array $in, ?int $id = null): array
    {
        $db = Database::get();
        $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 100);
        $query = mb_substr(trim((string) ($in['query'] ?? '')), 0, 1000);
        if ($query === '') {
            throw new \InvalidArgumentException('Die Suche ist leer.');
        }
        if ($name === '') {
            $name = mb_substr($query, 0, 60);
        }
        if ($id !== null) {
            $db->update('saved_searches', ['name' => $name, 'query' => $query], 'id = :id', ['id' => $id]);
        } else {
            if ((int) $db->value('SELECT COUNT(*) FROM #__saved_searches') >= self::MAX) {
                throw new \InvalidArgumentException('Höchstens ' . self::MAX . ' gespeicherte Suchen.');
            }
            $pos = (int) $db->value('SELECT COALESCE(MAX(position), 0) + 1 FROM #__saved_searches');
            $id = $db->insert('saved_searches', ['name' => $name, 'query' => $query, 'view' => 'all', 'position' => $pos, 'created_at' => $db->now()]);
        }
        return ['id' => $id, 'name' => $name, 'query' => $query];
    }

    public static function delete(int $id): void
    {
        Database::get()->delete('saved_searches', 'id = :id', ['id' => $id]);
    }
}
