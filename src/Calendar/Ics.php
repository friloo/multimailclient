<?php
declare(strict_types=1);

namespace App\Calendar;

/**
 * iCalendar (RFC 5545) lesen und schreiben – so viel, wie Einladungen aus Outlook, Google, Apple & Co. brauchen.
 * Zeiten werden als UTC ('Y-m-d H:i:s') geliefert; ganztägige Termine als Datum 00:00:00 ohne Zeitzonenumrechnung.
 */
final class Ics
{
    /** Häufige Windows-Zeitzonennamen (Outlook/Exchange) → IANA */
    private const WINDOWS_TZ = [
        'W. Europe Standard Time' => 'Europe/Berlin',
        'Central Europe Standard Time' => 'Europe/Budapest',
        'Central European Standard Time' => 'Europe/Warsaw',
        'Romance Standard Time' => 'Europe/Paris',
        'GMT Standard Time' => 'Europe/London',
        'Greenwich Standard Time' => 'Atlantic/Reykjavik',
        'E. Europe Standard Time' => 'Europe/Chisinau',
        'FLE Standard Time' => 'Europe/Kiev',
        'GTB Standard Time' => 'Europe/Bucharest',
        'Russian Standard Time' => 'Europe/Moscow',
        'Turkey Standard Time' => 'Europe/Istanbul',
        'Eastern Standard Time' => 'America/New_York',
        'Central Standard Time' => 'America/Chicago',
        'Mountain Standard Time' => 'America/Denver',
        'Pacific Standard Time' => 'America/Los_Angeles',
        'China Standard Time' => 'Asia/Shanghai',
        'Tokyo Standard Time' => 'Asia/Tokyo',
        'India Standard Time' => 'Asia/Kolkata',
        'AUS Eastern Standard Time' => 'Australia/Sydney',
        'UTC' => 'UTC',
        'Coordinated Universal Time' => 'UTC',
    ];

    /**
     * @return array{method: string, events: list<array<string, mixed>>}
     */
    public static function parse(string $data, string $defaultTz = 'Europe/Berlin'): array
    {
        $lines = self::unfold($data);
        $method = '';
        $events = [];
        $stack = [];
        $cur = null;
        foreach ($lines as $line) {
            $p = self::parseLine($line);
            if ($p === null) {
                continue;
            }
            [$name, $params, $value] = $p;
            if ($name === 'BEGIN') {
                $stack[] = strtoupper($value);
                if (strtoupper($value) === 'VEVENT' && count($stack) <= 3) {
                    $cur = ['props' => []];
                }
                continue;
            }
            if ($name === 'END') {
                $what = array_pop($stack);
                if ($what === 'VEVENT' && $cur !== null) {
                    $ev = self::event($cur['props'], $defaultTz);
                    if ($ev !== null) {
                        $events[] = $ev;
                    }
                    $cur = null;
                }
                continue;
            }
            $top = end($stack);
            if ($top === 'VCALENDAR' && $name === 'METHOD') {
                $method = strtoupper(trim($value));
            } elseif ($top === 'VEVENT' && $cur !== null) {
                $cur['props'][] = [$name, $params, $value];
            }
        }
        return ['method' => $method, 'events' => $events];
    }

    /** Zeilen entfalten (RFC 5545 3.1). */
    public static function unfold(string $data): array
    {
        $data = str_replace(["\r\n", "\r"], "\n", $data);
        $data = preg_replace("/\n[ \t]/", '', $data) ?? $data;
        return array_values(array_filter(explode("\n", $data), static fn ($l) => trim($l) !== ''));
    }

    /** @return array{0: string, 1: array<string, string>, 2: string}|null */
    public static function parseLine(string $line): ?array
    {
        // Name;PARAM=wert;PARAM="wert:mit:doppelpunkt":Inhalt
        if (!preg_match('/^([A-Za-z0-9-]+)((?:;[A-Za-z0-9-]+=(?:"[^"]*"|[^";:,]*)(?:,(?:"[^"]*"|[^";:,]*))*)*):(.*)$/s', $line, $m)) {
            return null;
        }
        $params = [];
        if ($m[2] !== '' && preg_match_all('/;([A-Za-z0-9-]+)=((?:"[^"]*"|[^";:,]*)(?:,(?:"[^"]*"|[^";:,]*))*)/', $m[2], $pm, PREG_SET_ORDER)) {
            foreach ($pm as $x) {
                $params[strtoupper($x[1])] = trim($x[2], '"');
            }
        }
        return [strtoupper($m[1]), $params, $m[3]];
    }

