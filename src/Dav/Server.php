<?php
declare(strict_types=1);

namespace App\Dav;

use App\Calendar\Calendar;
use App\Calendar\Ics;
use App\Contacts\AddressBook;
use App\Core\Auth;
use App\Core\Log;
use App\Core\Request;
use App\Core\Response;

/**
 * CalDAV/CardDAV-Server für Telefone und Kalenderprogramme (RFC 4918, 4791, 6352).
 *
 *   /dav/                              Einstieg
 *   /dav/principal/                    die angemeldete Person
 *   /dav/calendars/{konto}/{uid}.ics   ein Kalender je Postfach
 *   /dav/addressbooks/contacts/{x}.vcf das Adressbuch
 *
 * Abgleich über getctag/getetag (kein sync-collection). Anmeldung nur mit Gerätepasswörtern.
 */
final class Server
{
    private const METHODS = 'OPTIONS, GET, HEAD, PUT, DELETE, PROPFIND, PROPPATCH, REPORT, MOVE';
    private const D = Xml::D;
    private const C = Xml::C;
    private const CARD = Xml::CARD;
    private const CS = Xml::CS;
    private const ICAL = Xml::ICAL;

    private string $base;
    private array $user = [];

    public function __construct(private readonly Request $req)
    {
        $this->base = $req->basePath;
    }

    /** /.well-known/caldav und /.well-known/carddav (RFC 6764) */
    public static function wellKnown(Request $req): Response
    {
        return Response::redirect($req->basePath . '/dav/', 301);
    }

    public function handle(): Response
    {
        try {
            if ($this->req->method === 'OPTIONS') {
                return $this->options();
            }
            [$state, $user] = DevicePasswords::authenticate($this->req);
            if ($state === 'limited') {
                return Response::text('Zu viele fehlgeschlagene Anmeldungen. Bitte in 15 Minuten erneut versuchen.', 429)->header('Retry-After', '900');
            }
            if ($user === null) {
                return Response::text('Bitte mit Benutzername und Gerätepasswort anmelden (Einstellungen → Geräte & Abgleich).', 401)
                    ->header('WWW-Authenticate', 'Basic realm="MultiMailClient", charset="UTF-8"');
            }
            $this->user = $user;
            Auth::setUserForCli(['id' => (int) $user['id'], 'username' => (string) $user['username'], 'is_admin' => (int) $user['is_admin'], 'totp_enabled' => 0]);
            $node = $this->resolve($this->req->path);
            return match ($this->req->method) {
                'PROPFIND' => $this->propfind($node),
                'PROPPATCH' => $this->proppatch($node),
                'REPORT' => $this->report($node),
                'GET', 'HEAD' => $this->get($node),
                'PUT' => $this->put($node),
                'DELETE' => $this->delete($node),
                'MOVE' => $this->move($node),
                'MKCOL', 'MKCALENDAR' => throw new DavException(403, 'Neue Kalender entstehen mit neuen Postfächern in MultiMailClient.'),
                default => Response::text('Methode nicht unterstützt.', 405)->header('Allow', self::METHODS),
            };
        } catch (DavException $e) {
            $r = $e->condition !== null
                ? new Response(Xml::error($e->condition, $e->conditionInner), $e->status, ['Content-Type' => 'application/xml; charset=utf-8'])
                : Response::text($e->getMessage(), $e->status);
            return $r;
        } catch (\LengthException $e) {
            return Response::text($e->getMessage(), 413);
        } catch (\InvalidArgumentException $e) {
            return Response::text($e->getMessage(), 400);
        } catch (\Throwable $e) {
            Log::exception($e, 'DAV ' . $this->req->method . ' ' . $this->req->path);
            return Response::text('Interner Fehler.', 500);
        }
    }

    private function options(): Response
    {
        return (new Response('', 200))
            ->header('DAV', '1, 3, calendar-access, addressbook')
            ->header('Allow', self::METHODS)
            ->header('MS-Author-Via', 'DAV')
            ->header('Content-Length', '0');
    }

