<?php
declare(strict_types=1);

namespace App\Calendar;

use App\Core\Database;
use App\Core\Log;
use App\Core\Settings;
use App\Mail\Accounts;
use App\Mail\MessageBuilder;
use App\Support\Push;

/**
 * Erinnerungen vor Terminen. Der Cronjob (bzw. die Hintergrundaufgaben im Browser) prüft regelmäßig, welche
 * Erinnerungen fällig sind, und meldet sie per Web-Push, auf Wunsch per Mail und in der geöffneten Oberfläche.
 */
final class Reminders
{
    /** Verspätete Erinnerungen (Cron lief nicht) höchstens so lange nach Terminbeginn noch zeigen. */
    private const LATE = 10 * 60;
    /** Ganztägige Termine: Erinnerung um diese Uhrzeit (lokal). */
    private const ALL_DAY_HOUR = 8;

    public static function defaultMinutes(): int
    {
        return (int) Settings::get('calendar_reminder_default', 15);
    }

    public static function settings(): array
    {
        return [
            'default' => self::defaultMinutes(),
            'mail' => (bool) Settings::get('calendar_reminder_mail', false),
        ];
    }

    public static function saveSettings(array $in): array
    {
        if (array_key_exists('default', $in)) {
            $v = (int) $in['default'];
            Settings::set('calendar_reminder_default', $v < 0 ? -1 : min($v, 7 * 1440));
        }
        if (array_key_exists('mail', $in)) {
            Settings::set('calendar_reminder_mail', filter_var($in['mail'], FILTER_VALIDATE_BOOLEAN));
        }
        return self::settings();
    }

    /** Minuten vor Beginn für ein Vorkommen, oder null (keine Erinnerung). */
    public static function minutesFor(array $occ, int $default): ?int
    {
        $m = $occ['reminder_min'];
        if ($m === null) {
            // Abonnierte Kalender (Feiertage …) und ganztägige Termine erinnern nur, wenn ausdrücklich eingestellt
            if ($occ['sub_id'] !== null || $occ['all_day']) {
                return null;
            }
            $m = $default;
        }
        return $m < 0 ? null : (int) $m;
    }

    /** Zeitpunkt (Unix) des Terminbeginns und der Erinnerung. */
    public static function times(array $occ, int $minutes, \DateTimeZone $tz): array
    {
        if ($occ['all_day']) {
            $start = new \DateTimeImmutable($occ['occ_start'] . ' 00:00:00', $tz);
            $days = intdiv($minutes + 1439, 1440);
            $at = $start->modify('-' . $days . ' days')->setTime(self::ALL_DAY_HOUR, 0);
            return [$start->getTimestamp(), $at->getTimestamp()];
        }
        $start = strtotime((string) $occ['occ_start']);
        return [$start, $start - $minutes * 60];
    }

    /** Fällige Erinnerungen auslösen. */
    public static function run(float $deadline): int
    {
        $db = Database::get();
        $default = self::defaultMinutes();
        $maxMin = max($default, (int) $db->value('SELECT COALESCE(MAX(reminder_min), 0) FROM #__events'));
        $maxMin = min($maxMin, 28 * 1440);
        $now = time();
        $from = gmdate('Y-m-d H:i:s', $now - self::LATE - 86400);
        $to = gmdate('Y-m-d H:i:s', $now + ($maxMin + 1440) * 60);
        $tz = new \DateTimeZone(Calendar::timezone());
        $hiddenAcc = array_flip(Calendar::hiddenAccounts());
        $hiddenSub = array_flip(Subscriptions::hidden());
        $n = 0;
        foreach (Calendar::range($from, $to) as $occ) {
            if (microtime(true) > $deadline) {
                break;
            }
            if ($occ['status'] === 'CANCELLED' || $occ['my_partstat'] === 'DECLINED' || Calendar::isHiddenSource($occ, $hiddenAcc, $hiddenSub)) {
                continue;
            }
            $min = self::minutesFor($occ, $default);
            if ($min === null) {
                continue;
            }
            [$start, $at] = self::times($occ, $min, $tz);
            if ($at > $now || $start < $now - self::LATE) {
                continue;
            }
            $occStart = gmdate('Y-m-d H:i:s', $start);
            $info = self::describe($occ, $start, $tz);
            $claimed = $db->query(
                'INSERT IGNORE INTO #__event_reminders (event_id, occ_start, summary, info, shown, created_at) VALUES (:e, :o, :s, :i, 0, :c)',
                ['e' => (int) $occ['id'], 'o' => $occStart, 's' => mb_substr((string) $occ['summary'], 0, 500), 'i' => mb_substr($info, 0, 500), 'c' => $db->now()]
            )->rowCount() === 1;
            if (!$claimed) {
                continue;
            }
            $n++;
            $day = (new \DateTimeImmutable('@' . $start))->setTimezone($tz)->format('Y-m-d');
            try {
                Push::sendAll([
                    'title' => $occ['summary'],
                    'body' => $info,
                    'url' => '#/calendar/' . $day,
                    'tag' => 'event-' . $occ['id'] . '-' . $start,
                ]);
            } catch (\Throwable $e) {
                Log::exception($e, 'Erinnerung per Push');
            }
            if ((bool) Settings::get('calendar_reminder_mail', false)) {
                try {
                    self::mail($occ, $info);
                } catch (\Throwable $e) {
                    Log::warning('Erinnerung per Mail fehlgeschlagen: ' . $e->getMessage());
                }
            }
        }
        // Alte Einträge aufräumen
        if (random_int(1, 50) === 1) {
            $db->delete('event_reminders', 'created_at < :d', ['d' => gmdate('Y-m-d H:i:s', $now - 60 * 86400)]);
        }
        return $n;
    }

