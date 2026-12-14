<?php
declare(strict_types=1);

namespace App\Calendar;

use App\Core\Audit;
use App\Core\Database;
use App\Core\Log;
use App\Core\Settings;
use App\Mail\Accounts;
use App\Mail\Folders;
use App\Mail\MailService;
use App\Mail\MessageBuilder;
use App\Mail\Mime\AddressParser;
use App\Mail\Mime\ParsedMessage;

/**
 * Kalender: Termine aus Einladungen aller Postfächer, Antworten (Zusagen/Absagen/Vielleicht)
 * und eigene Termine mit Einladungen an Teilnehmende.
 */
final class Calendar
{
    public const PARTSTATS = ['ACCEPTED', 'DECLINED', 'TENTATIVE'];
    public const REPEAT = [
        '' => '',
        'daily' => 'FREQ=DAILY',
        'weekdays' => 'FREQ=WEEKLY;BYDAY=MO,TU,WE,TH,FR',
        'weekly' => 'FREQ=WEEKLY',
        'biweekly' => 'FREQ=WEEKLY;INTERVAL=2',
        'monthly' => 'FREQ=MONTHLY',
        'yearly' => 'FREQ=YEARLY',
    ];
    private const MAX_ATTENDEES = 100;

    // ------------------------------------------------------------------ Einlesen

    /** Kalenderteil einer Nachricht finden: text/calendar, sonst eine .ics-Datei. */
    public static function extract(ParsedMessage $p): ?array
    {
        $best = null;
        foreach ($p->root->leaves() as $leaf) {
            $ct = strtolower($leaf->contentType);
            $name = strtolower((string) $leaf->filename());
            if ($ct === 'text/calendar') {
                $best = $leaf;
                break;
            }
            if ($best === null && ($ct === 'application/ics' || str_ends_with($name, '.ics'))) {
                $best = $leaf;
            }
        }
        if ($best === null) {
            return null;
        }
        $data = $best->text();
        if (strlen($data) > 2_000_000 || stripos($data, 'BEGIN:VCALENDAR') === false) {
            return null;
        }
        $cal = Ics::parse($data, self::timezone());
        if ($cal['method'] === '' && !empty($best->ctParams['method'])) {
            $cal['method'] = strtoupper((string) $best->ctParams['method']);
        }
        return $cal['events'] ? $cal : null;
    }

    /** Neu eingegangene Einladungen verarbeiten (aus dem Tick). */
    public static function scan(float $deadline, int $limit = 25): int
    {
        $db = Database::get();
        // Einladungen im Spam oder Papierkorb nicht übernehmen
        $db->query("UPDATE #__messages SET calendar_done = 1 WHERE has_calendar = 1 AND calendar_done = 0 AND folder_id IN (SELECT id FROM #__folders WHERE role IN ('junk', 'trash'))");
        $ids = array_map('intval', array_column($db->all(
            'SELECT id FROM #__messages WHERE has_calendar = 1 AND calendar_done = 0 ORDER BY id DESC LIMIT ' . max(1, $limit)
        ), 'id'));
        $svc = new MailService();
        $done = 0;
        foreach ($ids as $id) {
            if (microtime(true) > $deadline) {
                break;
            }
            try {
                $msg = $svc->find($id);
                if ($msg !== null) {
                    self::processMessage($msg, $svc->parsed($msg));
                }
                $done++;
            } catch (\Throwable $e) {
                Log::warning('Kalender: Nachricht ' . $id . ' nicht lesbar: ' . $e->getMessage());
            }
            $db->update('messages', ['calendar_done' => 1], 'id = :id', ['id' => $id]);
        }
        return $done;
    }

    /**
     * Einladung, Absage oder Antwort aus einer Nachricht übernehmen.
     * @return array{method: string, events: list<array>}|null für die Karte im Lesebereich
     */
    public static function processMessage(array $msg, ParsedMessage $p): ?array
    {
        $cal = self::extract($p);
        if ($cal === null) {
            return null;
        }
        $db = Database::get();
        $accountId = (int) $msg['account_id'];
        $account = Accounts::find($accountId);
        if ($account === null) {
            return null;
        }
        $own = self::ownAddresses($account);
        $from = strtolower((string) ($msg['from_email'] ?? ''));
        $method = $cal['method'] ?: 'PUBLISH';
        $role = $msg['folder_role'] ?? null;
        $ids = [];
        foreach (array_slice($cal['events'], 0, 50) as $ev) {
            if ($method === 'REPLY') {
                self::applyReply($ev, $from);
                $row = $db->one("SELECT id FROM #__events WHERE uid = :u AND recurrence_id = :r AND source = 'own' LIMIT 1", ['u' => $ev['uid'], 'r' => $ev['recurrence_id']]);
                if ($row) {
                    $ids[] = (int) $row['id'];
                }
                continue;
            }
            if ($method === 'CANCEL') {
                self::applyCancel($accountId, $ev, $from);
            } elseif ($role !== 'sent' && $role !== 'drafts' && !isset($own[$from])) {
                // Eigene, verschickte Einladungen (Ordner „Gesendet“) nicht als fremde Termine übernehmen
                self::upsert($accountId, $ev, (int) $msg['id'], $own);
            }
            $row = $db->one('SELECT id FROM #__events WHERE account_id = :a AND uid = :u AND recurrence_id = :r', ['a' => $accountId, 'u' => $ev['uid'], 'r' => $ev['recurrence_id']])
                ?? $db->one("SELECT id FROM #__events WHERE uid = :u AND recurrence_id = :r AND source = 'own' LIMIT 1", ['u' => $ev['uid'], 'r' => $ev['recurrence_id']]);
            if ($row) {
                $ids[] = (int) $row['id'];
            }
        }
        $events = [];
        foreach (array_unique($ids) as $id) {
            $r = self::find($id);
            if ($r !== null) {
                $events[] = self::toPublic($r, true);
            }
        }
        return ['method' => $method, 'events' => $events];
    }

