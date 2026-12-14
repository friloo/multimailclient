<?php
/**
 * Volltextsuche: Text jeder Nachricht (Betreff, Absender, Empfänger, Inhalt ohne Zitate) in einem FULLTEXT-Index.
 * Idempotent: kann bei einem Abbruch gefahrlos erneut laufen.
 */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $opts = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $hasIndex = static fn (string $table, string $index): bool => (int) $db->value(
        'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :i',
        ['t' => $db->prefix() . $table, 'i' => $index]
    ) > 0;

    $db->exec("CREATE TABLE IF NOT EXISTS #__message_text (
        message_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        content MEDIUMTEXT NOT NULL,
        indexed_at DATETIME NOT NULL
    ) {$opts}");
    if (!$hasIndex('message_text', 'ft_message_text')) {
        try {
            $db->exec('ALTER TABLE #__message_text ADD FULLTEXT KEY ft_message_text (content)');
        } catch (\Throwable) {
            // Sehr alte Server ohne FULLTEXT für InnoDB: die Suche fällt dann auf LIKE zurück.
        }
    }
};
