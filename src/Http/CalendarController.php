<?php
declare(strict_types=1);

namespace App\Http;

use App\Calendar\Calendar;
use App\Calendar\Reminders;
use App\Calendar\Subscriptions;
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
            'hidden_subs' => Subscriptions::hidden(),
            'subscriptions' => array_map([Subscriptions::class, 'toPublic'], Subscriptions::all()),
            'reminder_default' => Reminders::defaultMinutes(),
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
        $occ = (string) $req->input('occurrence', '');
        if ($id !== null && $occ !== '') {
            // Nur dieses Vorkommen einer Serie ändern
            return Response::json(Calendar::saveOccurrence($id, $occ, $req->all()));
        }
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
        $occ = (string) $req->input('occurrence', '');
        $sent = $occ !== ''
            ? Calendar::removeOccurrence((int) $req->param('id'), $occ, (bool) $req->input('notify', true))
            : Calendar::remove((int) $req->param('id'), (bool) $req->input('notify', true));
        return Response::json(['ok' => true, 'sent' => $sent]);
    }

    public function accounts(Request $req): Response
    {
        $out = [];
        $ids = $req->input('hidden', null);
        if ($ids !== null) {
            $out['hidden_accounts'] = Calendar::setHiddenAccounts(is_array($ids) ? $ids : []);
        }
        $subs = $req->input('hidden_subs', null);
        if ($subs !== null) {
            $out['hidden_subs'] = Subscriptions::setHidden(is_array($subs) ? $subs : []);
        }
        return Response::json($out + ['hidden_accounts' => Calendar::hiddenAccounts(), 'hidden_subs' => Subscriptions::hidden()]);
    }

    public function move(Request $req): Response
    {
        return Response::json(Calendar::move((int) $req->param('id'), (string) $req->input('start', ''), (string) $req->input('end', ''), (bool) $req->input('notify', false), (string) $req->input('occurrence', '')));
    }

    /** Freie Zeiten für Terminvorschläge in einer Mail. */
    public function free(Request $req): Response
    {
        $slots = Calendar::freeSlots(
            (int) ($req->query['minutes'] ?? 60),
            (int) ($req->query['days'] ?? 7),
            max(1, min(12, (int) ($req->query['limit'] ?? 6))),
            max(0, min(23, (int) ($req->query['from'] ?? 9))),
            max(1, min(24, (int) ($req->query['to'] ?? 17))),
        );
        return Response::json(['items' => $slots, 'timezone' => Calendar::timezone()]);
    }

    public function reminder(Request $req): Response
    {
        return Response::json(['item' => Calendar::setReminder((int) $req->param('id'), $req->input('minutes', null))]);
    }

    public function settings(Request $req): Response
    {
        if ($req->method === 'POST') {
            Reminders::saveSettings($req->all());
        }
        return Response::json(['reminders' => Reminders::settings(), 'subscriptions' => array_map([Subscriptions::class, 'toPublic'], Subscriptions::all())]);
    }

    public function saveSubscription(Request $req): Response
    {
        $id = $req->param('id') !== null ? (int) $req->param('id') : null;
        return Response::json(['item' => Subscriptions::save($req->all(), $id)]);
    }

    public function refreshSubscription(Request $req): Response
    {
        $id = (int) $req->param('id');
        Subscriptions::refresh(Subscriptions::find($id));
        $s = Subscriptions::find($id);
        if ($s === null) {
            return Response::error('Abo nicht gefunden.', 404);
        }
        return Response::json(['item' => Subscriptions::toPublic($s)]);
    }

    public function deleteSubscription(Request $req): Response
    {
        Subscriptions::delete((int) $req->param('id'));
        return Response::json(['ok' => true]);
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
