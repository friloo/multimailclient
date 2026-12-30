<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Crypto as AppCrypto;
use App\Core\Database;

/**
 * S/MIME beim Senden: signieren mit dem eigenen Zertifikat, verschlüsseln an die Zertifikate der Empfänger.
 *
 * Das eigene Zertifikat kommt als PKCS#12-Datei (.p12/.pfx) mit Passwort. Gespeichert wird der private
 * Schlüssel ohne das Passwort der Datei, aber mit dem App-Schlüssel verschlüsselt – wie die Kontozugänge.
 * Damit kann der Server auch verschlüsselte Mails an dieses Konto lesbar machen.
 * Zertifikate anderer werden aus Mails übernommen, deren Signatur unverändert geprüft wurde.
 */
final class Smime
{
    public static function available(): bool
    {
        return function_exists('openssl_pkcs7_sign') && function_exists('openssl_pkcs12_read');
    }

    // ------------------------------------------------------------ eigenes Zertifikat

    /** Liest eine .p12/.pfx-Datei und speichert Zertifikat und Schlüssel für das Konto. */
    public static function import(int $accountId, string $p12, string $password): array
    {
        if (!self::available()) {
            throw new \RuntimeException('Für S/MIME fehlt auf dem Server die PHP-Erweiterung „openssl“.');
        }
        $account = Accounts::findOrFail($accountId);
        $certs = [];
        if (!@openssl_pkcs12_read($p12, $certs, $password)) {
            self::clearErrors();
            throw new \InvalidArgumentException('Die Datei ließ sich nicht öffnen. Ist das Passwort richtig und ist es eine .p12- oder .pfx-Datei?');
        }
        $cert = (string) ($certs['cert'] ?? '');
        $key = (string) ($certs['pkey'] ?? '');
        if ($cert === '' || $key === '' || !openssl_x509_check_private_key($cert, $key)) {
            throw new \InvalidArgumentException('Die Datei enthält kein Zertifikat mit passendem privatem Schlüssel.');
        }
        $info = self::info($cert);
        if ($info === null) {
            throw new \InvalidArgumentException('Das Zertifikat ist nicht lesbar.');
        }
        if ($info['not_after'] !== null && strtotime($info['not_after'] . ' UTC') < time()) {
            throw new \InvalidArgumentException('Das Zertifikat ist am ' . date('d.m.Y', (int) strtotime($info['not_after'] . ' UTC')) . ' abgelaufen.');
        }
        $own = array_map('strtolower', array_merge([(string) $account['email']], array_column(Accounts::aliases($account), 'email')));
        if (!array_intersect($own, $info['emails'])) {
            throw new \InvalidArgumentException('Das Zertifikat gilt für ' . ($info['emails'] ? implode(', ', $info['emails']) : 'keine E-Mail-Adresse')
                . ', nicht für ' . $account['email'] . '. Empfänger würden die Signatur als ungültig anzeigen.');
        }
        $chain = implode("\n", array_map('strval', (array) ($certs['extracerts'] ?? [])));
        $db = Database::get();
        $db->delete('smime_identities', 'account_id = :a', ['a' => $accountId]);
        $db->insert('smime_identities', [
            'account_id' => $accountId,
            'cert_pem' => $cert,
            'chain_pem' => $chain !== '' ? $chain : null,
            'key_enc' => AppCrypto::fromConfig()->encrypt($key),
            'emails' => mb_substr(implode(',', $info['emails']), 0, 1000),
            'subject' => mb_substr($info['subject'], 0, 500),
            'issuer' => mb_substr($info['issuer'], 0, 500),
            'not_after' => $info['not_after'],
            'sign_default' => 1,
            'created_at' => $db->now(),
        ]);
        // Das eigene Zertifikat ist auch ein Empfängerzertifikat (Kopie an sich selbst, andere Konten)
        self::rememberCert($cert, 'own');
        return self::identityPublic($accountId);
    }

