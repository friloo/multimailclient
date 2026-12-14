<?php
declare(strict_types=1);

namespace App\Calendar;

/**
 * Wiederholungsregeln (RRULE) auf einen Zeitraum ausrollen: FREQ=DAILY/WEEKLY/MONTHLY/YEARLY mit
 * INTERVAL, COUNT, UNTIL, BYDAY (auch „2MO“, „-1FR“), BYMONTHDAY, BYMONTH sowie EXDATE.
 * Gerechnet wird in der Zeitzone des Termins, damit eine Serie um 9:00 auch nach der Zeitumstellung um 9:00 liegt.
 */
final class Recurrence
{
    private const DAYS = ['MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7];
    private const MAX_STEPS = 5000;

    /** @return array<string, string> */
    public static function parseRule(string $rrule): array
    {
        $out = [];
        foreach (explode(';', strtoupper(trim($rrule))) as $p) {
            if (str_contains($p, '=')) {
                [$k, $v] = explode('=', $p, 2);
                $out[trim($k)] = trim($v);
            }
        }
        return $out;
    }

    /**
     * Startzeitpunkte (UTC 'Y-m-d H:i:s') aller Vorkommen, die den Zeitraum [$from, $to) berühren.
     * @param list<string> $exdates UTC-Zeiten
     * @return list<string>
     */
    public static function occurrences(string $startUtc, int $durationSec, string $rrule, string $tzid, bool $allDay, array $exdates, string $fromUtc, string $toUtc, int $limit = 500): array
    {
        $r = self::parseRule($rrule);
        $freq = $r['FREQ'] ?? '';
        if (!in_array($freq, ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true)) {
            return [$startUtc];
        }
        $utc = new \DateTimeZone('UTC');
        $tz = $allDay ? $utc : (Ics::zone($tzid) ?? $utc);
        $start = (new \DateTimeImmutable($startUtc, $utc))->setTimezone($tz);
        $interval = max(1, (int) ($r['INTERVAL'] ?? 1));
        $count = isset($r['COUNT']) ? max(1, (int) $r['COUNT']) : null;
        $until = null;
        if (isset($r['UNTIL'])) {
            [$u] = Ics::time($r['UNTIL'], [], $tz->getName());
            if ($u !== null) {
                $until = $u;
                if (preg_match('/^\d{8}$/', $r['UNTIL'])) {
                    // Datum ohne Uhrzeit: der ganze Tag zählt noch dazu
                    $until = (new \DateTimeImmutable($u, $tz))->modify('+1 day -1 second')->setTimezone($utc)->format('Y-m-d H:i:s');
                }
            }
        }
        $byDay = [];
        foreach (array_filter(explode(',', $r['BYDAY'] ?? '')) as $d) {
            if (preg_match('/^([+-]?\d{1,2})?(MO|TU|WE|TH|FR|SA|SU)$/', $d, $m)) {
                $byDay[] = [(int) ($m[1] ?? 0), self::DAYS[$m[2]]];
            }
        }
        $byMonthDay = array_map('intval', array_filter(explode(',', $r['BYMONTHDAY'] ?? ''), 'strlen'));
        $byMonth = array_map('intval', array_filter(explode(',', $r['BYMONTH'] ?? ''), 'strlen'));
        $ex = array_flip($exdates);

        $from = new \DateTimeImmutable($fromUtc, $utc);
        $to = new \DateTimeImmutable($toUtc, $utc);
        $out = [];
        $n = 0;
        $time = $start->format('H:i:s');
        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            $period = self::period($start, $freq, $interval * $step);
            $candidates = self::expand($period, $start, $freq, $byDay, $byMonthDay, $byMonth, $time, $tz);
            $stop = false;
            foreach ($candidates as $c) {
                if ($c < $start) {
                    continue;
                }
                $cu = $c->setTimezone($utc);
                $cuStr = $cu->format('Y-m-d H:i:s');
                if ($until !== null && $cuStr > $until) {
                    $stop = true;
                    break;
                }
                $n++;
                if ($count !== null && $n > $count) {
                    $stop = true;
                    break;
                }
                if ($cu >= $to) {
                    $stop = true;
                    break;
                }
                if (isset($ex[$cuStr])) {
                    continue;
                }
                if ($cu->getTimestamp() + $durationSec > $from->getTimestamp() || ($durationSec === 0 && $cu >= $from)) {
                    $out[] = $cuStr;
                    if (count($out) >= $limit) {
                        return $out;
                    }
                }
            }
            if ($stop) {
                break;
            }
        }
        return $out;
    }

    /** Anfang der n-ten Periode (Tag, Woche ab Montag, Monat, Jahr). */
    private static function period(\DateTimeImmutable $start, string $freq, int $k): \DateTimeImmutable
    {
        return match ($freq) {
            'DAILY' => $start->modify("+{$k} day"),
            'WEEKLY' => $start->modify('-' . ((int) $start->format('N') - 1) . ' day')->modify("+{$k} week"),
            'MONTHLY' => $start->modify('first day of this month')->modify("+{$k} month"),
            default => $start->setDate((int) $start->format('Y') + $k, 1, 1),
        };
    }