    public static function unescape(string $v): string
    {
        return preg_replace_callback('/\\\\([\\\;,nN])/', static fn ($m) => in_array($m[1], ['n', 'N'], true) ? "\n" : $m[1], $v) ?? $v;
    }

    public static function escape(string $v): string
    {
        return str_replace(["\\", ';', ',', "\r\n", "\n", "\r"], ["\\\\", '\;', '\\,', '\\n', '\\n', ''], $v);
    }

    /** Adresse aus „mailto:a@b“ */
    private static function mailto(string $v): string
    {
        $v = trim($v);
        if (stripos($v, 'mailto:') === 0) {
            $v = substr($v, 7);
        }
        return strtolower(rawurldecode($v));
    }

    private static function event(array $props, string $defaultTz): ?array
    {
        $ev = [
            'uid' => '', 'recurrence_id' => '', 'summary' => '', 'location' => '', 'description' => '', 'url' => '',
            'start' => null, 'end' => null, 'all_day' => false, 'tzid' => '', 'rrule' => '', 'exdates' => [],
            'organizer' => null, 'attendees' => [], 'status' => 'CONFIRMED', 'sequence' => 0,
        ];
        $duration = null;
        foreach ($props as [$name, $params, $value]) {
            switch ($name) {
                case 'UID': $ev['uid'] = mb_substr(trim($value), 0, 255); break;
                case 'SUMMARY': $ev['summary'] = mb_substr(self::unescape($value), 0, 500); break;
                case 'LOCATION': $ev['location'] = mb_substr(self::unescape($value), 0, 500); break;
                case 'DESCRIPTION': $ev['description'] = mb_substr(self::unescape($value), 0, 20000); break;
                case 'URL': $ev['url'] = mb_substr(trim($value), 0, 1000); break;
                case 'STATUS': $ev['status'] = strtoupper(trim($value)); break;
                case 'SEQUENCE': $ev['sequence'] = (int) $value; break;
                case 'RRULE': $ev['rrule'] = mb_substr(strtoupper(trim($value)), 0, 500); break;
                case 'DTSTART':
                    [$ev['start'], $allDay, $tz] = self::time($value, $params, $defaultTz);
                    $ev['all_day'] = $allDay;
                    $ev['tzid'] = $tz;
                    break;
                case 'DTEND': [$ev['end']] = self::time($value, $params, $defaultTz); break;
                case 'DURATION': $duration = trim($value); break;
                case 'RECURRENCE-ID': [$rid] = self::time($value, $params, $defaultTz); $ev['recurrence_id'] = (string) $rid; break;
                case 'EXDATE':
                    foreach (explode(',', $value) as $x) {
                        [$t] = self::time($x, $params, $defaultTz);
                        if ($t !== null) {
                            $ev['exdates'][] = $t;
                        }
                    }
                    break;
                case 'ORGANIZER':
                    $ev['organizer'] = ['email' => self::mailto($value), 'name' => self::unescape($params['CN'] ?? '')];
                    break;
                case 'ATTENDEE':
                    $email = self::mailto($value);
                    if ($email !== '' && count($ev['attendees']) < 300) {
                        $ev['attendees'][] = [
                            'email' => $email,
                            'name' => self::unescape($params['CN'] ?? ''),
                            'partstat' => strtoupper($params['PARTSTAT'] ?? 'NEEDS-ACTION'),
                            'role' => strtoupper($params['ROLE'] ?? 'REQ-PARTICIPANT'),
                        ];
                    }
                    break;
            }
        }
        if ($ev['uid'] === '' || $ev['start'] === null) {
            return null;
        }
        if ($ev['end'] === null) {
            $start = new \DateTimeImmutable($ev['start'], new \DateTimeZone('UTC'));
            if ($duration !== null && ($iv = self::duration($duration)) !== null) {
                $ev['end'] = $start->add($iv)->format('Y-m-d H:i:s');
            } else {
                $ev['end'] = $ev['all_day'] ? $start->modify('+1 day')->format('Y-m-d H:i:s') : $ev['start'];
            }
        }
        if ($ev['end'] < $ev['start']) {
            $ev['end'] = $ev['start'];
        }
        return $ev;
    }

