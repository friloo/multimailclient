<?php
declare(strict_types=1);

namespace App\Support;

use App\Core\Config;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\I18n;
use App\Core\Log;
use App\Core\Settings;

/**
 * Web-Push (RFC 8030/8291/8292) ohne Fremdbibliothek: Benachrichtigungen auf Handy und PC, auch wenn
 * MultiMailClient nicht geöffnet ist. Die Nachricht wird Ende-zu-Ende für den Browser verschlüsselt
 * (aes128gcm) – der Push-Dienst des Browserherstellers sieht nur Chiffretext.
 */
final class Push
{
    /** Push-Dienste der Browser (Chrome/Edge/Android, Firefox, Safari/iOS, Windows). Andere Ziele werden abgelehnt. */
    private const HOST_SUFFIXES = ['.googleapis.com', '.mozilla.com', '.mozaws.net', '.push.apple.com', '.notify.windows.com'];
    private const SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    // ------------------------------------------------------------------ Schlüssel (VAPID)

    /** @return array{public: string, private_pem: string} public = unkomprimierter Punkt, base64url */
    public static function vapid(): array
    {
        $enc = (string) Settings::get('vapid_private', '');
        if ($enc !== '') {
            $pem = Crypto::fromConfig()->decrypt($enc);
            $key = openssl_pkey_get_private($pem);
            if ($key !== false) {
                return ['public' => self::b64u(self::rawPublic($key)), 'private_pem' => $pem];
            }
        }
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if ($key === false || !openssl_pkey_export($key, $pem)) {
            throw new \RuntimeException('OpenSSL kann keinen Schlüssel für Web-Push erzeugen.');
        }
        Settings::set('vapid_private', Crypto::fromConfig()->encrypt($pem));
        return ['public' => self::b64u(self::rawPublic($key)), 'private_pem' => $pem];
    }

    public static function publicKey(): string
    {
        return self::vapid()['public'];
    }

    // ------------------------------------------------------------------ Abos

    public static function validateEndpoint(string $endpoint): void
    {
        $p = parse_url($endpoint);
        $host = strtolower((string) ($p['host'] ?? ''));
        if (($p['scheme'] ?? '') !== 'https' || $host === '') {
            throw new \InvalidArgumentException('Ungültiges Push-Abo.');
        }
        foreach (self::HOST_SUFFIXES as $suffix) {
            if (str_ends_with('.' . $host, $suffix)) {
                return;
            }
        }
        throw new \InvalidArgumentException('Unbekannter Push-Dienst: ' . $host);
    }

    public static function subscribe(array $in, string $label): int
    {
        $endpoint = trim((string) ($in['endpoint'] ?? ''));
        $p256 = (string) ($in['keys']['p256dh'] ?? $in['p256dh'] ?? '');
        $auth = (string) ($in['keys']['auth'] ?? $in['auth'] ?? '');
        self::validateEndpoint($endpoint);
        if (strlen(self::b64uDecode($p256)) !== 65 || strlen(self::b64uDecode($auth)) !== 16) {
            throw new \InvalidArgumentException('Ungültige Schlüssel im Push-Abo.');
        }
        $db = Database::get();
        $hash = hash('sha256', $endpoint);
        $row = ['endpoint' => $endpoint, 'p256dh' => $p256, 'auth' => $auth, 'label' => mb_substr($label, 0, 255), 'fail_count' => 0];
        $id = (int) $db->value('SELECT id FROM #__push_subscriptions WHERE endpoint_hash = :h', ['h' => $hash]);
        if ($id) {
            $db->update('push_subscriptions', $row, 'id = :id', ['id' => $id]);
            return $id;
        }
        return $db->insert('push_subscriptions', $row + ['endpoint_hash' => $hash, 'created_at' => $db->now()]);
    }

    public static function unsubscribe(string $endpoint): void
    {
        Database::get()->delete('push_subscriptions', 'endpoint_hash = :h', ['h' => hash('sha256', trim($endpoint))]);
    }

