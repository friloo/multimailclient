<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\Config;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Paths;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Database\Migrator;
use App\Update\AutoMigrator;

/**
 * Einfacher Web-Installer: Dateien hochladen, Seite aufrufen, Datenbank angeben, fertig.
 * Ist die Installation abgeschlossen (config/config.php vorhanden), ist der Installer gesperrt.
 */
final class InstallController
{
    public function handle(Request $req): Response
    {
        Session::start($req);
        $step = (int) ($req->query['step'] ?? 1);
        $error = null;

        if ($req->method === 'POST') {
            if (!Session::verifyCsrf((string) $req->input('_csrf', ''))) {
                $error = 'Die Seite war zu lange geöffnet. Bitte erneut versuchen.';
            } else {
                try {
                    return match ($step) {
                        2 => $this->saveDatabase($req),
                        3 => $this->install($req),
                        default => $this->redirect($req, 1),
                    };
                } catch (\Throwable $e) {
                    $error = $e->getMessage();
                }
            }
        }

        if ($step >= 2 && !$this->requirementsOk()) {
            $step = 1;
        }
        if ($step === 3 && !Session::get('install_db')) {
            $step = 2;
        }

        return Response::html(View::render('install', [
            'title' => 'Installation',
            'base' => $req->basePath,
            'csrf' => Session::csrfToken(),
            'step' => $step,
            'error' => $error,
            'checks' => $this->checks(),
            'ok' => $this->requirementsOk(),
            'db' => Session::get('install_db', ['host' => 'localhost', 'port' => 3306, 'name' => '', 'user' => '', 'prefix' => 'mmc_']),
            'old' => $req->post,
        ]), $error !== null ? 422 : 200);
    }

    private function redirect(Request $req, int $step): Response
    {
        return Response::redirect($req->basePath . '/index.php?step=' . $step);
    }

    /** @return array<int, array{label: string, ok: bool, required: bool, hint: string}> */
    public function checks(): array
    {
        $writable = static function (string $dir): bool {
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            return is_dir($dir) && is_writable($dir);
        };
        return [
            ['label' => 'PHP 8.1 oder neuer (installiert: ' . PHP_VERSION . ')', 'ok' => PHP_VERSION_ID >= 80100, 'required' => true, 'hint' => 'PHP-Version in der Hosting-Verwaltung umstellen.'],
            ['label' => 'PDO MySQL (pdo_mysql)', 'ok' => extension_loaded('pdo_mysql'), 'required' => true, 'hint' => 'Erweiterung beim Hoster aktivieren.'],
            ['label' => 'OpenSSL', 'ok' => extension_loaded('openssl'), 'required' => true, 'hint' => 'Für verschlüsselte Verbindungen zu IMAP/SMTP.'],
            ['label' => 'mbstring', 'ok' => extension_loaded('mbstring'), 'required' => true, 'hint' => 'Für Zeichensätze.'],
            ['label' => 'DOM / libxml', 'ok' => extension_loaded('dom'), 'required' => true, 'hint' => 'Für die sichere Darstellung von HTML-Mails.'],
            ['label' => 'iconv', 'ok' => function_exists('iconv'), 'required' => false, 'hint' => 'Empfohlen für seltene Zeichensätze.'],
            ['label' => 'cURL', 'ok' => extension_loaded('curl'), 'required' => false, 'hint' => 'Für Aktualisierungen und Newsletter-Abmeldungen.'],
            ['label' => 'ZIP (ZipArchive)', 'ok' => class_exists('ZipArchive'), 'required' => false, 'hint' => 'Für den eingebauten Updater.'],
            ['label' => 'sodium', 'ok' => extension_loaded('sodium'), 'required' => false, 'hint' => 'Optional, sonst wird AES-256-GCM verwendet.'],
            ['label' => 'Verzeichnis storage/ beschreibbar', 'ok' => $writable(Paths::storage()), 'required' => true, 'hint' => 'Schreibrechte (z. B. 775) für den Webserver setzen.'],
            ['label' => 'Verzeichnis config/ beschreibbar', 'ok' => is_writable(MMC_ROOT . '/config'), 'required' => true, 'hint' => 'Schreibrechte (z. B. 775) setzen; nach der Installation reicht Lesen.'],
            ['label' => 'Programmverzeichnis beschreibbar (für Updates)', 'ok' => is_writable(MMC_ROOT) && is_writable(MMC_ROOT . '/src'), 'required' => false, 'hint' => 'Ohne Schreibrechte funktioniert der Updater nicht.'],
        ];
    }

