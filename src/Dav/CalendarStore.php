<?php
declare(strict_types=1);

namespace App\Dav;

use App\Calendar\Calendar;
use App\Calendar\Ics;
use App\Calendar\Reminders;
use App\Core\Audit;
use App\Core\Database;
use App\Core\Log;
use App\Mail\Accounts;

/**
 * Kalender für CalDAV: ein Kalender je Postfach. Ein Objekt (.ics) fasst alle Zeilen einer UID zusammen
 * (Serie und geänderte Einzeltermine). Eigene Termine sind änderbar, Einladungen nur beantwortbar.
 *
 * Was ein Telefon schickt, wird zusätzlich im Original abgelegt (cal_objects) und unverändert zurückgegeben,
 * solange sich der Termin nicht anderswo geändert hat – so gehen Zusatzangaben des Telefons nicht verloren.
 */
final class CalendarStore
{
    /** Bei Änderungen an der erzeugten Ausgabe erhöhen, damit Geräte neu laden. */
    private const GEN = 'g1';
    public const MAX_BYTES = 1048576;
    private const FIELDS = ['recurrence_id', 'summary', 'location', 'description', 'url', 'start_at', 'end_at', 'all_day', 'tzid', 'rrule', 'exdates',
        'organizer_email', 'organizer_name', 'attendees', 'status', 'my_partstat', 'sequence', 'reminder_min', 'source', 'hidden'];

    /** @var array<int, array<string, array>> */
    private static array $cache = [];

    /** @return list<array> eingeschaltete Postfächer */
    public static function accounts(): array
    {
        return Accounts::all(true);
    }

    public static function account(int $id): ?array
    {
        $a = Accounts::find($id);
        return ($a !== null && (int) $a['enabled'] === 1) ? $a : null;
    }

    public static function forget(): void
    {
        self::$cache = [];
    }

    /**
     * Alle Objekte eines Kalenders, nach URI.
     * @return array<string, array{uri: string, uid: string, etag: string, own: bool, raw: bool, rows: list<array>, updated: string, fingerprint: string}>
     */
    public static function objects(int $accountId): array
    {
        if (isset(self::$cache[$accountId])) {
            return self::$cache[$accountId];
        }
        $db = Database::get();
        $groups = [];
        foreach ($db->all('SELECT * FROM #__events WHERE account_id = :a AND sub_id IS NULL ORDER BY uid, recurrence_id', ['a' => $accountId]) as $r) {
            $groups[$r['uid']][] = $r;
        }
        $maps = [];
        foreach ($db->all('SELECT uri, uid, fingerprint, etag FROM #__cal_objects WHERE account_id = :a', ['a' => $accountId]) as $m) {
            $maps[$m['uid']] = $m;
        }
        $default = Reminders::defaultMinutes();
        $out = [];
        foreach ($groups as $uid => $rows) {
            $uid = (string) $uid;
            $own = false;
            foreach ($rows as $r) {
                $own = $own || $r['source'] === 'own';
            }
            if (!$own) {
                $lead = $rows[0];
                if ((int) $lead['hidden'] === 1 || strtoupper((string) $lead['my_partstat']) === 'DECLINED') {
                    continue;
                }
            }
            $fp = self::fingerprint($rows);
            $map = $maps[$uid] ?? null;
            $raw = $map !== null && $map['etag'] !== '' && $map['fingerprint'] === $fp;
            $uri = $map['uri'] ?? self::defaultUri($uid);
            if (isset($out[$uri])) {
                $uri = sha1($uid) . '.ics';
            }
            $updated = max(array_column($rows, 'updated_at'));
            $out[$uri] = [
                'uri' => $uri,
                'uid' => $uid,
                'etag' => $raw ? (string) $map['etag'] : md5(self::GEN . '|' . $fp . '|' . $default),
                'own' => $own,
                'raw' => $raw,
                'rows' => $rows,
                'updated' => (string) $updated,
                'fingerprint' => $fp,
            ];
        }
        return self::$cache[$accountId] = $out;
    }

    public static function find(int $accountId, string $uri): ?array
    {
        return self::objects($accountId)[$uri] ?? null;
    }

    public static function byUid(int $accountId, string $uid): ?array
    {
        foreach (self::objects($accountId) as $o) {
            if ($o['uid'] === $uid) {
                return $o;
            }
        }
        return null;
    }

