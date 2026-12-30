<?php
/**
 * Terminbuchung: öffentliche Buchungsseiten (Link mit zufälligem Schlüssel) und eingegangene Anfragen.
 * Eine Anfrage blockiert ihren Zeitraum sofort (vorläufiger Termin im Kalender); die Einladung geht erst
 * nach Bestätigung hinaus – außer die Seite ist auf „sofort bestätigen“ gestellt.
 * Idempotent: kann bei einem Abbruch gefahrlos erneut laufen.
 */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $opts = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $db->exec("CREATE TABLE IF NOT EXISTS #__booking_pages (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        token CHAR(24) NOT NULL,
        title VARCHAR(200) NOT NULL,
        description TEXT NULL,
        duration_min SMALLINT UNSIGNED NOT NULL DEFAULT 30,
        days_ahead SMALLINT UNSIGNED NOT NULL DEFAULT 14,
        day_start TINYINT UNSIGNED NOT NULL DEFAULT 9,
        day_end TINYINT UNSIGNED NOT NULL DEFAULT 17,
        weekdays VARCHAR(7) NOT NULL DEFAULT '12345',
        location VARCHAR(500) NOT NULL DEFAULT '',
        account_id INT UNSIGNED NOT NULL,
        auto_confirm TINYINT(1) NOT NULL DEFAULT 0,
        enabled TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL,
        UNIQUE KEY uq_booking_token (token)
    ) {$opts}");
    $db->exec("CREATE TABLE IF NOT EXISTS #__bookings (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        page_id INT UNSIGNED NOT NULL,
        event_id INT UNSIGNED NULL,
        start_at DATETIME NOT NULL,
        end_at DATETIME NOT NULL,
        name VARCHAR(200) NOT NULL,
        email VARCHAR(320) NOT NULL,
        note TEXT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'requested',
        ip_hash CHAR(16) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL,
        KEY idx_bookings_status (status, start_at),
        KEY idx_bookings_ip (ip_hash, created_at)
    ) {$opts}");
};
