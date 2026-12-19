<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\I18n;
use App\Core\Request;
use App\Core\Response;
use App\Mail\SharedFiles;

/** Große Anhänge als Download-Link: öffentlicher Download und Verwaltung in den Einstellungen. */
final class SharedFilesController
{
    /** GET /d/<token> – ohne Anmeldung, für die Empfänger der Mail. */
    public function download(Request $req): Response
    {
        $row = SharedFiles::findValid((string) $req->param('token'));
        if ($row === null) {
            return $this->gone();
        }
        SharedFiles::countDownload((int) $row['id']);
        // Immer als Download (nie im Browser anzeigen): keine fremden HTML-/SVG-Inhalte unter unserer Adresse
        return Response::file(SharedFiles::path($row['storage_name']), 'application/octet-stream', $row['filename'])
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function index(Request $req): Response
    {
        return Response::json(['files' => SharedFiles::active(), 'days' => SharedFiles::days()]);
    }

    public function revoke(Request $req): Response
    {
        SharedFiles::revoke((int) $req->param('id'));
        return Response::json(['files' => SharedFiles::active()]);
    }

    private function gone(): Response
    {
        $e = static fn (string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $html = '<!DOCTYPE html><html lang="' . I18n::lang() . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex"><title>' . $e(I18n::t('Download nicht verfügbar')) . '</title>'
            . '<style>body{font-family:system-ui,sans-serif;max-width:32rem;margin:15vh auto;padding:0 1rem;color:#1f2937;line-height:1.5}h1{font-size:1.3rem}</style></head><body>'
            . '<h1>' . $e(I18n::t('Dieser Download-Link ist abgelaufen oder wurde zurückgezogen.')) . '</h1>'
            . '<p>' . $e(I18n::t('Bitte fragen Sie den Absender nach einem neuen Link.')) . '</p></body></html>';
        return Response::html($html, 410)->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