    /** @return list<\DateTimeImmutable> Vorkommen innerhalb einer Periode, aufsteigend */
    private static function expand(\DateTimeImmutable $p, \DateTimeImmutable $start, string $freq, array $byDay, array $byMonthDay, array $byMonth, string $time, \DateTimeZone $tz): array
    {
        $at = static function (int $y, int $m, int $d) use ($time, $tz): ?\DateTimeImmutable {
            if (!checkdate($m, $d, $y)) {
                return null;
            }
            return new \DateTimeImmutable(sprintf('%04d-%02d-%02d %s', $y, $m, $d, $time), $tz);
        };
        $y = (int) $p->format('Y');
        $m = (int) $p->format('n');
        $list = [];
        switch ($freq) {
            case 'DAILY':
                $c = $at($y, $m, (int) $p->format('j'));
                if ($c && (!$byDay || in_array((int) $c->format('N'), array_column($byDay, 1), true)) && (!$byMonth || in_array((int) $c->format('n'), $byMonth, true))) {
                    $list[] = $c;
                }
                break;
            case 'WEEKLY':
                $days = $byDay ? array_unique(array_column($byDay, 1)) : [(int) $start->format('N')];
                sort($days);
                foreach ($days as $wd) {
                    $d = $p->modify('+' . ($wd - 1) . ' day');
                    $c = $at((int) $d->format('Y'), (int) $d->format('n'), (int) $d->format('j'));
                    if ($c) {
                        $list[] = $c;
                    }
                }
                break;
            case 'MONTHLY':
                if ($byMonth && !in_array($m, $byMonth, true)) {
                    break;
                }
                $list = self::monthDays($y, $m, $byDay, $byMonthDay ?: ($byDay ? [] : [(int) $start->format('j')]), $at);
                break;
            case 'YEARLY':
                $months = $byMonth ?: [(int) $start->format('n')];
                foreach ($months as $mm) {
                    $md = $byMonthDay ?: ($byDay ? [] : [(int) $start->format('j')]);
                    foreach (self::monthDays($y, $mm, $byDay, $md, $at) as $c) {
                        $list[] = $c;
                    }
                }
                break;
        }
        usort($list, static fn ($a, $b) => $a <=> $b);
        return $list;
    }

    private static function monthDays(int $y, int $m, array $byDay, array $byMonthDay, callable $at): array
    {
        $dim = (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m)))->format('t');
        $out = [];
        foreach ($byMonthDay as $d) {
            $day = $d < 0 ? $dim + $d + 1 : $d;
            if ($day >= 1 && $day <= $dim && ($c = $at($y, $m, $day))) {
                $out[$day] = $c;
            }
        }
        foreach ($byDay as [$nth, $wd]) {
            $matches = [];
            for ($d = 1; $d <= $dim; $d++) {
                if ((int) date('N', gmmktime(0, 0, 0, $m, $d, $y)) === $wd) {
                    $matches[] = $d;
                }
            }
            $pick = $nth === 0 ? $matches : [($nth > 0 ? $matches[$nth - 1] ?? null : $matches[count($matches) + $nth] ?? null)];
            foreach ($pick as $d) {
                if ($d !== null && (!$byMonthDay || isset($out[$d])) && ($c = $at($y, $m, $d))) {
                    $out[$d] = $c;
                }
            }
        }
        if ($byDay && $byMonthDay) {
            // Beides gesetzt: nur Tage, die beide Bedingungen erfüllen
            $out = array_filter($out, static function ($c) use ($byDay) {
                return in_array((int) $c->format('N'), array_column($byDay, 1), true);
            });
        }
        ksort($out);
        return array_values($out);
    }

    /** Lesbare Beschreibung, z. B. „jede Woche am Mo, Mi“. */
    public static function describe(string $rrule): string
    {
        $r = self::parseRule($rrule);
        $iv = max(1, (int) ($r['INTERVAL'] ?? 1));
        $names = ['MO' => 'Mo', 'TU' => 'Di', 'WE' => 'Mi', 'TH' => 'Do', 'FR' => 'Fr', 'SA' => 'Sa', 'SU' => 'So'];
        $base = match ($r['FREQ'] ?? '') {
            'DAILY' => $iv === 1 ? 'täglich' : "alle {$iv} Tage",
            'WEEKLY' => $iv === 1 ? 'jede Woche' : "alle {$iv} Wochen",
            'MONTHLY' => $iv === 1 ? 'jeden Monat' : "alle {$iv} Monate",
            'YEARLY' => $iv === 1 ? 'jedes Jahr' : "alle {$iv} Jahre",
            default => '',
        };
        if ($base === '') {
            return '';
        }
        if (!empty($r['BYDAY'])) {
            $days = [];
            foreach (explode(',', $r['BYDAY']) as $d) {
                if (preg_match('/^([+-]?\d{1,2})?(MO|TU|WE|TH|FR|SA|SU)$/', $d, $m)) {
                    $nth = (int) ($m[1] ?? 0);
                    $days[] = ($nth === -1 ? 'letzten ' : ($nth > 0 ? $nth . '. ' : '')) . $names[$m[2]];
                }
            }
            $base .= ' am ' . implode(', ', $days);
        }
        if (isset($r['COUNT'])) {
            $base .= ', ' . (int) $r['COUNT'] . '-mal';
        } elseif (isset($r['UNTIL']) && preg_match('/^(\d{4})(\d{2})(\d{2})/', $r['UNTIL'], $m)) {
            $base .= ' bis ' . "{$m[3]}.{$m[2]}.{$m[1]}";
        }
        return $base;
    }
}
