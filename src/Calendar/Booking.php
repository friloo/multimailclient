<?php
declare(strict_types=1);

namespace App\Calendar;

use App\Core\Audit;
use App\Core\Database;
use App\Mail\Accounts;
use App\Mail\Mime\AddressParser;
use App\Support\Push;

/**
 * Terminbuchung: Andere wählen über einen Link selbst einen freien Termin.
 *
 * Eine Anfrage blockiert ihren Zeitraum sofort als vorläufiger Termin im Kalender. Die Einladung an
 * die anfragende Person geht erst hinaus, wenn der Nutzer bestätigt – so kann niemand über die
 * öffentliche Seite Mails an beliebige Adressen auslösen. Nur wenn eine Seite ausdrücklich auf
 * „sofort bestätigen“ steht, wird die Einladung direkt verschickt (gebremst je Absender-IP).
 */
final class Booking
{
    public const MAX_PER_IP_HOUR = 3;
    public const MAX_OPEN = 30;
    /** So oft darf ein Gast seinen Termin verschieben. */
    public const MAX_MOVES = 3;

    // ------------------------------------------------------------------ Seiten

    /** Einstellungen einer Seite, die in die Sicherung wandern. */
    public const PAGE_FIELDS = ['title', 'description', 'duration_min', 'days_ahead', 'day_start', 'day_end', 'weekdays', 'location', 'auto_confirm', 'enabled',
        'buffer_min', 'notice_hours', 'max_per_day', 'lang'];

    public static function pages(): array
    {
        return array_map([self::class, 'pagePublic'], Database::get()->all('SELECT * FROM #__booking_pages ORDER BY id'));
    }

    public static function page(int $id): array
    {
        $p = Database::get()->one('SELECT * FROM #__booking_pages WHERE id = :id', ['id' => $id]);
        if ($p === null) {
            throw new \InvalidArgumentException('Buchungsseite nicht gefunden.');
        }
        return $p;
    }

