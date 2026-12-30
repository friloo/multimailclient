<?php
/**
 * S/MIME beim Senden: eigenes Zertifikat je Konto (privater Schlüssel mit dem App-Schlüssel verschlüsselt),
 * Zertifikate der Empfänger (aus geprüften signierten Mails) und Schalter je Entwurf.
 * Idempotent: kann bei einem Abbruch gefahrlos erneut laufen.
 */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS #__smime_identities (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        account_id INT UNSIGNED NOT NULL,
        cert_pem TEXT NOT NULL,
        chain_pem MEDIUMTEXT NULL,
        key_enc TEXT NOT NULL,
        emails VARCHAR(1000) NOT NULL DEFAULT '',
        subject VARCHAR(500) NOT NULL DEFAULT '',
        issuer VARCHAR(500) NOT NULL DEFAULT '',
        not_after DATETIME NULL,
        sign_default TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        UNIQUE KEY uq_smime_account (account_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS #__smime_certs (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(320) NOT NULL,
        cert_pem TEXT NOT NULL,
        fingerprint CHAR(64) NOT NULL,
        subject VARCHAR(500) NOT NULL DEFAULT '',
        not_after DATETIME NULL,
        updated_at DATETIME NOT NULL,
        UNIQUE KEY uq_smime_email (email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    foreach (['smime_sign', 'smime_encrypt'] as $col) {
        $has = (int) $db->value(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
            ['t' => $db->prefix() . 'drafts', 'c' => $col]
        ) > 0;
        if (!$has) {
            $db->exec("ALTER TABLE #__drafts ADD COLUMN {$col} TINYINT(1) NOT NULL DEFAULT 0");
        }
    }
};
