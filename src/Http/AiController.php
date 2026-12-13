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
            return ['ok' => true, 'replies' => $a->suggestReplies($mail, $hint)];
        });
    }

    private function withMail(Request $req, string $action, callable $fn): Response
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
            $res = $fn(new Assistant($claude), $mail);
            // Nur Metadaten protokollieren – nie den Inhalt.
            Audit::log($action, ['message_id' => (int) $msg['id'], 'chars' => mb_strlen($text), 'model' => $claude->model()]);
            return Response::json($res);
        } catch (AiException $e) {
            return Response::error($e->getMessage(), 422);
        }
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
            'SELECT COUNT(*) FROM #__audit_log WHERE action IN (\'ai.rewrite\', \'ai.summarize\', \'ai.suggest\') AND created_at > :s',
            ['s' => gmdate('Y-m-d H:i:s', time() - 3600)]
        );
        return $n >= self::PER_HOUR;
    }
}
