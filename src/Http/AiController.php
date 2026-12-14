<?php
declare(strict_types=1);

namespace App\Http;

use App\Ai\AiException;
use App\Ai\Assistant;
use App\Ai\Claude;
use App\Ai\Rewriter;
use App\Core\Audit;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Mail\HtmlToText;
use App\Mail\MailService;
use App\Mail\Threads;
use App\Calendar\Calendar;
use App\Calendar\Ics;

/** Umformulieren mit Claude (direkter API-Aufruf mit hinterlegtem Schlüssel). */
final class AiController
{
    private const PER_HOUR = 120;

    public function rewrite(Request $req): Response
    {
        Session::release();
        @set_time_limit(130);
        try {
            $claude = Claude::fromSettings();
            if ($claude === null) {
                return Response::error('Für das Umformulieren ist noch kein Claude-API-Schlüssel hinterlegt (Einstellungen → KI-Schnittstelle).', 409, ['not_configured' => true]);
            }
            if ($this->tooMany()) {
                return Response::error('Stundenlimit für KI-Umformulierungen erreicht. Bitte später erneut versuchen.', 429);
            }
            $preset = (string) $req->input('preset', 'improve');
            $selection = filter_var($req->input('selection', false), FILTER_VALIDATE_BOOLEAN);
            $html = (string) $req->input('html', '');
            $res = (new Rewriter($claude))->rewrite($html, $preset, (string) $req->input('instruction', ''), $selection);
            // Nur Metadaten protokollieren – nie den Text.
            Audit::log('ai.rewrite', ['preset' => $preset, 'chars' => mb_strlen(strip_tags($html)), 'selection' => $selection, 'model' => $claude->model()]);
            return Response::json(['ok' => true, 'html' => $res['html']]);
        } catch (AiException $e) {
            return Response::error($e->getMessage(), 422);
        }
    }

    /** Zusammenfassung einer empfangenen Nachricht. */
    public function summarize(Request $req): Response
    {
        return $this->withMail($req, 'ai.summarize', function (Assistant $a, array $mail) {
            return ['ok' => true] + $a->summarize($mail);
        });
    }

    /** Drei Antwortvorschläge zu einer empfangenen Nachricht. */
    public function suggest(Request $req): Response
    {
        $hint = (string) $req->input('hint', '');
        return $this->withMail($req, 'ai.suggest', function (Assistant $a, array $mail) use ($hint) {
            return ['ok' => true, 'replies' => $a->suggestReplies($mail, $hint), 'thread' => count($mail['thread'] ?? [])];
        }, true);
    }

    /** Übersetzung einer empfangenen Nachricht. */
    public function translate(Request $req): Response
    {
        $target = (string) $req->input('target', 'Deutsch');
        return $this->withMail($req, 'ai.translate', function (Assistant $a, array $mail) use ($target) {
            return ['ok' => true] + $a->translate($mail, $target);
        });
    }

    /** Termin aus einer Mail vorschlagen – gespeichert wird erst nach Bestätigung im Termin-Dialog. */
    public function event(Request $req): Response
    {
        return $this->withMail($req, 'ai.event', function (Assistant $a, array $mail) {
            $tz = \App\Calendar\Calendar::timezone();
            $today = (new \DateTimeImmutable('now', new \DateTimeZone($tz)))->format('l, Y-m-d');
            return ['ok' => true] + $a->extractEvent($mail, $today, $tz);
        });
    }

