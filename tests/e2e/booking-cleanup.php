<?php
/**
 * Für die Browser-Tests: entfernt die Buchungen einer Testperson, damit die Sperre gegen Massenanfragen
 * (höchstens drei je Stunde und Adresse) nicht die Tests der nächsten Browser trifft.
 */
declare(strict_types=1);

require __DIR__ . '/env.php';
App\Core\Database::get()->delete('bookings', 'name = :n', ['n' => (string) ($argv[1] ?? '')]);
echo "ok\n";
