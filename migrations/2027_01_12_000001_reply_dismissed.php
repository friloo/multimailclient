<?php
/**
 * „Keine Antwort nötig“: Mails, die im Posteingang bleiben, aber nicht mehr unter „Wartet auf mich“ stehen sollen.
 * Nur lokal gespeichert (kein IMAP-Schlüsselwort), weil nicht jeder Server eigene Schlüsselwörter dauerhaft speichert.
 * Idempotent: kann bei einem Abbruch gefahrlos erneut laufen.
 */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $has = (int) $db->value(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
        ['t' => $db->prefix() . 'messages', 'c' => 'reply_dismissed']
    ) > 0;
    if (!$has) {
        $db->exec('ALTER TABLE #__messages ADD COLUMN reply_dismissed TINYINT(1) NOT NULL DEFAULT 0');
    }
};