    /** Ändert sich, sobald sich irgendein Objekt des Kalenders ändert. */
    public static function ctag(int $accountId): string
    {
        $parts = [];
        foreach (self::objects($accountId) as $o) {
            $parts[] = $o['uri'] . ':' . $o['etag'];
        }
        sort($parts);
        return md5(implode('|', $parts));
    }

    public static function defaultUri(string $uid): string
    {
        return (preg_match('/^[A-Za-z0-9@._-]{1,200}$/', $uid) ? $uid : sha1($uid)) . '.ics';
    }

    /** @param list<array> $rows */
    public static function fingerprint(array $rows): string
    {
        usort($rows, static fn ($a, $b) => strcmp((string) $a['recurrence_id'], (string) $b['recurrence_id']));
        $norm = [];
        foreach ($rows as $r) {
            $x = [];
            foreach (self::FIELDS as $f) {
                $v = $r[$f] ?? null;
                $x[] = $v === null ? null : (string) $v;
            }
            $norm[] = $x;
        }
        return md5((string) json_encode($norm, JSON_UNESCAPED_UNICODE));
    }

    /** Inhalt eines Objekts: das Original vom Telefon oder aus den gespeicherten Feldern erzeugt. */
    public static function data(int $accountId, array $obj): string
    {
        if ($obj['raw']) {
            $data = Database::get()->value('SELECT data FROM #__cal_objects WHERE account_id = :a AND uri = :u', ['a' => $accountId, 'u' => $obj['uri']]);
            if (is_string($data) && $data !== '') {
                return $data;
            }
        }
        $account = Accounts::find($accountId) ?? ['email' => ''];
        return self::generate($obj['rows'], $account);
    }

