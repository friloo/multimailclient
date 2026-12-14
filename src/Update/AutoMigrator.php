<?php
declare(strict_types=1);

namespace App\Update;

use App\Core\Config;
use App\Core\Log;
use App\Core\Paths;
use App\Database\Migrator;

/**
 * Führt nach einem Update beim ersten Seitenaufruf ausstehende Migrationen aus.
 * - nur wenn installiert und nicht in Tests
 * - nur wenn sich der Fingerabdruck der Migrationsdateien geändert hat
 * - mit Sperre (Lock-Datei) gegen Parallellauf
 * - Fehler werden protokolliert, NICHT geworfen
 */
final class AutoMigrator
{
    private const RETRY_AFTER_FAILURE = 300;

    public static function run(?Migrator $migrator = null, ?string $migrationsDir = null, ?string $storageDir = null, bool $force = false): ?int
    {
        if (!$force && (!Config::isInstalled() || getenv('MMC_TESTING'))) {
            return null;
        }
        $migrationsDir ??= MMC_ROOT . '/migrations';
        $storageDir ??= Paths::storage();
        $fpFile = $storageDir . '/.migrations-fingerprint';
        $failFile = $storageDir . '/.migrations-failed';

        $fingerprint = Migrator::fingerprintOf($migrationsDir);
        if (is_file($fpFile) && trim((string) @file_get_contents($fpFile)) === $fingerprint) {
            return 0; // Häufigster Fall: nichts zu tun, kein DB-Zugriff.
        }
        if (is_file($failFile)) {
            $fail = json_decode((string) @file_get_contents($failFile), true);
            if (is_array($fail) && ($fail['fp'] ?? '') === $fingerprint && time() - (int) ($fail['ts'] ?? 0) < self::RETRY_AFTER_FAILURE) {
                return null;
            }
        }

        $lock = @fopen($storageDir . '/.migrate.lock', 'c');
        if ($lock === false) {
            Log::warning('Auto-Migration: Lock-Datei nicht anlegbar (storage/ schreibbar?)');
            return null;
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return null; // Läuft bereits in einem anderen Request.
            }
            // Nach Erhalt der Sperre erneut prüfen – evtl. war ein anderer Request schneller.
            if (is_file($fpFile) && trim((string) @file_get_contents($fpFile)) === $fingerprint) {
                return 0;
            }
            $migrator ??= Migrator::default();
            $count = $migrator->run();
            @file_put_contents($fpFile, $fingerprint, LOCK_EX);
            @unlink($failFile);
            if ($count > 0) {
                Log::info("Auto-Migration: {$count} Migration(en) ausgeführt.");
            }
            return $count;
        } catch (\Throwable $e) {
            Log::exception($e, 'Auto-Migration fehlgeschlagen');
            @file_put_contents($failFile, json_encode(['fp' => $fingerprint, 'ts' => time(), 'error' => $e->getMessage()]));
            return null;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Für den Updater: wartet auf die Sperre (statt aufzugeben), führt offene Migrationen aus und
     * merkt sich den Fingerabdruck. Fehler werden geworfen.
     */
    public static function runLocked(?Migrator $migrator = null, ?string $migrationsDir = null, ?string $storageDir = null): int
    {
        $storageDir ??= Paths::storage();
        $lock = @fopen($storageDir . '/.migrate.lock', 'c');
        if ($lock !== false) {
            flock($lock, LOCK_EX);
        }
        try {
            $count = ($migrator ?? Migrator::default())->run();
            self::rememberFingerprint($migrationsDir, $storageDir);
            @unlink($storageDir . '/.migrations-failed');
            return $count;
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    public static function rememberFingerprint(?string $migrationsDir = null, ?string $storageDir = null): void
    {
        $fp = Migrator::fingerprintOf($migrationsDir ?? MMC_ROOT . '/migrations');
        @file_put_contents(($storageDir ?? Paths::storage()) . '/.migrations-fingerprint', $fp, LOCK_EX);
    }
}
