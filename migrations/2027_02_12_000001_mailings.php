<?php
/**
 * Serienmails: eine Nachricht mit Platzhaltern, einzeln und gedrosselt an viele Empfänger.
 * Idempotent: kann bei einem Abbruch gefahrlos erneut laufen.
 */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $opts = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $db->exec("CREATE TABLE IF NOT EXISTS #__mailings (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        account_id INT UNSIGNED NOT NULL,
        from_email VARCHAR(320) NULL,
        subject VARCHAR(998) NOT NULL DEFAULT '',
        body_text MEDIUMTEXT NOT NULL,
        per_hour INT UNSIGNED NOT NULL DEFAULT 100,
        status VARCHAR(20) NOT NULL DEFAULT 'sending',
        total INT UNSIGNED NOT NULL DEFAULT 0,
        sent INT UNSIGNED NOT NULL DEFAULT 0,
        failed INT UNSIGNED NOT NULL DEFAULT 0,
        last_error VARCHAR(1000) NULL,
        created_at DATETIME NOT NULL,
        last_sent_at DATETIME NULL,
        finished_at DATETIME NULL,
        KEY idx_mailings_status (status)
    ) {$opts}");
    $db->exec("CREATE TABLE IF NOT EXISTS #__mailing_recipients (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        mailing_id INT UNSIGNED NOT NULL,
        email VARCHAR(320) NOT NULL,
        name VARCHAR(255) NOT NULL DEFAULT '',
        vars TEXT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'pending',
        error VARCHAR(500) NULL,
        message_id VARCHAR(255) NULL,
        sent_at DATETIME NULL,
        KEY idx_mr_mailing (mailing_id, status, id),
        KEY idx_mr_msgid (message_id(100))
    ) {$opts}");
};
