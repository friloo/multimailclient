<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Paths;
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
            'background' => self::background($req),
        ]);
    }

    /**
     * Abruf im Hintergrund: Ohne regelmäßigen Cron-Lauf holt der Server keine Post, solange keine Seite offen ist –
     * dann gibt es auch keine Push-Meldungen. Adresse und Befehl zum Einrichten nur für Admins.
     */
    public static function background(Request $req): array
    {
        $last = Settings::get('cron_last_run');
        $age = is_string($last) && ($ts = strtotime($last)) !== false ? time() - $ts : null;
        $out = ['last_run' => $last, 'ok' => $age !== null && $age <= 20 * 60];
        if (Auth::isAdmin()) {
            $key = (string) Config::get('cron_key', '');
            $out['webcron_url'] = $key !== '' ? $req->baseUrl() . '/cron/' . $key : null;
            $out['cron_command'] = 'php ' . Paths::root('cron.php');
        }
        return $out;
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

    /**
     * Knopf in einer Push-Meldung (Archivieren/Gelesen/Später). Ohne Sitzung: Der Service Worker
     * schickt das signierte Token aus der Meldung mit, das nur für diese eine Nachricht gilt.
     */
    public function action(Request $req): Response
    {
        $id = (int) $req->input('id', 0);
        $action = (string) $req->input('action', '');
        if ($id <= 0 || !Push::verifyActionToken($id, (string) $req->input('token', ''))) {
            return Response::json(['error' => 'Die Meldung ist abgelaufen. Bitte die App öffnen.'], 403);
        }
        if (!isset(Push::ACTIONS[$action])) {
            return Response::json(['error' => 'Unbekannte Aktion.'], 422);
        }
        try {
            $message = Push::runAction($id, $action);
        } catch (\Throwable $e) {
            return Response::json(['error' => $e->getMessage()], 422);
        }
        return Response::json(['ok' => true, 'message' => $message, 'unread' => Push::inboxUnread()]);
    }
}
