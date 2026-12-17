<?php
/**
 * Vor jedem Testlauf: Tabellen mit dem Test-Präfix löschen, Test-Konfiguration und -storage entfernen,
 * Test-Postfach leeren. Nur CLI. Angaben aus Umgebungsvariablen (siehe tests/e2e/README.md).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/env.php';

$prefix = getenv('E2E_DB_PREFIX') ?: 'e2e_';
if (!preg_match('/^[a-z0-9_]{2,20}$/', $prefix)) {
    fwrite(STDERR, "Ungültiges Präfix\n");
    exit(1);
}
$pdo = new PDO(
    sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('E2E_DB_HOST') ?: '127.0.0.1', (int) (getenv('E2E_DB_PORT') ?: 3306), getenv('E2E_DB_NAME') ?: 'mmc_e2e'),
    getenv('E2E_DB_USER') ?: 'mmc',
    (string) getenv('E2E_DB_PASS'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
$tables = $pdo->query("SHOW TABLES LIKE '" . str_replace('_', '\\_', $prefix) . "%'")->fetchAll(PDO::FETCH_COLUMN);
foreach ($tables as $t) {
    $pdo->exec('DROP TABLE `' . $t . '`');
}

$dir = getenv('MMC_E2E_DIR') ?: MMC_ROOT . '/storage/e2e-run';
@unlink($dir . '/config.php');
$rm = static function (string $d) use (&$rm): void {
    foreach (glob($d . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
        if (in_array(basename($f), ['.', '..'], true)) {
            continue;
        }
        is_dir($f) && !is_link($f) ? $rm($f) : @unlink($f);
    }
    @rmdir($d);
};
$rm($dir . '/storage');

// Test-Postfach leeren (lokal wiederverwendet; im CI ist GreenMail ohnehin frisch)
$imap = new App\Mail\Imap\ImapClient(getenv('E2E_IMAP_HOST') ?: '127.0.0.1', (int) (getenv('E2E_IMAP_PORT') ?: 143), 'none', false, 10);
$imap->connect();
$imap->login(getenv('E2E_MAIL_USER') ?: 'e2e@test.example', getenv('E2E_MAIL_PASS') ?: 'e2e-pass');
foreach ($imap->listFolders() as $f) {
    $path = (string) $f['path'];
    if (strcasecmp($path, 'INBOX') !== 0 && str_starts_with($path, 'E2E')) {
        $imap->deleteFolder($path);
        continue;
    }
    if (in_array('\\noselect', $f['flags'] ?? [], true)) {
        continue;
    }
    $imap->select($path);
    if ($imap->uidSearch('ALL')) {
        $imap->uidStore('1:*', '+FLAGS.SILENT', ['\\Deleted']);
        $imap->expunge();
    }
}
$imap->logout();
echo "reset ok\n";