    private static function upsert(int $accountId, array $ev, int $messageId, array $own): int
    {
        $db = Database::get();
        $existing = $db->one('SELECT * FROM #__events WHERE account_id = :a AND uid = :u AND recurrence_id = :r', ['a' => $accountId, 'u' => $ev['uid'], 'r' => $ev['recurrence_id']]);
        if ($existing && ($existing['source'] === 'own' || (int) $ev['sequence'] < (int) $existing['sequence'])) {
            return (int) $existing['id'];
        }
        if ($existing && (int) $existing['message_id'] > $messageId && (int) $ev['sequence'] === (int) $existing['sequence']) {
            // Ältere Mail mit demselben Stand – nichts ändern
            return (int) $existing['id'];
        }
        $mine = '';
        foreach ($ev['attendees'] as $a) {
            if (isset($own[$a['email']])) {
                $mine = $a['partstat'];
                break;
            }
        }
        if ($existing && $existing['my_partstat'] !== '' && (int) $existing['sequence'] === (int) $ev['sequence']) {
            $mine = $existing['my_partstat'];
        }
        $data = self::rowFromIcs($ev) + [
            'account_id' => $accountId,
            'source' => 'invite',
            'message_id' => $messageId,
            'my_partstat' => mb_substr($mine, 0, 20),
            'updated_at' => $db->now(),
        ];
        if ($existing) {
            $db->update('events', $data, 'id = :id', ['id' => (int) $existing['id']]);
            return (int) $existing['id'];
        }
        $data['created_at'] = $db->now();
        return $db->insert('events', $data);
    }

    public static function rowFromIcs(array $ev): array
    {
        return [
            'uid' => mb_substr($ev['uid'], 0, 255),
            'recurrence_id' => (string) $ev['recurrence_id'],
            'summary' => mb_substr($ev['summary'], 0, 500),
            'location' => mb_substr($ev['location'], 0, 500),
            'description' => $ev['description'],
            'url' => mb_substr($ev['url'], 0, 1000),
            'start_at' => $ev['start'],
            'end_at' => $ev['end'],
            'all_day' => $ev['all_day'] ? 1 : 0,
            'tzid' => mb_substr($ev['tzid'], 0, 64),
            'rrule' => mb_substr($ev['rrule'], 0, 500),
            'exdates' => $ev['exdates'] ? json_encode(array_values(array_unique($ev['exdates']))) : null,
            'organizer_email' => mb_substr((string) ($ev['organizer']['email'] ?? ''), 0, 255),
            'organizer_name' => mb_substr((string) ($ev['organizer']['name'] ?? ''), 0, 255),
            'attendees' => json_encode($ev['attendees'], JSON_UNESCAPED_UNICODE),
            'status' => mb_substr($ev['status'] ?: 'CONFIRMED', 0, 20),
            'sequence' => (int) $ev['sequence'],
        ];
    }

    /** Absage des Organisators: Termin (oder ein einzelnes Vorkommen) als abgesagt markieren. */
    private static function applyCancel(int $accountId, array $ev, string $from): void
    {
        $db = Database::get();
        $rows = $db->all("SELECT * FROM #__events WHERE account_id = :a AND uid = :u AND source = 'invite'", ['a' => $accountId, 'u' => $ev['uid']]);
        foreach ($rows as $r) {
            // Nur der Organisator darf absagen
            $org = strtolower((string) $r['organizer_email']);
            if ($org !== '' && $org !== $from && $org !== strtolower((string) ($ev['organizer']['email'] ?? ''))) {
                continue;
            }
            if ($ev['recurrence_id'] === '' || $r['recurrence_id'] === $ev['recurrence_id']) {
                $db->update('events', ['status' => 'CANCELLED', 'sequence' => max((int) $r['sequence'], (int) $ev['sequence']), 'updated_at' => $db->now()], 'id = :id', ['id' => (int) $r['id']]);
            } elseif ($r['recurrence_id'] === '' && $r['rrule'] !== '') {
                $ex = json_decode((string) $r['exdates'], true) ?: [];
                $ex[] = $ev['recurrence_id'];
                $db->update('events', ['exdates' => json_encode(array_values(array_unique($ex))), 'updated_at' => $db->now()], 'id = :id', ['id' => (int) $r['id']]);
            }
        }
    }

