<?php
/**
 * Große Anhänge als Download-Link: Kennzeichen am Entwurfsanhang und Tabelle der freigegebenen Dateien.
 * Idempotent: kann bei einem Abbruch gefahrlos erneut laufen.
 */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $opts = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $has = (int) $db->value(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
        ['t' => $db->prefix() . 'draft_attachments', 'c' => 'as_link']
    ) > 0;
    if (!$has) {
        $db->exec('ALTER TABLE #__draft_attachments ADD COLUMN as_link TINYINT(1) NOT NULL DEFAULT 0');
    }
    $db->exec("CREATE TABLE IF NOT EXISTS #__shared_files (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        token CHAR(32) NOT NULL,
        filename VARCHAR(255) NOT NULL,
        mime VARCHAR(150) NOT NULL DEFAULT 'application/octet-stream',
        size BIGINT UNSIGNED NOT NULL DEFAULT 0,
        storage_name VARCHAR(64) NOT NULL,
        subject VARCHAR(255) NOT NULL DEFAULT '',
        recipients VARCHAR(500) NOT NULL DEFAULT '',
        expires_at DATETIME NOT NULL,
        downloads INT UNSIGNED NOT NULL DEFAULT 0,
        last_download_at DATETIME NULL,
        created_at DATETIME NOT NULL,
        UNIQUE KEY uq_shared_token (token),
        KEY idx_shared_expires (expires_at)
    ) {$opts}");
};
