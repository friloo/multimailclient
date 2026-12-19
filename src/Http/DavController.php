<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Dav\DevicePasswords;
use App\Dav\Server;

/** Abgleich mit Telefonen: DAV-Endpunkte, Gerätepasswörter und das iPhone-Profil. */
final class DavController
{
    public function handle(Request $req): Response
    {
        return (new Server($req))->handle();
    }

    public function wellKnown(Request $req): Response
    {
        return Server::wellKnown($req);
    }

    public function devices(Request $req): Response
    {
        $user = Auth::user();
        return Response::json([
            'items' => DevicePasswords::list((int) $user['id']),
            'username' => (string) $user['username'],
            'server' => $req->baseUrl() . '/dav/',
            'host' => $req->host(),
            'https' => $req->isHttps(),
        ]);
    }

    /** Neues Gerätepasswort – nur mit dem Anmeldepasswort (wie Passkeys und Weiterleitungen). */
    public function createDevice(Request $req): Response
    {
        $user = Auth::user();
        $row = Database::get()->one('SELECT password_hash FROM #__users WHERE id = :id', ['id' => (int) $user['id']]);
        if (!password_verify((string) $req->input('password', ''), (string) ($row['password_hash'] ?? ''))) {
            return Response::error('Das Passwort ist falsch.', 422);
        }
        $created = DevicePasswords::create((int) $user['id'], (string) $req->input('name', ''));
        return Response::json(['ok' => true, 'created' => $created, 'items' => DevicePasswords::list((int) $user['id'])]);
    }

    public function revokeDevice(Request $req): Response
    {
        $user = Auth::user();
        DevicePasswords::revoke((int) $user['id'], (int) $req->param('id'));
        return Response::json(['ok' => true, 'items' => DevicePasswords::list((int) $user['id'])]);
    }

    /**
     * Konfigurationsprofil für iPhone, iPad und Mac: richtet Kalender und Kontakte ein.
     * Enthält bewusst kein Passwort – das fragt das Gerät bei der Installation ab.
     */
    public function mobileconfig(Request $req): Response
    {
        $user = Auth::user();
        $host = $req->host();
        $port = 0;
        if (preg_match('/^(.*):(\d+)$/', $host, $m)) {
            [$host, $port] = [$m[1], (int) $m[2]];
        }
        $ssl = $req->isHttps();
        $port = $port ?: ($ssl ? 443 : 80);
        $principal = $req->basePath . '/dav/principal/';
        $name = 'MultiMailClient (' . $host . ')';
        $ident = 'de.multimailclient.' . preg_replace('/[^a-z0-9.-]/i', '-', $host);
        $payload = static function (string $kind, string $type) use ($host, $port, $ssl, $principal, $user, $name, $ident): string {
            $p = $kind === 'CalDAV' ? 'CalDAV' : 'CardDAV';
            return self::dict([
                'PayloadType' => $type,
                'PayloadVersion' => 1,
                'PayloadIdentifier' => $ident . '.' . strtolower($p),
                'PayloadUUID' => self::uuid($ident . $p),
                'PayloadDisplayName' => ($p === 'CalDAV' ? 'Kalender' : 'Kontakte') . ' – ' . $name,
                $p . 'AccountDescription' => ($p === 'CalDAV' ? 'Kalender' : 'Kontakte') . ' (MultiMailClient)',
                $p . 'HostName' => $host,
                $p . 'Port' => $port,
                $p . 'UseSSL' => $ssl,
                $p . 'Username' => (string) $user['username'],
                $p . 'PrincipalURL' => $principal,
            ]);
        };
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">' . "\n"
            . '<plist version="1.0">' . self::dict([
                'PayloadType' => 'Configuration',
                'PayloadVersion' => 1,
                'PayloadIdentifier' => $ident,
                'PayloadUUID' => self::uuid($ident),
                'PayloadDisplayName' => $name,
                'PayloadDescription' => 'Richtet Kalender und Kontakte aus MultiMailClient ein. Das Gerät fragt bei der Installation nach dem Gerätepasswort.',
                'PayloadOrganization' => 'MultiMailClient',
                'PayloadRemovalDisallowed' => false,
                'PayloadContent' => [
                    $payload('CalDAV', 'com.apple.caldav.account'),
                    $payload('CardDAV', 'com.apple.carddav.account'),
                ],
            ]) . "</plist>\n";
        return (new Response($xml, 200, ['Content-Type' => 'application/x-apple-aspen-config']))
            ->header('Content-Disposition', Response::disposition('attachment', 'MultiMailClient.mobileconfig'))
            ->header('Cache-Control', 'no-store');
    }

    private static function dict(array $d): string
    {
        $x = '<dict>';
        foreach ($d as $k => $v) {
            $x .= '<key>' . htmlspecialchars((string) $k, ENT_XML1) . '</key>' . self::value($v);
        }
        return $x . '</dict>';
    }

    private static function value(mixed $v): string
    {
        if (is_bool($v)) {
            return $v ? '<true/>' : '<false/>';
        }
        if (is_int($v)) {
            return '<integer>' . $v . '</integer>';
        }
        if (is_array($v)) {
            return '<array>' . implode('', array_map(static fn ($x) => str_starts_with((string) $x, '<dict>') ? $x : self::value($x), $v)) . '</array>';
        }
        return '<string>' . htmlspecialchars((string) $v, ENT_XML1) . '</string>';
    }

    /** Gleichbleibende UUID je Server, damit eine neue Installation das alte Profil ersetzt. */
    private static function uuid(string $seed): string
    {
        $h = md5('multimailclient-profile|' . $seed);
        return strtoupper(sprintf('%s-%s-4%s-a%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), substr($h, 17, 3), substr($h, 20, 12)));
    }
}