    // ------------------------------------------------------------------ Pfade

    private function principalHref(): string
    {
        return $this->base . '/dav/principal/';
    }

    private function calendarHref(int $accountId): string
    {
        return $this->base . '/dav/calendars/' . $accountId . '/';
    }

    private function addressbookHref(): string
    {
        return $this->base . '/dav/addressbooks/contacts/';
    }

    /** Knoten zu einem Pfad. Objekte, die es (noch) nicht gibt, haben obj = null; unbekannte Pfade → null. */
    private function resolve(string $path): ?array
    {
        if ($path === '/' || $path === '') {
            return ['type' => 'root', 'href' => $this->base . '/'];
        }
        if ($path !== '/dav' && !str_starts_with($path, '/dav/')) {
            return null;
        }
        $parts = array_values(array_filter(explode('/', substr($path, 4)), static fn ($p) => $p !== ''));
        $n = count($parts);
        if ($n === 0) {
            return ['type' => 'root', 'href' => $this->base . '/dav/'];
        }
        if ($parts[0] === 'principal' && $n === 1) {
            return ['type' => 'principal', 'href' => $this->principalHref()];
        }
        if ($parts[0] === 'calendars') {
            if ($n === 1) {
                return ['type' => 'cal-home', 'href' => $this->base . '/dav/calendars/'];
            }
            if (!ctype_digit($parts[1]) || ($account = CalendarStore::account((int) $parts[1])) === null || $n > 3) {
                return null;
            }
            if ($n === 2) {
                return ['type' => 'calendar', 'href' => $this->calendarHref((int) $account['id']), 'account' => $account];
            }
            return $this->calObjectNode($account, $parts[2]);
        }
        if ($parts[0] === 'addressbooks') {
            if ($n === 1) {
                return ['type' => 'card-home', 'href' => $this->base . '/dav/addressbooks/'];
            }
            if ($parts[1] !== 'contacts' || $n > 3) {
                return null;
            }
            if ($n === 2) {
                return ['type' => 'addressbook', 'href' => $this->addressbookHref()];
            }
            return $this->cardObjectNode($parts[2], AddressBook::findByUri($parts[2]));
        }
        return null;
    }

    private function calObjectNode(array $account, string $uri, ?array $obj = null): array
    {
        return [
            'type' => 'cal-object',
            'href' => $this->calendarHref((int) $account['id']) . self::seg($uri),
            'account' => $account,
            'uri' => $uri,
            'obj' => $obj ?? CalendarStore::find((int) $account['id'], $uri),
        ];
    }

    private function cardObjectNode(string $uri, ?array $row): array
    {
        return ['type' => 'card-object', 'href' => $this->addressbookHref() . self::seg($uri), 'uri' => $uri, 'obj' => $row];
    }

    /** Pfadteil kodieren; @ : + = , ~ bleiben lesbar (Telefone vergleichen hrefs teils wörtlich). */
    private static function seg(string $s): string
    {
        return str_replace(['%40', '%3A', '%2B', '%3D', '%2C', '%7E'], ['@', ':', '+', '=', ',', '~'], rawurlencode($s));
    }

    private static function isObject(array $n): bool
    {
        return $n['type'] === 'cal-object' || $n['type'] === 'card-object';
    }

