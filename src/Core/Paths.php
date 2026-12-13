<?php
declare(strict_types=1);

namespace App\Core;

/** Zentrale Pfadangaben. In Tests lässt sich das Storage-Verzeichnis umbiegen. */
final class Paths
{
    private static ?string $storage = null;

    public static function root(string $sub = ''): string
    {
        return MMC_ROOT . ($sub !== '' ? '/' . ltrim($sub, '/') : '');
    }

    public static function storage(string $sub = ''): string
    {
        $base = self::$storage ?? MMC_ROOT . '/storage';
        return $base . ($sub !== '' ? '/' . ltrim($sub, '/') : '');
    }

    public static function setStorage(?string $dir): void
    {
        self::$storage = $dir;
    }

    public static function configFile(): string
    {
        return MMC_ROOT . '/config/config.php';
    }

    public static function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("Verzeichnis kann nicht angelegt werden: {$dir} – bitte Schreibrechte prüfen.");
        }
    }
}
