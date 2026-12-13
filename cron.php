<?php
/**
 * MultiMailClient – Cronjob für den Postfachabgleich.
 *
 * Aufruf per Cron (empfohlen alle 5 Minuten):
 *   php /pfad/zu/multimailclient/cron.php
 *
 * Alternativ ohne CLI-Cron (Webcron): https://ihre-domain/cron?key=<Cron-Schlüssel>
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/src/bootstrap.php';

exit((new App\Kernel())->runCron(STDOUT));