    /** @return list<array> */
    private function children(array $n): array
    {
        switch ($n['type']) {
            case 'root':
                return [
                    ['type' => 'principal', 'href' => $this->principalHref()],
                    ['type' => 'cal-home', 'href' => $this->base . '/dav/calendars/'],
                    ['type' => 'card-home', 'href' => $this->base . '/dav/addressbooks/'],
                ];
            case 'cal-home':
                return array_map(fn ($a) => ['type' => 'calendar', 'href' => $this->calendarHref((int) $a['id']), 'account' => $a], CalendarStore::accounts());
            case 'card-home':
                return [['type' => 'addressbook', 'href' => $this->addressbookHref()]];
            case 'calendar':
                return array_values(array_map(fn ($o) => $this->calObjectNode($n['account'], $o['uri'], $o), CalendarStore::objects((int) $n['account']['id'])));
            case 'addressbook':
                return array_map(fn ($r) => $this->cardObjectNode((string) $r['uri'], $r), \App\Core\Database::get()->all('SELECT id, uri, etag, updated_at FROM #__address_cards ORDER BY id'));
        }
        return [];
    }

    /** Pfad aus einem href (absolut oder relativ), ohne Basis-Pfad der Installation. */
    private function pathFromHref(string $href): string
    {
        $path = (string) (parse_url(trim($href), PHP_URL_PATH) ?? '');
        $path = rawurldecode($path);
        if ($this->base !== '' && str_starts_with($path, $this->base)) {
            $path = substr($path, strlen($this->base));
        }
        return '/' . trim($path, '/');
    }

    // ------------------------------------------------------------------ Eigenschaften

