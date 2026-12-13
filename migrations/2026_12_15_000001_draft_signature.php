<?php
/** Signatur je Entwurf – getrennt vom Text, damit der Editor ihr Layout (Tabellen, Logo) nicht verändert. */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $has = (int) $db->value(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
        ['t' => $db->prefix() . 'drafts', 'c' => 'signature_html']
    ) > 0;
    if (!$has) {
        $db->exec('ALTER TABLE #__drafts ADD COLUMN signature_html MEDIUMTEXT NULL');
    }
};