    /** Antwort einer eingeladenen Person auf einen eigenen Termin. */
    private static function applyReply(array $ev, string $from): void
    {
        $db = Database::get();
        foreach ($ev['attendees'] as $a) {
            // Antworten dürfen nur für die eigene Adresse gelten
            if ($a['email'] !== $from && count($ev['attendees']) > 1) {
                continue;
            }
            foreach ($db->all("SELECT * FROM #__events WHERE uid = :u AND source = 'own'", ['u' => $ev['uid']]) as $r) {
                $list = json_decode((string) $r['attendees'], true) ?: [];
                $changed = false;
                foreach ($list as &$x) {
                    if (strtolower($x['email']) === $a['email'] && in_array($a['partstat'], ['ACCEPTED', 'DECLINED', 'TENTATIVE', 'DELEGATED'], true)) {
                        $x['partstat'] = $a['partstat'];
                        $changed = true;
                    }
                }
                unset($x);
                if ($changed) {
                    $db->update('events', ['attendees' => json_encode($list, JSON_UNESCAPED_UNICODE), 'updated_at' => $db->now()], 'id = :id', ['id' => (int) $r['id']]);
                }
            }
        }
    }

    // ------------------------------------------------------------------ Anzeigen

    public static function find(int $id): ?array
    {
        return Database::get()->one('SELECT * FROM #__events WHERE id = :id', ['id' => $id]);
    }

    public static function findOrFail(int $id): array
    {
        $r = self::find($id);
        if ($r === null) {
            throw new \InvalidArgumentException('Termin nicht gefunden.');
        }
        return $r;
    }

