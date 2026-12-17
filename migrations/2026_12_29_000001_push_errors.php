<?php
/**
 * Web-Push: letzte Fehlermeldung des Push-Dienstes je Gerät merken, damit sie in den Einstellungen sichtbar ist.
 * Idempotent: kann bei einem Abbruch gefahrlos erneut laufen.
 */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $has = static fn (string $table, string $col): bool => (int) $db->value(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
        ['t' => $db->prefix() . $table, 'c' => $col]
    ) > 0;
    if (!$has('push_subscriptions', 'last_error')) {
        $db->exec('ALTER TABLE #__push_subscriptions ADD COLUMN last_error VARCHAR(255) NULL');
    }
    if (!$has('push_subscriptions', 'last_error_at')) {
        $db->exec('ALTER TABLE #__push_subscriptions ADD COLUMN last_error_at DATETIME NULL');
    }
};
