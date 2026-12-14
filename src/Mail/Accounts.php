<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Crypto;
use App\Core\Database;
use App\Mail\Imap\ImapClient;
use App\Mail\Mime\AddressParser;
use App\Mail\Smtp\SmtpClient;

/** Verwaltung der Mailkonten; Passwörter liegen verschlüsselt in der Datenbank. */
final class Accounts
{
    private const FIELDS = ['name', 'email', 'display_name', 'color', 'imap_host', 'imap_port', 'imap_security', 'imap_user',
        'smtp_host', 'smtp_port', 'smtp_security', 'smtp_user', 'verify_cert', 'save_sent', 'signature_html', 'sort_order', 'enabled'];

    public static function all(bool $onlyEnabled = false): array
    {
        $sql = 'SELECT * FROM #__accounts' . ($onlyEnabled ? ' WHERE enabled = 1' : '') . ' ORDER BY sort_order, id';
        return Database::get()->all($sql);
    }

    public static function find(int $id): ?array
    {
        return Database::get()->one('SELECT * FROM #__accounts WHERE id = :id', ['id' => $id]);
    }

    public static function findOrFail(int $id): array
    {
        $a = self::find($id);
        if ($a === null) {
            throw new \InvalidArgumentException('Konto nicht gefunden.');
        }
        return $a;
    }

    /** @return list<array{name: string, email: string}> */
    public static function aliases(array $a): array
    {
        $list = json_decode((string) ($a['aliases'] ?? ''), true);
        return is_array($list) ? array_values(array_filter($list, static fn ($x) => is_array($x) && isset($x['email']))) : [];
    }

    /**
     * Aliase aus der Oberfläche: Liste oder Text mit einer Adresse je Zeile („Name <adresse>“ oder nur die Adresse).
     * @return list<array{name: string, email: string}>
     */
    public static function parseAliases(mixed $value, string $mainEmail = ''): array
    {
        $lines = is_array($value) ? $value : preg_split('/\r?\n/', (string) $value);
        $out = [];
        $seen = [strtolower($mainEmail) => true];
        foreach ($lines as $line) {
            if (is_array($line)) {
                $addrs = isset($line['email']) ? [['name' => trim((string) ($line['name'] ?? '')), 'email' => trim((string) $line['email'])]] : [];
            } else {
                $line = trim((string) $line);
                if ($line === '') {
                    continue;
                }
                $addrs = AddressParser::parse($line);
                if (count($addrs) !== 1) {
                    throw new \InvalidArgumentException('Alias nicht lesbar: ' . mb_substr($line, 0, 80));
                }
            }
            foreach ($addrs as $a) {
                if (!AddressParser::isValidEmail($a['email'])) {
                    throw new \InvalidArgumentException('Ungültige Alias-Adresse: ' . mb_substr($a['email'], 0, 80));
                }
                $k = strtolower($a['email']);
                if (isset($seen[$k])) {
                    continue;
                }
                $seen[$k] = true;
                $out[] = ['name' => mb_substr($a['name'], 0, 100), 'email' => $a['email']];
            }
        }
        if (count($out) > 20) {
            throw new \InvalidArgumentException('Höchstens 20 Aliase je Konto.');
        }
        return $out;
    }

    /** Absender für einen Entwurf: Hauptadresse oder ein hinterlegter Alias. */
    public static function sender(array $account, ?string $fromEmail): array
    {
        $main = ['name' => (string) ($account['display_name'] ?: ''), 'email' => (string) $account['email']];
        if ($fromEmail === null || $fromEmail === '' || strcasecmp($fromEmail, $main['email']) === 0) {
            return $main;
        }
        foreach (self::aliases($account) as $a) {
            if (strcasecmp($a['email'], $fromEmail) === 0) {
                return ['name' => $a['name'] !== '' ? $a['name'] : $main['name'], 'email' => $a['email']];
            }
        }
        return $main;
    }

    /** Für die Oberfläche/KI: ohne Passwörter. */
    /** $full: mit Signaturen (Einstellungen). Ohne – für die häufig abgefragten Zähler – bleibt die Antwort klein. */
    public static function toPublic(array $a, bool $full = true): array
    {
        $out = [
            'id' => (int) $a['id'],
            'name' => $a['name'],
            'email' => $a['email'],
            'display_name' => $a['display_name'],
            'color' => $a['color'],
            'imap_host' => $a['imap_host'],
            'imap_port' => (int) $a['imap_port'],
            'imap_security' => $a['imap_security'],
            'imap_user' => $a['imap_user'],
            'smtp_host' => $a['smtp_host'],
            'smtp_port' => (int) $a['smtp_port'],
            'smtp_security' => $a['smtp_security'],
            'smtp_user' => $a['smtp_user'],
            'verify_cert' => (bool) $a['verify_cert'],
            'save_sent' => (bool) $a['save_sent'],
            'sig_new_id' => isset($a['sig_new_id']) ? (int) $a['sig_new_id'] : null,
            'sig_reply_id' => isset($a['sig_reply_id']) ? (int) $a['sig_reply_id'] : null,
            'aliases' => self::aliases($a),
            'sort_order' => (int) $a['sort_order'],
            'enabled' => (bool) $a['enabled'],
            'last_sync_at' => $a['last_sync_at'],
            'last_error' => $a['last_error'],
            'quota_used' => isset($a['quota_used']) ? (int) $a['quota_used'] : null,
            'quota_total' => isset($a['quota_total']) ? (int) $a['quota_total'] : null,
        ];
        if ($full) {
            $out['signature_html'] = (string) ($a['signature_html'] ?? '');
            $out['signatures'] = Signatures::forAccount((int) $a['id']);
        }
        return $out;
    }

