<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\Audit;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Settings;
use App\Mail\Cleanup;
use App\Mail\SpamFilter;
use App\Mail\Accounts;
use App\Mail\Contacts;
use App\Mail\Favicons;
use App\Mail\Folders;
use App\Mail\HtmlSanitizer;
use App\Mail\Attachments;
use App\Mail\MailService;
use App\Mail\Rules;
use App\Mail\SavedSearches;
use App\Mail\Tags;
use App\Mail\Snooze;
use App\Mail\Sync;
use App\Mail\Unsubscriber;

final class MailController
{
    /**
     * Neue ungelesene Nachrichten in den Posteingängen seit einer bekannten ID – für Browser-Benachrichtigungen.
     * Mit since=0 nur die aktuelle höchste ID (Ausgangspunkt).
     */
    public function newest(Request $req): Response
    {
        $db = Database::get();
        $since = max(0, (int) $req->input('since', 0));
        $maxId = (int) $db->value('SELECT COALESCE(MAX(id), 0) FROM #__messages');
        $items = [];
        if ($since > 0) {
            $rows = $db->all(
                "SELECT m.id, m.subject, m.from_name, m.from_email, a.name AS account_name
                 FROM #__messages m JOIN #__folders f ON f.id = m.folder_id JOIN #__accounts a ON a.id = m.account_id
                 WHERE m.id > :s AND m.seen = 0 AND f.role = 'inbox' AND a.enabled = 1
                 ORDER BY m.id DESC LIMIT 20",
                ['s' => $since]
            );
            foreach ($rows as $r) {
                $items[] = [
                    'id' => (int) $r['id'],
                    'subject' => $r['subject'],
                    'from' => $r['from_name'] !== '' ? $r['from_name'] : $r['from_email'],
                    'account' => $r['account_name'],
                ];
            }
        }
        return Response::json(['max_id' => $maxId, 'items' => $items]);
    }

    /** Absender-Logo (Favicon der Domain), über den Server geholt und zwischengespeichert. */
    public function favicon(Request $req): Response
    {
        Session::release();
        @set_time_limit(30);
        $domain = Favicons::domain((string) $req->param('domain'));
        $icon = ($domain !== null && Settings::get('sender_icons', true)) ? Favicons::get($domain) : null;
        if ($icon === null) {
            return Response::text('', 404)->header('Cache-Control', 'private, max-age=86400');
        }
        return Response::file($icon['path'], $icon['mime'])
            ->header('Cache-Control', 'private, max-age=604800')
            ->header('Content-Security-Policy', "default-src 'none'; sandbox")
            ->header('X-Content-Type-Options', 'nosniff');
    }

    /** Abgleich mit Zeitbudget. Body: { account_id?, folder_id?, force? } */
    public function sync(Request $req): Response
    {
        Session::release();
        @set_time_limit(60);
        ignore_user_abort(true);
        $deadline = microtime(true) + 20;
        $sync = new Sync();
        $folderId = $req->input('folder_id') !== null ? (int) $req->input('folder_id') : null;
        $accountId = $req->input('account_id') !== null ? (int) $req->input('account_id') : null;
        $force = (bool) $req->input('force', false);

        if ($folderId !== null) {
            $folder = Folders::find($folderId);
            if ($folder === null) {
                return Response::error('Ordner nicht gefunden.', 404);
            }
            $accounts = [Accounts::findOrFail((int) $folder['account_id'])];
            $folders = [$folderId];
        } else {
            $accounts = $accountId !== null ? [Accounts::findOrFail($accountId)] : Accounts::all(true);
            $folders = null;
        }
        $results = [];
        foreach ($accounts as $a) {
            $results[] = $sync->syncAccount($a, $deadline, $folders, $force);
        }
        return Response::json(['ok' => true, 'results' => $results] + AppController::countsData());
    }