    public static function remove(int $accountId): void
    {
        Database::get()->delete('smime_identities', 'account_id = :a', ['a' => $accountId]);
    }

    public static function setSignDefault(int $accountId, bool $on): void
    {
        Database::get()->update('smime_identities', ['sign_default' => $on ? 1 : 0], 'account_id = :a', ['a' => $accountId]);
    }

    public static function identity(int $accountId): ?array
    {
        try {
            return Database::get()->one('SELECT * FROM #__smime_identities WHERE account_id = :a', ['a' => $accountId]);
        } catch (\Throwable) {
            return null; // Tabelle fehlt noch (vor der Migration)
        }
    }

    public static function identityPublic(int $accountId): ?array
    {
        $i = self::identity($accountId);
        if ($i === null) {
            return null;
        }
        return [
            'emails' => array_values(array_filter(explode(',', (string) $i['emails']))),
            'subject' => (string) $i['subject'],
            'issuer' => (string) $i['issuer'],
            'not_after' => $i['not_after'] ? substr((string) $i['not_after'], 0, 10) : null,
            'expired' => $i['not_after'] !== null && strtotime($i['not_after'] . ' UTC') < time(),
            'sign_default' => (bool) $i['sign_default'],
        ];
    }

    // ------------------------------------------------------------ Zertifikate der Empfänger

    /**
     * Speichert ein Zertifikat, dem der Nutzer selbst vertraut (eigenes oder von Hand hinzugefügt),
     * für alle Adressen darin.
     *
     * @param 'own'|'manual'|'confirmed' $source
     */
    public static function rememberCert(string $pem, string $source = 'manual', ?string $onlyEmail = null): void
    {
        $info = self::info($pem);
        if ($info === null || !$info['emails'] || !self::canEncrypt($pem)) {
            return;
        }
        $db = Database::get();
        $fp = (string) openssl_x509_fingerprint($pem, 'sha256');
        foreach ($info['emails'] as $email) {
            if ($onlyEmail !== null && $email !== strtolower($onlyEmail)) {
                continue;
            }
            self::store($email, $pem, $fp, $info, $source);
            $db->delete('smime_cert_candidates', 'email = :e AND fingerprint = :f', ['e' => $email, 'f' => $fp]);
        }
    }

    /**
     * Zertifikat aus einer eingegangenen, unverändert signierten Mail.
     *
     * Automatisch übernommen wird es nur, wenn eine bekannte Zertifizierungsstelle es ausgestellt hat
     * ($status 'valid') UND die Absenderadresse der Mail darin steht – und nur für diese Adresse.
     * Alles andere (selbst ausgestellt, unbekannte Stelle, oder ein anderes als das gespeicherte
     * Zertifikat ohne Bestätigung einer Stelle) landet als Vorschlag, den der Nutzer bestätigen muss.
     * So kann eine gefälschte Mail das Zertifikat eines Kontakts nicht austauschen.
     */
    public static function observeCert(string $pem, string $status, string $fromEmail, bool $fromMatch): void
    {
        $fromEmail = strtolower(trim($fromEmail));
        if (!$fromMatch || $fromEmail === '' || !in_array($status, ['valid', 'untrusted'], true)) {
            return;
        }
        $info = self::info($pem);
        if ($info === null || !in_array($fromEmail, $info['emails'], true) || !self::canEncrypt($pem)) {
            return;
        }
        $db = Database::get();
        $fp = (string) openssl_x509_fingerprint($pem, 'sha256');
        $old = $db->one('SELECT id, fingerprint, source FROM #__smime_certs WHERE email = :e', ['e' => $fromEmail]);
        if ($old !== null && $old['fingerprint'] === $fp) {
            return; // bekannt
        }
        if ($status === 'valid' && ($old === null || in_array($old['source'], ['ca', 'legacy'], true))) {
            // Von einer bekannten Stelle für genau diese Adresse ausgestellt: übernehmen.
            // Ein Wechsel (z. B. erneuertes Zertifikat) wird vermerkt und in den Einstellungen angezeigt.
            self::store($fromEmail, $pem, $fp, $info, 'ca', $old !== null);
            $db->delete('smime_cert_candidates', 'email = :e', ['e' => $fromEmail]);
            return;
        }
        // Selbst ausgestellt, unbekannte Stelle – oder ein bestätigtes/eigenes Zertifikat würde ersetzt: nur vorschlagen
        $row = ['cert_pem' => $pem, 'subject' => mb_substr($info['subject'], 0, 500), 'issuer' => mb_substr($info['issuer'], 0, 500),
            'not_after' => $info['not_after'], 'ca_trusted' => $status === 'valid' ? 1 : 0, 'seen_at' => $db->now()];
        $cand = $db->one('SELECT id FROM #__smime_cert_candidates WHERE email = :e AND fingerprint = :f', ['e' => $fromEmail, 'f' => $fp]);
        if ($cand === null) {
            $db->insert('smime_cert_candidates', ['email' => mb_substr($fromEmail, 0, 320), 'fingerprint' => $fp] + $row);
        } else {
            $db->update('smime_cert_candidates', $row, 'id = :id', ['id' => $cand['id']]);
        }
    }

