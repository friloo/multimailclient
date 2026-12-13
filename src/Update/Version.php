<?php
declare(strict_types=1);

namespace App\Update;

use App\App;
use App\Core\Paths;

/**
 * Installierter Stand als Git-Commit-SHA – bewusst in einer DATEI (storage/.version),
 * damit der Updater sie auch lesen kann, wenn die Datenbank hängt. storage/ ist ein
 * geschützter Pfad: ein Update überschreibt die Datei nie mit dem Stand aus dem Archiv.
 */
final class Version
{
    private string $file;

    public function __construct(?string $file = null)
    {
        $this->file = $file ?? Paths::storage('.version');
    }

    /** Volle SHA oder null bei Erstinstallation. */
    public function current(): ?string
    {
        if (!is_file($this->file)) {
            return null;
        }
        $sha = strtolower(trim((string) @file_get_contents($this->file)));
        return self::isValidSha($sha) ? $sha : null;
    }

    public function save(string $sha): void
    {
        $sha = strtolower(trim($sha));
        if (!self::isValidSha($sha)) {
            throw new \InvalidArgumentException('Ungültige Commit-SHA: erwartet werden 40 Hex-Zeichen.');
        }
        $dir = dirname($this->file);
        Paths::ensureDir($dir);
        $tmp = $this->file . '.tmp';
        if (@file_put_contents($tmp, $sha . "\n", LOCK_EX) === false || !@rename($tmp, $this->file)) {
            @unlink($tmp);
            throw new \RuntimeException("Versionsdatei nicht schreibbar: {$this->file} – bitte Schreibrechte für {$dir} prüfen.");
        }
    }

    public function short(): ?string
    {
        $sha = $this->current();
        return $sha === null ? null : substr($sha, 0, 7);
    }

    public static function release(): string
    {
        return App::VERSION;
    }

    /** z. B. "1.4.2 (a1b2c3d)" */
    public function full(): string
    {
        $short = $this->short();
        return self::release() . ($short !== null ? " ({$short})" : '');
    }

    public static function isValidSha(string $sha): bool
    {
        return (bool) preg_match('/^[0-9a-f]{40}$/', $sha);
    }
}