    /** „Heute, 14:00–15:00 Uhr · Raum 2“ */
    public static function describe(array $occ, int $start, \DateTimeZone $tz): string
    {
        $s = (new \DateTimeImmutable('@' . $start))->setTimezone($tz);
        $today = (new \DateTimeImmutable('now', $tz))->format('Y-m-d');
        $tomorrow = (new \DateTimeImmutable('tomorrow', $tz))->format('Y-m-d');
        $dayTxt = match ($s->format('Y-m-d')) {
            $today => 'Heute',
            $tomorrow => 'Morgen',
            default => ['So.', 'Mo.', 'Di.', 'Mi.', 'Do.', 'Fr.', 'Sa.'][(int) $s->format('w')] . ' ' . $s->format('d.m.'),
        };
        if ($occ['all_day']) {
            $txt = $dayTxt . ', ganztägig';
        } else {
            $e = (new \DateTimeImmutable((string) $occ['occ_end']))->setTimezone($tz);
            $txt = $dayTxt . ', ' . $s->format('H:i') . '–' . $e->format('H:i') . ' Uhr';
        }
        return $txt . ($occ['location'] !== '' ? ' · ' . $occ['location'] : '');
    }

    private static function mail(array $occ, string $info): void
    {
        $account = $occ['sub_id'] === null ? Accounts::find((int) $occ['account_id']) : null;
        $account ??= Accounts::all(true)[0] ?? null;
        if ($account === null) {
            return;
        }
        $me = ['name' => (string) $account['display_name'], 'email' => (string) $account['email']];
        $b = new MessageBuilder();
        $b->from = $me;
        $b->to = [$me];
        $b->subject = 'Erinnerung: ' . $occ['summary'] . ' – ' . $info;
        $b->text = $occ['summary'] . "\n" . $info . "\n\n– Erinnerung aus MultiMailClient";
        $b->html = '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body style="font-family:Arial,Helvetica,sans-serif;font-size:14px">'
            . '<p style="font-size:16px;font-weight:bold;margin:0 0 6px">' . htmlspecialchars($occ['summary'], ENT_QUOTES) . '</p>'
            . '<p style="margin:0 0 16px">' . htmlspecialchars($info, ENT_QUOTES) . '</p>'
            . '<p style="color:#64748b;font-size:12px">Erinnerung aus MultiMailClient</p></body></html>';
        $b->extraHeaders = ['Auto-Submitted' => 'auto-generated', 'X-Auto-Response-Suppress' => 'All'];
        Accounts::smtp($account)->send((string) $account['email'], [(string) $account['email']], $b->build());
    }

    /** Für die geöffnete Oberfläche: noch nicht angezeigte Erinnerungen der letzten 30 Minuten (und als angezeigt markieren). */
    public static function takePending(): array
    {
        $db = Database::get();
        $rows = $db->all(
            'SELECT r.id, r.event_id, r.occ_start, r.summary, r.info FROM #__event_reminders r
             WHERE r.shown = 0 AND r.created_at >= :d ORDER BY r.id LIMIT 10',
            ['d' => gmdate('Y-m-d H:i:s', time() - 1800)]
        );
        if ($rows) {
            [$in, $p] = $db->in(array_map(static fn ($r) => (int) $r['id'], $rows));
            $db->query("UPDATE #__event_reminders SET shown = 1 WHERE id IN {$in}", $p);
        }
        $tz = new \DateTimeZone(Calendar::timezone());
        return array_map(static fn ($r) => [
            'event_id' => (int) $r['event_id'],
            'occ_start' => str_replace(' ', 'T', $r['occ_start']) . 'Z',
            'summary' => $r['summary'],
            'info' => $r['info'],
            'url' => '#/calendar/' . (new \DateTimeImmutable($r['occ_start'], new \DateTimeZone('UTC')))->setTimezone($tz)->format('Y-m-d'),
        ], $rows);
    }
}