    private static function store(string $email, string $pem, string $fp, array $info, string $source, bool $changed = false): void
    {
        $db = Database::get();
        $old = $db->one('SELECT id, fingerprint FROM #__smime_certs WHERE email = :e', ['e' => $email]);
        $row = ['cert_pem' => $pem, 'fingerprint' => $fp, 'subject' => mb_substr($info['subject'], 0, 500), 'issuer' => mb_substr($info['issuer'], 0, 500),
            'not_after' => $info['not_after'], 'source' => $source, 'updated_at' => $db->now()];
        if ($old === null) {
            $db->insert('smime_certs', ['email' => mb_substr($email, 0, 320)] + $row);
            return;
        }
        if ($changed || $old['fingerprint'] !== $fp) {
            $row['changed_at'] = $db->now();
        }
        $db->update('smime_certs', $row, 'id = :id', ['id' => $old['id']]);
    }

    public static function hasCert(string $email): bool
    {
        return Database::get()->value('SELECT COUNT(*) FROM #__smime_certs WHERE email = :e', ['e' => strtolower(trim($email))]) > 0;
    }

    /** Aus der Sicherung: ein Zertifikat für genau eine Adresse, mit seiner bisherigen Herkunft. */
    public static function restoreCert(string $email, string $pem, string $source): bool
    {
        $email = strtolower(trim($email));
        $info = self::info($pem);
        if ($info === null || !in_array($email, $info['emails'], true) || !self::canEncrypt($pem)) {
            return false;
        }
        self::store($email, $pem, (string) openssl_x509_fingerprint($pem, 'sha256'), $info, $source);
        return true;
    }

    /** Vorschlag übernehmen (der Nutzer hat den Fingerabdruck geprüft). */
    public static function confirmCandidate(int $id): void
    {
        $db = Database::get();
        $c = $db->one('SELECT * FROM #__smime_cert_candidates WHERE id = :id', ['id' => $id]);
        if ($c === null) {
            throw new \InvalidArgumentException('Dieser Vorschlag existiert nicht mehr.');
        }
        self::rememberCert((string) $c['cert_pem'], 'confirmed', (string) $c['email']);
        $db->delete('smime_cert_candidates', 'email = :e', ['e' => $c['email']]);
    }

    public static function discardCandidate(int $id): void
    {
        Database::get()->delete('smime_cert_candidates', 'id = :id', ['id' => $id]);
    }

    /** Wurde schon „gesehen“, aber noch nicht bestätigt? */
    public static function pendingFor(array $emails): array
    {
        if (!$emails) {
            return [];
        }
        try {
            $rows = Database::get()->all('SELECT DISTINCT email FROM #__smime_cert_candidates');
        } catch (\Throwable) {
            return [];
        }
        return array_values(array_intersect(array_map('strtolower', $emails), array_column($rows, 'email')));
    }

