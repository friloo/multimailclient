<?php
declare(strict_types=1);

namespace App\Update;

use App\Core\Audit;
use App\Core\Log;
use App\Core\Paths;

/**
 * Kern des Self-Updaters: lädt den neuesten Stand eines Kanals vom Update-Proxy,
 * entpackt ihn kontrolliert, legt ihn über die Produktion (geschützte Pfade bleiben),
 * führt Migrationen aus, leert Caches und merkt sich die neue SHA.
 */
final class Updater
{
    /** @var callable(): int */
    private $migrate;

    public function __construct(
        private string $channel,
        private string $baseUrl,
        private HttpClient $http,
        private string $root,
        private Version $version,
        private Progress $progress,
        private Maintenance $maintenance,
        private ProtectedPaths $protected,
        ?callable $migrate = null,
        private ?string $storageDir = null,
    ) {
        $this->baseUrl = rtrim($this->baseUrl, '/');
        $this->storageDir ??= Paths::storage();
        $this->migrate = $migrate ?? static function (): int {
            $count = \App\Database\Migrator::default()->run();
            AutoMigrator::rememberFingerprint();
            return $count;
        };
    }

    public function channel(): string
    {
        return $this->channel;
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    public function changelogUrl(): string
    {
        return $this->baseUrl . '/changelog';
    }

    /** GET /version */
    public function latest(): array
    {
        return $this->http->getJson($this->baseUrl . '/version', 20);
    }

    /**
     * GET /check?current_sha=<sha>. Bei einer frischen Installation (keine SHA bekannt)
     * fragt der Client ohne current_sha und merkt sich die gemeldete latest_sha.
     */
    public function check(): array
    {
        $current = $this->version->current();
        $url = $this->baseUrl . '/check' . ($current !== null ? '?current_sha=' . rawurlencode($current) : '');
        $data = $this->http->getJson($url, 20);

        if ($current === null && !empty($data['latest_sha']) && Version::isValidSha(strtolower((string) $data['latest_sha']))) {
            $this->version->save((string) $data['latest_sha']);
            $data['remembered_sha'] = true;
        }
        return $data;
    }

    /**
     * Führt das Update aus. Liefert ['sha' => …, 'migrations' => n, 'files' => n].
     * Wirft bei Fehlern; Fortschritt/Audit/Wartungsmodus werden in jedem Fall gepflegt.
     */
    public function installUpdate(?string $user = null): array
    {
        // Klassen vorab laden, die nach dem Überschreiben noch gebraucht werden.
        class_exists(Audit::class);
        class_exists(UpdateException::class);

        $zipFile = $this->storageDir . '/.update-download.zip';
        $staging = $this->storageDir . '/.update-staging';
        $targetSha = null;
        $migrations = 0;
        $from = $this->version->current();

        try {
            $this->progress->set(0, 'maintenance', 'Wartungsmodus wird aktiviert …');
            $this->maintenance->activate(600);

            $this->progress->set(5, 'version', 'Neuester Stand wird ermittelt …');
            $info = $this->latest();
            $targetSha = strtolower((string) ($info['sha'] ?? ''));
            if (!Version::isValidSha($targetSha)) {
                throw new UpdateException('Der Update-Server hat keinen gültigen Stand gemeldet.');
            }

            $this->progress->set(20, 'download', 'Neue Fassung wird heruntergeladen …');
            self::removeTree($staging);
            @unlink($zipFile);
            $headers = $this->http->download($this->baseUrl . '/zip?ref=' . rawurlencode($targetSha), $zipFile, 180);
            $this->verifyZip($zipFile, $headers, $targetSha);

            $this->progress->set(50, 'extract', 'Archiv wird entpackt und geprüft …');
            $count = (new ZipExtractor())->extract($zipFile, $staging);
            if ($count === 0) {
                throw new UpdateException('Das Archiv enthält keine Dateien.');
            }

            $this->progress->set(65, 'apply', 'Dateien werden übernommen …');
            $applied = (new FileApplier($this->protected))->apply($staging, $this->root);

            $this->progress->set(80, 'migrate', 'Datenbank wird aktualisiert …');
            $migrations = (int) ($this->migrate)();

            $this->progress->set(90, 'cache', 'Caches werden geleert …');
            self::clearCaches($this->storageDir);

            $this->progress->set(100, 'done', 'Aktualisierung abgeschlossen.');
            $this->version->save($targetSha);
            Audit::log('update.install', [
                'result' => 'success',
                'channel' => $this->channel,
                'from_sha' => $from,
                'target_sha' => $targetSha,
                'version' => $info['version'] ?? null,
                'migrations' => $migrations,
                'files' => $applied['written'],
                'user' => $user,
            ], $user ?? 'system');

            return ['sha' => $targetSha, 'migrations' => $migrations, 'files' => $applied['written'], 'version' => $info['version'] ?? null];
        } catch (\Throwable $e) {
            $msg = $e instanceof UpdateException ? $e->getMessage() : 'Unerwarteter Fehler: ' . $e->getMessage();
            $this->progress->fail($msg);
            Log::exception($e, 'Update fehlgeschlagen');
            Audit::log('update.install', [
                'result' => 'error',
                'channel' => $this->channel,
                'from_sha' => $from,
                'target_sha' => $targetSha,
                'migrations' => $migrations,
                'error' => $msg,
                'user' => $user,
            ], $user ?? 'system');
            throw $e instanceof UpdateException ? $e : new UpdateException($msg, null, $e);
        } finally {
            $this->maintenance->deactivate();
            @unlink($zipFile);
            self::removeTree($staging);
        }
    }

    private function verifyZip(string $file, array $headers, string $sha): void
    {
        $fh = @fopen($file, 'rb');
        $magic = $fh ? (string) fread($fh, 2) : '';
        if ($fh) {
            fclose($fh);
        }
        if ($magic !== 'PK') {
            throw new UpdateException('Die Antwort des Update-Servers ist kein ZIP-Archiv (vermutlich eine Fehlerseite). Bitte später erneut versuchen.');
        }
        if (!empty($headers['x-commit-sha']) && strtolower($headers['x-commit-sha']) !== $sha) {
            throw new UpdateException('Der gelieferte Stand passt nicht zum angeforderten (Commit-SHA weicht ab).');
        }
        if (!empty($headers['x-content-sha256']) && !hash_equals(strtolower($headers['x-content-sha256']), hash_file('sha256', $file))) {
            throw new UpdateException('Das heruntergeladene Archiv ist unvollständig oder beschädigt (Prüfsumme stimmt nicht).');
        }
    }

    /** App-Cache leeren und Bytecode-Cache verwerfen. */
    public static function clearCaches(?string $storageDir = null): void
    {
        $storageDir ??= Paths::storage();
        self::removeTree($storageDir . '/cache/app');
        clearstatcache(true);
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        if (function_exists('apcu_clear_cache')) {
            @apcu_clear_cache();
        }
    }

    public static function removeTree(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            if (is_link($dir)) {
                @unlink($dir);
            }
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            if ($f->isDir() && !$f->isLink()) {
                @rmdir($f->getPathname());
            } else {
                @unlink($f->getPathname());
            }
        }
        @rmdir($dir);
    }
}
