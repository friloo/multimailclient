<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Paths;
use App\Core\Settings;
use App\Core\Vault;

/** Zwischenspeicher für vollständige Nachrichten (storage/mail/…/<id>.eml). */
final class MessageCache
{
    public static function path(int $messageId): string
    {
        $bucket = str_pad((string) ($messageId % 256), 3, '0', STR_PAD_LEFT);
        return Paths::storage('mail/' . $bucket . '/' . $messageId . '.eml');
    }

    public static function get(int $messageId): ?string
    {
        $p = self::path($messageId);
        if (!is_file($p)) {
            return null;
        }
        @touch($p);
        try {
            return Vault::readFile($p);
        } catch (\RuntimeException) {
            @unlink($p); // unlesbar (z. B. anderer Schlüssel): neu vom Server holen
            return null;
        }
    }

    public static function put(int $messageId, string $raw): void
    {
        $p = self::path($messageId);
        Paths::ensureDir(dirname($p));
        Vault::writeFile($p, $raw, true);
        if (random_int(1, 40) === 1) {
            self::prune();
        }
    }

    public static function forget(int $messageId): void
    {
        $p = self::path($messageId);
        if (is_file($p)) {
            @unlink($p);
        }
    }

    /** Älteste Einträge löschen, wenn das Limit überschritten ist. */
    public static function prune(): void
    {
        $limit = max(20, (int) Settings::get('mail_cache_mb', 300)) * 1024 * 1024;
        $dir = Paths::storage('mail');
        if (!is_dir($dir)) {
            return;
        }
        $files = [];
        $total = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            /** @var \SplFileInfo $f */
            if ($f->isFile()) {
                $files[] = [$f->getPathname(), $f->getMTime(), $f->getSize()];
                $total += $f->getSize();
            }
        }
        if ($total <= $limit) {
            return;
        }
        usort($files, static fn ($a, $b) => $a[1] <=> $b[1]);
        foreach ($files as [$path, , $size]) {
            @unlink($path);
            $total -= $size;
            if ($total <= $limit * 0.8) {
                break;
            }
        }
    }
}
