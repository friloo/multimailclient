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

    /** Texte der öffentlichen Seiten auf Englisch (Deutsch ist der Schlüssel). */
    private const EN = [
        'Buchungsseite nicht gefunden' => 'Booking page not found',
        'Diese Buchungsseite gibt es nicht (mehr). Bitte fragen Sie nach einem neuen Link.' => 'This booking page does not exist (any more). Please ask for a new link.',
        'Diese Buchungsseite gibt es nicht (mehr).' => 'This booking page does not exist (any more).',
        'Termin nicht gefunden' => 'Appointment not found',
        'Diesen Link gibt es nicht (mehr).' => 'This link does not exist (any more).',
        'Minuten' => 'minutes',
        'Termin gebucht' => 'Appointment booked',
        'Sie bekommen gleich eine Einladung per E-Mail, die Sie in Ihren Kalender übernehmen können.' => 'You will shortly receive an invitation by email that you can add to your calendar.',
        'Anfrage gesendet' => 'Request sent',
        'Der Termin ist für Sie vorgemerkt. Sobald er bestätigt ist, bekommen Sie eine Einladung per E-Mail.' => 'The time is reserved for you. Once it is confirmed, you will receive an invitation by email.',
        'Diesen Link sollten Sie aufheben – damit können Sie den Termin absagen oder verschieben:' => 'Keep this link – you can use it to cancel or reschedule the appointment:',
        'In den Kalender eintragen (.ics)' => 'Add to calendar (.ics)',
        'andere Zeit wählen' => 'choose another time',
        'Website' => 'Website',
        'Ihr Name' => 'Your name',
        'Ihre E-Mail-Adresse' => 'Your email address',
        'Worum geht es?' => 'What is it about?',
        '(freiwillig)' => '(optional)',
        'Termin buchen' => 'Book appointment',
        'Termin anfragen' => 'Request appointment',
        'Diese Zeit ist leider nicht mehr frei. Bitte eine andere wählen.' => 'Sorry, this time is no longer available. Please choose another one.',
        'Zurzeit sind keine Termine frei. Bitte später noch einmal vorbeischauen.' => 'There are no free times at the moment. Please check again later.',
        'Zeit wählen' => 'Choose a time',
        'Zeiten in' => 'Times in',
        'In Klammern: Ihre Ortszeit' => 'In brackets: your local time',
        'Ihr Termin' => 'Your appointment',
        'Bestätigt' => 'Confirmed',
        'Wartet auf Bestätigung' => 'Waiting for confirmation',
        'Abgesagt' => 'Cancelled',
        'Abgelehnt' => 'Declined',
        'Termin absagen' => 'Cancel appointment',
        'Anderen Termin wählen' => 'Choose another time',
        'Neue Zeit wählen' => 'Choose a new time',
        'Auf diese Zeit verschieben' => 'Move to this time',
        'zurück' => 'back',
        'Der Termin ist abgesagt.' => 'The appointment has been cancelled.',
        'Der Termin wurde verschoben.' => 'The appointment has been moved.',
        'Die neue Zeit muss noch bestätigt werden. Sie bekommen dann eine Einladung per E-Mail.' => 'The new time still needs to be confirmed. You will then receive an invitation by email.',
        'Diesen Termin können Sie hier nicht mehr ändern.' => 'This appointment can no longer be changed here.',
        'Wirklich absagen?' => 'Really cancel?',
        'Ja, absagen' => 'Yes, cancel',
        'Die Seite war zu lange offen oder das Formular ist ungültig. Bitte noch einmal versuchen.' => 'The page was open too long or the form is invalid. Please try again.',
        'Bitte Ihren Namen angeben.' => 'Please enter your name.',
        'Bitte eine gültige E-Mail-Adresse angeben.' => 'Please enter a valid email address.',
        'Die Nachricht ist zu lang.' => 'The message is too long.',
        'Zu viele Anfragen in kurzer Zeit. Bitte später erneut versuchen.' => 'Too many requests in a short time. Please try again later.',
        'Zurzeit sind sehr viele Anfragen offen. Bitte später erneut versuchen.' => 'There are a lot of open requests right now. Please try again later.',
        'Dieser Termin ist leider nicht mehr frei. Bitte einen anderen wählen.' => 'Sorry, this time is no longer available. Please choose another one.',
        'Dieser Termin lässt sich nicht mehr absagen.' => 'This appointment can no longer be cancelled.',
        'Dieser Termin lässt sich nicht mehr verschieben.' => 'This appointment can no longer be moved.',
        'Der Termin wurde schon mehrmals verschoben. Bitte melden Sie sich direkt.' => 'The appointment has already been moved several times. Please get in touch directly.',
    ];

    public function show(Request $req): Response
    {
        $page = Booking::byToken((string) $req->param('token'));
        if ($page === null) {
            return self::notFound($req, 'Diese Buchungsseite gibt es nicht (mehr). Bitte fragen Sie nach einem neuen Link.');
        }
        $slots = Booking::slots($page);
        $t = (string) ($req->query['t'] ?? '');
        $chosen = self::pick($slots, $t);
        return self::page($req, $page, $page['title'], [
            'days' => self::byDay($slots, self::lang($req, $page)), 'chosen' => $chosen,
            'gone' => $t !== '' && $chosen === null, 'form' => self::formToken((string) $page['token']), 'values' => [],
        ]);
    }

    public function submit(Request $req): Response
    {
        $page = Booking::byToken((string) $req->param('token'));
        if ($page === null) {
            return self::notFound($req, 'Diese Buchungsseite gibt es nicht (mehr).');
        }
        $lang = self::lang($req, $page);
        $start = (string) $req->input('start', '');
        $values = ['name' => (string) $req->input('name', ''), 'email' => (string) $req->input('email', ''), 'note' => (string) $req->input('note', '')];
        $error = null;
        // Einfache Schutzschicht gegen Formular-Roboter: verstecktes Feld muss leer bleiben,
        // und zwischen Aufruf und Absenden müssen ein paar Sekunden liegen (signiert, ohne Sitzung).
        if ((string) $req->input('website', '') !== '' || !self::checkFormToken((string) $page['token'], (string) $req->input('form', ''))) {
            $error = 'Die Seite war zu lange offen oder das Formular ist ungültig. Bitte noch einmal versuchen.';
        } else {
            try {
                $res = Booking::request($page, $start, $values['name'], $values['email'], $values['note'], $req->ip(), $req->baseUrl() . '/book/m/');
                return self::page($req, $page, $page['title'], ['done' => $res, 'when' => self::when($res['start'], $res['end'], $lang),
                    'manage' => $req->baseUrl() . '/book/m/' . $res['guest_token']]);
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }
        $slots = Booking::slots($page);
        $chosen = self::pick($slots, $start);
        return self::page($req, $page, $page['title'], [
            'days' => self::byDay($slots, $lang), 'chosen' => $chosen, 'gone' => $chosen === null,
            'form' => self::formToken((string) $page['token']), 'values' => $values, 'error' => $error,
        ], 422);
    }

    /** Seite des Gastes: Termin ansehen, absagen, verschieben. */
    public function manage(Request $req): Response
    {
        $found = Booking::byGuestToken((string) $req->param('guest'));
        if ($found === null) {
            return self::notFound($req, 'Diesen Link gibt es nicht (mehr).', 'Termin nicht gefunden');
        }
        [$b, $page] = $found;
        return self::managePage($req, $b, $page);
    }

    public function manageSubmit(Request $req): Response
    {
        $found = Booking::byGuestToken((string) $req->param('guest'));
        if ($found === null) {
            return self::notFound($req, 'Diesen Link gibt es nicht (mehr).', 'Termin nicht gefunden');
        }
        [$b, $page] = $found;
        $error = null;
        $notice = null;
        if (!self::checkFormToken((string) $b['guest_token'], (string) $req->input('form', ''), null, 0)) {
            $error = 'Die Seite war zu lange offen oder das Formular ist ungültig. Bitte noch einmal versuchen.';
        } else {
            try {
                if ($req->input('action') === 'cancel') {
                    Booking::guestCancel($b);
                    $notice = 'Der Termin ist abgesagt.';
                } else {
                    $res = Booking::guestMove($b, $page, (string) $req->input('start', ''));
                    $notice = $res['status'] === 'confirmed' ? 'Der Termin wurde verschoben.'
                        : 'Die neue Zeit muss noch bestätigt werden. Sie bekommen dann eine Einladung per E-Mail.';
                }
                [$b, $page] = Booking::byGuestToken((string) $b['guest_token']);
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }
        return self::managePage($req, $b, $page, $error, $notice, $error !== null ? 422 : 200);
    }

    public function guestIcs(Request $req): Response
    {
        $found = Booking::byGuestToken((string) $req->param('guest'));
        if ($found === null || !in_array($found[0]['status'], ['requested', 'confirmed'], true)) {
            return Response::error('Nicht gefunden.', 404);
        }
        [$b, $page] = $found;
        return new Response(Booking::guestIcs($b, $page, self::owner($page)), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => Response::disposition('attachment', 'termin.ics'),
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    private static function managePage(Request $req, array $b, array $page, ?string $error = null, ?string $notice = null, int $status = 200): Response
    {
        $lang = self::lang($req, $page);
        $can = Booking::guestCanChange($b);
        $t = (string) ($req->query['t'] ?? '');
        $moving = $can && ($req->query['move'] ?? '') === '1';
        $slots = $moving ? Booking::slots($page) : [];
        return self::page($req, $page, $page['title'], [
            'manageView' => true, 'booking' => $b, 'can' => $can, 'moving' => $moving,
            'when' => self::when(gmdate('c', strtotime($b['start_at'] . ' UTC')), gmdate('c', strtotime($b['end_at'] . ' UTC')), $lang),
            'days' => self::byDay($slots, $lang), 'chosen' => $moving ? self::pick($slots, $t) : null, 'gone' => $moving && $t !== '' && self::pick($slots, $t) === null,
            'form' => self::formToken((string) $b['guest_token']), 'error' => $error, 'notice' => $notice,
            'self' => $req->basePath . '/book/m/' . $b['guest_token'],
        ], $status);
    }

    private static function pick(array $slots, string $t): ?array
    {
        if ($t === '') {
            return null;
        }
        foreach ($slots as $s) {
            if ($s['start'] === $t) {
                return $s;
            }
        }
        return null;
    }

    private static function notFound(Request $req, string $message, string $title = 'Buchungsseite nicht gefunden'): Response
    {
        $lang = self::acceptLang($req);
        $html = View::render('book', ['page' => null, 'title' => self::tr($title, $lang), 'message' => self::tr($message, $lang), 'base' => $req->basePath,
            'self' => '', 'lang' => $lang, 'L' => static fn (string $s) => self::tr($s, $lang)], null);
        return Response::html($html, 404)->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    private static function page(Request $req, array $page, string $title, array $vars, int $status = 200): Response
    {
        $lang = self::lang($req, $page);
        $L = static fn (string $s) => self::tr($s, $lang);
        if (isset($vars['error'])) {
            $vars['error'] = $L((string) $vars['error']);
        }
        if (isset($vars['notice'])) {
            $vars['notice'] = $L((string) $vars['notice']);
        }
        $tz = new \DateTimeZone(Calendar::timezone());
        $html = View::render('book', $vars + [
            'page' => $page, 'owner' => self::owner($page), 'title' => $title, 'base' => $req->basePath,
            'self' => $req->basePath . '/book/' . $req->param('token'), 'lang' => $lang, 'L' => $L,
            'tz' => $tz->getName(), 'tzOffset' => (new \DateTimeImmutable('now', $tz))->format('P'),
        ], null);
        return Response::html($html, $status)
            ->header('Cache-Control', 'no-store')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /** Sprache der öffentlichen Seite: fest eingestellt oder nach Browser (Deutsch, sonst Englisch). */
    public static function lang(Request $req, array $page): string
    {
        $l = (string) ($page['lang'] ?? 'auto');
        return in_array($l, ['de', 'en'], true) ? $l : self::acceptLang($req);
    }

    private static function acceptLang(Request $req): string
    {
        $h = strtolower(trim((string) $req->header('Accept-Language', '')));
        if ($h === '') {
            return 'de';
        }
        return str_starts_with($h, 'de') ? 'de' : 'en';
    }

    public static function tr(string $de, string $lang): string
    {
        return $lang === 'en' ? (self::EN[$de] ?? $de) : $de;
    }

    private static function owner(array $page): string
    {
        $acc = Accounts::find((int) $page['account_id']);
        if ($acc === null) {
            return '';
        }
        return trim((string) ($acc['display_name'] ?: $acc['name']));
    }

    private const DAYS = ['de' => ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'],
        'en' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']];
    private const MONTHS = ['de' => ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'],
        'en' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']];

    /** Freie Zeiten nach Tag (lokale Zeit) gruppiert. */
    private static function byDay(array $slots, string $lang = 'de'): array
    {
        $tz = new \DateTimeZone(Calendar::timezone());
        $lang = $lang === 'en' ? 'en' : 'de';
        $out = [];
        foreach ($slots as $s) {
            $d = (new \DateTimeImmutable($s['start']))->setTimezone($tz);
            $key = $d->format('Y-m-d');
            $name = self::DAYS[$lang][(int) $d->format('N') - 1];
            $month = self::MONTHS[$lang][(int) $d->format('n') - 1];
            $out[$key] ??= ['label' => $lang === 'en' ? "{$name}, {$month} {$d->format('j')}" : "{$name}, {$d->format('j')}. {$month}", 'times' => []];
            $out[$key]['times'][] = ['start' => $s['start'], 'label' => $d->format('H:i')];
        }
        return array_values($out);
    }

    public static function when(string $start, string $end, string $lang = 'de'): string
    {
        $tz = new \DateTimeZone(Calendar::timezone());
        $s = (new \DateTimeImmutable($start))->setTimezone($tz);
        $e = (new \DateTimeImmutable($end))->setTimezone($tz);
        if ($lang === 'en') {
            return self::DAYS['en'][(int) $s->format('N') - 1] . ', ' . self::MONTHS['en'][(int) $s->format('n') - 1] . ' ' . $s->format('j, Y') . ', ' . $s->format('H:i') . '–' . $e->format('H:i');
        }
        return self::DAYS['de'][(int) $s->format('N') - 1] . ', ' . $s->format('d.m.Y') . ', ' . $s->format('H:i') . '–' . $e->format('H:i') . ' Uhr';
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

    public static function checkFormToken(string $token, string $form, ?int $now = null, int $minAge = 3): bool
    {
        if (!preg_match('/^(\d{9,12})\.([a-f0-9]{32})$/', $form, $m)) {
            return false;
        }
        $age = ($now ?? time()) - (int) $m[1];
        return $age >= $minAge && $age <= 4 * 3600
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
