<?php
/**
 * Angemeldete Geräte: je Anmeldung ein Eintrag, damit sich einzelne Sitzungen abmelden lassen.
 * Idempotent: kann bei einem Abbruch gefahrlos erneut laufen.
 */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS #__login_sessions (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        token_hash CHAR(64) NOT NULL,
        user_agent VARCHAR(400) NOT NULL DEFAULT '',
        ip VARCHAR(64) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL,
        last_seen_at DATETIME NOT NULL,
        revoked_at DATETIME NULL,
        UNIQUE KEY uq_login_sessions_token (token_hash),
        KEY idx_login_sessions_user (user_id, last_seen_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
