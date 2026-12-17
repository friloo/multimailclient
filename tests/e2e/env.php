<?php
/**
 * Gemeinsame Grundlage für Router und Seed der Browser-Tests: eigene Konfiguration und eigenes storage/,
 * damit die Tests nie die echte Installation berühren. Verzeichnis über MMC_E2E_DIR (Standard: storage/e2e-run).
 */
declare(strict_types=1);

define('MMC_ROOT', dirname(__DIR__, 2));
require MMC_ROOT . '/src/bootstrap.php';

$dir = getenv('MMC_E2E_DIR') ?: MMC_ROOT . '/storage/e2e-run';
\App\Core\Paths::ensureDir($dir . '/storage');
\App\Core\Paths::setStorage($dir . '/storage');
\App\Core\Paths::setConfigFile($dir . '/config.php');