    /** Wert einer Eigenschaft als XML, null = gibt es hier nicht. */
    private function prop(array $n, string $p): ?string
    {
        $t = $n['type'];
        $object = self::isObject($n);
        $obj = $n['obj'] ?? null;
        switch ($p) {
            case self::D . 'resourcetype':
                return match ($t) {
                    'principal' => '<d:collection/><d:principal/>',
                    'calendar' => '<d:collection/><c:calendar/>',
                    'addressbook' => '<d:collection/><card:addressbook/>',
                    'cal-object', 'card-object' => '',
                    default => '<d:collection/>',
                };
            case self::D . 'displayname':
                return match ($t) {
                    'root' => 'MultiMailClient',
                    'principal' => Xml::esc((string) $this->user['username']),
                    'cal-home' => 'Kalender',
                    'card-home' => 'Adressbücher',
                    'calendar' => Xml::esc((string) ($n['account']['name'] ?: $n['account']['email'])),
                    'addressbook' => 'Kontakte',
                    default => null,
                };
            case self::D . 'current-user-principal':
                return Xml::href($this->principalHref());
            case self::D . 'principal-URL':
                return $t === 'principal' ? Xml::href($this->principalHref()) : null;
            case self::D . 'principal-collection-set':
                return Xml::href($this->base . '/dav/');
            case self::D . 'owner':
                return $object ? null : Xml::href($this->principalHref());
            case self::D . 'current-user-privilege-set':
                $privs = ['read', 'write', 'write-properties', 'write-content', 'bind', 'unbind', 'read-current-user-privilege-set'];
                return implode('', array_map(static fn ($x) => '<d:privilege><d:' . $x . '/></d:privilege>', $privs));
            case self::D . 'supported-report-set':
                $reports = match ($t) {
                    'calendar' => ['c:calendar-multiget', 'c:calendar-query'],
                    'addressbook' => ['card:addressbook-multiget', 'card:addressbook-query'],
                    default => [],
                };
                return $reports ? implode('', array_map(static fn ($x) => '<d:supported-report><d:report><' . $x . '/></d:report></d:supported-report>', $reports)) : null;
            case self::D . 'getetag':
                return $object && $obj !== null ? Xml::esc('"' . $obj['etag'] . '"') : null;
            case self::D . 'getcontenttype':
                return match ($t) {
                    'cal-object' => 'text/calendar; charset=utf-8; component=vevent',
                    'card-object' => 'text/vcard; charset=utf-8',
                    default => null,
                };
            case self::D . 'getlastmodified':
                if (!$object || $obj === null) {
                    return null;
                }
                $ts = strtotime(($t === 'cal-object' ? $obj['updated'] : $obj['updated_at']) . ' UTC') ?: time();
                return gmdate('D, d M Y H:i:s', $ts) . ' GMT';
            case self::CS . 'getctag':
                return match ($t) {
                    'calendar' => CalendarStore::ctag((int) $n['account']['id']),
                    'addressbook' => Xml::esc(AddressBook::ctag()),
                    default => null,
                };
            case self::C . 'calendar-home-set':
                return $t === 'principal' ? Xml::href($this->base . '/dav/calendars/') : null;
            case self::CARD . 'addressbook-home-set':
                return $t === 'principal' ? Xml::href($this->base . '/dav/addressbooks/') : null;
            case self::C . 'calendar-user-address-set':
                if ($t !== 'principal') {
                    return null;
                }
                $x = '';
                foreach ($this->ownAddresses() as $email) {
                    $x .= Xml::href('mailto:' . $email);
                }
                return $x . Xml::href($this->principalHref());
            case self::CS . 'email-address-set':
                return $t === 'principal' ? implode('', array_map(static fn ($e) => '<cs:email-address>' . Xml::esc($e) . '</cs:email-address>', $this->ownAddresses())) : null;
            case self::C . 'calendar-user-type':
                return $t === 'principal' ? 'INDIVIDUAL' : null;
            case self::C . 'supported-calendar-component-set':
                return $t === 'calendar' ? '<c:comp name="VEVENT"/>' : null;
            case self::C . 'supported-calendar-data':
                return $t === 'calendar' ? '<c:calendar-data content-type="text/calendar" version="2.0"/>' : null;
            case self::C . 'calendar-description':
                return $t === 'calendar' ? Xml::esc((string) $n['account']['email']) : null;
            case self::C . 'calendar-timezone':
                if ($t !== 'calendar' || ($tz = Ics::zone(Calendar::timezone())) === null) {
                    return null;
                }
                $lines = array_merge(['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//MultiMailClient//CalDAV//DE'], CalendarStore::vtimezone($tz), ['END:VCALENDAR']);
                return Xml::esc(implode("\r\n", $lines) . "\r\n");
            case self::C . 'max-resource-size':
                return $t === 'calendar' ? (string) CalendarStore::MAX_BYTES : null;
            case self::CARD . 'max-resource-size':
                return $t === 'addressbook' ? (string) AddressBook::MAX_CARD_BYTES : null;
            case self::C . 'schedule-calendar-transp':
                return $t === 'calendar' ? '<c:opaque/>' : null;
            case self::ICAL . 'calendar-color':
                if ($t !== 'calendar') {
                    return null;
                }
                $c = (string) $n['account']['color'];
                return preg_match('/^#[0-9a-f]{6}$/i', $c) ? strtoupper($c) . 'FF' : '#3B82F6FF';
            case self::ICAL . 'calendar-order':
                if ($t !== 'calendar') {
                    return null;
                }
                $ids = array_map(static fn ($a) => (int) $a['id'], CalendarStore::accounts());
                return (string) ((int) array_search((int) $n['account']['id'], $ids, true) + 1);
            case self::CARD . 'supported-address-data':
                return $t === 'addressbook' ? '<card:address-data-type content-type="text/vcard" version="3.0"/>' : null;
            case self::CARD . 'addressbook-description':
                return $t === 'addressbook' ? 'Kontakte aus MultiMailClient' : null;
            case self::C . 'calendar-data':
                return $t === 'cal-object' && $obj !== null ? Xml::esc(CalendarStore::data((int) $n['account']['id'], $obj)) : null;
            case self::CARD . 'address-data':
                if ($t !== 'card-object' || $obj === null) {
                    return null;
                }
                $vcard = $obj['vcard'] ?? AddressBook::findOrFail((int) $obj['id'])['vcard'];
                return Xml::esc((string) $vcard);
        }
        return null;
    }

    /** @return list<string> */
    private function ownAddresses(): array
    {
        $out = [];
        foreach (CalendarStore::accounts() as $a) {
            foreach (array_keys(Calendar::ownAddresses($a)) as $e) {
                $out[$e] = true;
            }
        }
        return array_keys($out);
    }

