<?php
/**
 * Filterregeln: Weiterleiten (nach einmaliger Freigabe der Zieladresse) und Warteschlange der Weiterleitungen.
 * Idempotent: kann bei einem Abbruch gefahrlos erneut laufen.
 */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $opts = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $has = static fn (string $table, string $col): bool => (int) $db->value(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
        ['t' => $db->prefix() . $table, 'c' => $col]
    ) > 0;

    if (!$has('rules', 'forward_approved')) {
        // Die freigegebene Adresse – gilt nur, solange sie der Weiterleitungsadresse der Regel entspricht
        $db->exec('ALTER TABLE #__rules ADD COLUMN forward_approved VARCHAR(254) NULL, ADD COLUMN forward_approved_at DATETIME NULL');
    }
    $db->exec("CREATE TABLE IF NOT EXISTS #__rule_forwards (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        rule_id INT UNSIGNED NOT NULL,
        message_id BIGINT UNSIGNED NOT NULL,
        target VARCHAR(254) NOT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'pending',
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        error VARCHAR(300) NULL,
        created_at DATETIME NOT NULL,
        sent_at DATETIME NULL,
        UNIQUE KEY uq_rule_msg (rule_id, message_id),
        KEY idx_status (status, created_at)
    ) {$opts}");
};