    /** @return array{0: ?string, 1: bool, 2: string} UTC-Zeit, ganztägig?, Zeitzone */
    public static function time(string $value, array $params, string $defaultTz): array
    {
        $value = trim($value);
        if (($params['VALUE'] ?? '') === 'DATE' || preg_match('/^\d{8}$/', $value)) {
            if (!preg_match('/^(\d{4})(\d{2})(\d{2})$/', $value, $m)) {
                return [null, true, ''];
            }
            return ["{$m[1]}-{$m[2]}-{$m[3]} 00:00:00", true, ''];
        }
        if (!preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(Z?)$/', $value, $m)) {
            return [null, false, ''];
        }
        $local = "{$m[1]}-{$m[2]}-{$m[3]} {$m[4]}:{$m[5]}:{$m[6]}";
        if ($m[7] === 'Z') {
            return [$local, false, 'UTC'];
        }
        $tz = self::zone($params['TZID'] ?? '') ?? self::zone($defaultTz) ?? new \DateTimeZone('UTC');
        $dt = new \DateTimeImmutable($local, $tz);
        return [$dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), false, $tz->getName()];
    }

    public static function zone(string $name): ?\DateTimeZone
    {
        $name = trim($name, " \"/");
        if ($name === '') {
            return null;
        }
        $name = self::WINDOWS_TZ[$name] ?? $name;
        // Manche Programme hängen Präfixe an („/mozilla.org/20050126_1/Europe/Berlin“)
        if (preg_match('#([A-Za-z]+/[A-Za-z_]+(?:/[A-Za-z_]+)?)$#', $name, $m)) {
            $name = $m[1];
        }
        try {
            return new \DateTimeZone($name);
        } catch (\Exception) {
            return null;
        }
    }

    public static function duration(string $v): ?\DateInterval
    {
        if (!preg_match('/^([+-])?P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/', strtoupper($v), $m)) {
            return null;
        }
        $days = (int) ($m[2] ?? 0) * 7 + (int) ($m[3] ?? 0);
        $spec = 'P' . $days . 'DT' . (int) ($m[4] ?? 0) . 'H' . (int) ($m[5] ?? 0) . 'M' . (int) ($m[6] ?? 0) . 'S';
        try {
            $iv = new \DateInterval($spec);
        } catch (\Exception) {
            return null;
        }
        if (($m[1] ?? '') === '-') {
            $iv->invert = 1;
        }
        return $iv;
    }

    // ---------------------------------------------------------------- Schreiben

    /**
     * Kalenderdatei für eine Einladung (REQUEST), Absage durch den Organisator (CANCEL) oder Antwort (REPLY).
     * $ev: uid, summary, location, description, start, end (UTC), all_day, sequence, organizer{email,name}, attendees[], status, rrule?
     * Bei REPLY enthält attendees genau einen Eintrag: die antwortende Person mit PARTSTAT.
     */
    public static function build(string $method, array $ev): string
    {
        $L = [];
        $L[] = 'BEGIN:VCALENDAR';
        $L[] = 'PRODID:-//MultiMailClient//DE';
        $L[] = 'VERSION:2.0';
        $L[] = 'CALSCALE:GREGORIAN';
        $L[] = 'METHOD:' . strtoupper($method);
        $L[] = 'BEGIN:VEVENT';
        $L[] = 'UID:' . $ev['uid'];
        $L[] = 'DTSTAMP:' . gmdate('Ymd\THis\Z');
        if (!empty($ev['all_day'])) {
            $L[] = 'DTSTART;VALUE=DATE:' . substr(str_replace('-', '', (string) $ev['start']), 0, 8);
            $L[] = 'DTEND;VALUE=DATE:' . substr(str_replace('-', '', (string) $ev['end']), 0, 8);
        } else {
            $L[] = 'DTSTART:' . self::utcStamp((string) $ev['start']);
            $L[] = 'DTEND:' . self::utcStamp((string) $ev['end']);
        }
        $dateOnly = static fn (string $v): string => substr(str_replace('-', '', $v), 0, 8);
        if (!empty($ev['recurrence_id'])) {
            $L[] = !empty($ev['all_day'])
                ? 'RECURRENCE-ID;VALUE=DATE:' . $dateOnly((string) $ev['recurrence_id'])
                : 'RECURRENCE-ID:' . self::utcStamp((string) $ev['recurrence_id']);
        }
        if (!empty($ev['rrule']) && $method !== 'REPLY') {
            $L[] = 'RRULE:' . preg_replace('/[^A-Z0-9=;,:+-]/', '', strtoupper((string) $ev['rrule']));
            // Ausgefallene Einzeltermine der Serie
            foreach (array_slice(array_values(array_filter((array) ($ev['exdates'] ?? []), 'is_string')), 0, 200) as $x) {
                $L[] = !empty($ev['all_day']) ? 'EXDATE;VALUE=DATE:' . $dateOnly($x) : 'EXDATE:' . self::utcStamp($x);
            }
        }
        $L[] = 'SEQUENCE:' . (int) ($ev['sequence'] ?? 0);
        $L[] = 'SUMMARY:' . self::escape((string) ($ev['summary'] ?? ''));
        if (($ev['location'] ?? '') !== '') {
            $L[] = 'LOCATION:' . self::escape((string) $ev['location']);
        }
        if (($ev['description'] ?? '') !== '' && $method !== 'REPLY') {
            $L[] = 'DESCRIPTION:' . self::escape((string) $ev['description']);
        }
        $status = strtoupper($method) === 'CANCEL' ? 'CANCELLED' : strtoupper((string) ($ev['status'] ?? 'CONFIRMED'));
        $L[] = 'STATUS:' . (in_array($status, ['CONFIRMED', 'TENTATIVE', 'CANCELLED'], true) ? $status : 'CONFIRMED');
        if (!empty($ev['organizer']['email'])) {
            $L[] = 'ORGANIZER' . self::cn($ev['organizer']['name'] ?? '') . ':mailto:' . $ev['organizer']['email'];
        }
        foreach ($ev['attendees'] ?? [] as $a) {
            $part = strtoupper((string) ($a['partstat'] ?? 'NEEDS-ACTION'));
            $part = in_array($part, ['NEEDS-ACTION', 'ACCEPTED', 'DECLINED', 'TENTATIVE', 'DELEGATED'], true) ? $part : 'NEEDS-ACTION';
            $L[] = 'ATTENDEE' . self::cn($a['name'] ?? '') . ';ROLE=' . (($a['role'] ?? '') === 'OPT-PARTICIPANT' ? 'OPT-PARTICIPANT' : 'REQ-PARTICIPANT')
                . ';PARTSTAT=' . $part . ($method === 'REQUEST' ? ';RSVP=TRUE' : '') . ':mailto:' . $a['email'];
        }
        $L[] = 'TRANSP:OPAQUE';
        $L[] = 'END:VEVENT';
        $L[] = 'END:VCALENDAR';
        return implode("\r\n", array_map([self::class, 'fold'], $L)) . "\r\n";
    }

    private static function cn(string $name): string
    {
        $name = trim(str_replace(['"', "\r", "\n"], ["'", '', ''], $name));
        return $name !== '' ? ';CN="' . $name . '"' : '';
    }

    private static function utcStamp(string $utc): string
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->format('Ymd\THis\Z');
    }

    /** Zeilen auf 75 Oktette falten (UTF-8-sicher). */
    public static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $out = '';
        $cur = '';
        $limit = 75;
        foreach (mb_str_split($line) as $ch) {
            if (strlen($cur) + strlen($ch) > $limit) {
                $out .= $cur . "\r\n ";
                $cur = '';
                $limit = 74;
            }
            $cur .= $ch;
        }
        return $out . $cur;
    }
}
