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

    // ------------------------------------------------------------------ Seiten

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
        ];
    }

    // ------------------------------------------------------------------ Freie Zeiten

    /** @return list<array{start: string, end: string}> UTC */
    public static function slots(array $page, ?int $now = null): array
    {
        return Calendar::freeSlots((int) $page['duration_min'], (int) $page['days_ahead'], 500, (int) $page['day_start'], (int) $page['day_end'],
            null, $now, 100, null, false, (string) $page['weekdays'], true);
    }

    // ------------------------------------------------------------------ Anfragen

    /**
     * Anfrage über die öffentliche Seite.
     * @return array{status: string, start: string, end: string}
     */
    public static function request(array $page, string $start, string $name, string $email, string $note, string $ip): array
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
            $ts = strtotime($start);
            $slot = null;
            foreach (self::slots($page) as $s) {
                if ($ts !== false && strtotime($s['start']) === $ts) {
                    $slot = $s;
                    break;
                }
            }
            if ($slot === null) {
                throw new \InvalidArgumentException('Dieser Termin ist leider nicht mehr frei. Bitte einen anderen wählen.');
            }
            $desc = "Gebucht über die Seite „{$page['title']}“.\nName: {$name}\nE-Mail: {$email}" . ($note !== '' ? "\n\nNachricht:\n{$note}" : '');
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
                'status' => 'requested', 'ip_hash' => $ipHash, 'created_at' => $db->now(),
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
        return ['status' => $status, 'start' => $slot['start'], 'end' => $slot['end']];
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
