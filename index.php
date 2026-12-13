<?php
/**
 * MultiMailClient – Front-Controller.
 * Alle Anfragen laufen über diese Datei (siehe .htaccess).
 */
declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';

(new App\Kernel())->handle(App\Core\Request::fromGlobals())->send();
