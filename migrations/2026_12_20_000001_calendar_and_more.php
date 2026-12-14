<?php
/**
 * Kalender (Termine aus Einladungen und eigene), gespeicherte Suchen, Schlagworte, Anhänge-Übersicht,
 * Speicherplatz je Konto und Mailvorlagen. Idempotent: kann bei einem Abbruch gefahrlos erneut laufen.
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

    // ---- Kalender
    $db->exec("CREATE TABLE IF NOT EXISTS #__events (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        account_id INT UNSIGNED NOT NULL,
        uid VARCHAR(255) NOT NULL,
        recurrence_id VARCHAR(30) NOT NULL DEFAULT '',
        source VARCHAR(10) NOT NULL DEFAULT 'invite',
        message_id BIGINT UNSIGNED NULL,
        summary VARCHAR(500) NOT NULL DEFAULT '',
        location VARCHAR(500) NOT NULL DEFAULT '',
        description MEDIUMTEXT NULL,
        url VARCHAR(1000) NOT NULL DEFAULT '',
        start_at DATETIME NOT NULL,
        end_at DATETIME NOT NULL,
        all_day TINYINT(1) NOT NULL DEFAULT 0,
        tzid VARCHAR(64) NOT NULL DEFAULT '',
        rrule VARCHAR(500) NOT NULL DEFAULT '',
        exdates TEXT NULL,
        organizer_email VARCHAR(255) NOT NULL DEFAULT '',
        organizer_name VARCHAR(255) NOT NULL DEFAULT '',
        attendees MEDIUMTEXT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'CONFIRMED',
        my_partstat VARCHAR(20) NOT NULL DEFAULT '',
        sequence INT NOT NULL DEFAULT 0,
        hidden TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        UNIQUE KEY uq_events_uid (account_id, uid(180), recurrence_id),
        KEY idx_events_start (start_at),
        KEY idx_events_message (message_id)
    ) {$opts}");

    if (!$has('messages', 'has_calendar')) {
        $db->exec('ALTER TABLE #__messages ADD COLUMN has_calendar TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN calendar_done TINYINT(1) NOT NULL DEFAULT 0');
    }
    if (!$hasIndex('messages', 'idx_messages_calendar')) {
        $db->exec('ALTER TABLE #__messages ADD KEY idx_messages_calendar (has_calendar, calendar_done)');
    }

    // ---- Schlagworte (IMAP-Keywords)
    if (!$has('messages', 'keywords')) {
        $db->exec('ALTER TABLE #__messages ADD COLUMN keywords VARCHAR(500) NOT NULL DEFAULT \'\'');
    }
    $db->exec("CREATE TABLE IF NOT EXISTS #__tags (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        keyword VARCHAR(100) NOT NULL,
        label VARCHAR(100) NOT NULL,
        color VARCHAR(20) NOT NULL DEFAULT '#64748b',
        position INT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        UNIQUE KEY uq_tags_keyword (keyword)
    ) {$opts}");

    // ---- Gespeicherte Suchen
    $db->exec("CREATE TABLE IF NOT EXISTS #__saved_searches (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        query VARCHAR(1000) NOT NULL,
        view VARCHAR(100) NOT NULL DEFAULT 'all',
        position INT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL
    ) {$opts}");

    // ---- Anhänge-Übersicht
    $db->exec("CREATE TABLE IF NOT EXISTS #__attachments (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        message_id BIGINT UNSIGNED NOT NULL,
        part VARCHAR(40) NOT NULL,
        filename VARCHAR(255) NOT NULL DEFAULT '',
        mime VARCHAR(255) NOT NULL DEFAULT '',
        size INT UNSIGNED NOT NULL DEFAULT 0,
        KEY idx_att_message (message_id),
        KEY idx_att_name (filename(50))
    ) {$opts}");
    if (!$has('messages', 'att_indexed')) {
        $db->exec('ALTER TABLE #__messages ADD COLUMN att_indexed TINYINT(1) NOT NULL DEFAULT 0');
    }

    // ---- Speicherplatz
    if (!$has('accounts', 'quota_used')) {
        $db->exec('ALTER TABLE #__accounts ADD COLUMN quota_used BIGINT UNSIGNED NULL, ADD COLUMN quota_total BIGINT UNSIGNED NULL, ADD COLUMN quota_checked_at DATETIME NULL');
    }

    // ---- Vorlagen (Textbausteine mit Betreff und Empfängern)
    if (!$has('snippets', 'kind')) {
        $db->exec("ALTER TABLE #__snippets ADD COLUMN kind VARCHAR(10) NOT NULL DEFAULT 'snippet', ADD COLUMN subject VARCHAR(1000) NOT NULL DEFAULT '', ADD COLUMN to_list TEXT NULL, ADD COLUMN cc_list TEXT NULL");
    }

    // ---- Versandzeitpunkt, den die KI vorschlägt (wird nie automatisch übernommen)
    if (!$has('drafts', 'suggested_send_at')) {
        $db->exec('ALTER TABLE #__drafts ADD COLUMN suggested_send_at DATETIME NULL');
    }
};
