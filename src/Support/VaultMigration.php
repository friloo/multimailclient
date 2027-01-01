<?php
declare(strict_types=1);

namespace App\Support;

use App\Core\Database;
use App\Core\Paths;
use App\Core\Settings;
use App\Core\Vault;

/**
 * Verschlüsselt Inhalte, die vor 1.15 unverschlüsselt gespeichert wurden – nach und nach im Hintergrund
 * (Webcron bzw. offene Seite), damit kein Aufruf zu lange dauert. Neu Gespeichertes ist sofort verschlüsselt.
 */
final class VaultMigration
{
    private const PK = ['auto_replies' => 'account_id'];

    /** @return array{fields: int, files: int, done: bool} */
    public static function run(float $deadline): array
    {
        $out = ['fields' => 0, 'files' => 0, 'done' => true];
        if (!Vault::enabled()) {
            return $out;
        }
        if (!Settings::get('vault_fields_done')) {
            $out['fields'] = self::fields($deadline, $fieldsDone);
            if ($fieldsDone) {
                Settings::set('vault_fields_done', 1);
            } else {
                $out['done'] = false;
            }
        }
        if (!Settings::get('vault_files_done') && microtime(true) < $deadline) {
            $out['files'] = self::files($deadline, $filesDone);
            if ($filesDone) {
                Settings::set('vault_files_done', 1);
            } else {
                $out['done'] = false;
            }
        } elseif (!Settings::get('vault_files_done')) {
            $out['done'] = false;
        }
        return $out;
    }

    public static function done(): bool
    {
        return !Vault::enabled() || (Settings::get('vault_fields_done') && Settings::get('vault_files_done'));
    }

    /** Noch unverschlüsselte Felder (gezählt bis 10 000 je Spalte). */
    public static function pendingFields(): int
    {
        $db = Database::get();
        $n = 0;
        foreach (Vault::FIELDS as $table => $cols) {
            foreach ($cols as $c) {
                $n += (int) $db->value("SELECT COUNT(*) FROM (SELECT 1 FROM #__{$table} WHERE " . self::plainWhere($c) . ' LIMIT 10000) x');
            }
        }
        return $n;
    }

    private static function plainWhere(string $col): string
    {
        return "`{$col}` IS NOT NULL AND `{$col}` <> '' AND `{$col}` <> '[]' AND `{$col}` NOT LIKE '~mmc1:%'";
    }

    private static function fields(float $deadline, ?bool &$done): int
    {
        $db = Database::get();
        $n = 0;
        $done = true;
        foreach (Vault::FIELDS as $table => $cols) {
            $pk = self::PK[$table] ?? 'id';
            foreach ($cols as $c) {
                while (true) {
                    if (microtime(true) >= $deadline) {
                        $done = false;
                        return $n;
                    }
                    // Rohwerte lesen – die Abfrage liefert nur Unverschlüsseltes, die Entschlüsselung greift nicht
                    $rows = $db->all("SELECT `{$pk}` AS pk, `{$c}` AS v FROM #__{$table} WHERE " . self::plainWhere($c) . ' LIMIT 100');
                    if (!$rows) {
                        break;
                    }
                    foreach ($rows as $r) {
                        $db->update($table, [$c => $r['v']], "`{$pk}` = :pk AND `{$c}` = :old", ['pk' => $r['pk'], 'old' => $r['v']]);
                        $n++;
                    }
                }
            }
        }
        return $n;
    }

    private static function files(float $deadline, ?bool &$done): int
    {
        $n = 0;
        $done = true;
        foreach (Vault::DIRS as $d) {
            $dir = Paths::storage($d);
            if (!is_dir($dir)) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
                /** @var \SplFileInfo $f */
                if (microtime(true) >= $deadline) {
                    $done = false;
                    return $n;
                }
                $name = $f->getFilename();
                if (!$f->isFile() || str_starts_with($name, '.') || str_contains($name, '.tmp')) {
                    continue;
                }
                if (Vault::encryptFileInPlace($f->getPathname())) {
                    $n++;
                }
            }
        }
        return $n;
    }
}
