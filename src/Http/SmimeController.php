<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\Audit;
use App\Core\Request;
use App\Core\Response;
use App\Mail\Accounts;
use App\Mail\Smime;

/** S/MIME: eigene Zertifikate je Konto, Zertifikate der Empfänger, Prüfung beim Schreiben. */
final class SmimeController
{
    public function index(Request $req): Response
    {
        return Response::json(self::state());
    }

    private static function state(): array
    {
        $accounts = [];
        foreach (Accounts::all() as $a) {
            $accounts[] = ['account_id' => (int) $a['id'], 'identity' => Smime::identityPublic((int) $a['id'])];
        }
        return ['available' => Smime::available(), 'accounts' => $accounts] + Smime::certs();
    }

    public function import(Request $req): Response
    {
        $id = (int) $req->param('id');
        $account = Accounts::findOrFail($id);
        $data = self::upload($req, 50_000);
        $identity = Smime::import($id, $data, (string) $req->input('password', ''));
        Audit::log('smime.import', ['account' => $account['email'], 'certificate' => $identity['subject'], 'valid_to' => $identity['not_after']]);
        return Response::json(['ok' => true] + self::state());
    }

    public function remove(Request $req): Response
    {
        $id = (int) $req->param('id');
        $account = Accounts::findOrFail($id);
        Smime::remove($id);
        Audit::log('smime.remove', ['account' => $account['email']]);
        return Response::json(['ok' => true] + self::state());
    }

    public function signDefault(Request $req): Response
    {
        $id = (int) $req->param('id');
        Accounts::findOrFail($id);
        Smime::setSignDefault($id, filter_var($req->input('on'), FILTER_VALIDATE_BOOLEAN));
        return Response::json(['ok' => true] + self::state());
    }

    /** Zertifikat eines Empfängers von Hand hinzufügen (.cer/.crt/.pem). */
    public function importCert(Request $req): Response
    {
        $data = self::upload($req, 50_000);
        $pem = str_contains($data, '-----BEGIN CERTIFICATE-----') ? $data
            : "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($data), 64, "\n") . "-----END CERTIFICATE-----\n";
        if (!preg_match('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $pem, $m) || ($info = Smime::info($m[0])) === null) {
            return Response::error('Die Datei ist kein lesbares Zertifikat (.cer, .crt oder .pem).', 422);
        }
        if (!$info['emails']) {
            return Response::error('Im Zertifikat steht keine E-Mail-Adresse.', 422);
        }
        Smime::rememberCert($m[0], 'manual');
        Audit::log('smime.cert_import', ['emails' => $info['emails']]);
        return Response::json(['ok' => true] + self::state());
    }

    public function forgetCert(Request $req): Response
    {
        Smime::forgetCert((int) $req->param('id'));
        return Response::json(['ok' => true] + self::state());
    }

    public function confirmCandidate(Request $req): Response
    {
        $id = (int) $req->param('id');
        Smime::confirmCandidate($id);
        Audit::log('smime.cert_confirm', ['candidate' => $id]);
        return Response::json(['ok' => true] + self::state());
    }

    public function discardCandidate(Request $req): Response
    {
        Smime::discardCandidate((int) $req->param('id'));
        return Response::json(['ok' => true] + self::state());
    }

    /** Für das Schreibfenster: Kann dieses Konto signieren, fehlen Zertifikate für die Empfänger? */
    public function check(Request $req): Response
    {
        $emails = array_values(array_filter(array_map('strval', (array) $req->input('emails', [])), static fn ($e) => $e !== ''));
        $id = Smime::identityPublic((int) $req->input('account_id', 0));
        return Response::json([
            'available' => Smime::available(),
            'identity' => $id !== null && !$id['expired'],
            'missing' => $missing = Smime::missingCerts(array_slice($emails, 0, 200)),
            'pending' => Smime::pendingFor($missing),
        ]);
    }

    private static function upload(Request $req, int $max): string
    {
        $file = $req->files['file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new \InvalidArgumentException('Bitte eine Datei auswählen.');
        }
        if ((int) $file['size'] > $max) {
            throw new \InvalidArgumentException('Die Datei ist zu groß für ein Zertifikat.');
        }
        return (string) file_get_contents((string) $file['tmp_name']);
    }
}
