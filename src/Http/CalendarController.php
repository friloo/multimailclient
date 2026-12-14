<?php
declare(strict_types=1);

namespace App\Http;

use App\Calendar\Calendar;
use App\Core\Request;
use App\Core\Response;

final class CalendarController
{
    /** GET /api/calendar?from=ISO&to=ISO[&hidden=1] */
    public function range(Request $req): Response
    {
        $from = strtotime((string) $req->input('from', ''));
        $to = strtotime((string) $req->input('to', ''));
        if ($from === false || $to === false || $to <= $from) {
            return Response::error('Ungültiger Zeitraum.', 422);
        }
        if ($to - $from > 120 * 86400) {
            $to = $from + 120 * 86400;
        }
        return Response::json([
            'items' => Calendar::range(gmdate('Y-m-d H:i:s', $from), gmdate('Y-m-d H:i:s', $to), (bool) $req->input('hidden', false)),
            'hidden_accounts' => Calendar::hiddenAccounts(),
            'timezone' => Calendar::timezone(),
        ]);
    }

    public function show(Request $req): Response
    {
        return Response::json(['item' => Calendar::toPublic(Calendar::findOrFail((int) $req->param('id')), true)]);
    }

    public function save(Request $req): Response
    {
        $id = $req->param('id') !== null ? (int) $req->param('id') : null;
        return Response::json(Calendar::save($req->all(), $id));
    }

    public function rsvp(Request $req): Response
    {
        $item = Calendar::rsvp((int) $req->param('id'), (string) $req->input('partstat', ''), (string) $req->input('comment', ''));
        return Response::json(['item' => $item]);
    }

    public function hide(Request $req): Response
    {
        $id = (int) $req->param('id');
        Calendar::setHidden($id, (bool) $req->input('hidden', true));
        return Response::json(['item' => Calendar::toPublic(Calendar::findOrFail($id), true)]);
    }

    public function delete(Request $req): Response
    {
        $sent = Calendar::remove((int) $req->param('id'), (bool) $req->input('notify', true));
        return Response::json(['ok' => true, 'sent' => $sent]);
    }

    public function accounts(Request $req): Response
    {
        $ids = $req->input('hidden', []);
        return Response::json(['hidden_accounts' => Calendar::setHiddenAccounts(is_array($ids) ? $ids : [])]);
    }

    public function ics(Request $req): Response
    {
        $id = (int) $req->param('id');
        return (new Response(Calendar::icsFile($id), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="termin-' . $id . '.ics"',
            'Cache-Control' => 'no-store',
        ]));
    }
}
