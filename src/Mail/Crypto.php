<?php
declare(strict_types=1);

namespace App\Mail;

use App\Mail\Mime\ParsedMessage;

/**
 * Signierte und verschlüsselte Nachrichten erkennen.
 * S/MIME-Signaturen werden geprüft (unverändert? vertrauenswürdige Stelle? passt die Adresse?).
 * Entschlüsseln geht nur für S/MIME und nur mit einem hochgeladenen Zertifikat (siehe Smime).
 * PGP wird nur erkannt, nicht geprüft.
 */
final class Crypto
{
    public const SIGNATURE_TYPES = ['application/pkcs7-signature', 'application/x-pkcs7-signature', 'application/pgp-signature', 'application/pgp-encrypted'];

    /** @return array{kind: string, signed: bool, encrypted: bool, status: ?string, signer: ?array, from_match: ?bool, title: string, text: string}|null */
    public static function analyze(string $raw, ParsedMessage $p, ?string $caFile = null): ?array
    {
        $root = $p->root;
        $ct = $root->contentType;
        $protocol = strtolower((string) ($root->ctParams['protocol'] ?? ''));
        $smimeType = strtolower((string) ($root->ctParams['smime-type'] ?? ''));

        if ($ct === 'multipart/encrypted' || (in_array($ct, ['application/pkcs7-mime', 'application/x-pkcs7-mime'], true) && !str_contains($smimeType, 'signed'))) {
            $kind = $ct === 'multipart/encrypted' ? 'pgp' : 'smime';
            return self::result($kind, false, true, null, null, null, $p);
        }
        if ($ct === 'multipart/signed' && str_contains($protocol, 'pgp')) {
            return self::result('pgp', true, false, 'unchecked', null, null, $p);
        }
        if (($ct === 'multipart/signed' && str_contains($protocol, 'pkcs7')) || (in_array($ct, ['application/pkcs7-mime', 'application/x-pkcs7-mime'], true) && str_contains($smimeType, 'signed'))) {
            [$status, $signer, $pem] = self::verifySmime($raw, $caFile);
            $match = null;
            if ($signer !== null && $p->from['email'] !== '') {
                $match = in_array(strtolower($p->from['email']), $signer['emails'], true);
            }
            // Zertifikat für verschlüsselte Antworten merken – automatisch nur von bekannter Stelle und passend zum Absender
            if ($pem !== null) {
                try {
                    Smime::observeCert($pem, $status, (string) $p->from['email'], $match === true);
                } catch (\Throwable) {
                }
            }
            return self::result('smime', true, false, $status, $signer, $match, $p);
        }
        // Inline-PGP im Text
        $text = (string) $p->text;
        if (str_contains($text, '-----BEGIN PGP MESSAGE-----')) {
            return self::result('pgp', false, true, null, null, null, $p);
        }
        if (str_contains($text, '-----BEGIN PGP SIGNED MESSAGE-----')) {
            return self::result('pgp', true, false, 'unchecked', null, null, $p);
        }
        return null;
    }

    /** Ergebnis für eine hier entschlüsselte Mail; eine Signatur darin bleibt erhalten. */
    public static function decrypted(?array $inner, ParsedMessage $p): array
    {
        $r = $inner ?? self::result('smime', false, true, null, null, null, $p);
        $r['encrypted'] = true;
        $r['decrypted'] = true;
        if ($inner !== null && $inner['signed']) {
            $r['title'] = 'Verschlüsselt und ' . lcfirst($inner['title']);
            $r['text'] = 'Die Nachricht kam verschlüsselt an und wurde mit Ihrem S/MIME-Schlüssel lesbar gemacht. ' . $inner['text'];
        } else {
            $r['title'] = 'Verschlüsselte Nachricht (S/MIME)';
            $r['text'] = 'Die Nachricht kam verschlüsselt an und wurde mit Ihrem S/MIME-Schlüssel lesbar gemacht.';
        }
        return $r;
    }

    /** 0 = nein, 1 = signiert, 2 = verschlüsselt (für die Liste) */
    public static function level(?array $info): int
    {
        return $info === null ? 0 : ($info['encrypted'] ? 2 : 1);
    }

