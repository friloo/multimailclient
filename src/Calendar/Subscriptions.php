<?php
declare(strict_types=1);

namespace App\Calendar;

use App\Core\Audit;
use App\Core\Database;
use App\Core\Log;
use App\Core\Settings;
use App\Support\SafeHttp;

/**
 * Abonnierte Kalender (ICS-Adresse, z. B. Feiertage oder ein freigegebener Google-/Outlook-Kalender).
 * Nur lesend: die Termine werden regelmäßig komplett neu geladen und lassen sich nicht bearbeiten.
 */
final class Subscriptions
{
    private const MAX_BYTES = 8 * 1024 * 1024;
    private const MAX_EVENTS = 5000;
    private const MAX_SUBS = 30;

    /** @return list<array> */
    public static function all(): array
    {
        return Database::get()->all('SELECT * FROM #__calendar_subscriptions ORDER BY name, id');
    }

    public static function find(int $id): ?array
    {
        return Database::get()->one('SELECT * FROM #__calendar_subscriptions WHERE id = :id', ['id' => $id]);
    }

    public static function toPublic(array $s): array
    {
        return [
            'id' => (int) $s['id'],
            'name' => $s['name'],
            'url' => self::maskUrl((string) $s['url']),
            'color' => $s['color'],
            'enabled' => (bool) $s['enabled'],
            'refresh_min' => (int) $s['refresh_min'],
            'event_count' => (int) $s['event_count'],
            'last_ok_at' => $s['last_ok_at'] ? str_replace(' ', 'T', $s['last_ok_at']) . 'Z' : null,
            'last_error' => $s['last_error'],
        ];
    }

    /** Geheime Kalender-Adressen (Google „privat“, Outlook) nicht vollständig anzeigen. */
    public static function maskUrl(string $url): string
    {
        $p = parse_url($url);
        if (!is_array($p) || empty($p['host'])) {
            return '';
        }
        $path = (string) ($p['path'] ?? '');
        if (strlen($path) > 28) {
            $path = substr($path, 0, 14) . '…' . substr($path, -10);
        }
        return ($p['scheme'] ?? 'https') . '://' . $p['host'] . $path . (isset($p['query']) ? '?…' : '');
    }

    /** webcal:// → https://; nur https erlaubt (SSRF-Schutz in SafeHttp). */
    public static function normalizeUrl(string $url): string
    {
        $url = trim($url);
        if (preg_match('#^webcals?://#i', $url)) {
            $url = 'https://' . preg_replace('#^webcals?://#i', '', $url);
        }
        if (!preg_match('#^https://[^/\s]+#i', $url)) {
            throw new \InvalidArgumentException('Bitte eine https- oder webcal-Adresse angeben.');
        }
        if (strlen($url) > 2000) {
            throw new \InvalidArgumentException('Die Adresse ist zu lang.');
        }
        return $url;
    }

