<?php
/** Weitere Absenderadressen (Aliase) je Konto und gewählte Absenderadresse je Entwurf. */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $has = static fn (string $table, string $col): bool => (int) $db->value(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
        ['t' => $db->prefix() . $table, 'c' => $col]
    ) > 0;
    if (!$has('accounts', 'aliases')) {
        $db->exec('ALTER TABLE #__accounts ADD COLUMN aliases TEXT NULL');
    }
    if (!$has('drafts', 'from_email')) {
        $db->exec('ALTER TABLE #__drafts ADD COLUMN from_email VARCHAR(255) NULL');
    }
};
