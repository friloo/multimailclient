<?php
/**
 * Große Postfächer: Sortierzeitpunkt als eigene, indizierte Spalte (Eingang bzw. „wieder vorgelegt“),
 * damit die Liste nicht bei jedem Aufruf alle Nachrichten sortieren muss. Dazu Indizes für Ungelesen/Newsletter.
 * Idempotent: kann bei einem Abbruch gefahrlos erneut laufen.
 */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $has = static fn (string $table, string $col): bool => (int) $db->value(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
        ['t' => $db->prefix() . $table, 'c' => $col]
    ) > 0;
    $hasIndex = static fn (string $table, string $index): bool => (int) $db->value(
        'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :i',
        ['t' => $db->prefix() . $table, 'i' => $index]
    ) > 0;

    if (!$has('messages', 'sort_at')) {
        $db->exec('ALTER TABLE #__messages ADD COLUMN sort_at DATETIME NULL');
    }
    // in Stücken, damit auch sehr große Tabellen nicht an Zeitlimits scheitern
    do {
        $n = $db->query('UPDATE #__messages SET sort_at = GREATEST(received_at, COALESCE(resurfaced_at, received_at)) WHERE sort_at IS NULL LIMIT 20000')->rowCount();
    } while ($n > 0);
    if (!$hasIndex('messages', 'idx_messages_folder_sort')) {
        $db->exec('ALTER TABLE #__messages ADD INDEX idx_messages_folder_sort (folder_id, sort_at)');
    }
    if (!$hasIndex('messages', 'idx_messages_sort')) {
        $db->exec('ALTER TABLE #__messages ADD INDEX idx_messages_sort (sort_at)');
    }
    if (!$hasIndex('messages', 'idx_messages_unread')) {
        $db->exec('ALTER TABLE #__messages ADD INDEX idx_messages_unread (seen, sort_at)');
    }
    if (!$hasIndex('messages', 'idx_messages_flagged')) {
        $db->exec('ALTER TABLE #__messages ADD INDEX idx_messages_flagged (flagged, sort_at)');
    }
};
