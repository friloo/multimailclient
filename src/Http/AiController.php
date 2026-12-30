<?php
declare(strict_types=1);

namespace App\Http;

use App\Ai\AiException;
use App\Ai\Assistant;
use App\Ai\Providers;
use App\Ai\Rewriter;
use App\Core\Audit;
use App\Support\MorningMail;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Mail\FolderSuggest;
use App\Mail\HtmlToText;
use App\Mail\MailService;
use App\Mail\Threads;
use App\Calendar\Calendar;
use App\Calendar\Ics;

/** KI-Funktionen im Postfach (direkter API-Aufruf beim gewählten Anbieter). */
final class AiController
{
    private const PER_HOUR = 120;

    public function rewrite(Request $req): Response
    {
        Session::release();
        @set_time_limit(130);
        try {
            $claude = Providers::fromSettings();
            if ($claude === null) {
                return Response::error('Für das Umformulieren ist noch keine KI eingerichtet (Einstellungen → KI-Schnittstelle).', 409, ['not_configured' => true]);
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

    /** Nachfassen: Erinnerungstext für eine eigene Mail ohne Antwort. Es entsteht nur ein Entwurf. */
    public function followup(Request $req): Response
    {
        $hint = (string) $req->input('hint', '');
        return $this->withMail($req, 'ai.followup', function (Assistant $a, array $mail) use ($hint) {
            $text = $a->followup($mail, $hint);
            return ['ok' => true, 'text' => $text, 'html' => TextToHtml::convert($text)];
        });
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
            $claude = Providers::fromSettings();
            if ($claude === null) {
                return Response::error('Für diese Funktion ist noch keine KI eingerichtet (Einstellungen → KI-Schnittstelle).', 409, ['not_configured' => true]);
            }
            if ($this->tooMany()) {
                return Response::error('Stundenlimit für KI-Anfragen erreicht. Bitte später erneut versuchen.', 429);
            }
            $data = MorningMail::collect(3);
            $list = $data['list'];
            $mails = $data['mails'];
            $events = array_map(static fn ($e) => array_diff_key($e, ['start' => 1]), $data['events']);
            $now = new \DateTimeImmutable('now', Ics::zone(Calendar::timezone()) ?? new \DateTimeZone('UTC'));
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

    /**
     * „Wohin damit?“ – Ordnervorschlag. Ohne Claude (oder bei einem Fehler) aus den bisherigen Ablagen.
     * Verschoben wird erst, wenn der Nutzer den Vorschlag anklickt.
     */
    public function folder(Request $req): Response
    {
        Session::release();
        @set_time_limit(60);
        $svc = new MailService();
        $msg = $svc->findOrFail((int) $req->input('message_id', 0));
        $cands = FolderSuggest::candidates((int) $msg['account_id']);
        $history = FolderSuggest::history($msg, $cands);
        $pick = static fn (?int $id): ?array => $id !== null && isset($cands[$id]) ? ['id' => $id, 'path' => $cands[$id]['path']] : null;
        $out = ['source' => 'history', 'folder' => $pick(FolderSuggest::fromHistory($history)), 'reason' => '', 'alternatives' => [], 'new_folder' => '', 'note' => ''];
        if ($out['folder'] !== null) {
            $h = $history[$out['folder']['id']];
            $out['reason'] = $h['thread'] ? 'Dort liegt bereits ein Teil dieser Unterhaltung.' : ($h['sender'] ? 'Dort liegen schon ' . $h['sender'] . ' Mail(s) dieses Absenders.' : 'Dort liegen schon Mails von dieser Domain.');
        }
        $claude = Providers::fromSettings();
        if ($claude !== null && $cands) {
            if ($this->tooMany()) {
                $out['note'] = 'Stundenlimit für KI-Anfragen erreicht – Vorschlag aus bisherigen Ablagen.';
            } else {
                try {
                    $p = \App\Mail\Mime\ParsedMessage::fromRaw($svc->raw($msg)); // verschlüsselte Mails gehen nicht entschlüsselt an die KI
                    $text = trim((string) $p->text);
                    if ($text === '' && $p->html !== null) {
                        $text = HtmlToText::convert($p->html, false);
                    }
                    $from = $p->from['name'] !== '' ? $p->from['name'] . ' <' . $p->from['email'] . '>' : $p->from['email'];
                    $mail = ['subject' => $p->subject !== '' ? $p->subject : (string) $msg['subject'], 'from' => $from, 'date' => (string) ($p->date ?? $msg['received_at']), 'text' => $text !== '' ? $text : '(kein Text)'];
                    $r = (new Assistant($claude))->suggestFolder($mail, $cands, FolderSuggest::historyText($history, $cands));
                    $out = ['source' => 'ai', 'folder' => $pick($r['folder_id']), 'reason' => $r['reason'],
                        'alternatives' => array_values(array_filter(array_map($pick, $r['alternatives']))), 'new_folder' => $r['new_folder'], 'note' => ''];
                    Audit::log('ai.folder', ['message_id' => (int) $msg['id'], 'chars' => mb_strlen($text), 'model' => $claude->model()]);
                } catch (AiException $e) {
                    $out['note'] = $e->getMessage() . ' Vorschlag aus bisherigen Ablagen.';
                }
            }
        }
        if ($out['source'] === 'history' && $out['folder'] !== null) {
            // weitere Ordner aus der Geschichte als Alternativen
            uasort($history, static fn ($a, $b) => ($b['thread'] * 5 + $b['sender'] * 3 + $b['domain']) <=> ($a['thread'] * 5 + $a['sender'] * 3 + $a['domain']));
            foreach (array_keys($history) as $fid) {
                if ($fid !== $out['folder']['id'] && count($out['alternatives']) < 2 && ($f = $pick($fid))) {
                    $out['alternatives'][] = $f;
                }
            }
        }
        if ($out['source'] === 'history' && $out['folder'] === null && $out['note'] === '') {
            $out['source'] = 'none';
        }
        return Response::json(['ok' => true, 'account_id' => (int) $msg['account_id'], 'ai_configured' => $claude !== null] + $out);
    }

    private function withMail(Request $req, string $action, callable $fn, bool $withThread = false): Response
    {
        Session::release();
        @set_time_limit(130);
        try {
            $claude = Providers::fromSettings();
            if ($claude === null) {
                return Response::error('Für diese Funktion ist noch keine KI eingerichtet (Einstellungen → KI-Schnittstelle).', 409, ['not_configured' => true]);
            }
            if ($this->tooMany()) {
                return Response::error('Stundenlimit für KI-Anfragen erreicht. Bitte später erneut versuchen.', 429);
            }
            $svc = new MailService();
            $msg = $svc->findOrFail((int) $req->input('message_id', 0));
            $p = \App\Mail\Mime\ParsedMessage::fromRaw($svc->raw($msg)); // verschlüsselte Mails gehen nicht entschlüsselt an die KI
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
                $p = \App\Mail\Mime\ParsedMessage::fromRaw($svc->raw($m)); // verschlüsselte Mails gehen nicht entschlüsselt an die KI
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
            $claude = Providers::fromSettings();
            if ($claude === null) {
                return Response::error('Die KI ist noch nicht vollständig eingerichtet (Schlüssel, Modell oder Adresse fehlt).', 409);
            }
            $info = $claude->test();
            return Response::json(['ok' => true, 'message' => 'Verbindung erfolgreich – Modell: ' . $info['name'] . '.'] + $info);
        } catch (AiException $e) {
            return Response::error($e->getMessage(), 422);
        }
    }

    /** Modelle, die der gewählte Anbieter nennt – für die Auswahl in den Einstellungen. */
    public function models(Request $req): Response
    {
        Session::release();
        @set_time_limit(30);
        try {
            $id = (string) $req->input('provider', Providers::current());
            if (!Providers::exists($id)) {
                return Response::error('Unbekannter Anbieter.', 422);
            }
            $p = Providers::LIST[$id];
            if ($p['key'] && !Providers::hasKey($id)) {
                return Response::error('Bitte zuerst den API-Schlüssel speichern.', 409);
            }
            if (Providers::baseUrl($id) === '') {
                return Response::error('Bitte zuerst die Server-Adresse speichern.', 409);
            }
            $tmp = Providers::make($id, Providers::model($id) !== '' ? Providers::model($id) : '-');
            $items = array_slice($tmp?->models() ?? [], 0, 500);
            return Response::json(['ok' => true, 'items' => $items]);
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
            'SELECT COUNT(*) FROM #__audit_log WHERE action IN (\'ai.rewrite\', \'ai.summarize\', \'ai.suggest\', \'ai.translate\', \'ai.briefing\', \'ai.folder\') AND created_at > :s',
            ['s' => gmdate('Y-m-d H:i:s', time() - 3600)]
        );
        return $n >= self::PER_HOUR;
    }
}
