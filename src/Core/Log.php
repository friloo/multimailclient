<?php
declare(strict_types=1);

namespace App\Core;

/** Einfaches Datei-Log unter storage/logs. Schlägt nie fehl. */
final class Log
{
    public static function error(string $msg, array $ctx = []): void
    {
        self::write('ERROR', $msg, $ctx);
    }

    public static function warning(string $msg, array $ctx = []): void
    {
        self::write('WARN', $msg, $ctx);
    }

    public static function info(string $msg, array $ctx = []): void
    {
        self::write('INFO', $msg, $ctx);
    }

    public static function debug(string $msg, array $ctx = []): void
    {
        if (getenv('MMC_DEBUG')) {
            self::write('DEBUG', $msg, $ctx);
        }
    }

    public static function exception(\Throwable $e, string $prefix = ''): void
    {
        self::error(($prefix !== '' ? $prefix . ': ' : '') . get_class($e) . ': ' . $e->getMessage()
            . ' in ' . $e->getFile() . ':' . $e->getLine());
    }

    private static function write(string $level, string $msg, array $ctx): void
    {
        try {
            $dir = Paths::storage('logs');
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $line = gmdate('Y-m-d H:i:s') . " [{$level}] " . str_replace(["\r", "\n"], ' ', $msg);
            if ($ctx) {
                $line .= ' ' . json_encode($ctx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $file = $dir . '/app-' . gmdate('Y-m') . '.log';
            @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
            // Logging darf nie selbst einen Fehler auslösen.
        }
    }
}