    /** Liegt das Objekt (ganz oder teilweise) im Zeitraum? Serien gelten immer als betroffen. */
    public static function overlaps(array $obj, ?string $startUtc, ?string $endUtc): bool
    {
        foreach ($obj['rows'] as $r) {
            if ($r['rrule'] !== '') {
                return true;
            }
            if (($endUtc === null || $r['start_at'] < $endUtc) && ($startUtc === null || $r['end_at'] > $startUtc || $r['end_at'] === $r['start_at'] && $r['start_at'] >= $startUtc)) {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------------ Schreiben

    /**
     * Objekt vom Gerät ablegen.
     * @return array{status: int, etag: ?string}
     */
    public static function put(array $account, string $uri, string $data, ?array $existing): array
    {
        $accountId = (int) $account['id'];
        if (strlen($data) > self::MAX_BYTES) {
            throw new DavException(413, 'Der Termin ist zu groß.');
        }
        if (!str_contains(strtoupper($data), 'BEGIN:VCALENDAR')) {
            throw new DavException(415, 'Kein iCalendar.', Xml::C . 'supported-calendar-data');
        }
        $tz = Calendar::timezone();
        $parsed = Ics::parse($data, $tz)['events'];
        if (!$parsed) {
            throw new DavException(400, 'Kein gültiger Termin (VEVENT mit UID und DTSTART).', Xml::C . 'valid-calendar-data');
        }
        $uids = array_values(array_unique(array_column($parsed, 'uid')));
        if (count($uids) !== 1) {
            throw new DavException(400, 'Ein Objekt darf nur Termine mit derselben UID enthalten.', Xml::C . 'valid-calendar-object-resource');
        }
        $uid = (string) $uids[0];
        if ($existing !== null && $existing['uid'] !== $uid) {
            throw new DavException(400, 'Die UID eines Termins lässt sich nicht ändern.', Xml::C . 'no-uid-conflict');
        }
        if ($existing === null) {
            $other = self::byUid($accountId, $uid);
            if ($other !== null) {
                throw new DavException(403, 'Diesen Termin gibt es schon unter einer anderen Adresse.', Xml::C . 'no-uid-conflict', Xml::href($other['uri']));
            }
            // Ausgeblendete Einladung mit derselben UID: wie eine bestehende behandeln
            $hidden = Database::get()->one("SELECT id FROM #__events WHERE account_id = :a AND uid = :u AND source <> 'own' LIMIT 1", ['a' => $accountId, 'u' => $uid]);
            if ($hidden !== null) {
                throw new DavException(403, 'Diese Einladung wurde ausgeblendet oder abgesagt.', Xml::C . 'no-uid-conflict');
            }
        }
        $alarms = self::alarms($data, $tz);
        if ($existing !== null && !$existing['own']) {
            self::answerInvite($account, $existing, $parsed, $alarms);
            self::forget();
            return ['status' => 204, 'etag' => null];
        }

        $db = Database::get();
        $now = $db->now();
        $db->transaction(function () use ($db, $parsed, $accountId, $uid, $alarms, $now, $uri, $data) {
            $keep = [];
            foreach ($parsed as $ev) {
                $rid = (string) $ev['recurrence_id'];
                $keep[] = $rid;
                $row = Calendar::rowFromIcs($ev);
                $row['reminder_min'] = self::reminderFromAlarm($alarms, $rid, (bool) $ev['all_day']);
                $row['updated_at'] = $now;
                $cur = $db->one('SELECT id FROM #__events WHERE account_id = :a AND uid = :u AND recurrence_id = :r', ['a' => $accountId, 'u' => $uid, 'r' => $rid]);
                if ($cur !== null) {
                    $db->update('events', $row, 'id = :id', ['id' => (int) $cur['id']]);
                } else {
                    $db->insert('events', $row + ['account_id' => $accountId, 'source' => 'own', 'my_partstat' => 'ACCEPTED', 'hidden' => 0, 'created_at' => $now]);
                }
            }
            foreach ($db->all('SELECT id, recurrence_id FROM #__events WHERE account_id = :a AND uid = :u', ['a' => $accountId, 'u' => $uid]) as $r) {
                if (!in_array((string) $r['recurrence_id'], $keep, true)) {
                    $db->delete('events', 'id = :id', ['id' => (int) $r['id']]);
                }
            }
            $rows = $db->all('SELECT * FROM #__events WHERE account_id = :a AND uid = :u', ['a' => $accountId, 'u' => $uid]);
            $map = [
                'uid' => mb_substr($uid, 0, 255),
                'data' => $data,
                'fingerprint' => self::fingerprint($rows),
                'etag' => md5($data),
                'updated_at' => $now,
            ];
            if ($db->one('SELECT id FROM #__cal_objects WHERE account_id = :a AND uri = :u', ['a' => $accountId, 'u' => $uri]) !== null) {
                $db->update('cal_objects', $map, 'account_id = :a AND uri = :u', ['a' => $accountId, 'u' => $uri]);
            } else {
                $db->delete('cal_objects', 'account_id = :a AND uid = :id', ['a' => $accountId, 'id' => $uid]);
                $db->insert('cal_objects', $map + ['account_id' => $accountId, 'uri' => $uri]);
            }
        });
        self::forget();
        Audit::log($existing === null ? 'dav.event_created' : 'dav.event_updated', ['account' => $accountId, 'uid' => $uid, 'summary' => $parsed[0]['summary']]);
        return ['status' => $existing === null ? 201 : 204, 'etag' => md5($data)];
    }

    /** Einladung: nur die eigene Antwort und die Erinnerung übernehmen. */
    private static function answerInvite(array $account, array $obj, array $parsed, array $alarms): void
    {
        $db = Database::get();
        $own = Calendar::ownAddresses($account);
        $byRid = [];
        foreach ($parsed as $ev) {
            $byRid[(string) $ev['recurrence_id']] = $ev;
        }
        foreach ($obj['rows'] as $r) {
            $ev = $byRid[(string) $r['recurrence_id']] ?? null;
            if ($ev === null) {
                continue;
            }
            $rem = self::reminderFromAlarm($alarms, (string) $r['recurrence_id'], (bool) (int) $r['all_day']);
            if ($rem !== ($r['reminder_min'] === null ? null : (int) $r['reminder_min'])) {
                $db->update('events', ['reminder_min' => $rem], 'id = :id', ['id' => (int) $r['id']]);
            }
            $answer = '';
            foreach ($ev['attendees'] as $a) {
                if (isset($own[strtolower((string) $a['email'])])) {
                    $answer = strtoupper((string) $a['partstat']);
                    break;
                }
            }
            if (!in_array($answer, Calendar::PARTSTATS, true) || $answer === strtoupper((string) $r['my_partstat'])) {
                continue;
            }
            try {
                Calendar::rsvp((int) $r['id'], $answer);
            } catch (\Throwable $e) {
                // Antwort ließ sich nicht verschicken (z. B. SMTP) – trotzdem merken, damit das Telefon nicht endlos neu sendet
                Log::warning('CalDAV: Antwort auf Einladung nicht verschickt: ' . $e->getMessage());
                $db->update('events', ['my_partstat' => $answer, 'updated_at' => $db->now()], 'id = :id', ['id' => (int) $r['id']]);
                Audit::log('dav.rsvp_failed', ['id' => (int) $r['id'], 'partstat' => $answer, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }
    }

    /** Löschen: eigene Termine verschwinden, Einladungen werden ausgeblendet. */
    public static function delete(int $accountId, array $obj): void
    {
        $db = Database::get();
        if ($obj['own']) {
            $db->delete('events', 'account_id = :a AND uid = :u', ['a' => $accountId, 'u' => $obj['uid']]);
            Audit::log('dav.event_deleted', ['account' => $accountId, 'uid' => $obj['uid'], 'summary' => $obj['rows'][0]['summary'] ?? '']);
        } else {
            $db->update('events', ['hidden' => 1, 'updated_at' => $db->now()], 'account_id = :a AND uid = :u', ['a' => $accountId, 'u' => $obj['uid']]);
        }
        $db->delete('cal_objects', 'account_id = :a AND uid = :u', ['a' => $accountId, 'u' => $obj['uid']]);
        self::forget();
    }

    /** In einen anderen Kalender (Postfach) verschieben oder umbenennen. */
    public static function move(int $fromAccount, array $obj, int $toAccount, string $toUri): void
    {
        if (!$obj['own']) {
            throw new DavException(403, 'Einladungen bleiben im Postfach, in dem sie angekommen sind.');
        }
        $db = Database::get();
        $db->transaction(function () use ($db, $fromAccount, $obj, $toAccount, $toUri) {
            if ($toAccount !== $fromAccount) {
                if ($db->one('SELECT id FROM #__events WHERE account_id = :a AND uid = :u LIMIT 1', ['a' => $toAccount, 'u' => $obj['uid']]) !== null) {
                    throw new DavException(403, 'Im Zielkalender gibt es diesen Termin schon.', Xml::C . 'no-uid-conflict');
                }
                $db->update('events', ['account_id' => $toAccount, 'updated_at' => $db->now()], 'account_id = :a AND uid = :u', ['a' => $fromAccount, 'u' => $obj['uid']]);
            }
            $map = $db->one('SELECT id, data, etag FROM #__cal_objects WHERE account_id = :a AND uid = :u', ['a' => $fromAccount, 'u' => $obj['uid']]);
            $db->delete('cal_objects', 'account_id = :a AND uid = :u', ['a' => $fromAccount, 'u' => $obj['uid']]);
            $db->delete('cal_objects', 'account_id = :a AND uri = :u', ['a' => $toAccount, 'u' => $toUri]);
            $rows = $db->all('SELECT * FROM #__events WHERE account_id = :a AND uid = :u', ['a' => $toAccount, 'u' => $obj['uid']]);
            $db->insert('cal_objects', [
                'account_id' => $toAccount,
                'uri' => $toUri,
                'uid' => mb_substr($obj['uid'], 0, 255),
                'data' => $map['data'] ?? null,
                'fingerprint' => self::fingerprint($rows),
                'etag' => $map !== null && $map['data'] !== null ? (string) $map['etag'] : '',
                'updated_at' => $db->now(),
            ]);
        });
        self::forget();
        Audit::log('dav.event_moved', ['from' => $fromAccount, 'to' => $toAccount, 'uid' => $obj['uid']]);
    }

    // ------------------------------------------------------------------ Erinnerungen

    /**
     * Erste Erinnerung je Termin (Schlüssel: RECURRENCE-ID in UTC, '' für die Serie).
     * Wert: Minuten relativ zum Beginn (negativ = vorher), null = vorhanden, aber nicht relativ; fehlt = keine.
     * @return array<string, ?int>
     */
    public static function alarms(string $data, string $tz): array
    {
        $out = [];
        $stack = [];
        $rid = '';
        $first = false;
        $trigger = null;
        $action = '';
        $absolute = false;
        $found = null;
        foreach (Ics::unfold($data) as $line) {
            $p = Ics::parseLine($line);
            if ($p === null) {
                continue;
            }
            [$name, $params, $value] = $p;
            $v = strtoupper(trim($value));
            if ($name === 'BEGIN') {
                $stack[] = $v;
                if ($v === 'VEVENT') {
                    $rid = '';
                    $first = false;
                    $found = null;
                } elseif ($v === 'VALARM') {
                    $trigger = null;
                    $action = '';
                    $absolute = false;
                }
                continue;
            }
            if ($name === 'END') {
                $what = array_pop($stack);
                if ($what === 'VALARM' && !$first && $action !== 'NONE') {
                    $first = true;
                    $found = $absolute ? null : $trigger;
                } elseif ($what === 'VEVENT') {
                    if ($first) {
                        $out[$rid] = $found;
                    }
                }
                continue;
            }
            $top = end($stack);
            if ($top === 'VEVENT' && $name === 'RECURRENCE-ID') {
                [$t] = Ics::time($value, $params, $tz);
                $rid = (string) $t;
            } elseif ($top === 'VALARM' && $name === 'ACTION') {
                $action = $v;
            } elseif ($top === 'VALARM' && $name === 'TRIGGER' && $trigger === null) {
                if (strtoupper($params['VALUE'] ?? '') === 'DATE-TIME') {
                    $absolute = true;
                    continue;
                }
                $iv = Ics::duration(trim($value));
                if ($iv !== null) {
                    $min = $iv->d * 1440 + $iv->h * 60 + $iv->i + intdiv($iv->s, 60);
                    $trigger = $iv->invert ? -$min : $min;
                } else {
                    $absolute = true;
                }
            }
        }
        return $out;
    }

    /**
     * Erinnerung des Telefons → reminder_min: -1 = keine, null = Standard (feste Uhrzeit, die wir nicht abbilden),
     * sonst Minuten vorher (ganztägig: volle Tage, Erinnerung dann morgens).
     * @param array<string, ?int> $alarms aus alarms()
     */
    public static function reminderFromAlarm(array $alarms, string $rid, bool $allDay): ?int
    {
        if (!array_key_exists($rid, $alarms)) {
            return -1;
        }
        $a = $alarms[$rid];
        if ($a === null) {
            return null;
        }
        if ($allDay) {
            return $a >= 0 ? 0 : min((int) (ceil(-$a / 1440) * 1440), 28 * 1440);
        }
        return $a >= 0 ? 0 : min(-$a, 28 * 1440);
    }

    // ------------------------------------------------------------------ Erzeugen

    /** iCalendar aus den gespeicherten Zeilen (Serie zuerst), mit lokaler Zeitzone und Erinnerung. */
    public static function generate(array $rows, array $account): string
    {
        usort($rows, static fn ($a, $b) => strcmp((string) $a['recurrence_id'], (string) $b['recurrence_id']));
        $own = Calendar::ownAddresses($account);
        $default = Reminders::defaultMinutes();
        $zones = [];
        $events = [];
        foreach ($rows as $r) {
            $tz = null;
            if (!(int) $r['all_day'] && $r['tzid'] !== '' && strtoupper($r['tzid']) !== 'UTC' && ($z = Ics::zone((string) $r['tzid'])) !== null && $z->getName() !== 'UTC') {
                $tz = $z;
                $zones[$z->getName()] = $z;
            }
            $events[] = self::vevent($r, $tz, $own, $default);
        }
        $L = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//MultiMailClient//CalDAV//DE', 'CALSCALE:GREGORIAN'];
        foreach ($zones as $z) {
            array_push($L, ...self::vtimezone($z));
        }
        foreach ($events as $e) {
            array_push($L, ...$e);
        }
        $L[] = 'END:VCALENDAR';
        return implode("\r\n", array_map([Ics::class, 'fold'], $L)) . "\r\n";
    }

    /** @return list<string> */
    private static function vevent(array $r, ?\DateTimeZone $tz, array $own, int $default): array
    {
        $allDay = (bool) (int) $r['all_day'];
        $L = ['BEGIN:VEVENT', 'UID:' . $r['uid']];
        $L[] = 'DTSTAMP:' . self::utc((string) $r['updated_at']);
        if (!empty($r['created_at'])) {
            $L[] = 'CREATED:' . self::utc((string) $r['created_at']);
        }
        $L[] = 'LAST-MODIFIED:' . self::utc((string) $r['updated_at']);
        $L[] = 'DTSTART' . self::time((string) $r['start_at'], $allDay, $tz);
        $L[] = 'DTEND' . self::time((string) $r['end_at'], $allDay, $tz);
        if ($r['recurrence_id'] !== '') {
            $L[] = 'RECURRENCE-ID' . self::time((string) $r['recurrence_id'], $allDay, $tz);
        }
        if ($r['rrule'] !== '') {
            $L[] = 'RRULE:' . self::rrule((string) $r['rrule'], $allDay, $tz);
            foreach (array_slice(json_decode((string) ($r['exdates'] ?? ''), true) ?: [], 0, 500) as $x) {
                if (is_string($x) && $x !== '') {
                    $L[] = 'EXDATE' . self::time($x, $allDay, $tz);
                }
            }
        }
        $L[] = 'SEQUENCE:' . (int) $r['sequence'];
        $L[] = 'SUMMARY:' . Ics::escape((string) $r['summary']);
        if ((string) $r['location'] !== '') {
            $L[] = 'LOCATION:' . Ics::escape((string) $r['location']);
        }
        if (trim((string) $r['description']) !== '') {
            $L[] = 'DESCRIPTION:' . Ics::escape((string) $r['description']);
        }
        if ((string) $r['url'] !== '' && preg_match('#^https?://#i', (string) $r['url'])) {
            $L[] = 'URL:' . str_replace(["\r", "\n"], '', (string) $r['url']);
        }
        $status = strtoupper((string) $r['status']);
        $L[] = 'STATUS:' . (in_array($status, ['CONFIRMED', 'TENTATIVE', 'CANCELLED'], true) ? $status : 'CONFIRMED');
        $L[] = 'TRANSP:' . ($allDay ? 'TRANSPARENT' : 'OPAQUE');
        $attendees = json_decode((string) $r['attendees'], true) ?: [];
        if ($attendees) {
            if ((string) $r['organizer_email'] !== '') {
                $L[] = 'ORGANIZER' . self::cn((string) $r['organizer_name']) . ':mailto:' . $r['organizer_email'];
            }
            foreach ($attendees as $a) {
                $email = strtolower((string) ($a['email'] ?? ''));
                if ($email === '') {
                    continue;
                }
                $part = strtoupper((string) ($a['partstat'] ?? 'NEEDS-ACTION'));
                if (isset($own[$email]) && (string) $r['my_partstat'] !== '' && $r['source'] !== 'own') {
                    $part = strtoupper((string) $r['my_partstat']);
                }
                $part = in_array($part, ['NEEDS-ACTION', 'ACCEPTED', 'DECLINED', 'TENTATIVE', 'DELEGATED'], true) ? $part : 'NEEDS-ACTION';
                $role = ($a['role'] ?? '') === 'OPT-PARTICIPANT' ? 'OPT-PARTICIPANT' : 'REQ-PARTICIPANT';
                $L[] = 'ATTENDEE' . self::cn((string) ($a['name'] ?? '')) . ';CUTYPE=INDIVIDUAL;ROLE=' . $role . ';PARTSTAT=' . $part . ':mailto:' . $email;
            }
        }
        $m = $r['reminder_min'] === null ? ($allDay ? null : $default) : (int) $r['reminder_min'];
        if ($m !== null && $m >= 0) {
            if ($allDay) {
                $offset = 8 * 60 - intdiv($m + 1439, 1440) * 1440;
            } else {
                $offset = -$m;
            }
            $L[] = 'BEGIN:VALARM';
            $L[] = 'ACTION:DISPLAY';
            $L[] = 'DESCRIPTION:' . Ics::escape((string) $r['summary']);
            $L[] = 'TRIGGER:' . ($offset < 0 ? '-' : '') . 'PT' . abs($offset) . 'M';
            $L[] = 'END:VALARM';
        }
        $L[] = 'END:VEVENT';
        return $L;
    }

    private static function cn(string $name): string
    {
        $name = trim(str_replace(['"', "\r", "\n"], ["'", '', ''], $name));
        return $name !== '' ? ';CN="' . $name . '"' : '';
    }

    private static function utc(string $utc): string
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->format('Ymd\THis\Z');
    }

    /** „;VALUE=DATE:20261214“, „;TZID=Europe/Berlin:20261214T090000“ oder „:20261214T080000Z“ */
    private static function time(string $utc, bool $allDay, ?\DateTimeZone $tz): string
    {
        $dt = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
        if ($allDay) {
            return ';VALUE=DATE:' . $dt->format('Ymd');
        }
        if ($tz === null) {
            return ':' . $dt->format('Ymd\THis\Z');
        }
        return ';TZID=' . $tz->getName() . ':' . $dt->setTimezone($tz)->format('Ymd\THis');
    }

    /** UNTIL passend zu DTSTART schreiben (RFC 5545: bei Zeitzone als UTC, bei ganztägig als Datum). */
    private static function rrule(string $rule, bool $allDay, ?\DateTimeZone $tz): string
    {
        $rule = preg_replace('/[^A-Z0-9=;,:+-]/', '', strtoupper($rule)) ?? '';
        return preg_replace_callback('/UNTIL=(\d{8})(T(\d{6})(Z?))?/', static function ($m) use ($allDay, $tz) {
            if ($allDay) {
                return 'UNTIL=' . $m[1];
            }
            $zone = $tz ?? new \DateTimeZone('UTC');
            if (($m[2] ?? '') === '') {
                $local = new \DateTimeImmutable($m[1] . 'T235959', $zone);
            } elseif (($m[4] ?? '') === 'Z') {
                return $m[0];
            } else {
                $local = new \DateTimeImmutable($m[1] . 'T' . $m[3], $zone);
            }
            return 'UNTIL=' . $local->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
        }, $rule) ?? $rule;
    }

    /**
     * VTIMEZONE mit Regeln aus den Übergängen des laufenden Jahres (z. B. „letzter Sonntag im März“).
     * Telefone kennen Olson-Namen ohnehin; die Angabe ist für Programme, die sie brauchen.
     * @return list<string>
     */
    public static function vtimezone(\DateTimeZone $tz): array
    {
        $year = (int) gmdate('Y');
        $from = (new \DateTimeImmutable($year . '-01-01 00:00:00', new \DateTimeZone('UTC')))->getTimestamp();
        $to = (new \DateTimeImmutable($year . '-12-31 23:59:59', new \DateTimeZone('UTC')))->getTimestamp();
        $tr = $tz->getTransitions($from, $to) ?: [];
        $L = ['BEGIN:VTIMEZONE', 'TZID:' . $tz->getName()];
        $off = static function (int $s): string {
            $sign = $s < 0 ? '-' : '+';
            $s = abs($s);
            return $sign . sprintf('%02d%02d', intdiv($s, 3600), intdiv($s % 3600, 60));
        };
        if (count($tr) < 3) {
            $o = (int) ($tr[0]['offset'] ?? $tz->getOffset(new \DateTimeImmutable('now')));
            array_push($L, 'BEGIN:STANDARD', 'DTSTART:19700101T000000', 'TZOFFSETFROM:' . $off($o), 'TZOFFSETTO:' . $off($o), 'TZNAME:' . ($tr[0]['abbr'] ?? 'STD'), 'END:STANDARD');
        } else {
            $days = ['SU', 'MO', 'TU', 'WE', 'TH', 'FR', 'SA'];
            for ($i = 1; $i < count($tr); $i++) {
                $prev = (int) $tr[$i - 1]['offset'];
                $local = (new \DateTimeImmutable('@' . ($tr[$i]['ts'] + $prev)));
                $month = (int) $local->format('n');
                $day = (int) $local->format('j');
                $wd = (int) $local->format('w');
                $nth = $day + 7 > (int) $local->format('t') ? -1 : intdiv($day - 1, 7) + 1;
                // Erstes Auftreten der Regel im Jahr 1970 als Beginn
                $first = new \DateTimeImmutable(sprintf('1970-%02d-01', $month), new \DateTimeZone('UTC'));
                $cands = [];
                for ($d = 0; $d < (int) $first->format('t'); $d++) {
                    $x = $first->modify('+' . $d . ' days');
                    if ((int) $x->format('w') === $wd) {
                        $cands[] = $x;
                    }
                }
                $start = $nth === -1 ? end($cands) : ($cands[$nth - 1] ?? end($cands));
                $kind = $tr[$i]['isdst'] ? 'DAYLIGHT' : 'STANDARD';
                array_push(
                    $L,
                    'BEGIN:' . $kind,
                    'DTSTART:' . $start->format('Ymd') . 'T' . $local->format('His'),
                    'RRULE:FREQ=YEARLY;BYMONTH=' . $month . ';BYDAY=' . ($nth === -1 ? '-1' : (string) $nth) . $days[$wd],
                    'TZOFFSETFROM:' . $off($prev),
                    'TZOFFSETTO:' . $off((int) $tr[$i]['offset']),
                    'TZNAME:' . $tr[$i]['abbr'],
                    'END:' . $kind,
                );
            }
        }
        $L[] = 'END:VTIMEZONE';
        return $L;
    }
}