    /** Eingaben prüfen und normalisieren. */
    public static function validate(array $in, bool $isNew): array
    {
        $d = [];
        foreach (self::FIELDS as $f) {
            if (array_key_exists($f, $in)) {
                $d[$f] = is_string($in[$f]) ? trim($in[$f]) : $in[$f];
            }
        }
        $errors = [];
        if ($isNew || isset($d['email'])) {
            if (!filter_var($d['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Bitte eine gültige E-Mail-Adresse angeben.';
            }
        }
        if ($isNew || isset($d['imap_host'])) {
            if (!preg_match('/^[A-Za-z0-9.-]+$/', $d['imap_host'] ?? '')) {
                $errors[] = 'Bitte einen gültigen IMAP-Server angeben.';
            }
        }
        if ($isNew || isset($d['smtp_host'])) {
            if (!preg_match('/^[A-Za-z0-9.-]+$/', $d['smtp_host'] ?? '')) {
                $errors[] = 'Bitte einen gültigen SMTP-Server angeben.';
            }
        }
        foreach (['imap_security', 'smtp_security'] as $k) {
            if (isset($d[$k]) && !in_array($d[$k], ['ssl', 'starttls', 'none'], true)) {
                $errors[] = 'Ungültige Verschlüsselungsart.';
            }
        }
        foreach (['imap_port', 'smtp_port', 'sort_order'] as $k) {
            if (isset($d[$k])) {
                $d[$k] = (int) $d[$k];
            }
        }
        foreach (['verify_cert', 'save_sent', 'enabled'] as $k) {
            if (isset($d[$k])) {
                $d[$k] = filter_var($d[$k], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
            }
        }
        if (isset($d['color']) && !preg_match('/^#[0-9a-fA-F]{6}$/', (string) $d['color'])) {
            $d['color'] = '#3b82f6';
        }
        if (array_key_exists('aliases', $in)) {
            try {
                $d['aliases'] = json_encode(self::parseAliases($in['aliases'], (string) ($d['email'] ?? '')), JSON_UNESCAPED_UNICODE);
            } catch (\InvalidArgumentException $e) {
                $errors[] = $e->getMessage();
            }
        }
        if (isset($d['signature_html'])) {
            try {
                $d['signature_html'] = Drafts::cleanSignature((string) $d['signature_html']);
            } catch (\InvalidArgumentException $e) {
                $errors[] = $e->getMessage();
            }
        }
        if ($isNew) {
            $d['name'] = ($d['name'] ?? '') !== '' ? $d['name'] : ($d['email'] ?? 'Konto');
            $d['imap_user'] = ($d['imap_user'] ?? '') !== '' ? $d['imap_user'] : ($d['email'] ?? '');
            $d['smtp_user'] = ($d['smtp_user'] ?? '') !== '' ? $d['smtp_user'] : $d['imap_user'];
        }
        if ($errors) {
            throw new \InvalidArgumentException(implode(' ', $errors));
        }
        return $d;
    }

    public static function create(array $in): int
    {
        $d = self::validate($in, true);
        if (($in['imap_pass'] ?? '') === '') {
            throw new \InvalidArgumentException('Bitte das IMAP-Passwort angeben.');
        }
        $crypto = Crypto::fromConfig();
        $d['imap_pass'] = $crypto->encrypt((string) $in['imap_pass']);
        $smtpPass = ($in['smtp_pass'] ?? '') !== '' ? (string) $in['smtp_pass'] : (string) $in['imap_pass'];
        $d['smtp_pass'] = $crypto->encrypt($smtpPass);
        $d['created_at'] = gmdate('Y-m-d H:i:s');
        $d['sort_order'] ??= (int) Database::get()->value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM #__accounts');
        $id = Database::get()->insert('accounts', $d);
        self::saveSignatures($id, $in);
        return $id;
    }

    public static function update(int $id, array $in): void
    {
        self::findOrFail($id);
        $d = self::validate($in, false);
        $crypto = Crypto::fromConfig();
        if (($in['imap_pass'] ?? '') !== '') {
            $d['imap_pass'] = $crypto->encrypt((string) $in['imap_pass']);
        }
        if (($in['smtp_pass'] ?? '') !== '') {
            $d['smtp_pass'] = $crypto->encrypt((string) $in['smtp_pass']);
        }
        if ($d) {
            Database::get()->update('accounts', $d, 'id = :id', ['id' => $id]);
        }
        self::saveSignatures($id, $in);
    }

    private static function saveSignatures(int $id, array $in): void
    {
        if (isset($in['signatures']) && is_array($in['signatures'])) {
            Signatures::save($id, $in['signatures'], $in['sig_new'] ?? null, $in['sig_reply'] ?? null);
        }
    }

    public static function delete(int $id): void
    {
        $db = Database::get();
        foreach ($db->all('SELECT id FROM #__messages WHERE account_id = :a', ['a' => $id]) as $row) {
            MessageCache::forget((int) $row['id']);
        }
        $db->delete('messages', 'account_id = :a', ['a' => $id]);
        $db->delete('folders', 'account_id = :a', ['a' => $id]);
        $db->delete('signatures', 'account_id = :a', ['a' => $id]);
        // Termine, Erinnerungen, automatische Antworten und Umzüge dieses Kontos
        $db->query('DELETE r FROM #__event_reminders r JOIN #__events e ON e.id = r.event_id WHERE e.account_id = :a AND e.sub_id IS NULL', ['a' => $id]);
        $db->delete('events', 'account_id = :a AND sub_id IS NULL', ['a' => $id]);
        $db->delete('auto_replies', 'account_id = :a', ['a' => $id]);
        $db->delete('auto_reply_log', 'account_id = :a', ['a' => $id]);
        $db->query(
            "UPDATE #__mailbox_moves SET status = 'cancelled', last_error = 'Konto gelöscht.', finished_at = :n WHERE status IN ('pending','running') AND (source_account_id = :a OR target_account_id = :b)",
            ['n' => $db->now(), 'a' => $id, 'b' => $id]
        );
        $db->delete('accounts', 'id = :a', ['a' => $id]);
    }

    public static function imapPassword(array $a): string
    {
        return Crypto::fromConfig()->decrypt((string) $a['imap_pass']);
    }

    public static function smtpPassword(array $a): string
    {
        return Crypto::fromConfig()->decrypt((string) ($a['smtp_pass'] ?? ''));
    }

    public static function imap(array $a): ImapClient
    {
        $c = new ImapClient($a['imap_host'], (int) $a['imap_port'], $a['imap_security'], (bool) $a['verify_cert']);
        $c->connect();
        $c->login($a['imap_user'], self::imapPassword($a));
        return $c;
    }

    public static function smtp(array $a): SmtpClient
    {
        $helo = (string) ($_SERVER['SERVER_NAME'] ?? gethostname() ?: 'localhost');
        $helo = preg_replace('/[^A-Za-z0-9.-]/', '', $helo) ?: 'localhost';
        return new SmtpClient(
            $a['smtp_host'],
            (int) $a['smtp_port'],
            $a['smtp_security'],
            (string) $a['smtp_user'],
            self::smtpPassword($a),
            (bool) $a['verify_cert'],
            30,
            $helo,
        );
    }

    /** Verbindung testen, ohne zu speichern. Liefert Meldungen je Dienst. */
    public static function test(array $in): array
    {
        $result = ['imap' => null, 'smtp' => null, 'ok' => true];
        try {
            $c = new ImapClient(trim((string) $in['imap_host']), (int) $in['imap_port'], (string) $in['imap_security'], filter_var($in['verify_cert'] ?? true, FILTER_VALIDATE_BOOLEAN), 15);
            $c->connect();
            $c->login((string) ($in['imap_user'] ?: $in['email']), (string) $in['imap_pass']);
            $folders = count($c->listFolders());
            $c->logout();
            $result['imap'] = "Verbindung erfolgreich ({$folders} Ordner).";
        } catch (\Throwable $e) {
            $result['imap'] = 'Fehler: ' . $e->getMessage();
            $result['ok'] = false;
        }
        try {
            $s = new SmtpClient(
                trim((string) $in['smtp_host']),
                (int) $in['smtp_port'],
                (string) $in['smtp_security'],
                (string) (($in['smtp_user'] ?? '') ?: ($in['imap_user'] ?: $in['email'])),
                (string) (($in['smtp_pass'] ?? '') ?: $in['imap_pass']),
                filter_var($in['verify_cert'] ?? true, FILTER_VALIDATE_BOOLEAN),
                15,
            );
            $s->test();
            $result['smtp'] = 'Verbindung und Anmeldung erfolgreich.';
        } catch (\Throwable $e) {
            $result['smtp'] = 'Fehler: ' . $e->getMessage();
            $result['ok'] = false;
        }
        return $result;
    }
}
