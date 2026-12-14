<?php
/**
 * Signierte/verschlüsselte Nachrichten kennzeichnen (0 = nein, 1 = signiert, 2 = verschlüsselt).
 * Idempotent: kann bei einem Abbruch gefahrlos erneut laufen.
 */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $has = static fn (string $table, string $col): bool => (int) $db->value(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
        ['t' => $db->prefix() . $table, 'c' => $col]
    ) > 0;
    if (!$has('messages', 'crypto')) {
        $db->exec('ALTER TABLE #__messages ADD COLUMN crypto TINYINT UNSIGNED NOT NULL DEFAULT 0');
    }
};