    public static function devices(): array
    {
        return array_map(static fn ($r) => [
            'id' => (int) $r['id'], 'label' => $r['label'], 'host' => parse_url($r['endpoint'], PHP_URL_HOST),
            'created_at' => str_replace(' ', 'T', $r['created_at']) . 'Z',
            'last_ok_at' => $r['last_ok_at'] ? str_replace(' ', 'T', $r['last_ok_at']) . 'Z' : null,
            'last_error' => ($r['last_error'] ?? null) ?: null,
            'last_error_at' => !empty($r['last_error_at']) ? str_replace(' ', 'T', $r['last_error_at']) . 'Z' : null,
            'endpoint_hash' => $r['endpoint_hash'],
        ], Database::get()->all('SELECT * FROM #__push_subscriptions ORDER BY id'));
    }

    public static function removeDevice(int $id): void
    {
        Database::get()->delete('push_subscriptions', 'id = :id', ['id' => $id]);
    }

    // ------------------------------------------------------------------ Versand

    /**
     * An alle Geräte senden. $payload: title, body, url (Hash in der App), tag.
     * @return int erfolgreich zugestellt
     */
    public static function sendAll(array $payload, int $ttl = 3600): int
    {
        $subs = Database::get()->all('SELECT * FROM #__push_subscriptions');
        if (!$subs) {
            return 0;
        }
        $ok = 0;
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        if (strlen($json) > 3000) {
            $payload['body'] = mb_substr((string) ($payload['body'] ?? ''), 0, 500);
            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        }
        foreach ($subs as $s) {
            $ok += self::sendOne($s, $json, $ttl) ? 1 : 0;
        }
        return $ok;
    }

    private static function sendOne(array $sub, string $json, int $ttl): bool
    {
        $db = Database::get();
        try {
            self::validateEndpoint($sub['endpoint']);
            $body = self::encrypt($json, $sub['p256dh'], $sub['auth']);
            $vapid = self::vapid();
            $headers = [
                'Content-Type: application/octet-stream',
                'Content-Encoding: aes128gcm',
                'TTL: ' . $ttl,
                'Urgency: high',
                'Authorization: vapid t=' . self::jwt($sub['endpoint'], $vapid['private_pem']) . ', k=' . $vapid['public'],
            ];
            $r = SafeHttp::request('POST', $sub['endpoint'], $body, $headers, 0);
            $status = (int) $r['status'];
            $error = $status >= 200 && $status < 300 ? null : self::describeError($status, (string) $r['body']);
        } catch (\Throwable $e) {
            $status = 0;
            $error = $e->getMessage();
        }
        if ($error === null) {
            $db->update('push_subscriptions', ['last_ok_at' => $db->now(), 'fail_count' => 0, 'last_error' => null, 'last_error_at' => null], 'id = :id', ['id' => (int) $sub['id']]);
            return true;
        }
        Log::warning('Web-Push an ' . parse_url($sub['endpoint'], PHP_URL_HOST) . ': ' . $error);
        if ($status === 404 || $status === 410) {
            // Abo abgelaufen oder im Browser widerrufen
            $db->delete('push_subscriptions', 'id = :id', ['id' => (int) $sub['id']]);
        } else {
            $db->query('UPDATE #__push_subscriptions SET fail_count = fail_count + 1, last_error = :e, last_error_at = :t WHERE id = :id',
                ['id' => (int) $sub['id'], 'e' => mb_substr($error, 0, 250), 't' => $db->now()]);
            $db->delete('push_subscriptions', 'id = :id AND fail_count > 50', ['id' => (int) $sub['id']]);
        }
        return false;
    }

    /** Adresse der Installation: aus config.php, sonst die zuletzt über https aufgerufene. */
    public static function siteUrl(): string
    {
        $base = (string) Config::get('base_url', '');
        if (str_starts_with($base, 'https://')) {
            return $base;
        }
        $seen = (string) Settings::get('site_url', '');
        return $seen !== '' ? $seen : $base;
    }

