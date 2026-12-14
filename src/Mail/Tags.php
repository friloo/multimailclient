<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Database;

/**
 * Farbige Schlagworte. Gespeichert als IMAP-Keyword an der Nachricht – damit sehen auch andere
 * Programme (Thunderbird, Apple Mail mit passenden Namen) dieselben Schlagworte.
 */
final class Tags
{
    public const COLORS = ['#ef4444', '#f97316', '#eab308', '#22c55e', '#14b8a6', '#3b82f6', '#8b5cf6', '#ec4899', '#64748b'];
    private const MAX = 50;

    public static function all(): array
    {
        return array_map([self::class, 'toPublic'], Database::get()->all('SELECT * FROM #__tags ORDER BY position, label'));
    }

    public static function toPublic(array $r): array
    {
        return ['id' => (int) $r['id'], 'keyword' => $r['keyword'], 'label' => $r['label'], 'color' => $r['color']];
    }

    /** IMAP-taugliches Keyword aus einem Namen: „Rechnung offen“ → „rechnung_offen“. */
    public static function keywordFor(string $label): string
    {
        $k = mb_strtolower(trim($label));
        $k = strtr($k, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        $k = (string) (function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $k) : $k);
        $k = preg_replace('/[^a-z0-9]+/', '_', strtolower($k)) ?? '';
        $k = trim($k, '_');
        return substr($k, 0, 40);
    }

    public static function save(array $in, ?int $id = null): array
    {
        $db = Database::get();
        $label = mb_substr(trim((string) ($in['label'] ?? '')), 0, 40);
        if ($label === '') {
            throw new \InvalidArgumentException('Bitte einen Namen angeben.');
        }
        $color = (string) ($in['color'] ?? '');
        if (!preg_match('/^#[0-9a-f]{6}$/i', $color)) {
            $color = self::COLORS[(int) $db->value('SELECT COUNT(*) FROM #__tags') % count(self::COLORS)];
        }
        if ($id !== null) {
            if (!$db->one('SELECT id FROM #__tags WHERE id = :id', ['id' => $id])) {
                throw new \InvalidArgumentException('Schlagwort nicht gefunden.');
            }
            // Das Keyword bleibt beim Umbenennen gleich – sonst verlören Nachrichten ihre Zuordnung
            $db->update('tags', ['label' => $label, 'color' => $color], 'id = :id', ['id' => $id]);
            return self::toPublic($db->one('SELECT * FROM #__tags WHERE id = :id', ['id' => $id]));
        }
        $kw = self::keywordFor($label);
        if ($kw === '') {
            throw new \InvalidArgumentException('Der Name braucht mindestens einen Buchstaben oder eine Ziffer.');
        }
        if ($db->one('SELECT id FROM #__tags WHERE keyword = :k', ['k' => $kw])) {
            throw new \InvalidArgumentException('Ein Schlagwort mit diesem Namen gibt es schon.');
        }
        if ((int) $db->value('SELECT COUNT(*) FROM #__tags') >= self::MAX) {
            throw new \InvalidArgumentException('Höchstens ' . self::MAX . ' Schlagworte.');
        }
        $newId = $db->insert('tags', ['keyword' => $kw, 'label' => $label, 'color' => $color, 'position' => 0, 'created_at' => $db->now()]);
        return self::toPublic($db->one('SELECT * FROM #__tags WHERE id = :id', ['id' => $newId]));
    }

    public static function delete(int $id): void
    {
        Database::get()->delete('tags', 'id = :id', ['id' => $id]);
    }

    /** Schlagwort an Nachrichten setzen oder entfernen (auf dem Server und lokal). */
    public static function apply(array $ids, string $keyword, bool $on): int
    {
        $keyword = strtolower($keyword);
        if (!preg_match('/^[a-z0-9$_.\-]{1,60}$/', $keyword)) {
            throw new \InvalidArgumentException('Ungültiges Schlagwort.');
        }
        $svc = new MailService();
        return $svc->setKeyword($ids, $keyword, $on);
    }
}
