<?php
declare(strict_types=1);

namespace App\Core;

/** Liest die lokale Konfiguration (config/config.php, vom Installer erzeugt). */
final class Config
{
    private static ?array $data = null;

    public static function load(?string $file = null): array
    {
        if (self::$data === null) {
            $file ??= Paths::configFile();
            self::$data = is_file($file) ? (array) require $file : [];
        }
        return self::$data;
    }

    public static function set(array $data): void
    {
        self::$data = $data;
    }

    public static function isInstalled(): bool
    {
        $c = self::load();
        return !empty($c['installed']) && !empty($c['db']);
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $cur = self::load();
        foreach (explode('.', $key) as $part) {
            if (!is_array($cur) || !array_key_exists($part, $cur)) {
                return $default;
            }
            $cur = $cur[$part];
        }
        return $cur;
    }

    /** Schreibt die Konfiguration atomar. */
    public static function write(array $data, ?string $file = null): void
    {
        $file ??= Paths::configFile();
        $php = "<?php\n// Lokale Konfiguration von MultiMailClient – vom Installer erzeugt.\n"
            . "// Diese Datei wird bei Aktualisierungen nie überschrieben.\nreturn "
            . var_export($data, true) . ";\n";
        $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $php, LOCK_EX) === false) {
            throw new \RuntimeException('Konfigurationsdatei kann nicht geschrieben werden: ' . dirname($file)
                . ' – bitte Schreibrechte für den Webserver setzen (z. B. 775).');
        }
        @chmod($tmp, 0640);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('Konfigurationsdatei kann nicht gespeichert werden: ' . $file);
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
        self::$data = $data;
    }
}
