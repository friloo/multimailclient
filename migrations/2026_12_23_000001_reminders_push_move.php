<?php
/**
 * Terminerinnerungen, Kalender-Abos (ICS), Web-Push und Postfach-Umzug.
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
    $hasIndex = static fn (string $table, string $index): bool => (int) $db->value(
        'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :i',
        ['t' => $db->prefix() . $table, 'i' => $index]
    ) > 0;

    // ---- Erinnerungen: NULL = Standard, -1 = keine, sonst Minuten vor Beginn
    if (!$has('events', 'reminder_min')) {
        $db->exec('ALTER TABLE #__events ADD COLUMN reminder_min INT NULL');
    }
    if (!$has('events', 'sub_id')) {
        $db->exec('ALTER TABLE #__events ADD COLUMN sub_id INT UNSIGNED NULL');
    }
    if (!$hasIndex('events', 'idx_events_sub')) {
        $db->exec('ALTER TABLE #__events ADD KEY idx_events_sub (sub_id)');
    }
    $db->exec("CREATE TABLE IF NOT EXISTS #__event_reminders (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        event_id INT UNSIGNED NOT NULL,
        occ_start DATETIME NOT NULL,
        summary VARCHAR(500) NOT NULL DEFAULT '',
        info VARCHAR(500) NOT NULL DEFAULT '',
        shown TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        UNIQUE KEY uq_event_reminder (event_id, occ_start),
        KEY idx_event_reminder_created (created_at)
    ) {$opts}");

    // ---- Kalender-Abos (nur lesend)
    $db->exec("CREATE TABLE IF NOT EXISTS #__calendar_subscriptions (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        url TEXT NOT NULL,
        color VARCHAR(20) NOT NULL DEFAULT '#64748b',
        enabled TINYINT(1) NOT NULL DEFAULT 1,
        refresh_min INT NOT NULL DEFAULT 360,
        event_count INT NOT NULL DEFAULT 0,
        last_fetch_at DATETIME NULL,
        last_ok_at DATETIME NULL,
        last_error VARCHAR(500) NULL,
        created_at DATETIME NOT NULL
    ) {$opts}");

    // ---- Web-Push
    $db->exec("CREATE TABLE IF NOT EXISTS #__push_subscriptions (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        endpoint TEXT NOT NULL,
        endpoint_hash CHAR(64) NOT NULL,
        p256dh VARCHAR(255) NOT NULL,
        auth VARCHAR(64) NOT NULL,
        label VARCHAR(255) NOT NULL DEFAULT '',
        fail_count INT NOT NULL DEFAULT 0,
        last_ok_at DATETIME NULL,
        created_at DATETIME NOT NULL,
        UNIQUE KEY uq_push_endpoint (endpoint_hash)
    ) {$opts}");

    // ---- Postfach-Umzug (IMAP-Kopie im Hintergrund)
    $db->exec("CREATE TABLE IF NOT EXISTS #__mailbox_moves (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        source_account_id INT UNSIGNED NOT NULL,
        target_account_id INT UNSIGNED NOT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'running',
        state MEDIUMTEXT NULL,
        copied INT UNSIGNED NOT NULL DEFAULT 0,
        skipped INT UNSIGNED NOT NULL DEFAULT 0,
        failed INT UNSIGNED NOT NULL DEFAULT 0,
        bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
        total INT UNSIGNED NOT NULL DEFAULT 0,
        current_folder VARCHAR(500) NOT NULL DEFAULT '',
        last_error VARCHAR(500) NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        finished_at DATETIME NULL
    ) {$opts}");
};