    public function list(Request $req): Response
    {
        $svc = new MailService();
        $limit = (int) ($req->query['limit'] ?? Settings::get('page_size', 50));
        $res = $svc->list(
            (string) ($req->query['view'] ?? 'inbox'),
            (string) ($req->query['q'] ?? ''),
            $limit,
            (int) ($req->query['offset'] ?? 0),
            isset($req->query['account']) && $req->query['account'] !== '' ? (int) $req->query['account'] : null,
            ($req->query['sort'] ?? '') === 'relevance' ? 'relevance' : 'date',
        );
        return Response::json($res);
    }

    public function show(Request $req): Response
    {
        $svc = new MailService();
        $markRead = ($req->query['mark_read'] ?? '1') === '1' && (bool) Settings::get('mark_read_on_open', true);
        Session::release();
        return Response::json($svc->detail((int) $req->param('id'), $markRead));
    }

    /**
     * Bereinigtes HTML als eigenes Dokument für das sandboxed iframe.
     * CSP mit "sandbox" verhindert jede Skriptausführung – auch beim direkten Öffnen.
     */
    public function html(Request $req): Response
    {
        $svc = new MailService();
        $id = (int) $req->param('id');
        $msg = $svc->findOrFail($id);
        $p = $svc->parsed($msg);
        Session::release();
        $allowRemote = ($req->query['images'] ?? '0') === '1'
            || Settings::get('images_default') === 'allow'
            || $svc->senderAllowsImages((string) $msg['from_email']);
        $san = self::sanitizedBody($p, $id, $req->basePath, $allowRemote);
        $dark = ($req->query['dark'] ?? '0') === '1';
        $doc = '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="referrer" content="no-referrer">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<style>html,body{margin:0;padding:0}body{padding:16px;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;font-size:14px;line-height:1.5;color:#111;background:#fff;overflow-wrap:anywhere;word-break:break-word}'
            . 'img{max-width:100%;height:auto}table{max-width:100%}pre{white-space:pre-wrap}blockquote{margin:0 0 0 .8ex;border-left:2px solid #ccc;padding-left:1ex}'
            . 'img[data-mmc-blocked]{display:inline-block;min-width:24px;min-height:24px;max-width:100%;box-sizing:border-box;border-radius:4px;background:#f1f5f9 url("data:image/svg+xml,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#94a3b8" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.1-3.1a2 2 0 0 0-2.8 0L6 21"/></svg>') . '") center/20px no-repeat;outline:1px solid #e2e8f0;outline-offset:-1px}'
            . 'img[data-mmc-blocked][width="0"],img[data-mmc-blocked][width="1"],img[data-mmc-blocked][height="0"],img[data-mmc-blocked][height="1"]{display:none}'
            . ($dark ? 'html{filter:invert(0.9) hue-rotate(180deg)}img,picture,video,[style*="background-image"]{filter:invert(1) hue-rotate(180deg)}' : '')
            . '</style>'
            . ($san['css'] !== '' ? '<style>' . $san['css'] . '</style>' : '')
            // Newsletter setzen html/body gern auf height:100 % mit overflow:hidden – im iframe,
            // das sich der Höhe des Inhalts anpasst, schnitte das alles unterhalb ab.
            . '<style>html,body{height:auto!important;min-height:0!important;max-height:none!important;overflow:visible!important}#mmc-mail{display:flow-root}</style>'
            . '</head><body><div id="mmc-mail">' . $san['html'] . '</div></body></html>';

