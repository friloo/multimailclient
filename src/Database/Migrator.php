<?php
declare(strict_types=1);

namespace App\Database;

use App\Core\Database;

/**
 * Führt Migrationsdateien aus migrations/ in Namensreihenfolge aus.
 * Jede Datei liefert eine Funktion `function (Database $db): void`.
 */
final class Migrator
{
    public function __construct(private Database $db, private string $dir)
    {
    }

    public static function default(): self
    {
        return new self(Database::get(), MMC_ROOT . '/migrations');
    }

    /** @return string[] Dateinamen ohne Pfad, sortiert */
    public function files(): array
    {
        $files = glob($this->dir . '/*.php') ?: [];
        $names = array_map('basename', $files);
        sort($names, SORT_STRING);
        return $names;
    }

    /** Fingerabdruck über die Liste der Migrationsdateien. */
    public static function fingerprintOf(string $dir): string
    {
        $files = glob($dir . '/*.php') ?: [];
        $names = array_map('basename', $files);
        sort($names, SORT_STRING);
        return hash('sha256', implode("\n", $names));
    }

    public function fingerprint(): string
    {
        return self::fingerprintOf($this->dir);
    }

    public function ensureTable(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS #__migrations (
            name VARCHAR(191) NOT NULL PRIMARY KEY,
            applied_at DATETIME NOT NULL
        )');
    }

    /** @return array<string,string> name => applied_at */
    public function applied(): array
    {
        $this->ensureTable();
        $out = [];
        foreach ($this->db->all('SELECT name, applied_at FROM #__migrations ORDER BY name') as $row) {
            $out[$row['name']] = $row['applied_at'];
        }
        return $out;
    }

    /** @return string[] */
    public function pending(): array
    {
        $applied = $this->applied();
        return array_values(array_filter($this->files(), static fn ($f) => !isset($applied[$f])));
    }

    /** @return array<int, array{name:string, applied:bool, applied_at:?string}> */
    public function status(): array
    {
        $applied = $this->applied();
        return array_map(static fn ($f) => [
            'name' => $f,
            'applied' => isset($applied[$f]),
            'applied_at' => $applied[$f] ?? null,
        ], $this->files());
    }

    /** Führt alle offenen Migrationen aus und liefert ihre Anzahl. */
    public function run(): int
    {
        $count = 0;
        foreach ($this->pending() as $file) {
            // Kann inzwischen ein anderer Prozess erledigt haben (Migrationen sind idempotent geschrieben).
            if ($this->isApplied($file)) {
                continue;
            }
            $fn = require $this->dir . '/' . $file;
            if (!is_callable($fn)) {
                throw new \RuntimeException("Migration {$file} liefert keine Funktion.");
            }
            try {
                $fn($this->db);
            } catch (\Throwable $e) {
                throw new \RuntimeException("Migration {$file} fehlgeschlagen: " . $e->getMessage(), 0, $e);
            }
            try {
                $this->db->insert('migrations', ['name' => $file, 'applied_at' => gmdate('Y-m-d H:i:s')]);
            } catch (\Throwable $e) {
                // Gleichzeitig von einem anderen Prozess eingetragen: kein Fehler.
                if (!$this->isApplied($file)) {
                    throw $e;
                }
            }
            $count++;
        }
        return $count;
    }

    private function isApplied(string $file): bool
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM #__migrations WHERE name = :n', ['n' => $file]) > 0;
    }
}
