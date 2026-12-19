<?php
/** Für die Browser-Tests: gibt das Token für die Knöpfe einer Push-Meldung zur Nachricht <id> aus. */
declare(strict_types=1);

require __DIR__ . '/env.php';
echo \App\Support\Push::actionToken((int) ($argv[1] ?? 0));