        $imgSrc = "'self' data:" . ($allowRemote ? ' https: http:' : '');
        $csp = "default-src 'none'; img-src {$imgSrc}; style-src 'unsafe-inline'; font-src data:; media-src 'none'; "
            . "form-action 'none'; base-uri 'none'; frame-ancestors 'self'; "
            . 'sandbox allow-same-origin allow-popups allow-popups-to-escape-sandbox';
        return Response::html($doc)
            ->header('Content-Security-Policy', $csp)
            ->header('X-Blocked-Images', (string) $san['blocked_images'])
            ->header('Cache-Control', 'private, no-store');
    }

    private static function sanitizedBody(\App\Mail\Mime\ParsedMessage $p, int $id, string $base, bool $allowRemote): array
    {
        return (new HtmlSanitizer())->sanitize((string) $p->html, [
            'allow_remote' => $allowRemote,
            'placeholder' => true,
            'cid_resolver' => static function (string $cid) use ($p, $base, $id): ?string {
                $partId = $p->cidMap[$cid] ?? null;
                if ($partId === null) {
                    foreach ($p->attachments as $a) {
                        if ($a['cid'] === $cid) {
                            $partId = $a['part'];
                        }
                    }
                }
                return $partId !== null ? $base . '/message/' . $id . '/part/' . $partId . '?inline=1' : null;
            },
        ]);
    }

    /** Druckansicht (auch „Als PDF speichern“ über den Druckdialog des Browsers). */
    public function printView(Request $req): Response
    {
        $svc = new MailService();
        $id = (int) $req->param('id');
        $msg = $svc->findOrFail($id);
        $p = $svc->parsed($msg);
        Session::release();
        $allowRemote = ($req->query['images'] ?? '0') === '1'
            || Settings::get('images_default') === 'allow'
            || $svc->senderAllowsImages((string) $msg['from_email']);
        $e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $addr = static fn (array $list) => implode(', ', array_map(static fn ($a) => $a['name'] !== '' ? $a['name'] . ' <' . $a['email'] . '>' : $a['email'], $list));
        $tz = new \DateTimeZone((string) Settings::get('timezone', 'Europe/Berlin'));
        $date = $p->date ?? $msg['received_at'];
        $dateStr = $date ? (new \DateTimeImmutable($date . ' UTC'))->setTimezone($tz)->format('d.m.Y, H:i') . ' Uhr' : '';
        $rows = [['Von', $addr([$p->from])], ['An', $addr($p->to)]];
        if ($p->cc) {
            $rows[] = ['Cc', $addr($p->cc)];
        }
        $rows[] = ['Datum', $dateStr];
        $atts = array_values(array_filter($p->attachments, static fn ($a) => !$a['inline']));
        if ($atts) {
            $rows[] = ['Anhänge', implode(', ', array_map(static fn ($a) => $a['filename'], $atts))];
        }
        $head = '';
        foreach ($rows as [$k, $v]) {
            $head .= '<tr><th>' . $e($k) . '</th><td>' . $e($v) . '</td></tr>';
        }
        if ($p->html !== null && trim($p->html) !== '') {
            $san = self::sanitizedBody($p, $id, $req->basePath, $allowRemote);
            $body = $san['html'];
            $css = $san['css'];
        } else {
            $body = '<pre>' . $e($p->text) . '</pre>';
            $css = '';
        }
        $doc = '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="referrer" content="no-referrer"><title>' . $e($p->subject ?: $msg['subject']) . '</title>'
            . '<style>body{margin:24px;font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.45;color:#111}h1{font-size:18px;margin:0 0 10px}'
            . '.mmc-head{border-collapse:collapse;margin-bottom:14px;font-size:12px}.mmc-head th{text-align:left;color:#555;padding:2px 12px 2px 0;vertical-align:top;font-weight:600}.mmc-head td{padding:2px 0}'
            . 'hr.mmc{border:0;border-top:1px solid #ccc;margin:0 0 16px}img{max-width:100%;height:auto}pre{white-space:pre-wrap;font-family:inherit}'
            . 'img[data-mmc-blocked]{display:none}@page{margin:16mm}</style>'
            . ($css !== '' ? '<style>' . $css . '</style>' : '')
            . '<script src="' . $e($req->basePath) . '/assets/js/print.js" defer></script>'
            . '</head><body><h1>' . $e($p->subject ?: $msg['subject']) . '</h1><table class="mmc-head">' . $head . '</table><hr class="mmc"><div class="mmc-body">' . $body . '</div></body></html>';
        $imgSrc = "'self' data:" . ($allowRemote ? ' https: http:' : '');
        return Response::html($doc)
            ->header('Content-Security-Policy', "default-src 'none'; script-src 'self'; img-src {$imgSrc}; style-src 'unsafe-inline'; font-src data:; form-action 'none'; base-uri 'none'; frame-ancestors 'self'")
            ->header('Cache-Control', 'private, no-store');
    }

    /** Anhang bzw. eingebettetes Bild ausliefern. */
    public function part(Request $req): Response
    {
        $svc = new MailService();
        $id = (int) $req->param('id');
        $p = $svc->parsed($svc->findOrFail($id));
        Session::release();
        $partId = (string) $req->param('part');
        $part = $p->part($partId);
        if ($part === null || $part->isMultipart()) {
            return Response::error('Anhang nicht gefunden.', 404);
        }
        $name = $part->filename() ?? ('anhang-' . $partId . '.bin');
        foreach ($p->attachments as $a) {
            if ($a['part'] === $partId) {
                $name = $a['filename'];
            }
        }
        $data = $part->decodedBody();
        $inlineSafe = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp', 'application/pdf'];
        $mime = $part->contentType;
        $inline = ($req->query['inline'] ?? '0') === '1' && in_array($mime, $inlineSafe, true);
        if (!$inline) {
            // Herunterladen erzwingen – HTML/SVG etc. werden nie im Kontext der App angezeigt
            $mime = 'application/octet-stream';
        }
        $headers = [
            'Content-Type' => $mime,
            'Content-Disposition' => Response::disposition($inline ? 'inline' : 'attachment', $name),
            'Cache-Control' => 'private, max-age=3600',
        ];
        if ($mime !== 'application/pdf') {
            $headers['Content-Security-Policy'] = "default-src 'none'; sandbox";
        }
        return new Response($data, 200, $headers);
    }

    public function source(Request $req): Response
    {
        $svc = new MailService();
        $msg = $svc->findOrFail((int) $req->param('id'));
        $raw = $svc->raw($msg);
        $name = preg_replace('/[^\w äöüÄÖÜß.-]+/u', '_', mb_substr((string) $msg['subject'], 0, 60)) ?: 'nachricht';
        $view = (string) ($req->query['view'] ?? '');
        if ($view === 'raw') {
            return Response::text($raw)->header('Content-Security-Policy', "default-src 'none'; sandbox");
        }
        if ($view === '1') {
            return Response::html(self::sourcePage($msg, $raw, $svc->parsed($msg), $req->basePath))
                ->header('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox allow-popups allow-popups-to-escape-sandbox allow-downloads")
                ->header('Cache-Control', 'private, no-store');
        }
        return new Response($raw, 200, [
            'Content-Type' => 'message/rfc822',
            'Content-Disposition' => Response::disposition('attachment', $name . '.eml'),
        ]);
    }

    /**
     * Quelltext lesbar aufbereitet: Absenderprüfung (SPF/DKIM/DMARC) des eigenen Mailservers,
     * Weg der Mail über die Server (Received, älteste zuerst), wichtige Kopfzeilen und der Rohtext.
     * Ohne Skripte; alles Fremde wird maskiert.
     */
    private static function sourcePage(array $msg, string $raw, \App\Mail\Mime\ParsedMessage $p, string $base): string
    {
        $e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $one = static fn (string $v) => trim((string) preg_replace('/\s+/', ' ', $v));
        $auth = \App\Mail\Phishing::authResults($p->root->headerAll('authentication-results'));
        $labels = ['pass' => ['bestanden', 'ok'], 'fail' => ['fehlgeschlagen', 'bad'], 'softfail' => ['fraglich', 'warn'],
            'none' => ['nicht vorhanden', 'warn'], 'neutral' => ['ohne Aussage', 'warn'], 'temperror' => ['Fehler beim Prüfen', 'warn'],
            'permerror' => ['fehlerhaft eingerichtet', 'bad'], 'policy' => ['nach Richtlinie abgelehnt', 'bad']];
        $authHtml = '';
        foreach (['spf' => 'Darf der sendende Server für die Domain verschicken?', 'dkim' => 'Ist die Mail unterwegs unverändert geblieben?', 'dmarc' => 'Passt die Absenderadresse zur geprüften Domain?'] as $k => $what) {
            $v = $auth[$k];
            [$txt, $cls] = $v === '' ? ['keine Angabe', 'muted'] : ($labels[$v] ?? [$v, 'warn']);
            $authHtml .= '<tr><th>' . strtoupper($k) . '</th><td><span class="badge ' . $cls . '">' . $e($txt) . '</span></td><td class="muted">' . $e($what) . '</td></tr>';
        }
        $authNote = $auth['spf'] . $auth['dkim'] . $auth['dmarc'] === ''
            ? '<p class="muted">Ihr Mailserver hat keine Prüfergebnisse (Authentication-Results) eingetragen.</p>' : '';

        $hops = '';
        $received = array_reverse($p->root->headerAll('received'));
        foreach ($received as $i => $r) {
            $r = $one((string) $r);
            $date = '';
            if (($pos = strrpos($r, ';')) !== false) {
                $date = trim(substr($r, $pos + 1));
                $r = trim(substr($r, 0, $pos));
                $ts = strtotime($date);
                if ($ts) {
                    $tz = new \DateTimeZone((string) \App\Core\Settings::get('timezone', 'Europe/Berlin'));
                    $date = (new \DateTimeImmutable('@' . $ts))->setTimezone($tz)->format('d.m.Y, H:i:s');
                }
            }
            $from = preg_match('/\bfrom\s+(\S+)(?:\s+\(([^)]*)\))?/i', $r, $m) ? $m[1] . (isset($m[2]) && $m[2] !== '' ? ' (' . $m[2] . ')' : '') : '';
            $by = preg_match('/\bby\s+(\S+)/i', $r, $m) ? $m[1] : '';
            $hops .= '<li><span class="n">' . ($i + 1) . '</span><div><b>' . $e($by !== '' ? $by : '?') . '</b>'
                . ($from !== '' ? ' <span class="muted">empfängt von</span> ' . $e($from) : '')
                . ($date !== '' ? '<div class="muted small">' . $e($date) . '</div>' : '') . '</div></li>';
        }

        $rows = '';
        foreach (['From' => 'from', 'Reply-To' => 'reply-to', 'Return-Path' => 'return-path', 'To' => 'to', 'Cc' => 'cc', 'Date' => 'date',
            'Subject' => 'subject', 'Message-ID' => 'message-id', 'List-Unsubscribe' => 'list-unsubscribe', 'X-Mailer' => 'x-mailer'] as $label => $name) {
            $v = $p->root->header($name);
            if ($v !== null && $v !== '') {
                $rows .= '<tr><th>' . $e($label) . '</th><td>' . $e($one(\App\Mail\Mime\HeaderDecoder::decode($v))) . '</td></tr>';
            }
        }

        $id = (int) $msg['id'];
        $css = 'body{margin:0;font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#111;background:#f8fafc}'
            . 'main{max-width:1000px;margin:0 auto;padding:20px}h1{font-size:1.3em;margin:0 0 4px}h2{font-size:1.05em;margin:24px 0 8px}'
            . 'section{background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:14px 16px}table{border-collapse:collapse;width:100%}'
            . 'th{text-align:left;vertical-align:top;padding:4px 12px 4px 0;white-space:nowrap;font-weight:600}td{padding:4px 8px 4px 0;overflow-wrap:anywhere}'
            . '.muted{color:#64748b}.small{font-size:.9em}.badge{display:inline-block;white-space:nowrap;padding:1px 8px;border-radius:999px;font-size:.9em;font-weight:600}'
            . '.ok{background:#dcfce7;color:#166534}.bad{background:#fee2e2;color:#991b1b}.warn{background:#fef3c7;color:#92400e}'
            . 'ol{list-style:none;margin:0;padding:0}li{display:flex;gap:10px;padding:6px 0;border-bottom:1px solid #f1f5f9}li:last-child{border:0}'
            . '.n{flex:0 0 22px;height:22px;border-radius:50%;background:#e2e8f0;text-align:center;font-size:.8em;line-height:22px}'
            . 'pre{white-space:pre-wrap;overflow-wrap:anywhere;font:12px/1.45 ui-monospace,SFMono-Regular,Menlo,monospace;margin:0}'
            . '.links a{margin-right:14px}a{color:#2563eb}'
            . '@media (prefers-color-scheme:dark){body{background:#0f172a;color:#e2e8f0}section{background:#111827;border-color:#1f2937}'
            . 'li{border-color:#1f2937}.n{background:#1f2937}.muted{color:#94a3b8}a{color:#93c5fd}}';
        $size = strlen($raw);
        $shown = $size > 2_000_000 ? substr($raw, 0, 2_000_000) : $raw;
        return '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="referrer" content="no-referrer"><title>Quelltext: ' . $e($msg['subject']) . '</title><style>' . $css . '</style></head><body><main>'
            . '<h1>' . $e($msg['subject'] !== '' ? $msg['subject'] : '(ohne Betreff)') . '</h1>'
            . '<p class="links small"><a href="' . $e($base . '/message/' . $id . '/source') . '" download>Als .eml herunterladen</a>'
            . '<a href="' . $e($base . '/message/' . $id . '/source?view=raw') . '" target="_blank" rel="noopener">Nur Rohtext</a>'
            . '<span class="muted">' . number_format($size / 1024, 1, ',', '.') . ' KB</span></p>'
            . '<h2>Absenderprüfung durch Ihren Mailserver</h2><section><table>' . $authHtml . '</table>' . $authNote . '</section>'
            . ($hops !== '' ? '<h2>Weg der Mail (' . count($received) . ' Stationen, älteste zuerst)</h2><section><ol>' . $hops . '</ol></section>' : '')
            . '<h2>Kopfzeilen</h2><section><table>' . $rows . '</table></section>'
            . '<h2>Quelltext' . ($shown !== $raw ? ' (gekürzt auf 2 MB)' : '') . '</h2><section><pre>' . $e($shown) . '</pre></section>'
            . '</main></body></html>';
    }

    /** Sammelaktionen: { ids: [], action: read|unread|flag|unflag|move|archive|spam|notspam|delete|delete_forever, folder_id? } */
    public function action(Request $req): Response
    {
        $ids = array_values(array_filter(array_map('intval', (array) $req->input('ids', []))));
        // Massenaktion: alle Treffer einer Ansicht/Suche statt einzelner IDs
        $sel = $req->input('select');
        if (!$ids && is_array($sel)) {
            $ids = (new MailService())->ids((string) ($sel['view'] ?? 'inbox'), (string) ($sel['q'] ?? ''), isset($sel['account_id']) ? (int) $sel['account_id'] : null);
        }
        if (!$ids) {
            return Response::error('Keine Nachrichten ausgewählt.', 422);
        }
        $svc = new MailService();
        $action = (string) $req->input('action', '');
        $n = match ($action) {
            'read' => $svc->setFlag($ids, 'seen', true),
            'unread' => $svc->setFlag($ids, 'seen', false),
            'flag' => $svc->setFlag($ids, 'flagged', true),
            'unflag' => $svc->setFlag($ids, 'flagged', false),
            'move' => $svc->move($ids, (int) $req->input('folder_id')),
            'archive' => $svc->moveToRole($ids, 'archive'),
            'spam' => (static function () use ($svc, $ids) { SpamFilter::train($ids, true); return $svc->moveToRole($ids, 'junk'); })(),
            'notspam' => (static function () use ($svc, $ids) {
                SpamFilter::train($ids, false);
                try {
                    $svc->setKeyword($ids, '$Junk', false);
                    $svc->setKeyword($ids, '$NotJunk', true);
                } catch (\Throwable) {
                    // Server ohne Schlüsselwörter
                }
                return $svc->moveToRole($ids, 'inbox');
            })(),
            'delete' => $svc->delete($ids, false),
            'delete_forever' => $svc->delete($ids, true),
            'snooze' => Snooze::set($ids, (string) $req->input('until', ''), (bool) $req->input('no_reply', false)),
            'unsnooze' => Snooze::set($ids, null),
            'noreply' => $svc->setReplyDismissed($ids, true),
            'needreply' => $svc->setReplyDismissed($ids, false),
            'tag' => Tags::apply($ids, (string) $req->input('tag', ''), true),
            'untag' => Tags::apply($ids, (string) $req->input('tag', ''), false),
            default => throw new \InvalidArgumentException('Unbekannte Aktion.'),
        };
        if (in_array($action, ['delete_forever'], true)) {
            Audit::log('mail.delete_forever', ['count' => $n]);
        }
        $out = ['ok' => true, 'count' => $n];
        // Verschobenes lässt sich zehn Minuten lang zurückholen
        if (in_array($action, ['archive', 'delete', 'move'], true) && $svc->moved && $n <= 2000) {
            $out['undo'] = Crypto::fromConfig()->encrypt((string) json_encode(['exp' => time() + 600, 'moves' => $svc->moved]));
        }
        return Response::json($out + AppController::countsData());
    }

    /** Rückgängig für Archivieren/Löschen/Verschieben: { token } aus der Antwort von action() */
    public function undo(Request $req): Response
    {
        try {
            $data = json_decode(Crypto::fromConfig()->decrypt((string) $req->input('token', '')), true);
        } catch (\Throwable) {
            $data = null;
        }
        if (!is_array($data) || (int) ($data['exp'] ?? 0) < time()) {
            return Response::error('Das lässt sich nicht mehr rückgängig machen.', 410);
        }
        $n = (new MailService())->undoMoves((array) ($data['moves'] ?? []));
        return Response::json(['ok' => true, 'count' => $n] + AppController::countsData());
    }

    public function unsubscribe(Request $req): Response
    {
        $user = \App\Core\Auth::user();
        $res = Unsubscriber::unsubscribe((int) $req->param('id'), (string) $user['username']);
        return Response::json(['ok' => in_array($res['status'], ['done', 'manual', 'pending'], true)] + $res);
    }

    public function unsubscribes(Request $req): Response
    {
        return Response::json(['items' => Database::get()->all('SELECT * FROM #__unsubscribes ORDER BY id DESC LIMIT 200')]);
    }

    /** Absender (Adresse oder ganze Domain) blockieren: künftig und rückwirkend in den Spam-Ordner. */
    public function blockSender(Request $req): Response
    {
        $scope = $req->input('scope') === 'domain' ? 'domain' : 'address';
        $res = Rules::blockSender((string) $req->input('email', ''), $scope);
        Audit::log('sender.blocked', ['email' => (string) $req->input('email', ''), 'scope' => $scope, 'moved' => $res['moved']]);
        return Response::json(['ok' => true] + $res + AppController::countsData());
    }

    public function tags(Request $req): Response
    {
        return Response::json(['items' => Tags::all(), 'colors' => Tags::COLORS]);
    }

    public function saveTag(Request $req): Response
    {
        $id = $req->param('id') !== null ? (int) $req->param('id') : null;
        return Response::json(['item' => Tags::save($req->all(), $id), 'items' => Tags::all()]);
    }

    public function deleteTag(Request $req): Response
    {
        Tags::delete((int) $req->param('id'));
        return Response::json(['ok' => true, 'items' => Tags::all()]);
    }

    public function searches(Request $req): Response
    {
        return Response::json(['items' => SavedSearches::all(true)]);
    }

    public function saveSearch(Request $req): Response
    {
        $id = $req->param('id') !== null ? (int) $req->param('id') : null;
        return Response::json(['item' => SavedSearches::save($req->all(), $id), 'items' => SavedSearches::all(true)]);
    }

    public function deleteSearch(Request $req): Response
    {
        SavedSearches::delete((int) $req->param('id'));
        return Response::json(['ok' => true, 'items' => SavedSearches::all(true)]);
    }

    public function allowImages(Request $req): Response
    {
        $email = (string) $req->input('email', '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return Response::error('Ungültige Adresse.', 422);
        }
        (new MailService())->allowImagesFor($email);
        return Response::json(['ok' => true]);
    }

    /** Adressvorschläge aus dem Adressbuch (das sich aus gesendeten und empfangenen Mails selbst füllt). */
    public function addresses(Request $req): Response
    {
        $q = trim((string) ($req->query['q'] ?? ''));
        if (mb_strlen($q) < 1) {
            return Response::json(['items' => []]);
        }
        Session::release();
        Contacts::backfill(); // einmalig, danach sofort zurück
        // Echte Kontakte zuerst, dann gelernte Adressen (ohne doppelte)
        $items = [];
        $seen = [];
        foreach (array_merge(\App\Contacts\AddressBook::suggest($q, 8), Contacts::suggest($q, 8)) as $s) {
            $key = mb_strtolower($s['email']);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $items[] = $s;
            }
        }
        return Response::json(['items' => array_slice($items, 0, 8)]);
    }

    public function createFolder(Request $req): Response
    {
        $f = (new MailService())->createFolder(
            (int) $req->input('account_id'),
            (string) $req->input('name', ''),
            null,
            $req->input('parent_id') ? (int) $req->input('parent_id') : null,
        );
        return Response::json(['ok' => true, 'folder' => Folders::toPublic($f)] + AppController::countsData());
    }

    public function deleteFolder(Request $req): Response
    {
        (new MailService())->deleteFolder((int) $req->param('id'));
        return Response::json(['ok' => true] + AppController::countsData());
    }

    /** Ordner-Einstellungen: { sync_enabled?, role? } */
    public function folderSettings(Request $req): Response
    {
        $id = (int) $req->param('id');
        $f = Folders::find($id);
        if ($f === null) {
            return Response::error('Ordner nicht gefunden.', 404);
        }
        $upd = [];
        if ($req->input('sync_enabled') !== null) {
            $upd['sync_enabled'] = filter_var($req->input('sync_enabled'), FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        }
        if ($req->input('role') !== null) {
            $role = (string) $req->input('role');
            if (!in_array($role, ['', 'inbox', 'sent', 'drafts', 'trash', 'junk', 'archive'], true)) {
                return Response::error('Ungültige Rolle.', 422);
            }
            if ($role !== '') {
                Database::get()->update('folders', ['role' => null], 'account_id = :a AND role = :r', ['a' => (int) $f['account_id'], 'r' => $role]);
            }
            $upd['role'] = $role === '' ? null : $role;
        }
        if ($upd) {
            Database::get()->update('folders', $upd, 'id = :id', ['id' => $id]);
        }
        return Response::json(['ok' => true] + AppController::countsData());
    }

    public function cleanup(Request $req): Response
    {
        $acc = (string) ($req->query['account_id'] ?? '');
        return Response::json(Cleanup::overview($acc !== '' ? (int) $acc : null, ($req->query['sort'] ?? '') === 'count' ? 'count' : 'size'));
    }

    /** Vorschau „ältere Nachrichten“: Anzahl und Suchausdruck für die Massenaktion. */
    public function cleanupOld(Request $req): Response
    {
        $acc = (string) ($req->query['account_id'] ?? '');
        $view = ($req->query['scope'] ?? 'inbox') === 'all' ? 'all' : 'inbox';
        $q = Cleanup::oldQuery((int) ($req->query['months'] ?? 12), ($req->query['only_read'] ?? '1') === '1', ($req->query['keep_flagged'] ?? '1') === '1');
        $ids = (new MailService())->ids($view, $q, $acc !== '' ? (int) $acc : null);
        $bytes = 0;
        if ($ids) {
            $db = Database::get();
            foreach (array_chunk($ids, 1000) as $chunk) {
                [$in, $p] = $db->in($chunk, 'c');
                $bytes += (int) $db->value("SELECT COALESCE(SUM(size), 0) FROM #__messages WHERE id IN {$in}", $p);
            }
        }
        return Response::json(['count' => count($ids), 'bytes' => $bytes, 'view' => $view, 'q' => $q, 'capped' => count($ids) >= 5000]);
    }

    public function attachments(Request $req): Response
    {
        $acc = $req->query['account_id'] ?? '';
        return Response::json(Attachments::list(
            (string) ($req->query['q'] ?? ''),
            (string) ($req->query['type'] ?? ''),
            $acc !== '' ? (int) $acc : null,
            (int) ($req->query['limit'] ?? 50),
            (int) ($req->query['offset'] ?? 0)
        ));
    }
}