    /** Fingerabdruck zum Vergleichen am Telefon: SHA-256 in Vierergruppen. */
    public static function prettyFingerprint(string $fp): string
    {
        return strtoupper(implode(' ', str_split($fp, 4)));
    }

    /** Gültiges Zertifikat einer Adresse oder null. */
    public static function certFor(string $email): ?string
    {
        try {
            $row = Database::get()->one('SELECT cert_pem, not_after FROM #__smime_certs WHERE email = :e', ['e' => strtolower(trim($email))]);
        } catch (\Throwable) {
            return null;
        }
        if ($row === null || ($row['not_after'] !== null && strtotime($row['not_after'] . ' UTC') < time())) {
            return null;
        }
        return (string) $row['cert_pem'];
    }

    /** @param string[] $emails  @return string[] Adressen ohne gültiges Zertifikat */
    public static function missingCerts(array $emails): array
    {
        return array_values(array_filter(array_unique(array_map('strtolower', $emails)), static fn ($e) => self::certFor($e) === null));
    }

    public static function certs(): array
    {
        $db = Database::get();
        return [
            'certs' => array_map(static fn ($r) => [
                'id' => (int) $r['id'],
                'email' => (string) $r['email'],
                'subject' => (string) $r['subject'],
                'issuer' => (string) ($r['issuer'] ?? ''),
                'source' => (string) ($r['source'] ?? 'legacy'),
                'fingerprint' => self::prettyFingerprint((string) $r['fingerprint']),
                'changed_at' => !empty($r['changed_at']) ? substr((string) $r['changed_at'], 0, 10) : null,
                'not_after' => $r['not_after'] ? substr((string) $r['not_after'], 0, 10) : null,
                'expired' => $r['not_after'] !== null && strtotime($r['not_after'] . ' UTC') < time(),
            ], $db->all('SELECT * FROM #__smime_certs ORDER BY email')),
            'candidates' => array_map(static fn ($r) => [
                'id' => (int) $r['id'],
                'email' => (string) $r['email'],
                'subject' => (string) $r['subject'],
                'issuer' => (string) $r['issuer'],
                'ca_trusted' => (bool) $r['ca_trusted'],
                'fingerprint' => self::prettyFingerprint((string) $r['fingerprint']),
                'not_after' => $r['not_after'] ? substr((string) $r['not_after'], 0, 10) : null,
                'replaces' => $db->value('SELECT COUNT(*) FROM #__smime_certs WHERE email = :e', ['e' => $r['email']]) > 0,
            ], $db->all('SELECT * FROM #__smime_cert_candidates ORDER BY email, seen_at DESC')),
        ];
    }

    public static function forgetCert(int $id): void
    {
        Database::get()->delete('smime_certs', 'id = :id', ['id' => $id]);
    }

    // ------------------------------------------------------------ Senden

