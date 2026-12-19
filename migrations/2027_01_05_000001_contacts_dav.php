<?php
/**
 * Kontaktverwaltung und Abgleich mit Telefonen (CardDAV/CalDAV):
 * - address_cards: echte Kontakte, die vCard bleibt vollständig erhalten (auch Felder, die die Oberfläche nicht kennt)
 * - cal_objects: vom Telefon geschickte Termine im Original, damit dessen Zusatzangaben beim Abgleich nicht verloren gehen
 * - dav_passwords: eigene Passwörter für Geräte (nicht das Anmeldepasswort), einzeln widerrufbar
 * Idempotent: kann bei einem Abbruch gefahrlos erneut laufen.
 */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $opts = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $db->exec("CREATE TABLE IF NOT EXISTS #__address_cards (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        uid VARCHAR(255) NOT NULL,
        uri VARCHAR(255) NOT NULL,
        vcard MEDIUMTEXT NOT NULL,
        fn VARCHAR(255) NOT NULL DEFAULT '',
        sort_key VARCHAR(255) NOT NULL DEFAULT '',
        org VARCHAR(255) NOT NULL DEFAULT '',
        emails VARCHAR(2000) NOT NULL DEFAULT '',
        phones VARCHAR(1000) NOT NULL DEFAULT '',
        birthday VARCHAR(10) NOT NULL DEFAULT '',
        has_photo TINYINT(1) NOT NULL DEFAULT 0,
        etag CHAR(32) NOT NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        UNIQUE KEY uq_cards_uri (uri),
        KEY idx_cards_uid (uid(100)),
        KEY idx_cards_sort (sort_key(50))
    ) {$opts}");
    $db->exec("CREATE TABLE IF NOT EXISTS #__cal_objects (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        account_id INT UNSIGNED NOT NULL,
        uri VARCHAR(255) NOT NULL,
        uid VARCHAR(255) NOT NULL,
        data MEDIUMTEXT NULL,
        fingerprint CHAR(32) NOT NULL DEFAULT '',
        etag CHAR(32) NOT NULL DEFAULT '',
        updated_at DATETIME NOT NULL,
        UNIQUE KEY uq_calobj_uri (account_id, uri(190)),
        KEY idx_calobj_uid (uid(100))
    ) {$opts}");
    $db->exec("CREATE TABLE IF NOT EXISTS #__dav_passwords (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        name VARCHAR(100) NOT NULL,
        hash VARCHAR(255) NOT NULL,
        last_used_at DATETIME NULL,
        last_ip VARCHAR(64) NULL,
        created_at DATETIME NOT NULL,
        KEY idx_davpw_user (user_id)
    ) {$opts}");
};
