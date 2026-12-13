<?php
/**
 * Startet die Anwendung: Autoloader, Fehlerbehandlung, Grundeinstellungen.
 * Kommt ohne Composer aus – auf dem Zielserver muss nichts installiert werden.
 */
declare(strict_types=1);

if (!defined('MMC_ROOT')) {
    define('MMC_ROOT', dirname(__DIR__));
}

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "MultiMailClient benötigt PHP 8.1 oder neuer (installiert: " . PHP_VERSION . ").";
    exit;
}

// Fehlende Pflicht-Erweiterungen verständlich melden statt mit einem leeren „500“ abzustürzen
$missing = [];
foreach (['mbstring', 'json'] as $ext) {
    if (!extension_loaded($ext)) {
        $missing[] = $ext;
    }
}
if ($missing !== [] && PHP_SAPI !== 'cli') {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "MultiMailClient: Es fehlen PHP-Erweiterungen: " . implode(', ', $missing) . ".\n"
        . "Bitte im Verwaltungsbereich des Hosters aktivieren (PHP-Einstellungen / Erweiterungen).";
    exit;
}

spl_autoload_register(static function (string $class): void {
    if (strncmp($class, 'App\\', 4) !== 0) {
        return;
    }
    $file = MMC_ROOT . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

mb_internal_encoding('UTF-8');
date_default_timezone_set('UTC');
ini_set('default_charset', 'UTF-8');

require __DIR__ . '/helpers.php';

App\Core\ErrorHandler::register();