    private function requirementsOk(): bool
    {
        foreach ($this->checks() as $c) {
            if ($c['required'] && !$c['ok']) {
                return false;
            }
        }
        return true;
    }

    private function saveDatabase(Request $req): Response
    {
        $db = [
            'host' => trim((string) $req->input('host', 'localhost')),
            'port' => (int) $req->input('port', 3306),
            'name' => trim((string) $req->input('name', '')),
            'user' => trim((string) $req->input('user', '')),
            'pass' => (string) $req->input('pass', ''),
            'prefix' => trim((string) $req->input('prefix', 'mmc_')),
        ];
        if ($db['name'] === '' || $db['user'] === '') {
            throw new \InvalidArgumentException('Bitte Datenbankname und Benutzer angeben.');
        }
        if (!preg_match('/^[A-Za-z0-9_]{0,20}$/', $db['prefix'])) {
            throw new \InvalidArgumentException('Das Tabellenpräfix darf nur Buchstaben, Ziffern und _ enthalten.');
        }
        try {
            $conn = Database::connect($db);
            $version = (string) $conn->value('SELECT VERSION()');
        } catch (\PDOException $e) {
            throw new \InvalidArgumentException('Verbindung zur Datenbank fehlgeschlagen: ' . $e->getMessage());
        }
        if (stripos($version, 'mariadb') === false && version_compare($version, '5.7.0', '<')) {
            throw new \InvalidArgumentException("MySQL {$version} ist zu alt – benötigt wird MySQL 5.7+ oder MariaDB 10.3+.");
        }
        Session::set('install_db', $db);
        return $this->redirect($req, 3);
    }

    private function install(Request $req): Response
    {
        if (Config::isInstalled()) {
            throw new \RuntimeException('Bereits installiert.');
        }
        $db = Session::get('install_db');
        if (!is_array($db)) {
            return $this->redirect($req, 2);
        }
        $username = trim((string) $req->input('username', ''));
        $password = (string) $req->input('password', '');
        if (!preg_match('/^[A-Za-z0-9._@-]{3,100}$/', $username)) {
            throw new \InvalidArgumentException('Der Benutzername muss 3–100 Zeichen lang sein (Buchstaben, Ziffern, . _ @ -).');
        }
        if (mb_strlen($password) < 10) {
            throw new \InvalidArgumentException('Das Passwort muss mindestens 10 Zeichen lang sein.');
        }
        if ($password !== (string) $req->input('password2', '')) {
            throw new \InvalidArgumentException('Die Passwörter stimmen nicht überein.');
        }

        $conn = Database::connect($db);
        Database::setInstance($conn);
        $migrator = new Migrator($conn, MMC_ROOT . '/migrations');
        $migrator->run();

        $stamp = gmdate('c') . '-' . bin2hex(random_bytes(4));
        $existing = $conn->one('SELECT id FROM #__users WHERE username = :u', ['u' => $username]);
        if ($existing) {
            $conn->update('users', ['password_hash' => password_hash($password, PASSWORD_DEFAULT), 'password_changed_at' => $stamp, 'is_admin' => 1], 'id = :id', ['id' => (int) $existing['id']]);
        } else {
            $conn->insert('users', [
                'username' => $username,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'password_changed_at' => $stamp,
                'is_admin' => 1,
                'created_at' => $conn->now(),
            ]);
        }

        Config::write([
            'installed' => true,
            'installed_at' => gmdate('c'),
            'db' => $db,
            'app_key' => Crypto::generateKey(),
            'cron_key' => bin2hex(random_bytes(16)),
            'update' => ['protected_paths' => [], 'channels' => []],
        ]);
        AutoMigrator::rememberFingerprint();
        foreach (['sessions', 'logs', 'mail', 'uploads', 'cache', 'locks'] as $d) {
            Paths::ensureDir(Paths::storage($d));
        }
        Session::forget('install_db');

        return Response::html(View::render('install', [
            'title' => 'Installation abgeschlossen',
            'base' => $req->basePath,
            'csrf' => Session::csrfToken(),
            'step' => 4,
            'error' => null,
            'checks' => [],
            'ok' => true,
            'db' => [],
            'old' => [],
            'cron_key' => Config::get('cron_key'),
            'base_url' => $req->baseUrl(),
            'root' => MMC_ROOT,
        ]));
    }
}