    /**
     * Alle Vorkommen im Zeitraum (UTC) – Serien werden ausgerollt, geänderte Einzeltermine ersetzen ihr Vorkommen.
     * @return list<array>
     */
    public static function range(string $fromUtc, string $toUtc, bool $withHidden = false): array
    {
        $db = Database::get();
        $from = (new \DateTimeImmutable($fromUtc, new \DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d H:i:s');
        $to = (new \DateTimeImmutable($toUtc, new \DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d H:i:s');
        if ($to <= $from) {
            return [];
        }
        $rows = $db->all(
            'SELECT e.* FROM #__events e
             LEFT JOIN #__accounts a ON a.id = e.account_id
             LEFT JOIN #__calendar_subscriptions cs ON cs.id = e.sub_id
             WHERE ((e.sub_id IS NULL AND a.enabled = 1) OR (e.sub_id IS NOT NULL AND cs.enabled = 1)) AND e.start_at < :to AND (e.rrule <> \'\' OR e.end_at > :from)' . ($withHidden ? '' : ' AND e.hidden = 0') . '
             ORDER BY e.start_at LIMIT 5000',
            ['to' => $to, 'from' => $from]
        );
        $overrides = [];
        foreach ($rows as $r) {
            if ($r['recurrence_id'] !== '') {
                $overrides[$r['account_id'] . '|' . $r['uid'] . '|' . $r['recurrence_id']] = true;
            }
        }
        // Geänderte Einzeltermine außerhalb des Zeitraums verdrängen trotzdem ihr ursprüngliches Vorkommen
        foreach ($db->all("SELECT account_id, uid, recurrence_id FROM #__events WHERE recurrence_id <> '' AND recurrence_id >= :f AND recurrence_id < :t", ['f' => $from, 't' => $to]) as $o) {
            $overrides[$o['account_id'] . '|' . $o['uid'] . '|' . $o['recurrence_id']] = true;
        }
        $out = [];
        foreach ($rows as $r) {
            $pub = self::toPublic($r);
            $dur = max(0, strtotime($r['end_at'] . ' UTC') - strtotime($r['start_at'] . ' UTC'));
            if ($r['rrule'] === '' || $r['recurrence_id'] !== '') {
                $out[] = $pub + ['occ_start' => $pub['start'], 'occ_end' => $pub['end'], 'key' => $r['id'] . ':0'];
                continue;
            }
            $ex = json_decode((string) $r['exdates'], true) ?: [];
            foreach (Recurrence::occurrences($r['start_at'], $dur, $r['rrule'], $r['tzid'], (bool) $r['all_day'], $ex, $from, $to) as $occ) {
                if (isset($overrides[$r['account_id'] . '|' . $r['uid'] . '|' . $occ])) {
                    continue;
                }
                $end = gmdate('Y-m-d H:i:s', strtotime($occ . ' UTC') + $dur);
                $out[] = $pub + [
                    'occ_start' => self::fmt($occ, (bool) $r['all_day']),
                    'occ_end' => self::fmt($end, (bool) $r['all_day']),
                    'key' => $r['id'] . ':' . strtotime($occ . ' UTC'),
                ];
            }
        }
        usort($out, static fn ($a, $b) => [$a['occ_start'], $a['summary']] <=> [$b['occ_start'], $b['summary']]);
        return $out;
    }

    /** Nächste Termine ab jetzt (für Tagesüberblick und MCP). */
    public static function upcoming(int $days = 7, int $limit = 50): array
    {
        $now = gmdate('Y-m-d H:i:s');
        $to = gmdate('Y-m-d H:i:s', time() + $days * 86400);
        $hiddenAcc = array_flip(self::hiddenAccounts());
        $hiddenSub = array_flip(Subscriptions::hidden());
        $list = array_values(array_filter(self::range($now, $to), static fn ($e) => !self::isHiddenSource($e, $hiddenAcc, $hiddenSub) && $e['status'] !== 'CANCELLED' && $e['my_partstat'] !== 'DECLINED'));
        $list = array_values(array_filter($list, static function ($e) use ($now) {
            $end = $e['all_day'] ? $e['occ_end'] . ' 00:00:00' : str_replace(['T', 'Z'], [' ', ''], $e['occ_end']);
            return $end > $now;
        }));
        return array_slice($list, 0, $limit);
    }

    /** Gehört der Termin zu einem ausgeblendeten Postfach oder Abo? */
    public static function isHiddenSource(array $e, array $hiddenAcc, array $hiddenSub): bool
    {
        return $e['sub_id'] !== null ? isset($hiddenSub[$e['sub_id']]) : isset($hiddenAcc[$e['account_id']]);
    }

    private static function fmt(string $utc, bool $allDay): string
    {
        return $allDay ? substr($utc, 0, 10) : str_replace(' ', 'T', $utc) . 'Z';
    }

    public static function toPublic(array $r, bool $full = false): array
    {
        $allDay = (bool) $r['all_day'];
        $attendees = json_decode((string) $r['attendees'], true) ?: [];
        $account = Accounts::find((int) $r['account_id']);
        $own = $account ? self::ownAddresses($account) : [];
        $amAttendee = false;
        foreach ($attendees as $a) {
            if (isset($own[strtolower((string) $a['email'])])) {
                $amAttendee = true;
            }
        }
        $isOrganizer = $r['source'] === 'own' || isset($own[strtolower((string) $r['organizer_email'])]);
        $out = [
            'id' => (int) $r['id'],
            'account_id' => (int) $r['account_id'],
            'source' => $r['source'],
            'summary' => $r['summary'] !== '' ? $r['summary'] : '(ohne Titel)',
            'location' => $r['location'],
            'start' => self::fmt($r['start_at'], $allDay),
            'end' => self::fmt($r['end_at'], $allDay),
            'all_day' => $allDay,
            'recurring' => $r['rrule'] !== '',
            'is_exception' => $r['recurrence_id'] !== '',
            'status' => $r['status'],
            'my_partstat' => $r['my_partstat'],
            'organizer' => ['email' => $r['organizer_email'], 'name' => $r['organizer_name']],
            'is_organizer' => $isOrganizer,
            'attendee_count' => count($attendees),
            'hidden' => (bool) $r['hidden'],
            'message_id' => $r['message_id'] !== null ? (int) $r['message_id'] : null,
            'can_rsvp' => $r['source'] === 'invite' && !$isOrganizer && $amAttendee && $r['organizer_email'] !== '' && $r['status'] !== 'CANCELLED',
            'sub_id' => isset($r['sub_id']) && $r['sub_id'] !== null ? (int) $r['sub_id'] : null,
            'reminder_min' => isset($r['reminder_min']) && $r['reminder_min'] !== null ? (int) $r['reminder_min'] : null,
            // Eigene, nicht wiederkehrende Termine lassen sich im Raster verschieben
            'movable' => $r['source'] === 'own' && $r['rrule'] === '' && $r['recurrence_id'] === '' && !$allDay,
        ];
        if ($full) {
            $out += [
                'description' => (string) $r['description'],
                'url' => $r['url'],
                'attendees' => $attendees,
                'rrule' => $r['rrule'],
                'repeat' => array_search($r['rrule'], self::REPEAT, true) ?: ($r['rrule'] !== '' ? 'custom' : ''),
                'rrule_text' => $r['rrule'] !== '' ? Recurrence::describe($r['rrule']) : '',
                'tzid' => $r['tzid'],
                'sequence' => (int) $r['sequence'],
            ];
        }
        return $out;
    }

    // ------------------------------------------------------------------ Ausblenden

    /** @return list<int> */
    public static function hiddenAccounts(): array
    {
        $v = Settings::get('calendar_hidden_accounts', []);
        return is_array($v) ? array_values(array_map('intval', $v)) : [];
    }

    public static function setHiddenAccounts(array $ids): array
    {
        $valid = array_map(static fn ($a) => (int) $a['id'], Accounts::all());
        $ids = array_values(array_intersect(array_unique(array_map('intval', $ids)), $valid));
        Settings::set('calendar_hidden_accounts', $ids);
        return $ids;
    }

    public static function setHidden(int $id, bool $hidden): void
    {
        self::findOrFail($id);
        Database::get()->update('events', ['hidden' => $hidden ? 1 : 0, 'updated_at' => Database::get()->now()], 'id = :id', ['id' => $id]);
    }

    // ------------------------------------------------------------------ Antworten

    /** Zusagen, absagen oder „vielleicht“ – schickt die Antwort an den Organisator. */
    public static function rsvp(int $id, string $partstat, string $comment = ''): array
    {
        $partstat = strtoupper($partstat);
        if (!in_array($partstat, self::PARTSTATS, true)) {
            throw new \InvalidArgumentException('Unbekannte Antwort.');
        }
        $r = self::findOrFail($id);
        $pub = self::toPublic($r);
        if (!$pub['can_rsvp']) {
            throw new \InvalidArgumentException('Auf diesen Termin lässt sich nicht antworten.');
        }
        $account = Accounts::findOrFail((int) $r['account_id']);
        $own = self::ownAddresses($account);
        $me = null;
        foreach (json_decode((string) $r['attendees'], true) ?: [] as $a) {
            if (isset($own[strtolower((string) $a['email'])])) {
                $me = $a;
                break;
            }
        }
        $me ??= ['email' => $account['email'], 'name' => (string) $account['display_name']];
        $sender = Accounts::sender($account, $me['email']);
        $me['partstat'] = $partstat;
        $me['name'] = $sender['name'] ?: ($me['name'] ?? '');

        $ev = self::icsEvent($r);
        $ev['attendees'] = [$me];
        $ics = Ics::build('REPLY', $ev);
        $label = ['ACCEPTED' => 'Zugesagt', 'DECLINED' => 'Abgesagt', 'TENTATIVE' => 'Mit Vorbehalt'][$partstat];
        $who = $sender['name'] !== '' ? $sender['name'] : $sender['email'];
        $verb = ['ACCEPTED' => 'hat zugesagt', 'DECLINED' => 'hat abgesagt', 'TENTATIVE' => 'hat mit Vorbehalt zugesagt'][$partstat];
        $html = '<p>' . self::e($who) . ' ' . $verb . ': <b>' . self::e($pub['summary']) . '</b></p>'
            . '<p>' . self::e(self::when($r)) . '</p>'
            . (trim($comment) !== '' ? '<p>' . nl2br(self::e(trim($comment))) . '</p>' : '');
        $to = [['name' => (string) $r['organizer_name'], 'email' => (string) $r['organizer_email']]];
        self::sendMail($account, $sender, $to, $label . ': ' . $pub['summary'], $html, 'REPLY', $ics, 'calendar.rsvp');
        Database::get()->update('events', ['my_partstat' => $partstat, 'updated_at' => Database::get()->now()], 'id = :id', ['id' => $id]);
        return self::toPublic(self::findOrFail($id), true);
    }

    // ------------------------------------------------------------------ Eigene Termine

    /**
     * Eigenen Termin anlegen oder ändern. Mit Teilnehmenden und notify=true gehen Einladungen
     * (bzw. Aktualisierungen, und Absagen an Entfernte) hinaus.
     * Eingabe: account_id, summary, location, description, all_day, start, end (ISO-Zeit bzw. JJJJ-MM-TT, Ende inklusive), tz, repeat, attendees[], notify
     * @return array{event: array, sent: int}
     */
    public static function save(array $in, ?int $id = null): array
    {
        $db = Database::get();
        $existing = $id !== null ? self::findOrFail($id) : null;
        if ($existing !== null && $existing['source'] !== 'own') {
            throw new \InvalidArgumentException('Einladungen anderer lassen sich nicht bearbeiten.');
        }
        $account = Accounts::find((int) ($in['account_id'] ?? ($existing['account_id'] ?? 0)));
        if ($account === null || !(int) $account['enabled']) {
            throw new \InvalidArgumentException('Bitte ein Postfach für den Termin wählen.');
        }
        if ($existing !== null && (int) $existing['account_id'] !== (int) $account['id']) {
            throw new \InvalidArgumentException('Das Postfach eines bestehenden Termins lässt sich nicht ändern.');
        }
        $summary = trim((string) ($in['summary'] ?? ''));
        if ($summary === '') {
            throw new \InvalidArgumentException('Bitte einen Titel angeben.');
        }
        $allDay = !empty($in['all_day']);
        $tz = Ics::zone((string) ($in['tz'] ?? '')) ?? Ics::zone(self::timezone()) ?? new \DateTimeZone('UTC');
        [$start, $end] = self::parseTimes((string) ($in['start'] ?? ''), (string) ($in['end'] ?? ''), $allDay);
        $repeat = (string) ($in['repeat'] ?? '');
        if ($repeat === 'custom' && $existing !== null) {
            $rrule = (string) $existing['rrule'];
        } elseif (array_key_exists($repeat, self::REPEAT)) {
            $rrule = self::REPEAT[$repeat];
            if ($rrule !== '' && !empty($in['repeat_until']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $in['repeat_until'])) {
                $rrule .= ';UNTIL=' . str_replace('-', '', (string) $in['repeat_until']);
            }
        } else {
            throw new \InvalidArgumentException('Unbekannte Wiederholung.');
        }

        $old = $existing ? (json_decode((string) $existing['attendees'], true) ?: []) : [];
        $oldBy = [];
        foreach ($old as $a) {
            $oldBy[strtolower((string) $a['email'])] = $a;
        }
        $own = self::ownAddresses($account);
        $attendees = [];
        foreach ((array) ($in['attendees'] ?? []) as $a) {
            $email = strtolower(trim((string) (is_array($a) ? ($a['email'] ?? '') : $a)));
            if ($email === '' || isset($attendees[$email]) || isset($own[$email])) {
                continue;
            }
            if (!AddressParser::isValidEmail($email)) {
                throw new \InvalidArgumentException('Ungültige Adresse: ' . mb_substr($email, 0, 80));
            }
            $attendees[$email] = [
                'email' => $email,
                'name' => mb_substr(trim((string) (is_array($a) ? ($a['name'] ?? '') : '')), 0, 200),
                'partstat' => $oldBy[$email]['partstat'] ?? 'NEEDS-ACTION',
                'role' => (is_array($a) && !empty($a['optional'])) ? 'OPT-PARTICIPANT' : 'REQ-PARTICIPANT',
            ];
        }
        if (count($attendees) > self::MAX_ATTENDEES) {
            throw new \InvalidArgumentException('Höchstens ' . self::MAX_ATTENDEES . ' Teilnehmende.');
        }
        $attendees = array_values($attendees);
        $sender = Accounts::sender($account, null);
        $timesChanged = $existing === null || $existing['start_at'] !== $start || $existing['end_at'] !== $end || $existing['rrule'] !== $rrule || (int) $existing['all_day'] !== (int) $allDay;
        if ($existing !== null && $timesChanged) {
            // Neue Zeit: alle müssen neu antworten
            foreach ($attendees as &$a) {
                $a['partstat'] = 'NEEDS-ACTION';
            }
            unset($a);
        }
        $data = [
            'account_id' => (int) $account['id'],
            'summary' => mb_substr($summary, 0, 500),
            'location' => mb_substr(trim((string) ($in['location'] ?? '')), 0, 500),
            'description' => mb_substr(trim((string) ($in['description'] ?? '')), 0, 20000),
            'start_at' => $start,
            'end_at' => $end,
            'all_day' => $allDay ? 1 : 0,
            'tzid' => $allDay ? '' : $tz->getName(),
            'rrule' => $rrule,
            'organizer_email' => strtolower($sender['email']),
            'organizer_name' => $sender['name'],
            'attendees' => json_encode($attendees, JSON_UNESCAPED_UNICODE),
            'status' => 'CONFIRMED',
            'my_partstat' => 'ACCEPTED',
            'updated_at' => $db->now(),
        ];
        if (array_key_exists('reminder_min', $in)) {
            $data['reminder_min'] = self::reminderValue($in['reminder_min']);
        }
        if ($existing === null) {
            $data += ['uid' => bin2hex(random_bytes(16)) . '@multimailclient', 'recurrence_id' => '', 'source' => 'own', 'sequence' => 0, 'created_at' => $db->now()];
            $id = $db->insert('events', $data);
        } else {
            $data['sequence'] = (int) $existing['sequence'] + ($attendees || $old ? 1 : 0);
            $db->update('events', $data, 'id = :id', ['id' => $id]);
        }
        $row = self::findOrFail($id);
        $sent = 0;
        if (!empty($in['notify'])) {
            if ($attendees) {
                $sent += self::sendInvitation($row, $account, $attendees, $existing === null ? 'new' : 'update');
            }
            $removed = array_values(array_filter($old, static fn ($a) => !in_array(strtolower((string) $a['email']), array_column($attendees, 'email'), true)));
            if ($removed) {
                $sent += self::sendInvitation($row, $account, $removed, 'cancel');
            }
        }
        Audit::log($existing === null ? 'calendar.created' : 'calendar.updated', ['id' => $id, 'summary' => $summary, 'attendees' => count($attendees), 'sent' => $sent]);
        return ['event' => self::toPublic($row, true), 'sent' => $sent];
    }

    /** Erinnerung: null (Standard), -1 (keine) oder 0–40320 Minuten vorher. */
    public static function reminderValue(mixed $v): ?int
    {
        if ($v === null || $v === '' || $v === 'default') {
            return null;
        }
        $n = (int) $v;
        return $n < 0 ? -1 : min($n, 28 * 1440);
    }

    /** Erinnerung für einen einzelnen Termin festlegen (auch für Einladungen und Abos). */
    public static function setReminder(int $id, mixed $value): array
    {
        $r = self::findOrFail($id);
        Database::get()->update('events', ['reminder_min' => self::reminderValue($value)], 'id = :id', ['id' => $id]);
        return self::toPublic(self::findOrFail((int) $r['id']), true);
    }

    /** Verschieben oder Länge ändern (Ziehen im Kalender). Behält alles andere bei. */
    public static function move(int $id, string $start, string $end, bool $notify): array
    {
        $r = self::findOrFail($id);
        if ($r['source'] !== 'own' || $r['rrule'] !== '' || $r['recurrence_id'] !== '' || (int) $r['all_day']) {
            throw new \InvalidArgumentException('Nur eigene, einmalige Termine lassen sich verschieben.');
        }
        $attendees = json_decode((string) $r['attendees'], true) ?: [];
        return self::save([
            'account_id' => (int) $r['account_id'],
            'summary' => $r['summary'],
            'location' => $r['location'],
            'description' => (string) $r['description'],
            'all_day' => false,
            'start' => $start,
            'end' => $end,
            'tz' => $r['tzid'],
            'repeat' => '',
            'attendees' => array_map(static fn ($a) => ['email' => $a['email'], 'name' => $a['name'] ?? '', 'optional' => ($a['role'] ?? '') === 'OPT-PARTICIPANT'], $attendees),
            'notify' => $notify,
        ], $id);
    }

    /** Eigenen Termin löschen (mit Absage an die Teilnehmenden) bzw. eine Einladung ausblenden. */
    public static function remove(int $id, bool $notify): int
    {
        $db = Database::get();
        $r = self::findOrFail($id);
        if ($r['source'] !== 'own') {
            self::setHidden($id, true);
            return 0;
        }
        $sent = 0;
        $attendees = json_decode((string) $r['attendees'], true) ?: [];
        if ($notify && $attendees) {
            $account = Accounts::findOrFail((int) $r['account_id']);
            $r['sequence'] = (int) $r['sequence'] + 1;
            $sent = self::sendInvitation($r, $account, $attendees, 'cancel');
        }
        $db->delete('events', 'account_id = :a AND uid = :u', ['a' => (int) $r['account_id'], 'u' => $r['uid']]);
        Audit::log('calendar.deleted', ['id' => $id, 'summary' => $r['summary'], 'sent' => $sent]);
        return $sent;
    }

    /** @return array{0: string, 1: string} UTC-Start und -Ende */
    private static function parseTimes(string $start, string $end, bool $allDay): array
    {
        if ($allDay) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}/', $end ?: $start)) {
                throw new \InvalidArgumentException('Bitte ein Datum angeben.');
            }
            $s = substr($start, 0, 10);
            $e = substr($end ?: $start, 0, 10);
            if ($e < $s) {
                throw new \InvalidArgumentException('Das Ende liegt vor dem Beginn.');
            }
            // Ende ist in der Oberfläche inklusive, in iCalendar exklusiv
            return [$s . ' 00:00:00', (new \DateTimeImmutable($e))->modify('+1 day')->format('Y-m-d') . ' 00:00:00'];
        }
        $s = strtotime($start);
        $e = strtotime($end);
        if ($s === false || $e === false) {
            throw new \InvalidArgumentException('Bitte Beginn und Ende angeben.');
        }
        if ($e < $s) {
            throw new \InvalidArgumentException('Das Ende liegt vor dem Beginn.');
        }
        if ($e - $s > 60 * 86400) {
            throw new \InvalidArgumentException('Ein Termin darf höchstens 60 Tage dauern.');
        }
        return [gmdate('Y-m-d H:i:s', $s), gmdate('Y-m-d H:i:s', $e)];
    }

    /** iCalendar-Daten eines gespeicherten Termins. */
    private static function icsEvent(array $r): array
    {
        return [
            'uid' => $r['uid'],
            'recurrence_id' => $r['recurrence_id'],
            'summary' => $r['summary'],
            'location' => $r['location'],
            'description' => (string) $r['description'],
            'start' => $r['start_at'],
            'end' => $r['end_at'],
            'all_day' => (bool) $r['all_day'],
            'rrule' => $r['rrule'],
            'sequence' => (int) $r['sequence'],
            'status' => $r['status'],
            'organizer' => ['email' => $r['organizer_email'], 'name' => $r['organizer_name']],
            'attendees' => json_decode((string) $r['attendees'], true) ?: [],
        ];
    }

    /** .ics-Datei zum Herunterladen (für andere Kalenderprogramme). */
    public static function icsFile(int $id): string
    {
        $r = self::findOrFail($id);
        return Ics::build('PUBLISH', self::icsEvent($r));
    }

    /** $kind: new | update | cancel */
    private static function sendInvitation(array $r, array $account, array $to, string $kind): int
    {
        $sender = Accounts::sender($account, null);
        $ev = self::icsEvent($r);
        $method = $kind === 'cancel' ? 'CANCEL' : 'REQUEST';
        if ($kind === 'cancel') {
            $ev['attendees'] = $to;
        }
        $ics = Ics::build($method, $ev);
        $prefix = ['new' => 'Einladung', 'update' => 'Aktualisierte Einladung', 'cancel' => 'Abgesagt'][$kind];
        $html = self::invitationHtml($r, $kind, $sender);
        self::sendMail($account, $sender, array_map(static fn ($a) => ['name' => (string) ($a['name'] ?? ''), 'email' => (string) $a['email']], $to), $prefix . ': ' . $r['summary'] . ' – ' . self::when($r, true), $html, $method, $ics, 'calendar.invite');
        return count($to);
    }

    private static function invitationHtml(array $r, string $kind, array $sender): string
    {
        $intro = [
            'new' => 'Sie sind zu folgendem Termin eingeladen:',
            'update' => 'Der folgende Termin wurde geändert:',
            'cancel' => 'Der folgende Termin wurde abgesagt:',
        ][$kind];
        $rows = '<tr><td style="color:#64748b;padding:4px 16px 4px 0;vertical-align:top">Wann</td><td style="padding:4px 0">' . self::e(self::when($r)) . '</td></tr>';
        if ($r['rrule'] !== '') {
            $rows .= '<tr><td style="color:#64748b;padding:4px 16px 4px 0;vertical-align:top">Wiederholung</td><td style="padding:4px 0">' . self::e(Recurrence::describe($r['rrule'])) . '</td></tr>';
        }
        if ($r['location'] !== '') {
            $rows .= '<tr><td style="color:#64748b;padding:4px 16px 4px 0;vertical-align:top">Wo</td><td style="padding:4px 0">' . self::e($r['location']) . '</td></tr>';
        }
        $att = json_decode((string) $r['attendees'], true) ?: [];
        if ($att) {
            $names = array_map(static fn ($a) => self::e(($a['name'] ?? '') !== '' ? $a['name'] . ' <' . $a['email'] . '>' : $a['email']), $att);
            $rows .= '<tr><td style="color:#64748b;padding:4px 16px 4px 0;vertical-align:top">Teilnehmende</td><td style="padding:4px 0">' . implode('<br>', $names) . '</td></tr>';
        }
        $rows .= '<tr><td style="color:#64748b;padding:4px 16px 4px 0;vertical-align:top">Organisiert von</td><td style="padding:4px 0">' . self::e($sender['name'] !== '' ? $sender['name'] . ' <' . $sender['email'] . '>' : $sender['email']) . '</td></tr>';
        $desc = trim((string) $r['description']) !== '' ? '<p style="margin:16px 0 0;white-space:pre-wrap">' . nl2br(self::e(trim((string) $r['description']))) . '</p>' : '';
        $title = $kind === 'cancel' ? '<s>' . self::e($r['summary']) . '</s>' : self::e($r['summary']);
        return '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><div style="font-family: Arial, Helvetica, sans-serif; font-size: 14px; line-height: 1.5; color:#0f172a">'
            . '<p>' . $intro . '</p><h2 style="font-size:18px;margin:8px 0 12px">' . $title . '</h2>'
            . '<table style="border-collapse:collapse;font-size:14px">' . $rows . '</table>' . $desc
            . ($kind !== 'cancel' ? '<p style="color:#64748b;font-size:12px;margin-top:20px">Bitte antworten Sie über Ihr Kalenderprogramm (Zusagen, Absagen oder Vielleicht).</p>' : '')
            . '</div></body></html>';
    }

    private static function sendMail(array $account, array $sender, array $to, string $subject, string $html, string $method, string $ics, string $audit): void
    {
        $b = new MessageBuilder();
        $b->from = $sender;
        $b->to = $to;
        $b->subject = $subject;
        $b->html = $html;
        $b->calendar = ['method' => $method, 'ics' => $ics];
        $raw = $b->build();
        $rcpts = array_values(array_unique(array_map(static fn ($a) => $a['email'], $to)));
        Accounts::smtp($account)->send($account['email'], $rcpts, $raw);
        if ((int) $account['save_sent'] === 1 && ($sent = Folders::byRole((int) $account['id'], 'sent')) !== null) {
            try {
                (new MailService())->imap((int) $account['id'])->append($sent['path'], $raw, ['\\Seen']);
            } catch (\Throwable $e) {
                Log::warning('Kalender: Ablage in „Gesendet“ fehlgeschlagen: ' . $e->getMessage());
            }
        }
        Audit::log($audit, ['account' => $account['email'], 'to' => $rcpts, 'subject' => $subject, 'method' => $method]);
    }

    // ------------------------------------------------------------------ Hilfen

    /** @return array<string, true> eigene Adressen eines Kontos (Hauptadresse und Aliase), klein geschrieben */
    public static function ownAddresses(array $account): array
    {
        $own = [strtolower((string) $account['email']) => true];
        foreach (Accounts::aliases($account) as $a) {
            $own[strtolower($a['email'])] = true;
        }
        return $own;
    }

    public static function timezone(): string
    {
        return (string) Settings::get('timezone', 'Europe/Berlin') ?: 'Europe/Berlin';
    }

    /** „Mo., 14.12.2026, 09:00–10:00 Uhr“ in der eingestellten Zeitzone. */
    public static function when(array $r, bool $short = false): string
    {
        $days = ['Mo.', 'Di.', 'Mi.', 'Do.', 'Fr.', 'Sa.', 'So.'];
        $utc = new \DateTimeZone('UTC');
        if ((int) $r['all_day']) {
            $s = new \DateTimeImmutable(substr($r['start_at'], 0, 10), $utc);
            $e = (new \DateTimeImmutable(substr($r['end_at'], 0, 10), $utc))->modify('-1 day');
            $txt = $days[(int) $s->format('N') - 1] . ' ' . $s->format('d.m.Y');
            if ($e > $s) {
                $txt .= ' – ' . $days[(int) $e->format('N') - 1] . ' ' . $e->format('d.m.Y');
            }
            return $txt . ($short ? '' : ' (ganztägig)');
        }
        $tz = Ics::zone(self::timezone()) ?? $utc;
        $s = (new \DateTimeImmutable($r['start_at'], $utc))->setTimezone($tz);
        $e = (new \DateTimeImmutable($r['end_at'], $utc))->setTimezone($tz);
        $txt = $days[(int) $s->format('N') - 1] . ' ' . $s->format('d.m.Y') . ', ' . $s->format('H:i');
        if ($e->format('Y-m-d') === $s->format('Y-m-d')) {
            $txt .= '–' . $e->format('H:i') . ' Uhr';
        } else {
            $txt .= ' Uhr – ' . $days[(int) $e->format('N') - 1] . ' ' . $e->format('d.m.Y') . ', ' . $e->format('H:i') . ' Uhr';
        }
        return $txt . ($short ? '' : ' (' . $tz->getName() . ')');
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
