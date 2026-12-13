<?php
/** Filterregeln für eingehende Nachrichten. */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS #__rules (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        account_id INT UNSIGNED NULL,
        match_all TINYINT(1) NOT NULL DEFAULT 1,
        conditions TEXT NOT NULL,
        actions TEXT NOT NULL,
        enabled TINYINT(1) NOT NULL DEFAULT 1,
        position INT NOT NULL DEFAULT 0,
        hits INT UNSIGNED NOT NULL DEFAULT 0,
        last_hit_at DATETIME NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        KEY idx_rules_account (account_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
