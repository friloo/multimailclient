<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\Audit;
use App\Core\Request;
use App\Core\Response;
use App\Mail\Pgp;

/** PGP: öffentliche Schlüssel der Empfänger verwalten, im Web Key Directory suchen, Prüfung beim Schreiben. */
final class PgpController
{
    public function index(Request $req): Response
    {
        return Response::json(['ok' => true, 'keys' => Pgp::keys()]);
    }

    /** Schlüssel hinzufügen: hochgeladene Datei oder eingefügter Text. */
    public function import(Request $req): Response
    {
        $file = $req->files['file'] ?? null;
        if (is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            if ((int) $file['size'] > 256 * 1024) {
                return Response::error('Die Datei ist zu groß für einen öffentlichen Schlüssel.', 422);
            }
            $data = (string) file_get_contents((string) $file['tmp_name']);
        } else {
            $data = (string) $req->input('key', '');
        }
        if (trim($data) === '') {
            return Response::error('Bitte eine Schlüsseldatei wählen oder den Schlüssel einfügen.', 422);
        }
        $saved = Pgp::import($data);
        Audit::log('pgp.key_import', ['emails' => array_column($saved, 'email')]);
        return Response::json(['ok' => true, 'saved' => $saved, 'keys' => Pgp::keys()]);
    }

    /** Im Web Key Directory der Empfänger-Domain suchen. */
    public function lookup(Request $req): Response
    {
        $found = [];
        $notFound = [];
        foreach (array_slice(array_unique(array_map('strtolower', array_map('strval', (array) $req->input('emails', [])))), 0, 20) as $email) {
            try {
                $r = Pgp::lookupWkd($email);
            } catch (\InvalidArgumentException) {
                $r = null;
            }
            if ($r !== null) {
                $found[] = $r;
            } else {
                $notFound[] = $email;
            }
        }
        if ($found) {
            Audit::log('pgp.key_wkd', ['emails' => array_column($found, 'email')]);
        }
        return Response::json(['ok' => true, 'found' => $found, 'not_found' => $notFound, 'keys' => Pgp::keys()]);
    }

    public function forget(Request $req): Response
    {
        Pgp::forget((int) $req->param('id'));
        return Response::json(['ok' => true, 'keys' => Pgp::keys()]);
    }

    /** Für das Schreibfenster: Für wen fehlt ein Schlüssel? */
    public function check(Request $req): Response
    {
        $emails = array_values(array_filter(array_map('strval', (array) $req->input('emails', [])), static fn ($e) => $e !== ''));
        return Response::json(['ok' => true, 'any' => (int) \App\Core\Database::get()->value('SELECT COUNT(*) FROM #__pgp_keys') > 0, 'missing' => Pgp::missingKeys(array_slice($emails, 0, 200))]);
    }
}
