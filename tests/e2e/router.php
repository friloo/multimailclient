<?php
/**
 * Router für den eingebauten PHP-Server (ersetzt .htaccess) – nur für die Browser-Tests:
 *   php -S 127.0.0.1:8099 tests/e2e/router.php
 */
declare(strict_types=1);

$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$file = dirname(__DIR__, 2) . $path;
if (str_starts_with($path, '/assets/') && is_file($file)) {
    return false;
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__, 2) . '/index.php';

require __DIR__ . '/env.php';
(new App\Kernel())->handle(App\Core\Request::fromGlobals())->send();
