<?php
declare(strict_types=1);

namespace App\Support;

use App\Core\Audit;
use App\Core\Settings;

/**
 * Meldet neue Probleme aus dem Systemzustand per Push – ohne dass jemand die Seite öffnen muss.
 *
 * Läuft mit der regelmäßigen Kleinarbeit (Browser und Webcron), höchstens alle 15 Minuten.
 * Gemeldet wird nur „Problem“ (rot), und erst wenn es bei zwei Prüfungen hintereinander besteht –
 * ein einzelner Aussetzer des Mailservers soll niemanden wecken. Jedes Problem wird einmal gemeldet;
 * ist es behoben und kommt wieder, gibt es eine neue Meldung.
 */
final class HealthAlerts
{
    public const INTERVAL = 15 * 60;

    public static function enabled(): bool
    {
        return (bool) Settings::get('health_alerts', true);
    }

    /** @param list<array> $checks zum Testen; sonst Health::checks() @return list<string> gerade gemeldete Probleme */
    public static function run(?int $now = null, ?array $checks = null, bool $send = true): array
    {
        $now ??= time();
        if (!self::enabled()) {
            return [];
        }
        $last = (int) Settings::get('health_alert_checked', 0);
        if ($checks === null && $now - $last < self::INTERVAL) {
            return [];
        }
        Settings::set('health_alert_checked', $now);
        $checks ??= Health::checks();

        $state = Settings::get('health_alert_state', []);
        $state = is_array($state) ? $state : [];
        $next = [];
        $fresh = [];
        foreach ($checks as $c) {
            if ($c['status'] !== 'bad') {
                continue;
            }
            $key = $c['group'] . ' · ' . $c['label'];
            $prev = $state[$key] ?? null;
            $entry = ['since' => (int) ($prev['since'] ?? $now), 'seen' => (int) ($prev['seen'] ?? 0) + 1, 'alerted' => (bool) ($prev['alerted'] ?? false)];
            if (!$entry['alerted'] && $entry['seen'] >= 2) {
                $entry['alerted'] = true;
                $fresh[] = $key . ': ' . $c['value'];
            }
            $next[$key] = $entry;
        }
        Settings::set('health_alert_state', $next);
        if ($fresh && $send) {
            Audit::log('health.alert', ['problems' => $fresh], 'cron');
            try {
                Push::sendAll([
                    'title' => count($fresh) === 1 ? 'Systemzustand: ein Problem' : 'Systemzustand: ' . count($fresh) . ' Probleme',
                    'body' => mb_substr(implode("\n", $fresh), 0, 300),
                    'url' => '#/settings/health',
                    'tag' => 'health',
                ], 6 * 3600);
            } catch (\Throwable) {
            }
        }
        return $fresh;
    }

    /** Aktuelle Probleme und Hinweise für die Morgen-Mail (nur rot und gelb). @return list<array> */
    public static function forMorningMail(): array
    {
        if (!self::enabled()) {
            return [];
        }
        try {
            return array_values(array_filter(Health::checks(), static fn ($c) => in_array($c['status'], ['bad', 'warn'], true)));
        } catch (\Throwable) {
            return [];
        }
    }
}
