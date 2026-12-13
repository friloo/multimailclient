<?php
declare(strict_types=1);

namespace App\Update;

use App\Core\Paths;

/**
 * Fortschritt eines Updates als JSON in storage/.update-progress:
 * { pct: int, step: string, text: string, ts: int }. Fehler: pct = -1, step = "error".
 */
final class Progress
{
    public const STALE_AFTER = 600; // ~10 Minuten ohne Lebenszeichen = abgestürzt

    private string $file;

    public function __construct(?string $file = null)
    {
        $this->file = $file ?? Paths::storage('.update-progress');
    }

    public function set(int $pct, string $step, string $text = ''): void
    {
        $this->write(['pct' => max(0, min(100, $pct)), 'step' => $step, 'text' => $text, 'ts' => time()]);
    }

    public function fail(string $message): void
    {
        $this->write(['pct' => -1, 'step' => 'error', 'text' => $message, 'ts' => time()]);
    }

    public function get(): array
    {
        if (!is_file($this->file)) {
            return ['pct' => 0, 'step' => 'idle', 'text' => '', 'ts' => 0];
        }
        $data = json_decode((string) @file_get_contents($this->file), true);
        if (!is_array($data)) {
            return ['pct' => 0, 'step' => 'idle', 'text' => '', 'ts' => 0];
        }
        return [
            'pct' => (int) ($data['pct'] ?? 0),
            'step' => (string) ($data['step'] ?? 'idle'),
            'text' => (string) ($data['text'] ?? ''),
            'ts' => (int) ($data['ts'] ?? 0),
        ];
    }

    /** Läuft nur als aktiv, wenn das letzte Lebenszeichen jünger als ~10 Minuten ist. */
    public function isRunning(?int $now = null): bool
    {
        $p = $this->get();
        if (in_array($p['step'], ['idle', 'done', 'error'], true)) {
            return false;
        }
        return (($now ?? time()) - $p['ts']) < self::STALE_AFTER;
    }

    public function clear(): void
    {
        @unlink($this->file);
    }

    private function write(array $data): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $tmp = $this->file . '.tmp';
        @file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX);
        @rename($tmp, $this->file);
    }
}
