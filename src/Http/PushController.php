<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Support\Push;

/** Web-Push: Geräte anmelden/abmelden, Auslöser einstellen, Testnachricht. */
final class PushController
{
    public function show(Request $req): Response
    {
        return Response::json([
            'public_key' => Push::publicKey(),
            'devices' => Push::devices(),
            'mail' => (string) Settings::get('push_mail', 'all'),
        ]);
    }

    public function subscribe(Request $req): Response
    {
        $sub = $req->input('subscription', []);
        Push::subscribe(is_array($sub) ? $sub : [], (string) $req->input('label', ''));
        return Response::json(['devices' => Push::devices()]);
    }

    public function unsubscribe(Request $req): Response
    {
        Push::unsubscribe((string) $req->input('endpoint', ''));
        return Response::json(['devices' => Push::devices()]);
    }

    public function removeDevice(Request $req): Response
    {
        Push::removeDevice((int) $req->param('id'));
        return Response::json(['devices' => Push::devices()]);
    }

    public function settings(Request $req): Response
    {
        $mode = (string) $req->input('mail', 'all');
        if (!in_array($mode, ['off', 'all', 'known'], true)) {
            return Response::error('Unbekannte Einstellung.', 422);
        }
        Settings::set('push_mail', $mode);
        return Response::json(['mail' => $mode]);
    }

    public function test(Request $req): Response
    {
        $n = Push::sendAll(['title' => 'MultiMailClient', 'body' => 'Push-Benachrichtigungen funktionieren.', 'url' => '#/', 'tag' => 'test'], 300);
        return Response::json(['delivered' => $n, 'devices' => Push::devices()]);
    }
}