    /**
     * Absenderangabe im VAPID-Token. Apple lehnt Adressen ohne echte Domain (localhost, IP, „.invalid“) ab
     * („BadJwtToken“) – daher die Domain der Installation als https-Adresse, auch wenn sie mit http eingetragen ist.
     */
    public static function vapidSubject(string $baseUrl): string
    {
        $host = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));
        if ($host !== '' && str_contains($host, '.') && filter_var($host, FILTER_VALIDATE_IP) === false
            && !preg_match('/\.(local|localhost|invalid|test|example|internal|lan)$/', $host)) {
            return 'https://' . $host;
        }
        return 'mailto:webpush@multimailclient.invalid';
    }

    /** Antwort des Push-Dienstes in einen kurzen, verständlichen Satz übersetzen. */
    public static function describeError(int $status, string $body): string
    {
        $reason = '';
        $j = json_decode($body, true);
        if (is_array($j)) {
            $reason = (string) ($j['reason'] ?? $j['message'] ?? $j['error']['message'] ?? $j['error'] ?? '');
        } elseif (trim($body) !== '' && !str_contains($body, '<')) {
            $reason = trim($body);
        }
        $reason = mb_substr(preg_replace('/\s+/', ' ', $reason) ?? '', 0, 120);
        $hint = match (true) {
            $status === 0 => 'Push-Dienst nicht erreichbar',
            $status === 400 || $status === 401 || $status === 403 => 'Push-Dienst lehnt die Anmeldung des Servers ab',
            $status === 404 || $status === 410 => 'Abo abgelaufen – auf dem Gerät Push neu einschalten',
            $status === 413 => 'Nachricht zu groß',
            $status === 429 => 'zu viele Nachrichten – später erneut',
            $status >= 500 => 'Störung beim Push-Dienst',
            default => 'unerwartete Antwort',
        };
        return 'HTTP ' . $status . ' – ' . $hint . ($reason !== '' ? ' (' . $reason . ')' : '');
    }

    /** VAPID-Token (ES256) für den Push-Dienst. */
    public static function jwt(string $endpoint, string $privatePem, ?int $now = null): string
    {
        $p = parse_url($endpoint);
        $aud = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        $sub = self::vapidSubject(self::siteUrl());
        $head = self::b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::b64u(json_encode(['aud' => $aud, 'exp' => ($now ?? time()) + 12 * 3600, 'sub' => $sub], JSON_UNESCAPED_SLASHES));
        $data = $head . '.' . $claims;
        if (!openssl_sign($data, $der, $privatePem, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('VAPID-Signatur fehlgeschlagen.');
        }
        return $data . '.' . self::b64u(self::derToRaw($der));
    }

    // ------------------------------------------------------------------ Verschlüsselung (RFC 8291)

    /**
     * Inhalt für einen Browser verschlüsseln. $asPrivatePem und $salt nur für Tests (feste Werte).
     */
    public static function encrypt(string $plain, string $uaPublicB64, string $authB64, ?string $asPrivatePem = null, ?string $salt = null): string
    {
        $uaPublic = self::b64uDecode($uaPublicB64);
        $authSecret = self::b64uDecode($authB64);
        if (strlen($uaPublic) !== 65 || strlen($authSecret) !== 16) {
            throw new \InvalidArgumentException('Ungültige Schlüssel.');
        }
        $asKey = $asPrivatePem !== null
            ? openssl_pkey_get_private($asPrivatePem)
            : openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if ($asKey === false) {
            throw new \RuntimeException('OpenSSL: kein EC-Schlüssel.');
        }
        $asPublic = self::rawPublic($asKey);
        $peer = openssl_pkey_get_public(self::pemFromRawPublic($uaPublic));
        if ($peer === false) {
            throw new \InvalidArgumentException('Ungültiger Browser-Schlüssel.');
        }
        $ecdh = openssl_pkey_derive($peer, $asKey, 32);
        if ($ecdh === false) {
            throw new \RuntimeException('ECDH fehlgeschlagen.');
        }
        $salt ??= random_bytes(16);
        $prkKey = hash_hmac('sha256', $ecdh, $authSecret, true);
        $ikm = hash_hmac('sha256', "WebPush: info\x00" . $uaPublic . $asPublic . "\x01", $prkKey, true);
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\x00\x01", $prk, true), 0, 16);
        $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\x00\x01", $prk, true), 0, 12);
        $tag = '';
        $ct = openssl_encrypt($plain . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($ct === false) {
            throw new \RuntimeException('Verschlüsselung fehlgeschlagen.');
        }
        return $salt . pack('N', 4096) . chr(65) . $asPublic . $ct . $tag;
    }

    // ------------------------------------------------------------------ Hilfen

    /** @param \OpenSSLAsymmetricKey $key */
    public static function rawPublic($key): string
    {
        $d = openssl_pkey_get_details($key);
        if (!isset($d['ec']['x'], $d['ec']['y'])) {
            throw new \RuntimeException('Kein EC-Schlüssel.');
        }
        return "\x04" . str_pad($d['ec']['x'], 32, "\x00", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\x00", STR_PAD_LEFT);
    }

    public static function pemFromRawPublic(string $raw): string
    {
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin(self::SPKI_PREFIX) . $raw), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /** Privater Schlüssel aus Rohwerten (32 Byte d + 65 Byte öffentlicher Punkt) – für Testvektoren. */
    public static function pemFromRawPrivate(string $d, string $pub): string
    {
        $der = hex2bin('30770201010420') . $d . hex2bin('a00a06082a8648ce3d030107a144034200') . $pub;
        return "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
    }

    /** ECDSA-Signatur von DER (SEQUENCE r, s) nach r||s (je 32 Byte). */
    public static function derToRaw(string $der): string
    {
        $pos = 2;
        if (ord($der[1]) & 0x80) {
            $pos += ord($der[1]) & 0x7f;
        }
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $len = ord($der[$pos + 1]);
            $int = substr($der, $pos + 2, $len);
            $pos += 2 + $len;
            $out .= str_pad(ltrim($int, "\x00"), 32, "\x00", STR_PAD_LEFT);
        }
        return $out;
    }

    public static function b64u(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    public static function b64uDecode(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    }

    // ------------------------------------------------------------------ Auslöser: neue Mails

    /** Neue Posteingangs-Nachrichten melden (nach dem Abruf). Modus: off | all | known. */
    public static function notifyNewMail(): int
    {
        $db = Database::get();
        $mode = (string) Settings::get('push_mail', 'all');
        $last = (int) Settings::get('push_last_message_id', 0);
        $max = (int) $db->value('SELECT COALESCE(MAX(id), 0) FROM #__messages');
        if ($last === 0 || $max < $last) {
            Settings::set('push_last_message_id', $max);
            return 0;
        }
        if ($max === $last) {
            return 0;
        }
        Settings::set('push_last_message_id', $max);
        if ($mode === 'off' || !(int) $db->value('SELECT COUNT(*) FROM #__push_subscriptions')) {
            return 0;
        }
        $rows = $db->all(
            "SELECT m.id, m.subject, m.from_name, m.from_email, m.received_at, a.name AS account FROM #__messages m
             JOIN #__folders f ON f.id = m.folder_id JOIN #__accounts a ON a.id = m.account_id
             WHERE m.id > :last AND f.role = 'inbox' AND m.seen = 0 AND m.is_newsletter = 0 AND m.auto_submitted = 0
               AND m.received_at >= :recent" . ($mode === 'known' ? ' AND EXISTS (SELECT 1 FROM #__contacts c WHERE c.email = m.from_email AND c.sent_count > 0)' : '') . '
             ORDER BY m.id DESC LIMIT 20',
            ['last' => $last, 'recent' => gmdate('Y-m-d H:i:s', time() - 2 * 86400)]
        );
        if (!$rows) {
            return 0;
        }
        if (count($rows) <= 2) {
            $n = 0;
            foreach (array_reverse($rows) as $m) {
                $n += self::sendAll([
                    'title' => $m['from_name'] !== '' ? $m['from_name'] : $m['from_email'],
                    'body' => ($m['subject'] !== '' ? $m['subject'] : '(kein Betreff)') . ' · ' . $m['account'],
                    'url' => '#/v/inbox/' . $m['id'],
                    'tag' => 'mail-' . $m['id'],
                    'kind' => 'mail',
                    // Knöpfe in der Meldung (Android, Chrome/Edge am Desktop; iOS zeigt keine)
                    'id' => (int) $m['id'],
                    'act' => self::actionToken((int) $m['id']),
                    'actions' => self::actionLabels(),
                    'unread' => self::inboxUnread(),
                ], 6 * 3600);
            }
            return $n;
        }
        $lines = array_map(static fn ($m) => ($m['from_name'] !== '' ? $m['from_name'] : $m['from_email']) . ': ' . ($m['subject'] !== '' ? $m['subject'] : '(kein Betreff)'), array_slice($rows, 0, 3));
        return self::sendAll([
            'title' => count($rows) . ' neue Nachrichten',
            'body' => implode("\n", $lines),
            'url' => '#/v/inbox',
            'tag' => 'mail-batch',
            'kind' => 'mail',
            'unread' => self::inboxUnread(),
        ], 6 * 3600);
    }

    /** Aktionen aus der Meldung heraus: Schlüssel → Beschriftung (in der Reihenfolge der Knöpfe). */
    public const ACTIONS = ['archive' => 'Archivieren', 'read' => 'Gelesen', 'snooze' => 'Später'];

    /** Wie lange die Knöpfe einer Meldung funktionieren. */
    public const ACTION_TTL = 7 * 86400;

    /** @return list<array{action: string, title: string}> */
    public static function actionLabels(): array
    {
        $out = [];
        foreach (self::ACTIONS as $key => $label) {
            $out[] = ['action' => $key, 'title' => I18n::t($label)];
        }
        return $out;
    }

    /**
     * Berechtigung für die Knöpfe einer Meldung: gilt nur für diese eine Nachricht und eine Woche.
     * Der Service Worker schickt sie ohne Anmeldung zurück – deshalb signiert statt Sitzungs-Cookie.
     */
    public static function actionToken(int $messageId, ?int $now = null): string
    {
        $exp = ($now ?? time()) + self::ACTION_TTL;
        return $exp . '.' . self::actionSignature($messageId, $exp);
    }

    public static function verifyActionToken(int $messageId, string $token, ?int $now = null): bool
    {
        if (!preg_match('/^(\d{9,12})\.([a-f0-9]{40})$/', $token, $m)) {
            return false;
        }
        $exp = (int) $m[1];
        return $exp >= ($now ?? time()) && $exp <= ($now ?? time()) + self::ACTION_TTL
            && hash_equals(self::actionSignature($messageId, $exp), $m[2]);
    }

    private static function actionSignature(int $messageId, int $exp): string
    {
        $secret = (string) Settings::get('push_action_secret', '');
        if (strlen($secret) < 32) {
            $secret = bin2hex(random_bytes(32));
            Settings::set('push_action_secret', $secret);
        }
        return substr(hash_hmac('sha256', 'push-action|' . $messageId . '|' . $exp, $secret), 0, 40);
    }

    /** Knopf aus der Meldung ausführen. @return string Rückmeldung für den Service Worker */
    public static function runAction(int $messageId, string $action, ?\DateTimeImmutable $now = null): string
    {
        $ms = new \App\Mail\MailService();
        switch ($action) {
            case 'read':
                $ms->setFlag([$messageId], 'seen', true);
                return 'Als gelesen markiert.';
            case 'archive':
                $ms->setFlag([$messageId], 'seen', true);
                $ms->moveToRole([$messageId], 'archive');
                return 'Archiviert.';
            case 'snooze':
                \App\Mail\Snooze::set([$messageId], self::snoozeUntil($now)->format(DATE_ATOM));
                return 'Bis morgen früh zurückgestellt.';
        }
        throw new \InvalidArgumentException('Unbekannte Aktion.');
    }

    /** „Später“ = morgen um 8 Uhr in der Zeitzone der Einstellungen. */
    public static function snoozeUntil(?\DateTimeImmutable $now = null): \DateTimeImmutable
    {
        $tz = \App\Calendar\Ics::zone(\App\Calendar\Calendar::timezone()) ?? new \DateTimeZone('UTC');
        $now = ($now ?? new \DateTimeImmutable('now'))->setTimezone($tz);
        return $now->modify('+1 day')->setTime(8, 0);
    }

    /** Ungelesene Mails in allen Posteingängen – für die Zahl am App-Symbol. */
    public static function inboxUnread(): int
    {
        try {
            return (int) Database::get()->value(
                "SELECT COALESCE(SUM(f.unread), 0) FROM #__folders f JOIN #__accounts a ON a.id = f.account_id WHERE f.role = 'inbox' AND a.enabled = 1"
            );
        } catch (\Throwable) {
            return 0;
        }
    }
}