    /** Öffentliche Seite über ihren Schlüssel – nur eingeschaltete mit gültigem Postfach. */
    public static function byToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{24}$/', $token)) {
            return null;
        }
        $p = Database::get()->one('SELECT * FROM #__booking_pages WHERE token = :t AND enabled = 1', ['t' => $token]);
        if ($p === null) {
            return null;
        }
        $acc = Accounts::find((int) $p['account_id']);
        return $acc !== null && (int) $acc['enabled'] ? $p : null;
    }

    public static function savePage(array $in, ?int $id = null): array
    {
        $db = Database::get();
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '') {
            throw new \InvalidArgumentException('Bitte einen Titel angeben.');
        }
        $acc = Accounts::find((int) ($in['account_id'] ?? 0));
        if ($acc === null) {
            throw new \InvalidArgumentException('Bitte ein Postfach wählen.');
        }
        $start = max(0, min(23, (int) ($in['day_start'] ?? 9)));
        $end = max(1, min(24, (int) ($in['day_end'] ?? 17)));
        if ($end <= $start) {
            throw new \InvalidArgumentException('Das Ende der Buchungszeit muss nach dem Beginn liegen.');
        }
        $weekdays = implode('', array_unique(array_filter(str_split(preg_replace('/[^1-7]/', '', (string) ($in['weekdays'] ?? '12345')) ?? ''))));
        if ($weekdays === '') {
            throw new \InvalidArgumentException('Bitte mindestens einen Wochentag wählen.');
        }
        $data = [
            'title' => mb_substr($title, 0, 200),
            'description' => mb_substr(trim((string) ($in['description'] ?? '')), 0, 2000),
            'duration_min' => max(15, min(240, (int) ($in['duration_min'] ?? 30))),
            'days_ahead' => max(1, min(60, (int) ($in['days_ahead'] ?? 14))),
            'day_start' => $start,
            'day_end' => $end,
            'weekdays' => $weekdays,
            'location' => mb_substr(trim((string) ($in['location'] ?? '')), 0, 500),
            'account_id' => (int) $acc['id'],
            'auto_confirm' => !empty($in['auto_confirm']) ? 1 : 0,
            'enabled' => !array_key_exists('enabled', $in) || !empty($in['enabled']) ? 1 : 0,
            'buffer_min' => max(0, min(120, (int) ($in['buffer_min'] ?? 15))),
            'notice_hours' => max(0, min(336, (int) ($in['notice_hours'] ?? 1))),
            'max_per_day' => max(0, min(50, (int) ($in['max_per_day'] ?? 0))),
            'lang' => in_array($in['lang'] ?? 'auto', ['auto', 'de', 'en'], true) ? (string) ($in['lang'] ?? 'auto') : 'auto',
        ];
        if ($id === null) {
            $data += ['token' => bin2hex(random_bytes(12)), 'created_at' => $db->now()];
            $id = $db->insert('booking_pages', $data);
        } else {
            self::page($id);
            $db->update('booking_pages', $data, 'id = :id', ['id' => $id]);
        }
        Audit::log('booking.page_saved', ['id' => $id, 'title' => $data['title'], 'auto_confirm' => $data['auto_confirm']]);
        return self::pagePublic(self::page($id));
    }

    /** Neuer Schlüssel: der alte Link funktioniert danach nicht mehr. */
    public static function renewToken(int $id): array
    {
        self::page($id);
        Database::get()->update('booking_pages', ['token' => bin2hex(random_bytes(12))], 'id = :id', ['id' => $id]);
        Audit::log('booking.link_renewed', ['id' => $id]);
        return self::pagePublic(self::page($id));
    }

    public static function deletePage(int $id): void
    {
        self::page($id);
        Database::get()->delete('booking_pages', 'id = :id', ['id' => $id]);
        Audit::log('booking.page_deleted', ['id' => $id]);
    }

    public static function pagePublic(array $p): array
    {
        return [
            'id' => (int) $p['id'], 'token' => $p['token'], 'title' => $p['title'], 'description' => (string) $p['description'],
            'duration_min' => (int) $p['duration_min'], 'days_ahead' => (int) $p['days_ahead'],
            'day_start' => (int) $p['day_start'], 'day_end' => (int) $p['day_end'], 'weekdays' => $p['weekdays'],
            'location' => $p['location'], 'account_id' => (int) $p['account_id'],
            'auto_confirm' => (bool) $p['auto_confirm'], 'enabled' => (bool) $p['enabled'],
            'buffer_min' => (int) ($p['buffer_min'] ?? 15), 'notice_hours' => (int) ($p['notice_hours'] ?? 1),
            'max_per_day' => (int) ($p['max_per_day'] ?? 0), 'lang' => (string) ($p['lang'] ?? 'auto'),
        ];
    }

    // ------------------------------------------------------------------ Freie Zeiten

    /** @return list<array{start: string, end: string}> UTC */
    /**
     * Angefragte Zeit unter den freien Zeiten suchen. Fünf Minuten Nachsicht beim Mindestvorlauf:
     * Wer eine angezeigte Zeit wählt und das Formular ausfüllt, soll nicht knapp an der Grenze scheitern.
     */
    private static function matchSlot(array $page, string $start, ?int $now = null): ?array
    {
        $now ??= time();
        $ts = strtotime($start);
        if ($ts === false || $ts <= $now) {
            return null;
        }
        foreach (self::slots($page, $now - 300) as $s) {
            if (strtotime($s['start']) === $ts) {
                return $s;
            }
        }
        return null;
    }

    public static function slots(array $page, ?int $now = null): array
    {
        $slots = Calendar::freeSlots((int) $page['duration_min'], (int) $page['days_ahead'], 500, (int) $page['day_start'], (int) $page['day_end'],
            null, $now, 100, null, false, (string) $page['weekdays'], true, (int) ($page['buffer_min'] ?? 15), (int) ($page['notice_hours'] ?? 1) * 60);
        $max = (int) ($page['max_per_day'] ?? 0);
        if ($max <= 0 || !$slots) {
            return $slots;
        }
        // Höchstzahl pro Tag: bestehende Buchungen dieser Seite zählen (lokaler Tag)
        $tz = new \DateTimeZone(Calendar::timezone());
        $day = static fn (string $utc): string => (new \DateTimeImmutable($utc . (str_ends_with($utc, 'Z') ? '' : ' UTC')))->setTimezone($tz)->format('Y-m-d');
        $count = [];
        foreach (Database::get()->all("SELECT start_at FROM #__bookings WHERE page_id = :p AND status IN ('requested', 'confirmed') AND end_at > :now",
            ['p' => (int) $page['id'], 'now' => gmdate('Y-m-d H:i:s', $now ?? time())]) as $b) {
            $k = $day((string) $b['start_at']);
            $count[$k] = ($count[$k] ?? 0) + 1;
        }
        return array_values(array_filter($slots, static fn ($s) => ($count[$day($s['start'])] ?? 0) < $max));
    }

    // ------------------------------------------------------------------ Anfragen

    /**
     * Anfrage über die öffentliche Seite.
     * @return array{status: string, start: string, end: string}
     */
    public static function request(array $page, string $start, string $name, string $email, string $note, string $ip, string $manageBase = ''): array
    {
        $name = trim((string) preg_replace('/[\r\n\t]+/', ' ', $name));
        $email = strtolower(trim($email));
        $note = trim($note);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new \InvalidArgumentException('Bitte Ihren Namen angeben.');
        }
        if (!AddressParser::isValidEmail($email) || strlen($email) > 254) {
            throw new \InvalidArgumentException('Bitte eine gültige E-Mail-Adresse angeben.');
        }
        if (mb_strlen($note) > 2000) {
            throw new \InvalidArgumentException('Die Nachricht ist zu lang.');
        }
        $db = Database::get();
        $ipHash = substr(hash('sha256', 'booking|' . $ip), 0, 16);
        $since = gmdate('Y-m-d H:i:s', time() - 3600);
        if ((int) $db->value("SELECT COUNT(*) FROM #__bookings WHERE ip_hash = :h AND status <> 'confirmed' AND created_at > :s", ['h' => $ipHash, 's' => $since]) >= self::MAX_PER_IP_HOUR) {
            throw new \InvalidArgumentException('Zu viele Anfragen in kurzer Zeit. Bitte später erneut versuchen.');
        }
        if ((int) $db->value("SELECT COUNT(*) FROM #__bookings WHERE status = 'requested'") >= self::MAX_OPEN) {
            throw new \InvalidArgumentException('Zurzeit sind sehr viele Anfragen offen. Bitte später erneut versuchen.');
        }

        // Zwei gleichzeitige Buchungen desselben Zeitraums verhindern
        $db->value("SELECT GET_LOCK(CONCAT(DATABASE(), '.mmc_booking'), 10)");
        try {
            $slot = self::matchSlot($page, $start);
            if ($slot === null) {
                throw new \InvalidArgumentException('Dieser Termin ist leider nicht mehr frei. Bitte einen anderen wählen.');
            }
            $guestToken = bin2hex(random_bytes(16));
            $desc = "Gebucht über die Seite „{$page['title']}“.\nName: {$name}\nE-Mail: {$email}" . ($note !== '' ? "\n\nNachricht:\n{$note}" : '')
                . ($manageBase !== '' ? "\n\n" . self::t($page, 'Absagen oder verschieben:') . ' ' . $manageBase . $guestToken : '');
            $ev = Calendar::save([
                'account_id' => (int) $page['account_id'],
                'summary' => mb_substr($page['title'] . ': ' . $name, 0, 300),
                'start' => $slot['start'], 'end' => $slot['end'],
                'location' => (string) $page['location'],
                'description' => $desc,
            ]);
            $eventId = (int) $ev['event']['id'];
            $db->update('events', ['status' => 'TENTATIVE'], 'id = :id', ['id' => $eventId]);
            $id = $db->insert('bookings', [
                'page_id' => (int) $page['id'], 'event_id' => $eventId,
                'start_at' => gmdate('Y-m-d H:i:s', strtotime($slot['start'])), 'end_at' => gmdate('Y-m-d H:i:s', strtotime($slot['end'])),
                'name' => mb_substr($name, 0, 200), 'email' => $email, 'note' => mb_substr($note, 0, 2000),
                'status' => 'requested', 'ip_hash' => $ipHash, 'created_at' => $db->now(), 'guest_token' => $guestToken,
            ]);
        } finally {
            $db->value("SELECT RELEASE_LOCK(CONCAT(DATABASE(), '.mmc_booking'))");
        }
        Audit::log('booking.requested', ['id' => $id, 'page' => (int) $page['id']], 'Buchungsseite');
        $status = 'requested';
        if ((int) $page['auto_confirm']) {
            try {
                self::confirm($id, 'Buchungsseite');
                $status = 'confirmed';
            } catch (\Throwable $e) {
                \App\Core\Log::exception($e, 'Buchung sofort bestätigen');
            }
        }
        try {
            Push::sendAll([
                'title' => $status === 'confirmed' ? 'Neuer Termin gebucht' : 'Neue Terminanfrage',
                'body' => $name . ' · ' . Calendar::when(Calendar::findOrFail($eventId), true),
                'url' => '#/settings/booking',
                'tag' => 'booking-' . $id,
            ]);
        } catch (\Throwable) {
        }
        return ['status' => $status, 'start' => $slot['start'], 'end' => $slot['end'], 'guest_token' => $guestToken];
    }

    // ------------------------------------------------------------------ Gäste: absagen, verschieben

    /** Buchung über den Link des Gastes: [Buchung, Seite] oder null. */
    public static function byGuestToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }
        $b = Database::get()->one('SELECT * FROM #__bookings WHERE guest_token = :t', ['t' => $token]);
        if ($b === null) {
            return null;
        }
        $p = Database::get()->one('SELECT * FROM #__booking_pages WHERE id = :id', ['id' => (int) $b['page_id']]);
        return $p !== null ? [$b, $p] : null;
    }

    /** Kann der Gast noch etwas ändern? (offen oder bestätigt und noch nicht begonnen) */
    public static function guestCanChange(array $b): bool
    {
        return in_array($b['status'], ['requested', 'confirmed'], true) && strtotime($b['start_at'] . ' UTC') > time();
    }

    /**
     * Der Gast sagt ab. War der Termin bestätigt, bekommt er die Absage als Kalenderdatei –
     * an dieselbe Adresse, an die schon die Einladung ging; sonst geht keine Mail hinaus.
     */
    public static function guestCancel(array $b): void
    {
        if (!self::guestCanChange($b)) {
            throw new \InvalidArgumentException('Dieser Termin lässt sich nicht mehr absagen.');
        }
        if ($b['event_id'] && Calendar::find((int) $b['event_id']) !== null) {
            Calendar::remove((int) $b['event_id'], $b['status'] === 'confirmed');
        }
        Database::get()->update('bookings', ['status' => 'cancelled', 'event_id' => null], 'id = :id', ['id' => (int) $b['id']]);
        Audit::log('booking.cancelled', ['id' => (int) $b['id']], 'Gast');
        self::notifyOwner('Termin abgesagt', $b['name'] . ' · ' . self::whenUtc((string) $b['start_at'], (string) $b['end_at']), (int) $b['id']);
    }

    /**
     * Der Gast wählt eine andere Zeit. Ohne „sofort bestätigen“ wird daraus wieder eine Anfrage,
     * die der Nutzer bestätigt – mit „sofort bestätigen“ geht die geänderte Einladung direkt hinaus.
     */
    public static function guestMove(array $b, array $page, string $start): array
    {
        if (!self::guestCanChange($b)) {
            throw new \InvalidArgumentException('Dieser Termin lässt sich nicht mehr verschieben.');
        }
        if ((int) $b['moves'] >= self::MAX_MOVES) {
            throw new \InvalidArgumentException('Der Termin wurde schon mehrmals verschoben. Bitte melden Sie sich direkt.');
        }
        $event = $b['event_id'] ? Calendar::find((int) $b['event_id']) : null;
        if ($event === null) {
            throw new \InvalidArgumentException('Dieser Termin lässt sich nicht mehr verschieben.');
        }
        $db = Database::get();
        $db->value("SELECT GET_LOCK(CONCAT(DATABASE(), '.mmc_booking'), 10)");
        try {
            $slot = self::matchSlot($page, $start);
            if ($slot === null) {
                throw new \InvalidArgumentException('Dieser Termin ist leider nicht mehr frei. Bitte einen anderen wählen.');
            }
            $confirmed = $b['status'] === 'confirmed';
            $keep = $confirmed && (int) $page['auto_confirm'];
            Calendar::save([
                'account_id' => (int) $event['account_id'],
                'summary' => $event['summary'], 'location' => $event['location'], 'description' => $event['description'],
                'start' => $slot['start'], 'end' => $slot['end'],
                'attendees' => $confirmed ? [['email' => $b['email'], 'name' => $b['name']]] : [],
                'notify' => $keep,
            ], (int) $event['id']);
            if (!$keep) {
                $db->update('events', ['status' => 'TENTATIVE'], 'id = :id', ['id' => (int) $event['id']]);
            }
            $db->update('bookings', [
                'start_at' => gmdate('Y-m-d H:i:s', strtotime($slot['start'])), 'end_at' => gmdate('Y-m-d H:i:s', strtotime($slot['end'])),
                'status' => $keep ? 'confirmed' : 'requested', 'moves' => (int) $b['moves'] + 1,
            ], 'id = :id', ['id' => (int) $b['id']]);
        } finally {
            $db->value("SELECT RELEASE_LOCK(CONCAT(DATABASE(), '.mmc_booking'))");
        }
        Audit::log('booking.moved', ['id' => (int) $b['id']], 'Gast');
        self::notifyOwner($keep ? 'Termin verschoben' : 'Terminanfrage verschoben', $b['name'] . ' · ' . self::whenUtc($slot['start'], $slot['end']), (int) $b['id']);
        return ['status' => $keep ? 'confirmed' : 'requested', 'start' => $slot['start'], 'end' => $slot['end'], 'guest_token' => $b['guest_token']];
    }

    /** Kalenderdatei zum Eintragen beim Gast (vorläufig, solange nicht bestätigt). */
    public static function guestIcs(array $b, array $page, string $organizerName): string
    {
        $event = $b['event_id'] ? Calendar::find((int) $b['event_id']) : null;
        $acc = Accounts::find((int) $page['account_id']);
        return Ics::build('PUBLISH', [
            'uid' => $event['uid'] ?? ('booking-' . $b['id'] . '@multimailclient'),
            'summary' => $page['title'] . ($organizerName !== '' ? ' – ' . $organizerName : ''),
            'location' => (string) $page['location'],
            'description' => (string) $page['description'],
            'start' => gmdate('Y-m-d\TH:i:s\Z', strtotime($b['start_at'] . ' UTC')),
            'end' => gmdate('Y-m-d\TH:i:s\Z', strtotime($b['end_at'] . ' UTC')),
            'sequence' => (int) ($event['sequence'] ?? 0),
            'status' => $b['status'] === 'confirmed' ? 'CONFIRMED' : 'TENTATIVE',
            'organizer' => $acc !== null ? ['email' => $acc['email'], 'name' => $organizerName] : [],
            'attendees' => [],
        ]);
    }

    private static function whenUtc(string $start, string $end): string
    {
        $s = strtotime($start . (str_contains($start, 'T') ? '' : ' UTC'));
        $e = strtotime($end . (str_contains($end, 'T') ? '' : ' UTC'));
        $tz = new \DateTimeZone(Calendar::timezone());
        return (new \DateTimeImmutable('@' . $s))->setTimezone($tz)->format('d.m.Y H:i') . '–' . (new \DateTimeImmutable('@' . $e))->setTimezone($tz)->format('H:i');
    }

    private static function notifyOwner(string $title, string $body, int $id): void
    {
        try {
            Push::sendAll(['title' => $title, 'body' => $body, 'url' => '#/settings/booking', 'tag' => 'booking-' . $id]);
        } catch (\Throwable) {
        }
    }

    /** Ein Satz in der Sprache der Seite (für Text, den der Gast in der Einladung liest). */
    private static function t(array $page, string $de): string
    {
        $en = ['Absagen oder verschieben:' => 'Cancel or reschedule:'];
        return ($page['lang'] ?? 'auto') === 'en' ? ($en[$de] ?? $de) : $de;
    }

    /** Bestätigen: Termin festmachen und die Einladung an die anfragende Person schicken. */
    public static function confirm(int $id, string $actor = ''): array
    {
        $db = Database::get();
        $b = self::booking($id);
        if ($b['status'] !== 'requested') {
            throw new \InvalidArgumentException('Diese Anfrage ist schon erledigt.');
        }
        $event = $b['event_id'] ? Calendar::find((int) $b['event_id']) : null;
        if ($event === null) {
            throw new \InvalidArgumentException('Der vorläufige Termin wurde im Kalender gelöscht. Bitte die Anfrage ablehnen.');
        }
        $res = Calendar::save([
            'account_id' => (int) $event['account_id'],
            'summary' => $event['summary'], 'location' => $event['location'], 'description' => $event['description'],
            'start' => gmdate('Y-m-d\TH:i:s\Z', strtotime($event['start_at'] . ' UTC')),
            'end' => gmdate('Y-m-d\TH:i:s\Z', strtotime($event['end_at'] . ' UTC')),
            'attendees' => [['email' => $b['email'], 'name' => $b['name']]],
            'notify' => true,
        ], (int) $event['id']);
        $db->update('bookings', ['status' => 'confirmed'], 'id = :id', ['id' => $id]);
        Audit::log('booking.confirmed', ['id' => $id, 'sent' => $res['sent']], $actor !== '' ? $actor : null);
        return self::bookingPublic(self::booking($id)) + ['sent' => $res['sent']];
    }

    /** Ablehnen: vorläufigen Termin entfernen. Es geht keine Mail hinaus. */
    public static function decline(int $id): array
    {
        $b = self::booking($id);
        if ($b['status'] !== 'requested') {
            throw new \InvalidArgumentException('Diese Anfrage ist schon erledigt.');
        }
        if ($b['event_id'] && Calendar::find((int) $b['event_id']) !== null) {
            Calendar::remove((int) $b['event_id'], false);
        }
        Database::get()->update('bookings', ['status' => 'declined', 'event_id' => null], 'id = :id', ['id' => $id]);
        Audit::log('booking.declined', ['id' => $id]);
        return self::bookingPublic(self::booking($id));
    }

    public static function booking(int $id): array
    {
        $b = Database::get()->one('SELECT * FROM #__bookings WHERE id = :id', ['id' => $id]);
        if ($b === null) {
            throw new \InvalidArgumentException('Anfrage nicht gefunden.');
        }
        return $b;
    }

    /** Offene Anfragen und anstehende Buchungen für die Übersicht. */
    public static function bookings(): array
    {
        $rows = Database::get()->all(
            "SELECT b.*, p.title AS page_title FROM #__bookings b LEFT JOIN #__booking_pages p ON p.id = b.page_id
             WHERE b.status = 'requested' OR (b.status = 'confirmed' AND b.end_at > :now) ORDER BY b.status = 'requested' DESC, b.start_at LIMIT 100",
            ['now' => gmdate('Y-m-d H:i:s')]
        );
        return array_map([self::class, 'bookingPublic'], $rows);
    }

    public static function openCount(): int
    {
        try {
            return (int) Database::get()->value("SELECT COUNT(*) FROM #__bookings WHERE status = 'requested' AND end_at > :now", ['now' => gmdate('Y-m-d H:i:s')]);
        } catch (\Throwable) {
            return 0;
        }
    }

    public static function bookingPublic(array $b): array
    {
        return [
            'id' => (int) $b['id'], 'page_id' => (int) $b['page_id'], 'page_title' => (string) ($b['page_title'] ?? ''),
            'event_id' => $b['event_id'] !== null ? (int) $b['event_id'] : null,
            'start' => gmdate('Y-m-d\TH:i:s\Z', strtotime($b['start_at'] . ' UTC')), 'end' => gmdate('Y-m-d\TH:i:s\Z', strtotime($b['end_at'] . ' UTC')),
            'name' => $b['name'], 'email' => $b['email'], 'note' => (string) $b['note'], 'status' => $b['status'],
        ];
    }
}