    /**
     * Signiert und/oder verschlüsselt eine fertig gebaute Nachricht.
     * Die Kopfzeilen (From, To, Subject …) bleiben lesbar; geschützt wird der Inhalt samt Anhängen.
     * Verschlüsselt wird immer auch an das eigene Zertifikat, damit die Kopie in „Gesendet“ lesbar bleibt.
     *
     * @param string[] $recipients
     */
    public static function protect(string $raw, int $accountId, bool $sign, bool $encrypt, array $recipients): string
    {
        if (!$sign && !$encrypt) {
            return $raw;
        }
        if (!self::available()) {
            throw new \RuntimeException('Für S/MIME fehlt auf dem Server die PHP-Erweiterung „openssl“.');
        }
        $id = self::identity($accountId);
        if ($sign && $id === null) {
            throw new \InvalidArgumentException('Zum Signieren fehlt für dieses Konto ein S/MIME-Zertifikat (Einstellungen → Sicherheit).');
        }
        if ($sign && $id['not_after'] !== null && strtotime($id['not_after'] . ' UTC') < time()) {
            throw new \InvalidArgumentException('Das S/MIME-Zertifikat dieses Kontos ist abgelaufen. Bitte ein neues hochladen oder ohne Signatur senden.');
        }
        $certs = [];
        if ($encrypt) {
            $missing = self::missingCerts($recipients);
            if ($missing) {
                throw new \InvalidArgumentException('Verschlüsseln geht nicht: Für ' . implode(', ', $missing) . ' liegt kein Zertifikat vor. '
                    . 'Es wird automatisch übernommen, sobald von dort eine signierte Mail eingeht.');
            }
            foreach (array_unique(array_map('strtolower', $recipients)) as $r) {
                $certs[] = (string) self::certFor($r);
            }
            if ($id !== null) {
                $certs[] = (string) $id['cert_pem'];
            }
        }

        [$headers, $entity] = self::split($raw);
        $tmp = [];
        $file = static function (string $content = '') use (&$tmp): string {
            $f = tempnam(sys_get_temp_dir(), 'mmcsm');
            if ($f === false) {
                throw new \RuntimeException('Temporäre Datei für S/MIME nicht möglich.');
            }
            file_put_contents($f, $content);
            return $tmp[] = $f;
        };
        try {
            if ($sign) {
                $in = $file($entity);
                $out = $file();
                $key = AppCrypto::fromConfig()->decrypt((string) $id['key_enc']);
                $extra = null;
                if (!empty($id['chain_pem'])) {
                    $extra = $file((string) $id['chain_pem']);
                }
                $ok = $extra !== null
                    ? openssl_pkcs7_sign($in, $out, (string) $id['cert_pem'], $key, [], PKCS7_DETACHED, $extra)
                    : openssl_pkcs7_sign($in, $out, (string) $id['cert_pem'], $key, [], PKCS7_DETACHED);
                if (!$ok) {
                    throw new \RuntimeException('Signieren fehlgeschlagen: ' . self::lastError());
                }
                $entity = self::stripMimeVersion((string) file_get_contents($out));
            }
            if ($encrypt) {
                $in = $file($entity);
                $out = $file();
                if (!openssl_pkcs7_encrypt($in, $out, $certs, [], PKCS7_BINARY, OPENSSL_CIPHER_AES_256_CBC)) {
                    throw new \RuntimeException('Verschlüsseln fehlgeschlagen: ' . self::lastError());
                }
                $entity = self::stripMimeVersion((string) file_get_contents($out));
            }
        } finally {
            foreach ($tmp as $f) {
                @unlink($f);
            }
        }
        return $headers . "\r\n" . self::crlf($entity);
    }

    // ------------------------------------------------------------ Lesen

    /**
     * Macht eine an dieses Konto verschlüsselte Mail lesbar. Gibt null zurück, wenn sie nicht
     * verschlüsselt ist oder kein passender Schlüssel vorliegt.
     */
    public static function decrypt(string $raw, int $accountId): ?string
    {
        if (!preg_match('/^Content-Type:\s*application\/(x-)?pkcs7-mime\b[^\r\n]*(?:\r?\n[ \t][^\r\n]*)*/mi', self::headerBlock($raw), $m)
            || stripos($m[0], 'signed-data') !== false) {
            return null;
        }
        if (!self::available() || ($id = self::identity($accountId)) === null) {
            return null;
        }
        [$headers] = self::split($raw);
        $tmp = [tempnam(sys_get_temp_dir(), 'mmcsm'), tempnam(sys_get_temp_dir(), 'mmcsm')];
        try {
            file_put_contents($tmp[0], self::crlf($raw));
            $key = AppCrypto::fromConfig()->decrypt((string) $id['key_enc']);
            if (!@openssl_pkcs7_decrypt($tmp[0], $tmp[1], (string) $id['cert_pem'], $key)) {
                self::clearErrors();
                return null;
            }
            $entity = (string) file_get_contents($tmp[1]);
        } finally {
            foreach ($tmp as $f) {
                @unlink((string) $f);
            }
        }
        // Inhalt (eigene Content-Kopfzeilen) unter die äußeren Kopfzeilen ohne Content-*
        $outer = preg_replace('/^(Content-[A-Za-z-]+|MIME-Version):[^\r\n]*(?:\r?\n[ \t][^\r\n]*)*\r?\n/mi', '', $headers . "\r\n") ?? $headers;
        return rtrim($outer, "\r\n") . "\r\nMIME-Version: 1.0\r\n" . self::crlf(ltrim($entity, "\r\n"));
    }

