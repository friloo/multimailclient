<?php
declare(strict_types=1);

namespace App\Http;

use App\Ai\AiException;
use App\Ai\Claude;
use App\Ai\Rewriter;
use App\Core\Audit;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;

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
        $n = (int) $db->value('SELECT COUNT(*) FROM #__audit_log WHERE action = :a AND created_at > :s', ['a' => 'ai.rewrite', 's' => gmdate('Y-m-d H:i:s', time() - 3600)]);
        return $n >= self::PER_HOUR;
    }
}
