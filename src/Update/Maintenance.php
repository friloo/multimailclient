<?php
declare(strict_types=1);

namespace App\Update;

use App\Core\Paths;

/**
 * Wartungsmodus über die Flag-Datei storage/.maintenance mit { since, until }.
 * SELBSTHEILEND: ein abgelaufenes "until" wird beim Prüfen entfernt – sonst würde
 * ein Absturz mitten im Update die Installation dauerhaft lahmlegen.
 */
final class Maintenance
{
    private string $file;

    public function __construct(?string $file = null)
    {
        $this->file = $file ?? Paths::storage('.maintenance');
    }

    public function activate(int $maxSeconds = 600): void
    {
        $now = time();
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $ok = @file_put_contents($this->file, json_encode(['since' => $now, 'until' => $now + max(1, $maxSeconds)]), LOCK_EX);
        if ($ok === false) {
            throw new \RuntimeException("Wartungsmodus kann nicht aktiviert werden: {$this->file} ist nicht schreibbar – bitte Schreibrechte für storage/ prüfen.");
        }
    }

    public function deactivate(): void
    {
        if (is_file($this->file)) {
            @unlink($this->file);
        }
    }

    public function isActive(?int $now = null): bool
    {
        if (!is_file($this->file)) {
            return false;
        }
        $data = json_decode((string) @file_get_contents($this->file), true);
        $until = is_array($data) ? (int) ($data['until'] ?? 0) : 0;
        if ($until <= ($now ?? time())) {
            $this->deactivate(); // Selbstheilung
            return false;
        }
        return true;
    }

    /** Sekunden bis zum automatischen Ende (für Retry-After). */
    public function retryAfter(?int $now = null): int
    {
        $data = json_decode((string) @file_get_contents($this->file), true);
        $until = is_array($data) ? (int) ($data['until'] ?? 0) : 0;
        return max(5, min(120, $until - ($now ?? time())));
    }
}