    // ------------------------------------------------------------ Hilfen

    /** @return array{emails: string[], subject: string, issuer: string, not_after: ?string}|null */
    public static function info(string $pem): ?array
    {
        $c = @openssl_x509_parse($pem);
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
        $cn = $c['subject']['CN'] ?? '';
        $issuer = $c['issuer']['O'] ?? $c['issuer']['CN'] ?? '';
        return [
            'emails' => array_values(array_unique(array_filter($emails, static fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL) !== false))),
            'subject' => is_array($cn) ? (string) reset($cn) : (string) $cn,
            'issuer' => is_array($issuer) ? (string) reset($issuer) : (string) $issuer,
            'not_after' => isset($c['validTo_time_t']) ? gmdate('Y-m-d H:i:s', (int) $c['validTo_time_t']) : null,
        ];
    }

    /** Nur Zertifikate, die zum Verschlüsseln taugen (keine reinen Signatur-Zertifikate). */
    private static function canEncrypt(string $pem): bool
    {
        $c = @openssl_x509_parse($pem);
        $usage = (string) ($c['extensions']['keyUsage'] ?? '');
        return $usage === '' || stripos($usage, 'Key Encipherment') !== false || stripos($usage, 'Key Agreement') !== false;
    }

    /** @return array{0: string, 1: string} Kopfzeilen (ohne Content-Zeilen und MIME-Version) und die MIME-Einheit (Content-* + Rumpf) */
    private static function split(string $raw): array
    {
        $raw = self::crlf($raw);
        $pos = strpos($raw, "\r\n\r\n");
        $head = $pos === false ? $raw : substr($raw, 0, $pos);
        $body = $pos === false ? '' : substr($raw, $pos + 4);
        $outer = [];
        $content = [];
        foreach (preg_split('/\r\n(?![ \t])/', $head) ?: [] as $line) {
            if (preg_match('/^Content-[A-Za-z-]+:/i', $line)) {
                $content[] = $line;
            } elseif (!preg_match('/^MIME-Version:/i', $line)) {
                $outer[] = $line;
            }
        }
        $outer[] = 'MIME-Version: 1.0';
        return [implode("\r\n", $outer), implode("\r\n", $content) . "\r\n\r\n" . $body];
    }

    private static function headerBlock(string $raw): string
    {
        $pos = strpos($raw, "\r\n\r\n");
        if ($pos === false) {
            $pos = strpos($raw, "\n\n");
        }
        return $pos === false ? $raw : substr($raw, 0, $pos);
    }

    private static function stripMimeVersion(string $s): string
    {
        return ltrim(preg_replace('/^MIME-Version:[^\r\n]*\r?\n/mi', '', $s, 1) ?? $s, "\r\n");
    }

    private static function crlf(string $s): string
    {
        return preg_replace("/\r?\n/", "\r\n", $s) ?? $s;
    }

    private static function lastError(): string
    {
        $last = '';
        while (($e = openssl_error_string()) !== false) {
            $last = $e;
        }
        return $last !== '' ? $last : 'unbekannter Fehler';
    }

    private static function clearErrors(): void
    {
        while (openssl_error_string() !== false) {
        }
    }
}