    private const ALLPROP = [
        self::D . 'resourcetype', self::D . 'displayname', self::D . 'getetag', self::D . 'getcontenttype',
        self::D . 'getlastmodified', self::CS . 'getctag', self::D . 'current-user-principal',
    ];

    /** @param list<string>|null $names null = allprop */
    private function propResponse(array $n, ?array $names): string
    {
        $found = [];
        $missing = [];
        foreach ($names ?? self::ALLPROP as $p) {
            $v = $this->prop($n, $p);
            if ($v !== null) {
                $found[$p] = $v;
            } elseif ($names !== null) {
                $missing[] = $p;
            }
        }
        return Xml::response($n['href'], $found, $missing);
    }

    private static function multistatus(array $responses): Response
    {
        return new Response(Xml::multistatus($responses), 207, ['Content-Type' => 'application/xml; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    private static function notFound(): DavException
    {
        return new DavException(404, 'Nicht gefunden.');
    }

    // ------------------------------------------------------------------ Methoden

    private function propfind(?array $node): Response
    {
        if ($node === null || (self::isObject($node) && $node['obj'] === null)) {
            throw self::notFound();
        }
        $doc = Xml::parse($this->req->rawBody());
        $names = null;
        $propname = false;
        if ($doc !== null) {
            $root = $doc->documentElement;
            if (Xml::clark($root) !== self::D . 'propfind') {
                throw new DavException(400, 'PROPFIND erwartet <propfind>.');
            }
            if (($prop = Xml::child($root, self::D . 'prop')) !== null) {
                $names = Xml::propNames($prop);
            } elseif (Xml::child($root, self::D . 'propname') !== null) {
                $propname = true;
            }
        }
        $nodes = [$node];
        if (($this->req->header('depth') ?? 'infinity') !== '0') {
            array_push($nodes, ...$this->children($node));
        }
        $out = [];
        foreach ($nodes as $n) {
            if ($propname) {
                $found = [];
                foreach (self::ALLPROP as $p) {
                    if ($this->prop($n, $p) !== null) {
                        $found[$p] = '';
                    }
                }
                $out[] = Xml::response($n['href'], $found);
            } else {
                $out[] = $this->propResponse($n, $names);
            }
        }
        return self::multistatus($out);
    }

    /** Darstellungswünsche (Farbe, Reihenfolge, Name) werden angenommen, aber nicht gespeichert. */
    private function proppatch(?array $node): Response
    {
        if ($node === null) {
            throw self::notFound();
        }
        $doc = Xml::parse($this->req->rawBody());
        $found = [];
        if ($doc !== null) {
            foreach (Xml::children($doc->documentElement) as $op) {
                foreach (Xml::children($op) as $prop) {
                    foreach (Xml::propNames($prop) as $p) {
                        $found[$p] = '';
                    }
                }
            }
        }
        return self::multistatus([Xml::response($node['href'], $found)]);
    }

    private function report(?array $node): Response
    {
        if ($node === null) {
            throw self::notFound();
        }
        $doc = Xml::parse($this->req->rawBody());
        if ($doc === null) {
            throw new DavException(400, 'REPORT ohne Inhalt.');
        }
        $root = $doc->documentElement;
        $type = Xml::clark($root);
        $names = Xml::propNames(Xml::child($root, self::D . 'prop'));
        switch ($type) {
            case self::C . 'calendar-multiget':
            case self::CARD . 'addressbook-multiget':
                $out = [];
                foreach (Xml::children($root) as $el) {
                    if (Xml::clark($el) !== self::D . 'href') {
                        continue;
                    }
                    $href = trim($el->textContent);
                    $n = $this->resolve($this->pathFromHref($href));
                    $out[] = ($n !== null && self::isObject($n) && $n['obj'] !== null)
                        ? $this->propResponse($n, $names ?: [self::D . 'getetag'])
                        : Xml::statusResponse($href, 404, 'Not Found');
                }
                return self::multistatus($out);
            case self::C . 'calendar-query':
                if ($node['type'] !== 'calendar') {
                    return self::multistatus([]);
                }
                $comps = array_map(static fn ($e) => strtoupper($e->getAttribute('name')), Xml::find($root, self::C . 'comp-filter'));
                if (array_intersect($comps, ['VTODO', 'VJOURNAL', 'VFREEBUSY']) && !in_array('VEVENT', $comps, true)) {
                    return self::multistatus([]);
                }
                $start = $end = null;
                if (($tr = Xml::find($root, self::C . 'time-range')[0] ?? null) !== null) {
                    $start = self::icsTime($tr->getAttribute('start'));
                    $end = self::icsTime($tr->getAttribute('end'));
                }
                $out = [];
                foreach ($this->children($node) as $n) {
                    if (CalendarStore::overlaps($n['obj'], $start, $end)) {
                        $out[] = $this->propResponse($n, $names ?: [self::D . 'getetag']);
                    }
                }
                return self::multistatus($out);
            case self::CARD . 'addressbook-query':
                if ($node['type'] !== 'addressbook') {
                    return self::multistatus([]);
                }
                return self::multistatus(array_map(fn ($n) => $this->propResponse($n, $names ?: [self::D . 'getetag']), $this->children($node)));
            case self::D . 'principal-search-property-set':
                return new Response(Xml::document(self::D . 'principal-search-property-set', ''), 200, ['Content-Type' => 'application/xml; charset=utf-8']);
            case self::D . 'expand-property':
            case self::D . 'principal-property-search':
                return self::multistatus([]);
        }
        throw new DavException(403, 'Dieser Bericht wird nicht unterstützt.', self::D . 'supported-report');
    }

    private static function icsTime(string $v): ?string
    {
        if (!preg_match('/^(\d{4})(\d{2})(\d{2})(?:T(\d{2})(\d{2})(\d{2})Z?)?$/', trim($v), $m)) {
            return null;
        }
        return sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4] ?? '00', $m[5] ?? '00', $m[6] ?? '00');
    }

    private function get(?array $node): Response
    {
        if ($node === null) {
            throw self::notFound();
        }
        if (!self::isObject($node)) {
            return Response::text("MultiMailClient – CalDAV/CardDAV.\nBitte diese Adresse in einem Kalender- oder Adressbuchprogramm eintragen.");
        }
        $obj = $node['obj'] ?? throw self::notFound();
        if ($node['type'] === 'cal-object') {
            $body = CalendarStore::data((int) $node['account']['id'], $obj);
            $type = 'text/calendar; charset=utf-8';
            $modified = $obj['updated'];
        } else {
            $row = AddressBook::findOrFail((int) $obj['id']);
            $body = (string) $row['vcard'];
            $type = 'text/vcard; charset=utf-8';
            $modified = $row['updated_at'];
        }
        return (new Response($body, 200, ['Content-Type' => $type]))
            ->header('ETag', '"' . $obj['etag'] . '"')
            ->header('Last-Modified', gmdate('D, d M Y H:i:s', strtotime($modified . ' UTC') ?: time()) . ' GMT')
            ->header('Cache-Control', 'private, no-cache');
    }

    /** If-Match / If-None-Match prüfen (RFC 7232). */
    private function preconditions(?string $etag): void
    {
        $tags = static fn (string $h): array => array_map(static fn ($t) => preg_replace('#^W/#', '', trim($t)) ?? '', explode(',', $h));
        $im = $this->req->header('if-match');
        if ($im !== null) {
            if ($etag === null || (trim($im) !== '*' && !in_array('"' . $etag . '"', $tags($im), true))) {
                throw new DavException(412, 'Der Eintrag wurde inzwischen geändert.');
            }
        }
        $inm = $this->req->header('if-none-match');
        if ($inm !== null && $etag !== null) {
            if (trim($inm) === '*' || in_array('"' . $etag . '"', $tags($inm), true)) {
                throw new DavException(412, 'Den Eintrag gibt es schon.');
            }
        }
    }

    private static function checkName(string $uri): void
    {
        if ($uri === '' || strlen($uri) > 200 || $uri[0] === '.' || preg_match('/[\x00-\x1f\/\\\\]/', $uri)) {
            throw new DavException(400, 'Ungültiger Dateiname.');
        }
    }

    private function put(?array $node): Response
    {
        if ($node === null) {
            throw new DavException(409, 'Den Kalender bzw. das Adressbuch gibt es nicht.');
        }
        if (!self::isObject($node)) {
            throw new DavException(405, 'Auf Sammlungen kann nichts abgelegt werden.');
        }
        self::checkName($node['uri']);
        $obj = $node['obj'];
        $this->preconditions($obj['etag'] ?? null);
        $body = $this->req->rawBody();
        if ($node['type'] === 'cal-object') {
            $res = CalendarStore::put($node['account'], $node['uri'], $body, $obj);
            $r = new Response('', $res['status']);
            return $res['etag'] !== null ? $r->header('ETag', '"' . $res['etag'] . '"') : $r;
        }
        if (!preg_match('/^\s*BEGIN:VCARD/i', $body)) {
            throw new DavException(415, 'Keine vCard.', self::CARD . 'supported-address-data');
        }
        $res = AddressBook::putRaw($node['uri'], $body);
        $r = new Response('', $res['created'] ? 201 : 204);
        // ETag nur, wenn genau das Geschickte gespeichert ist (sonst lädt das Gerät neu)
        return $res['row']['etag'] === md5($body) ? $r->header('ETag', '"' . $res['row']['etag'] . '"') : $r;
    }

    private function delete(?array $node): Response
    {
        if ($node === null || !self::isObject($node)) {
            throw new DavException($node === null ? 404 : 403, $node === null ? 'Nicht gefunden.' : 'Kalender und Adressbuch lassen sich nicht löschen.');
        }
        $obj = $node['obj'] ?? throw self::notFound();
        $this->preconditions($obj['etag']);
        if ($node['type'] === 'cal-object') {
            CalendarStore::delete((int) $node['account']['id'], $obj);
        } else {
            AddressBook::delete((int) $obj['id']);
        }
        return new Response('', 204);
    }

    private function move(?array $node): Response
    {
        if ($node === null || $node['type'] !== 'cal-object' || $node['obj'] === null) {
            throw new DavException($node === null ? 404 : 403, 'Verschieben geht nur mit Terminen.');
        }
        $this->preconditions($node['obj']['etag']);
        $dest = $this->resolve($this->pathFromHref((string) $this->req->header('destination', '')));
        if ($dest === null || $dest['type'] !== 'cal-object') {
            throw new DavException(409, 'Ungültiges Ziel.');
        }
        self::checkName($dest['uri']);
        $from = (int) $node['account']['id'];
        $to = (int) $dest['account']['id'];
        if ($from === $to && $dest['uri'] === $node['uri']) {
            throw new DavException(403, 'Quelle und Ziel sind gleich.');
        }
        $existed = $dest['obj'] !== null;
        if ($existed) {
            if (strtoupper(trim((string) $this->req->header('overwrite', 'T'))) === 'F') {
                throw new DavException(412, 'Am Ziel gibt es schon einen Termin.');
            }
            if ($dest['obj']['uid'] !== $node['obj']['uid'] || $from !== $to) {
                CalendarStore::delete($to, $dest['obj']);
            }
        }
        CalendarStore::move($from, $node['obj'], $to, $dest['uri']);
        return new Response('', $existed ? 204 : 201);
    }
}
