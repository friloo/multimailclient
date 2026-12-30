<?php
declare(strict_types=1);

namespace App\Http;

use App\Calendar\Booking;
use App\Calendar\Calendar;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\View;
use App\Mail\Accounts;

/** Terminbuchung: öffentliche Seite /book/{token} und Verwaltung in den Einstellungen. */
final class BookingController
{
    // ------------------------------------------------------------------ Öffentlich (ohne Anmeldung)

    public function show(Request $req): Response
    {
        $page = Booking::byToken((string) $req->param('token'));
        if ($page === null) {
            return self::page($req, 'Buchungsseite nicht gefunden', ['message' => 'Diese Buchungsseite gibt es nicht (mehr). Bitte fragen Sie nach einem neuen Link.'], 404);
        }
        $slots = Booking::slots($page);
        $chosen = null;
        $t = (string) ($req->query['t'] ?? '');
        if ($t !== '') {
            foreach ($slots as $s) {
                if ($s['start'] === $t) {
                    $chosen = $s;
                }
            }
        }
        return self::page($req, $page['title'], [
            'page' => $page, 'owner' => self::owner($page), 'days' => self::byDay($slots), 'chosen' => $chosen,
            'gone' => $t !== '' && $chosen === null, 'form' => self::formToken((string) $page['token']), 'values' => [],
        ]);
    }

    public function submit(Request $req): Response
    {
        $page = Booking::byToken((string) $req->param('token'));
        if ($page === null) {
            return self::page($req, 'Buchungsseite nicht gefunden', ['message' => 'Diese Buchungsseite gibt es nicht (mehr).'], 404);
        }
        $start = (string) $req->input('start', '');
        $values = ['name' => (string) $req->input('name', ''), 'email' => (string) $req->input('email', ''), 'note' => (string) $req->input('note', '')];
        $error = null;
        // Einfache Schutzschicht gegen Formular-Roboter: verstecktes Feld muss leer bleiben,
        // und zwischen Aufruf und Absenden müssen ein paar Sekunden liegen (signiert, ohne Sitzung).
        if ((string) $req->input('website', '') !== '' || !self::checkFormToken((string) $page['token'], (string) $req->input('form', ''))) {
            $error = 'Die Seite war zu lange offen oder das Formular ist ungültig. Bitte noch einmal versuchen.';
        } else {
            try {
                $res = Booking::request($page, $start, $values['name'], $values['email'], $values['note'], $req->ip());
                return self::page($req, $page['title'], ['page' => $page, 'owner' => self::owner($page), 'done' => $res,
                    'when' => self::when($res['start'], $res['end'])]);
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }
        $slots = Booking::slots($page);
        $chosen = null;
        foreach ($slots as $s) {
            if ($s['start'] === $start) {
                $chosen = $s;
            }
        }
        return self::page($req, $page['title'], [
            'page' => $page, 'owner' => self::owner($page), 'days' => self::byDay($slots), 'chosen' => $chosen, 'gone' => $chosen === null,
            'form' => self::formToken((string) $page['token']), 'values' => $values, 'error' => $error,
        ], 422);
    }

    private static function page(Request $req, string $title, array $vars, int $status = 200): Response
    {
        $html = View::render('book', $vars + ['title' => $title, 'base' => $req->basePath, 'self' => $req->basePath . '/book/' . $req->param('token')], null);
        return Response::html($html, $status)
            ->header('Cache-Control', 'no-store')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    private static function owner(array $page): string
    {
        $acc = Accounts::find((int) $page['account_id']);
        if ($acc === null) {
            return '';
        }
        return trim((string) ($acc['display_name'] ?: $acc['name']));
    }

    /** Freie Zeiten nach Tag (lokale Zeit) gruppiert. */
    private static function byDay(array $slots): array
    {
        $tz = new \DateTimeZone(Calendar::timezone());
        $names = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];
        $months = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
        $out = [];
        foreach ($slots as $s) {
            $d = (new \DateTimeImmutable($s['start']))->setTimezone($tz);
            $key = $d->format('Y-m-d');
            $out[$key] ??= ['label' => $names[(int) $d->format('N') - 1] . ', ' . $d->format('j') . '. ' . $months[(int) $d->format('n') - 1], 'times' => []];
            $out[$key]['times'][] = ['start' => $s['start'], 'label' => $d->format('H:i')];
        }
        return array_values($out);
    }

    public static function when(string $start, string $end): string
    {
        $tz = new \DateTimeZone(Calendar::timezone());
        $names = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];
        $s = (new \DateTimeImmutable($start))->setTimezone($tz);
        $e = (new \DateTimeImmutable($end))->setTimezone($tz);
        return $names[(int) $s->format('N') - 1] . ', ' . $s->format('d.m.Y') . ', ' . $s->format('H:i') . '–' . $e->format('H:i') . ' Uhr';
    }

    private static function secret(): string
    {
        $secret = (string) Settings::get('booking_secret', '');
        if (strlen($secret) < 32) {
            $secret = bin2hex(random_bytes(32));
            Settings::set('booking_secret', $secret);
        }
        return $secret;
    }

    public static function formToken(string $token, ?int $now = null): string
    {
        $ts = $now ?? time();
        return $ts . '.' . substr(hash_hmac('sha256', $token . '|' . $ts, self::secret()), 0, 32);
    }

    public static function checkFormToken(string $token, string $form, ?int $now = null): bool
    {
        if (!preg_match('/^(\d{9,12})\.([a-f0-9]{32})$/', $form, $m)) {
            return false;
        }
        $age = ($now ?? time()) - (int) $m[1];
        return $age >= 3 && $age <= 4 * 3600
            && hash_equals(substr(hash_hmac('sha256', $token . '|' . $m[1], self::secret()), 0, 32), $m[2]);
    }

    // ------------------------------------------------------------------ Verwaltung (angemeldet)

    public function index(Request $req): Response
    {
        return Response::json(['pages' => Booking::pages(), 'bookings' => Booking::bookings(), 'base_url' => $req->baseUrl() . '/book/', 'timezone' => Calendar::timezone()]);
    }

    public function savePage(Request $req): Response
    {
        $id = $req->param('id');
        Booking::savePage($req->all(), $id !== null ? (int) $id : null);
        return $this->index($req);
    }

    public function renew(Request $req): Response
    {
        Booking::renewToken((int) $req->param('id'));
        return $this->index($req);
    }

    public function deletePage(Request $req): Response
    {
        Booking::deletePage((int) $req->param('id'));
        return $this->index($req);
    }

    public function confirm(Request $req): Response
    {
        $r = Booking::confirm((int) $req->param('id'));
        return Response::json(['sent' => $r['sent']] + json_decode((string) $this->index($req)->body(), true));
    }

    public function decline(Request $req): Response
    {
        Booking::decline((int) $req->param('id'));
        return $this->index($req);
    }
}
