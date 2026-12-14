<?php
/**
 * Lernender Spamfilter: Wortstatistik, Absender-Urteile und bereits gelernte Nachrichten.
 * Idempotent: kann bei einem Abbruch gefahrlos erneut laufen.
 */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $opts = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $db->exec("CREATE TABLE IF NOT EXISTS #__spam_tokens (
        token VARCHAR(80) COLLATE utf8mb4_bin NOT NULL PRIMARY KEY,
        spam INT NOT NULL DEFAULT 0,
        ham INT NOT NULL DEFAULT 0
    ) {$opts}");
    $db->exec("CREATE TABLE IF NOT EXISTS #__spam_senders (
        email VARCHAR(254) NOT NULL PRIMARY KEY,
        spam INT NOT NULL DEFAULT 0,
        ham INT NOT NULL DEFAULT 0,
        updated_at DATETIME NOT NULL
    ) {$opts}");
    $db->exec("CREATE TABLE IF NOT EXISTS #__spam_trained (
        msg_key CHAR(64) CHARACTER SET ascii NOT NULL PRIMARY KEY,
        is_spam TINYINT(1) NOT NULL,
        created_at DATETIME NOT NULL
    ) {$opts}");
};
