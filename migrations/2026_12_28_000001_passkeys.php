<?php
/**
 * Passkeys (WebAuthn): Anmeldung per Fingerabdruck, Gesicht oder Geräte-PIN.
 * Idempotent: kann bei einem Abbruch gefahrlos erneut laufen.
 */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $opts = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $db->exec("CREATE TABLE IF NOT EXISTS #__passkeys (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        credential_id VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        public_key TEXT NOT NULL,
        alg SMALLINT NOT NULL,
        sign_count INT UNSIGNED NOT NULL DEFAULT 0,
        name VARCHAR(100) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL,
        last_used_at DATETIME NULL,
        UNIQUE KEY uq_credential (credential_id),
        KEY idx_user (user_id)
    ) {$opts}");
};