    public static function save(array $in, ?int $id = null): array
    {
        $db = Database::get();
        $existing = $id !== null ? self::find($id) : null;
        if ($id !== null && $existing === null) {
            throw new \InvalidArgumentException('Abo nicht gefunden.');
        }
        $name = trim((string) ($in['name'] ?? ''));
        $color = (string) ($in['color'] ?? ($existing['color'] ?? '#64748b'));
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            $color = '#64748b';
        }
        $refresh = max(30, min(7 * 1440, (int) ($in['refresh_min'] ?? ($existing['refresh_min'] ?? 360))));
        $data = ['color' => $color, 'refresh_min' => $refresh];
        if (array_key_exists('enabled', $in)) {
            $data['enabled'] = filter_var($in['enabled'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        }
        if ($existing === null || trim((string) ($in['url'] ?? '')) !== '') {
            $data['url'] = self::normalizeUrl((string) ($in['url'] ?? ''));
        }
        if ($name !== '') {
            $data['name'] = mb_substr($name, 0, 100);
        } elseif ($existing === null) {
            $data['name'] = mb_substr((string) (parse_url($data['url'], PHP_URL_HOST) ?: 'Kalender'), 0, 100);
        }
        if ($existing === null) {
            if (count(self::all()) >= self::MAX_SUBS) {
                throw new \InvalidArgumentException('Höchstens ' . self::MAX_SUBS . ' Kalender-Abos.');
            }
            $id = $db->insert('calendar_subscriptions', $data + ['enabled' => 1, 'created_at' => $db->now()]);
            Audit::log('calendar.subscribed', ['name' => $data['name'], 'host' => parse_url($data['url'], PHP_URL_HOST)]);
            // Gleich laden, damit Fehler (falsche Adresse) sofort sichtbar werden
            self::refresh(self::find($id));
        } else {
            $db->update('calendar_subscriptions', $data, 'id = :id', ['id' => $id]);
            if (isset($data['url']) && $data['url'] !== $existing['url']) {
                self::refresh(self::find($id));
            }
        }
        return self::toPublic(self::find($id));
    }

    public static function delete(int $id): void
    {
        $db = Database::get();
        $s = self::find($id);
        if ($s === null) {
            return;
        }
        $ids = array_map('intval', array_column($db->all('SELECT id FROM #__events WHERE sub_id = :s', ['s' => $id]), 'id'));
        $db->delete('events', 'sub_id = :s', ['s' => $id]);
        if ($ids) {
            [$in, $p] = $db->in($ids);
            $db->query("DELETE FROM #__event_reminders WHERE event_id IN {$in}", $p);
        }
        $db->delete('calendar_subscriptions', 'id = :id', ['id' => $id]);
        Settings::set('calendar_hidden_subs', array_values(array_diff(self::hidden(), [$id])));
        Audit::log('calendar.unsubscribed', ['name' => $s['name']]);
    }

    /** @return list<int> */
    public static function hidden(): array
    {
        $v = Settings::get('calendar_hidden_subs', []);
        return is_array($v) ? array_values(array_map('intval', $v)) : [];
    }

    public static function setHidden(array $ids): array
    {
        $valid = array_map(static fn ($s) => (int) $s['id'], self::all());
        $ids = array_values(array_intersect(array_unique(array_map('intval', $ids)), $valid));
        Settings::set('calendar_hidden_subs', $ids);
        return $ids;
    }

    /** Fällige Abos neu laden. */
    public static function refreshDue(float $deadline): int
    {
        $n = 0;
        foreach (self::all() as $s) {
            if (microtime(true) > $deadline - 8) {
                break;
            }
            if (!(int) $s['enabled']) {
                continue;
            }
            $due = $s['last_fetch_at'] === null || strtotime($s['last_fetch_at'] . ' UTC') + (int) $s['refresh_min'] * 60 <= time();
            if ($due) {
                self::refresh($s);
                $n++;
            }
        }
        return $n;
    }

    /** Ein Abo laden und seine Termine vollständig ersetzen. Gibt false bei einem Fehler zurück (steht dann in last_error). */
    public static function refresh(?array $s): bool
    {
        if ($s === null) {
            return false;
        }
        $db = Database::get();
        $id = (int) $s['id'];
        $db->update('calendar_subscriptions', ['last_fetch_at' => $db->now()], 'id = :id', ['id' => $id]);
        try {
            $r = SafeHttp::fetch((string) $s['url'], self::MAX_BYTES, 20, ['Accept: text/calendar, */*;q=0.5']);
            if ($r['status'] < 200 || $r['status'] >= 300) {
                throw new \RuntimeException('Der Server antwortete mit HTTP ' . $r['status'] . '.');
            }
            if (!str_contains(substr($r['body'], 0, 2000), 'BEGIN:VCALENDAR')) {
                throw new \RuntimeException('Unter der Adresse liegt kein Kalender (iCalendar/ICS).');
            }
            $parsed = Ics::parse($r['body'], Calendar::timezone());
            $count = self::replaceEvents($id, $parsed['events']);
            $db->update('calendar_subscriptions', ['last_ok_at' => $db->now(), 'last_error' => null, 'event_count' => $count], 'id = :id', ['id' => $id]);
            return true;
        } catch (\Throwable $e) {
            $msg = mb_substr($e->getMessage(), 0, 480);
            $db->update('calendar_subscriptions', ['last_error' => $msg], 'id = :id', ['id' => $id]);
            Log::warning('Kalender-Abo „' . $s['name'] . '“: ' . $msg);
            return false;
        }
    }

    /** Termine eines Abos ersetzen; Erinnerungs-Einträge bleiben über die (stabile) UID erhalten. */
    public static function replaceEvents(int $subId, array $events): int
    {
        $db = Database::get();
        $events = array_slice($events, 0, self::MAX_EVENTS);
        return (int) $db->transaction(static function () use ($db, $subId, $events) {
            $old = [];
            foreach ($db->all('SELECT id, uid, recurrence_id, hidden, reminder_min FROM #__events WHERE sub_id = :s', ['s' => $subId]) as $o) {
                $old[$o['uid'] . '|' . $o['recurrence_id']] = $o;
            }
            $now = $db->now();
            $seen = [];
            foreach ($events as $ev) {
                if (($ev['uid'] ?? '') === '') {
                    $ev['uid'] = sha1(($ev['summary'] ?? '') . '|' . ($ev['start'] ?? ''));
                }
                $row = Calendar::rowFromIcs($ev);
                // UID je Abo eindeutig machen – derselbe Kalender darf zweimal abonniert sein
                $row['uid'] = mb_substr('s' . $subId . ':' . $row['uid'], 0, 255);
                $key = $row['uid'] . '|' . $row['recurrence_id'];
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $row += ['account_id' => 0, 'sub_id' => $subId, 'source' => 'sub', 'message_id' => null, 'my_partstat' => '', 'updated_at' => $now];
                // Teilnehmerlisten fremder Kalender werden nicht gebraucht
                $row['attendees'] = '[]';
                if (isset($old[$key])) {
                    $db->update('events', $row, 'id = :id', ['id' => (int) $old[$key]['id']]);
                    unset($old[$key]);
                } else {
                    $db->insert('events', $row + ['created_at' => $now]);
                }
            }
            if ($old) {
                $ids = array_map(static fn ($o) => (int) $o['id'], array_values($old));
                foreach (array_chunk($ids, 500) as $chunk) {
                    [$in, $p] = $db->in($chunk);
                    $db->query("DELETE FROM #__events WHERE id IN {$in}", $p);
                }
            }
            return count($seen);
        });
    }
}
