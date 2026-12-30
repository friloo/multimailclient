<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Mail\Mailings;

/** Serienmails: Vorschau, Start, Fortschritt, Anhalten/Fortsetzen/Abbrechen. */
final class MailingController
{
    public function index(Request $req): Response
    {
        return Response::json(['items' => Mailings::list()]);
    }

    public function show(Request $req): Response
    {
        $m = Mailings::find((int) $req->param('id')) ?? throw new \InvalidArgumentException('Serienmail nicht gefunden.');
        return Response::json(['item' => Mailings::toPublic($m, true)]);
    }

    /** Vorschau: { subject, body, cards?: [ids], text?: string } */
    public function preview(Request $req): Response
    {
        return Response::json(Mailings::preview((string) $req->input('subject', ''), (string) $req->input('body', ''), $this->recipients($req)));
    }

    /** Start: wie preview plus account_id, from_email, per_hour. Nur aus der Oberfläche, nach Bestätigung. */
    public function start(Request $req): Response
    {
        $id = Mailings::start(
            (int) $req->input('account_id', 0),
            $req->input('from_email') !== null ? (string) $req->input('from_email') : null,
            (string) $req->input('subject', ''),
            (string) $req->input('body', ''),
            $this->recipients($req),
            (int) $req->input('per_hour', 100)
        );
        return Response::json(['ok' => true, 'item' => Mailings::toPublic(Mailings::find($id) ?? [], false)]);
    }

    /** Solange die Serienmail im Browser offen ist: senden, was die Drosselung erlaubt. */
    public function tick(Request $req): Response
    {
        Session::release();
        $id = (int) $req->param('id');
        Mailings::process(microtime(true) + 20, $id);
        $m = Mailings::find($id) ?? throw new \InvalidArgumentException('Serienmail nicht gefunden.');
        return Response::json(['item' => Mailings::toPublic($m)]);
    }

    public function status(Request $req): Response
    {
        $id = (int) $req->param('id');
        Mailings::setStatus($id, (string) $req->param('action'));
        return Response::json(['ok' => true, 'item' => Mailings::toPublic(Mailings::find($id) ?? [])]);
    }

    private function recipients(Request $req): array
    {
        $out = [];
        $cards = $req->input('cards');
        if (is_array($cards) && $cards) {
            $out = array_merge($out, Mailings::fromCards($cards));
        }
        $text = (string) $req->input('text', '');
        if (trim($text) !== '') {
            $out = array_merge($out, Mailings::fromText($text));
        }
        return $out;
    }
}
