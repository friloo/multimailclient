<?php
/**
 * 1.13: Terminbuchung für Gäste – eigener Link zum Absagen/Verschieben (guest_token) –
 * und neue Einstellungen je Seite: Puffer, Mindestvorlauf, Höchstzahl pro Tag, Sprache.
 * Idempotent: kann bei einem Abbruch gefahrlos erneut laufen.
 */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $cols = static fn (string $t) => array_column($db->all(
        'SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t',
        ['t' => $db->prefix() . $t]
    ), 'c');
    $p = $cols('booking_pages');
    foreach ([
        'buffer_min' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 15',
        'notice_hours' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 1',
        'max_per_day' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
        'lang' => "VARCHAR(5) NOT NULL DEFAULT 'auto'",
    ] as $c => $def) {
        if (!in_array($c, $p, true)) {
            $db->exec("ALTER TABLE #__booking_pages ADD COLUMN {$c} {$def}");
        }
    }
    $b = $cols('bookings');
    if (!in_array('guest_token', $b, true)) {
        $db->exec('ALTER TABLE #__bookings ADD COLUMN guest_token CHAR(32) NULL, ADD UNIQUE KEY uq_bookings_guest (guest_token)');
    }
    if (!in_array('moves', $b, true)) {
        $db->exec('ALTER TABLE #__bookings ADD COLUMN moves TINYINT UNSIGNED NOT NULL DEFAULT 0');
    }
};