    /** @return array{0: string, 1: ?array, 2: ?string} Status valid|untrusted|expired|invalid|error, Zertifikatsangaben, Zertifikat (PEM) bei unveränderter Signatur */
    private static function verifySmime(string $raw, ?string $caFile): array
    {
        if (!function_exists('openssl_pkcs7_verify')) {
            return ['error', null, null];
        }
        $in = tempnam(sys_get_temp_dir(), 'mmcsig');
        $certs = tempnam(sys_get_temp_dir(), 'mmccrt');
        if ($in === false || $certs === false) {
            return ['error', null, null];
        }
        try {
            // Kanonische Zeilenenden (CRLF) – darüber wurde signiert
            file_put_contents($in, preg_replace("/\r?\n/", "\r\n", $raw));
            $intact = openssl_pkcs7_verify($in, PKCS7_NOVERIFY, $certs);
            while (openssl_error_string() !== false) {
                // Fehlerpuffer leeren
            }
            $certPem = (string) @file_get_contents($certs);
            $signer = self::signer($certPem);
            if ($intact !== true) {
                return [$intact === false ? 'invalid' : 'error', $signer, null];
            }
            $trusted = $caFile !== null ? openssl_pkcs7_verify($in, 0, null, [$caFile]) : openssl_pkcs7_verify($in, 0);
            while (openssl_error_string() !== false) {
            }
            if ($signer !== null && $signer['valid_to'] !== null && strtotime($signer['valid_to']) < time()) {
                return ['expired', $signer, null];
            }
            $pem = preg_match('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $certPem, $cm) ? $cm[0] : null;
            return [$trusted === true ? 'valid' : 'untrusted', $signer, $pem];
        } finally {
            @unlink($in);
            @unlink($certs);
        }
    }

    private static function signer(string $pem): ?array
    {
        if (!preg_match('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $pem, $m)) {
            return null;
        }
        $c = openssl_x509_parse($m[0]);
        if (!is_array($c)) {
            return null;
        }
        $emails = [];
        foreach ((array) ($c['subject']['emailAddress'] ?? []) as $e) {
            $emails[] = strtolower((string) $e);
        }
        foreach (explode(',', (string) ($c['extensions']['subjectAltName'] ?? '')) as $alt) {
            $alt = trim($alt);
            if (stripos($alt, 'email:') === 0) {
                $emails[] = strtolower(trim(substr($alt, 6)));
            }
        }
        $name = $c['subject']['CN'] ?? '';
        $issuer = $c['issuer']['O'] ?? $c['issuer']['CN'] ?? '';
        return [
            'name' => is_array($name) ? (string) reset($name) : (string) $name,
            'emails' => array_values(array_unique(array_filter($emails))),
            'issuer' => is_array($issuer) ? (string) reset($issuer) : (string) $issuer,
            'valid_to' => isset($c['validTo_time_t']) ? gmdate('Y-m-d', (int) $c['validTo_time_t']) : null,
        ];
    }

    private static function result(string $kind, bool $signed, bool $encrypted, ?string $status, ?array $signer, ?bool $match, ParsedMessage $p): array
    {
        $label = $kind === 'smime' ? 'S/MIME' : 'PGP';
        if ($encrypted) {
            $title = 'Verschlüsselte Nachricht (' . $label . ')';
            $text = $kind === 'smime'
                ? 'Der Inhalt ist verschlüsselt. Um ihn hier zu lesen, laden Sie unter Einstellungen → Sicherheit das passende S/MIME-Zertifikat hoch – oder öffnen Sie die Nachricht in einem Mailprogramm mit Ihrem Schlüssel, etwa Thunderbird oder Outlook.'
                : 'Der Inhalt ist mit PGP verschlüsselt und kann hier nicht gelesen werden. Öffnen Sie die Nachricht in einem Mailprogramm mit Ihrem Schlüssel, etwa Thunderbird.';
        } elseif ($status === 'unchecked') {
            $title = 'Mit ' . $label . ' signiert';
            $text = 'Die Signatur wird hier nicht geprüft. Zum Prüfen öffnen Sie die Nachricht in einem Programm mit ' . $label . '-Unterstützung.';
        } else {
            $who = $signer ? trim(($signer['name'] !== '' ? $signer['name'] : '') . ($signer['emails'] ? ' <' . $signer['emails'][0] . '>' : '')) : '';
            [$title, $text] = match ($status) {
                'valid' => ['Digital signiert (S/MIME)', 'Die Nachricht ist seit dem Signieren unverändert' . ($who !== '' ? ' und stammt von ' . $who : '') . '. Das Zertifikat ist von „' . ($signer['issuer'] ?? '') . '“ ausgestellt' . (!empty($signer['valid_to']) ? ' und gültig bis ' . date('d.m.Y', (int) strtotime($signer['valid_to'])) : '') . '.'],
                'untrusted' => ['Signiert, Aussteller unbekannt', 'Die Nachricht ist seit dem Signieren unverändert' . ($who !== '' ? ' (Zertifikat: ' . $who . ')' : '') . ', aber das Zertifikat stammt von keiner bekannten Stelle (z. B. selbst ausgestellt). Wer wirklich dahintersteht, ist damit nicht bestätigt.'],
                'expired' => ['Signatur mit abgelaufenem Zertifikat', 'Die Nachricht ist unverändert, das Zertifikat' . ($who !== '' ? ' von ' . $who : '') . ' ist aber abgelaufen.'],
                'invalid' => ['Signatur ungültig', 'Die Nachricht wurde nach dem Signieren verändert oder die Signatur ist beschädigt. Vorsicht beim Inhalt.'],
                default => ['Signiert (S/MIME)', 'Die Signatur konnte auf diesem Server nicht geprüft werden.'],
            };
            if ($match === false && in_array($status, ['valid', 'untrusted', 'expired'], true)) {
                $text .= ' Achtung: Die Absenderadresse ' . $p->from['email'] . ' steht nicht im Zertifikat.';
            }
        }
        return ['kind' => $kind, 'signed' => $signed, 'encrypted' => $encrypted, 'status' => $status, 'signer' => $signer, 'from_match' => $match, 'title' => $title, 'text' => $text];
    }
}
