<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Mail\Drafts;

final class ComposeController
{
    public function list(Request $req): Response
    {
        $status = (string) ($req->query['status'] ?? '');
        $statuses = match ($status) {
            'pending' => ['pending_approval'],
            'drafts' => ['draft'],
            'sent' => ['sent'],
            'scheduled' => ['scheduled'],
            default => ['draft', 'pending_approval', 'scheduled'],
        };
        return Response::json(['items' => Drafts::list($statuses)]);
    }

    /** Neuer Entwurf: { mode?, ref_message_id?, account_id?, to?, subject?, body_html? } */
    public function create(Request $req): Response
    {
        Session::release();
        $id = Drafts::create($req->all(), 'user');
        return Response::json(['ok' => true, 'draft' => Drafts::toPublic(Drafts::findOrFail($id), true)]);
    }

    public function show(Request $req): Response
    {
        return Response::json(['draft' => Drafts::toPublic(Drafts::findOrFail((int) $req->param('id')), true)]);
    }

    public function update(Request $req): Response
    {
        $id = (int) $req->param('id');
        Drafts::update($id, $req->all());
        return Response::json(['ok' => true, 'draft' => Drafts::toPublic(Drafts::findOrFail($id))]);
    }

    public function delete(Request $req): Response
    {
        Drafts::delete((int) $req->param('id'));
        return Response::json(['ok' => true]);
    }

    public function upload(Request $req): Response
    {
        $id = (int) $req->param('id');
        Drafts::findOrFail($id);
        $file = $req->files['file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
            $msg = in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'Die Datei ist größer als vom Server erlaubt (upload_max_filesize).'
                : 'Hochladen fehlgeschlagen.';
            return Response::error($msg, 422);
        }
        $mime = function_exists('mime_content_type') ? (string) @mime_content_type($file['tmp_name']) : '';
        if ($mime === '' || $mime === 'application/octet-stream') {
            $mime = (string) ($file['type'] ?? 'application/octet-stream');
        }
        $asLink = $req->input('as_link');
        $att = Drafts::addAttachmentFile($id, (string) $file['name'], $mime, (string) $file['tmp_name'],
            $asLink === null || $asLink === '' ? null : filter_var($asLink, FILTER_VALIDATE_BOOLEAN));
        return Response::json(['ok' => true, 'attachment' => $att]);
    }

    /** Anhang als Download-Link senden (oder wieder als Anhang). */
    public function attachmentLink(Request $req): Response
    {
        $id = (int) $req->param('id');
        Drafts::findOrFail($id);
        $list = Drafts::setAttachmentLink($id, (int) $req->param('att'), filter_var($req->input('on', false), FILTER_VALIDATE_BOOLEAN));
        return Response::json(['ok' => true, 'attachments' => $list]);
    }

    public function removeAttachment(Request $req): Response
    {
        Drafts::removeAttachment((int) $req->param('id'), (int) $req->param('att'));
        return Response::json(['ok' => true]);
    }

    public function downloadAttachment(Request $req): Response
    {
        $id = (int) $req->param('id');
        foreach (\App\Core\Database::get()->all('SELECT * FROM #__draft_attachments WHERE draft_id = :d AND id = :a', ['d' => $id, 'a' => (int) $req->param('att')]) as $a) {
            $path = Drafts::attachmentPath($id, $a['storage_name']);
            if (is_file($path)) {
                return Response::file($path, 'application/octet-stream', $a['filename']);
            }
        }
        return Response::error('Anhang nicht gefunden.', 404);
    }

    /** Zitat als JSON-Info (ob vorhanden). */
    public function quote(Request $req): Response
    {
        $d = Drafts::findOrFail((int) $req->param('id'));
        return Response::json(['has_quote' => $d['ref_message_id'] !== null]);
    }

    /** Zitat als eigenes, abgeschottetes Dokument (Vorschau im Editor). */
    public function quoteDocument(Request $req): Response
    {
        $d = Drafts::findOrFail((int) $req->param('id'));
        $d['include_quote'] = 1;
        Session::release();
        $html = Drafts::quoteHtml($d);
        $doc = '<!DOCTYPE html><html><head><meta charset="utf-8"><style>body{margin:0;padding:8px 12px;font-family:-apple-system,"Segoe UI",Roboto,Arial,sans-serif;font-size:13px;color:#444;background:#fff}img{max-width:100%;height:auto}</style></head><body>' . $html . '</body></html>';
        return Response::html($doc)->header(
            'Content-Security-Policy',
            "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'; sandbox allow-same-origin"
        );
    }

    /** Senden – nur mit angemeldeter Sitzung (nie über MCP). Bei KI-Entwürfen ist das die Freigabe. */
    public function send(Request $req): Response
    {
        $id = (int) $req->param('id');
        if ($req->input('draft') !== null && is_array($req->input('draft'))) {
            Drafts::update($id, (array) $req->input('draft'));
        }
        $user = Auth::user();
        Session::release();
        @set_time_limit(120);
        $res = Drafts::send($id, (string) $user['username']);
        return Response::json($res + AppController::countsData());
    }

    /** Versand planen: { send_at: ISO-Zeit } oder { delay: Sekunden } (für „Senden rückgängig“). */
    public function schedule(Request $req): Response
    {
        $id = (int) $req->param('id');
        if (is_array($req->input('draft'))) {
            Drafts::update($id, (array) $req->input('draft'));
        }
        if ($req->input('delay') !== null) {
            $at = time() + max(0, min(60, (int) $req->input('delay')));
        } else {
            $at = strtotime((string) $req->input('send_at', ''));
            if ($at === false || $at < time() - 60) {
                return Response::error('Bitte einen Zeitpunkt in der Zukunft wählen.', 422);
            }
        }
        $res = Drafts::schedule($id, $at, (string) Auth::user()['username']);
        return Response::json($res + AppController::countsData());
    }

    public function unschedule(Request $req): Response
    {
        Drafts::unschedule((int) $req->param('id'));
        return Response::json(['ok' => true, 'draft' => Drafts::toPublic(Drafts::findOrFail((int) $req->param('id')), true)] + AppController::countsData());
    }

    public function reject(Request $req): Response
    {
        Drafts::reject((int) $req->param('id'));
        return Response::json(['ok' => true] + AppController::countsData());
    }
}
