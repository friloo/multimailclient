<?php
/**
 * Automatische Antworten je Postfach, verschickt von MultiMailClient selbst (Cron).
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

    $db->exec("CREATE TABLE IF NOT EXISTS #__auto_replies (
        account_id INT UNSIGNED NOT NULL PRIMARY KEY,
        enabled TINYINT(1) NOT NULL DEFAULT 0,
        subject VARCHAR(500) NOT NULL DEFAULT '',
        body MEDIUMTEXT NULL,
        start_at DATETIME NULL,
        end_at DATETIME NULL,
        start_date VARCHAR(10) NOT NULL DEFAULT '',
        end_date VARCHAR(10) NOT NULL DEFAULT '',
        days SMALLINT UNSIGNED NOT NULL DEFAULT 4,
        only_known TINYINT(1) NOT NULL DEFAULT 0,
        only_direct TINYINT(1) NOT NULL DEFAULT 1,
        enabled_at DATETIME NULL,
        updated_at DATETIME NOT NULL
    ) {$opts}");

    $db->exec("CREATE TABLE IF NOT EXISTS #__auto_reply_log (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        account_id INT UNSIGNED NOT NULL,
        msg_ref VARCHAR(255) NOT NULL,
        message_id BIGINT UNSIGNED NULL,
        address VARCHAR(255) NOT NULL DEFAULT '',
        subject VARCHAR(500) NOT NULL DEFAULT '',
        status VARCHAR(10) NOT NULL DEFAULT 'pending',
        reason VARCHAR(255) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL,
        UNIQUE KEY uq_auto_reply_ref (account_id, msg_ref(190)),
        KEY idx_auto_reply_addr (account_id, address(100), created_at)
    ) {$opts}");

    // Kennzeichen „automatisch erzeugt“ (Auto-Submitted, Precedence, Return-Path <> …) – auf solche Mails wird nie geantwortet
    if (!$has('messages', 'auto_submitted')) {
        $db->exec('ALTER TABLE #__messages ADD COLUMN auto_submitted TINYINT(1) NOT NULL DEFAULT 0');
    }
};
