<?php
/**
 * PGP beim Senden: öffentliche Schlüssel der Empfänger und Schalter je Entwurf.
 * Idempotent: kann bei einem Abbruch gefahrlos erneut laufen.
 */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS #__pgp_keys (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(320) NOT NULL,
        fingerprint CHAR(40) NOT NULL,
        key_data MEDIUMTEXT NOT NULL,
        algo VARCHAR(40) NOT NULL DEFAULT '',
        user_id VARCHAR(300) NOT NULL DEFAULT '',
        source VARCHAR(20) NOT NULL DEFAULT 'manual',
        expires_at DATETIME NULL,
        updated_at DATETIME NOT NULL,
        UNIQUE KEY uq_pgp_email (email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $has = (int) $db->value(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
        ['t' => $db->prefix() . 'drafts', 'c' => 'pgp_encrypt']
    ) > 0;
    if (!$has) {
        $db->exec('ALTER TABLE #__drafts ADD COLUMN pgp_encrypt TINYINT(1) NOT NULL DEFAULT 0');
    }
};
