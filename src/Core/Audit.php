<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Audit-Protokoll. Schreibt in die Datenbank und – falls die gerade nicht
 * erreichbar ist (z. B. mitten im Update) – ersatzweise nach storage/logs/audit.log.
 */
final class Audit
{
    public static function log(string $action, array $details = [], ?string $actor = null, ?string $ip = null): void
    {
        $actor ??= Auth::currentUsername() ?? 'system';
        $ip ??= isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : null;
        $json = json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        try {
            Database::get()->insert('audit_log', [
                'created_at' => gmdate('Y-m-d H:i:s'),
                'actor' => mb_substr($actor, 0, 100),
                'action' => mb_substr($action, 0, 100),
                'details' => $json,
                'ip' => $ip,
            ]);
        } catch (\Throwable $e) {
            try {
                Paths::ensureDir(Paths::storage('logs'));
                @file_put_contents(
                    Paths::storage('logs/audit.log'),
                    gmdate('c') . "\t{$actor}\t{$action}\t{$json}\n",
                    FILE_APPEND | LOCK_EX
                );
            } catch (\Throwable) {
            }
        }
    }
}