    /** Tagesüberblick über ungelesene Post und anstehende Termine. */
    public function briefing(Request $req): Response
    {
        Session::release();
        @set_time_limit(130);
        try {
            $claude = Claude::fromSettings();
            if ($claude === null) {
                return Response::error('Für diese Funktion ist noch kein Claude-API-Schlüssel hinterlegt (Einstellungen → KI-Schnittstelle).', 409, ['not_configured' => true]);
            }
            if ($this->tooMany()) {
                return Response::error('Stundenlimit für KI-Anfragen erreicht. Bitte später erneut versuchen.', 429);
            }
            $svc = new MailService();
            $list = $svc->list('unread', '', 80, 0);
            $mails = array_map(static fn ($m) => [
                'id' => $m['id'],
                'from' => $m['from_name'] !== '' ? $m['from_name'] . ' <' . $m['from_email'] . '>' : $m['from_email'],
                'subject' => (string) $m['subject'],
                'snippet' => (string) $m['snippet'],
                'date' => (string) $m['date'],
                'account' => (string) ($m['account_name'] ?? ''),
            ], array_values(array_filter($list['items'], static fn ($m) => !$m['is_newsletter'] || count($list['items']) < 30)));
            $tz = Calendar::timezone();
            $events = [];
            foreach (Calendar::upcoming(3, 30) as $e) {
                $row = ['all_day' => $e['all_day'] ? 1 : 0,
                    'start_at' => $e['all_day'] ? $e['occ_start'] . ' 00:00:00' : str_replace(['T', 'Z'], [' ', ''], $e['occ_start']),
                    'end_at' => $e['all_day'] ? $e['occ_end'] . ' 00:00:00' : str_replace(['T', 'Z'], [' ', ''], $e['occ_end'])];
                $events[] = [
                    'when' => Calendar::when($row, true),
                    'summary' => $e['summary'],
                    'location' => $e['location'],
                    'status' => $e['my_partstat'] === 'NEEDS-ACTION' ? 'Einladung noch nicht beantwortet' : '',
                ];
            }
            $now = new \DateTimeImmutable('now', Ics::zone($tz) ?? new \DateTimeZone('UTC'));
            $days = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];
            $res = (new Assistant($claude))->briefing($mails, $events, $days[(int) $now->format('N') - 1] . ', ' . $now->format('d.m.Y H:i'));
            $byId = [];
            foreach ($list['items'] as $m) {
                $byId[$m['id']] = $m;
            }
            foreach ($res['important'] as &$i) {
                $m = $byId[$i['id']];
                $i += ['subject' => $m['subject'], 'from' => $m['from_name'] ?: $m['from_email'], 'account_color' => $m['account_color']];
            }
            unset($i);
            Audit::log('ai.briefing', ['mails' => count($mails), 'events' => count($events), 'model' => $claude->model()]);
            return Response::json(['ok' => true, 'unread' => $list['total'], 'events' => $events] + $res);
        } catch (AiException $e) {
            return Response::error($e->getMessage(), 422);
        }
    }

    private function withMail(Request $req, string $action, callable $fn, bool $withThread = false): Response
    {
        Session::release();
        @set_time_limit(130);
        try {
            $claude = Claude::fromSettings();
            if ($claude === null) {
                return Response::error('Für diese Funktion ist noch kein Claude-API-Schlüssel hinterlegt (Einstellungen → KI-Schnittstelle).', 409, ['not_configured' => true]);
            }
            if ($this->tooMany()) {
                return Response::error('Stundenlimit für KI-Anfragen erreicht. Bitte später erneut versuchen.', 429);
            }
            $svc = new MailService();
            $msg = $svc->findOrFail((int) $req->input('message_id', 0));
            $p = $svc->parsed($msg);
            $text = trim((string) $p->text);
            if ($text === '' && $p->html !== null) {
                $text = HtmlToText::convert($p->html, false);
            }
            $from = $p->from['name'] !== '' ? $p->from['name'] . ' <' . $p->from['email'] . '>' : $p->from['email'];
            $mail = [
                'subject' => $p->subject !== '' ? $p->subject : (string) $msg['subject'],
                'from' => $from,
                'date' => (string) ($p->date ?? $msg['received_at']),
                'text' => $text,
            ];
            if ($withThread) {
                $mail['thread'] = self::threadTexts($svc, $msg);
            }
            $res = $fn(new Assistant($claude), $mail);
            // Nur Metadaten protokollieren – nie den Inhalt.
            Audit::log($action, ['message_id' => (int) $msg['id'], 'chars' => mb_strlen($text), 'model' => $claude->model()]);
            return Response::json($res);
        } catch (AiException $e) {
            return Response::error($e->getMessage(), 422);
        }
    }

    /** Frühere Nachrichten derselben Unterhaltung als Text (höchstens fünf, die neuesten). */
    private static function threadTexts(MailService $svc, array $msg): array
    {
        $out = [];
        $items = array_values(array_filter(Threads::messages($msg), static fn ($t) => (int) $t['id'] !== (int) $msg['id']));
        $ownDate = (string) ($msg['sent_at'] ?? $msg['received_at']);
        foreach (array_slice($items, -5) as $t) {
            if (str_replace(['T', 'Z'], [' ', ''], (string) $t['date']) > $ownDate) {
                continue; // nur, was vor der beantworteten Nachricht kam
            }
            try {
                $m = $svc->find((int) $t['id']);
                if ($m === null) {
                    continue;
                }
                $p = $svc->parsed($m);
                $text = trim((string) $p->text);
                if ($text === '' && $p->html !== null) {
                    $text = HtmlToText::convert($p->html, false);
                }
                // Zitate abschneiden – der Verlauf steht ja schon einzeln da
                $text = preg_replace('/\n(Am .{5,120} schrieb .{1,200}:|On .{5,120} wrote:|-----\s*Original|>).*$/su', '', "\n" . $text) ?? $text;
                $out[] = ['date' => (string) $t['date'], 'from' => ($t['folder_role'] === 'sent' ? 'Ich (' . $t['from_email'] . ')' : ($t['from_name'] ?: $t['from_email'])), 'text' => trim($text)];
            } catch (\Throwable) {
                continue;
            }
        }
        return $out;
    }

    public function test(Request $req): Response
    {
        Session::release();
        @set_time_limit(30);
        try {
            $claude = Claude::fromSettings();
            if ($claude === null) {
                return Response::error('Es ist noch kein API-Schlüssel hinterlegt.', 409);
            }
            $info = $claude->test();
            return Response::json(['ok' => true, 'message' => 'Verbindung erfolgreich – Modell: ' . $info['name'] . '.'] + $info);
        } catch (AiException $e) {
            return Response::error($e->getMessage(), 422);
        }
    }

    public function presets(Request $req): Response
    {
        $out = [];
        foreach (Rewriter::PRESETS as $k => [$label]) {
            $out[] = ['key' => $k, 'label' => $label];
        }
        return Response::json(['items' => $out]);
    }

    private function tooMany(): bool
    {
        $db = Database::get();
        $n = (int) $db->value(
            'SELECT COUNT(*) FROM #__audit_log WHERE action IN (\'ai.rewrite\', \'ai.summarize\', \'ai.suggest\', \'ai.translate\', \'ai.briefing\') AND created_at > :s',
            ['s' => gmdate('Y-m-d H:i:s', time() - 3600)]
        );
        return $n >= self::PER_HOUR;
    }
}
