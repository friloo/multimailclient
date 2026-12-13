<?php
declare(strict_types=1);

namespace App\Update;

use App\Core\Config;

/**
 * Pfade, die beim Übernehmen eines Updates NIE überschrieben werden.
 * Verzeichnisse enden mit "/", Dateien werden exakt verglichen.
 * Ergänzbar über config/config.php: 'update' => ['protected_paths' => [...]].
 */
final class ProtectedPaths
{
    public const DEFAULTS = [
        '.env',
        '.git/',
        'storage/',
        'vendor/',
        'node_modules/',
        'composer.lock',
        'package-lock.json',
        'config/config.php',   // lokale Konfiguration (DB-Zugang, App-Schlüssel)
        '.user.ini',           // lokale PHP-Einstellungen des Hosters
        'php.ini',
    ];

    /** @var string[] */
    private array $paths;

    public function __construct(?array $paths = null)
    {
        $this->paths = array_values(array_unique(array_map(
            static fn ($p) => ltrim(str_replace('\\', '/', (string) $p), '/'),
            $paths ?? self::DEFAULTS
        )));
    }

    public static function fromConfig(): self
    {
        $extra = (array) Config::get('update.protected_paths', []);
        return new self(array_merge(self::DEFAULTS, $extra));
    }

    public function all(): array
    {
        return $this->paths;
    }

    public function isProtected(string $relativePath): bool
    {
        $rel = ltrim(str_replace('\\', '/', $relativePath), '/');
        foreach ($this->paths as $p) {
            if (str_ends_with($p, '/')) {
                if ($rel === rtrim($p, '/') || str_starts_with($rel, $p)) {
                    return true;
                }
            } elseif ($rel === $p) {
                return true;
            }
        }
        return false;
    }
}
