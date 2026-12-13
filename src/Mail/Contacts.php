<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Database;
use App\Core\Settings;
use App\Mail\Mime\AddressParser;

/**
 * Adressbuch: lernt aus empfangenen und gesendeten Mails und schlägt beim Schreiben Empfänger vor.
 * Gesendete Adressen zählen stärker – an wen man schreibt, ist wichtiger als wer einem schreibt.
 */
final class Contacts
{
    /** Automatische Absender nie vorschlagen. */
    private const NO_REPLY = '/^(no-?reply|do-?not-?reply|donotreply|mailer-daemon|postmaster|bounces?|notifications?|newsletter|news|info-noreply)([+._-]|@)/i';

    public static function isAutomated(string $email): bool
    {
        return (bool) preg_match(self::NO_REPLY, $email);
    }

    /** Adresse als benutzt vermerken: $kind = sent | received. */
    public static function touch(string $email, string $name, string $kind, ?string $when = null): void
    {
        $email = strtolower(trim($email));
        if ($email === '' || !AddressParser::isValidEmail($email) || self::isAutomated($email)) {
            return;
        }
        $db = Database::get();
        $col = $kind === 'sent' ? 'sent_count' : 'received_count';
        $now = $db->now();
        $when ??= $now;
        $name = mb_substr(trim($name, " \t\"'"), 0, 255);
        if (strtolower($name) === $email) {
            $name = '';
        }
        $db->query(
            "INSERT INTO #__contacts (email, name, {$col}, last_seen, created_at, updated_at)
             VALUES (:e, :n, 1, :w, :c, :u)
             ON DUPLICATE KEY UPDATE {$col} = {$col} + 1,
                name = IF(name_locked = 0 AND VALUES(name) <> '', VALUES(name), name),
                last_seen = GREATEST(COALESCE(last_seen, VALUES(last_seen)), VALUES(last_seen)),
                updated_at = VALUES(updated_at)",
            ['e' => mb_substr($email, 0, 255), 'n' => $name, 'w' => $when, 'c' => $now, 'u' => $now]
        );
    }

    /** Empfänger einer gesendeten Nachricht vermerken. */
    public static function touchRecipients(array $addresses, ?string $when = null): void
    {
        foreach ($addresses as $a) {
            self::touch((string) ($a['email'] ?? ''), (string) ($a['name'] ?? ''), 'sent', $when);
        }
    }

    /** Vorschläge fürs Empfängerfeld. */
    public static function suggest(string $q, int $limit = 8): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 1) {
            return [];
        }
        $esc = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
        $rows = Database::get()->all(
            "SELECT email, name, sent_count, received_count FROM #__contacts
             WHERE hidden = 0 AND (email LIKE :a OR name LIKE :b OR name LIKE :c)
             ORDER BY (email LIKE :p OR name LIKE :p2 OR name LIKE :p3) DESC,
                      (sent_count * 5 + received_count) DESC, last_seen DESC
             LIMIT " . max(1, min(20, $limit)),
            ['a' => "%{$esc}%", 'b' => "{$esc}%", 'c' => "% {$esc}%", 'p' => "{$esc}%", 'p2' => "{$esc}%", 'p3' => "% {$esc}%"]
        );
        return array_map(static fn ($r) => ['email' => $r['email'], 'name' => $r['name']], $rows);
    }

    /** Liste fürs Adressbuch in den Einstellungen. */
    public static function list(string $q = '', int $limit = 100, int $offset = 0): array
    {
        $db = Database::get();
        $where = 'hidden = 0';
        $params = [];
        if (trim($q) !== '') {
            $esc = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($q)) . '%';
            $where .= ' AND (email LIKE :a OR name LIKE :b)';
            $params = ['a' => $esc, 'b' => $esc];
        }
        $total = (int) $db->value("SELECT COUNT(*) FROM #__contacts WHERE {$where}", $params);
        $rows = $db->all(
            "SELECT * FROM #__contacts WHERE {$where} ORDER BY (sent_count * 5 + received_count) DESC, last_seen DESC
             LIMIT " . max(1, min(500, $limit)) . ' OFFSET ' . max(0, $offset),
            $params
        );
        return ['total' => $total, 'items' => array_map([self::class, 'toPublic'], $rows)];
    }

    public static function toPublic(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'email' => $r['email'],
            'name' => $r['name'],
            'sent_count' => (int) $r['sent_count'],
            'received_count' => (int) $r['received_count'],
            'last_seen' => MailService::iso($r['last_seen']),
        ];
    }

    /** Anlegen oder bearbeiten (von Hand – der Name wird dann nicht mehr automatisch überschrieben). */
    public static function save(array $in, ?int $id = null): array
    {
        $email = strtolower(trim((string) ($in['email'] ?? '')));
        $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 255);
        if (!AddressParser::isValidEmail($email)) {
            throw new \InvalidArgumentException('Bitte eine gültige E-Mail-Adresse angeben.');
        }
        $db = Database::get();
        $other = $db->one('SELECT id FROM #__contacts WHERE email = :e', ['e' => $email]);
        if ($id === null) {
            if ($other !== null) {
                $db->update('contacts', ['name' => $name, 'name_locked' => 1, 'hidden' => 0, 'updated_at' => $db->now()], 'id = :id', ['id' => (int) $other['id']]);
                $id = (int) $other['id'];
            } else {
                $id = $db->insert('contacts', [
                    'email' => $email, 'name' => $name, 'name_locked' => 1, 'sent_count' => 0, 'received_count' => 0,
                    'last_seen' => null, 'created_at' => $db->now(), 'updated_at' => $db->now(),
                ]);
            }
        } else {
            if ($other !== null && (int) $other['id'] !== $id) {
                throw new \InvalidArgumentException('Diese Adresse steht schon im Adressbuch.');
            }
            $db->update('contacts', ['email' => $email, 'name' => $name, 'name_locked' => 1, 'updated_at' => $db->now()], 'id = :id', ['id' => $id]);
        }
        return self::toPublic($db->one('SELECT * FROM #__contacts WHERE id = :id', ['id' => $id]));
    }

    /** Nicht mehr vorschlagen. Bleibt als „verborgen“ gespeichert, damit neue Mails die Adresse nicht zurückholen. */
    public static function hide(int $id): void
    {
        Database::get()->update('contacts', ['hidden' => 1, 'updated_at' => Database::get()->now()], 'id = :id', ['id' => $id]);
    }

    /** Einmalig: Adressbuch aus den vorhandenen Mails aufbauen. */
    public static function backfill(): void
    {
        if (Settings::get('contacts_backfilled')) {
            return;
        }
        $db = Database::get();
        // Absender empfangener Mails (keine Newsletter, kein Spam/Papierkorb/Gesendet)
        $rows = $db->all(
            "SELECT m.from_email AS email, MAX(m.from_name) AS name, COUNT(*) AS n, MAX(m.received_at) AS last
             FROM #__messages m JOIN #__folders f ON f.id = m.folder_id
             WHERE m.is_newsletter = 0 AND m.from_email <> '' AND (f.role IS NULL OR f.role NOT IN ('junk', 'trash', 'sent', 'drafts'))
             GROUP BY m.from_email"
        );
        $own = [];
        foreach (Accounts::all() as $a) {
            $own[strtolower((string) $a['email'])] = true;
            foreach (Accounts::aliases($a) as $al) {
                $own[strtolower($al['email'])] = true;
            }
        }
        $data = [];
        foreach ($rows as $r) {
            $e = strtolower((string) $r['email']);
            if (isset($own[$e]) || self::isAutomated($e) || !AddressParser::isValidEmail($e)) {
                continue;
            }
            $data[$e] = ['name' => (string) $r['name'], 'sent' => 0, 'recv' => (int) $r['n'], 'last' => $r['last']];
        }
        // Empfänger gesendeter Mails
        foreach ($db->all("SELECT m.to_list, m.cc_list, m.received_at FROM #__messages m JOIN #__folders f ON f.id = m.folder_id WHERE f.role = 'sent'") as $s) {
            foreach (array_merge(json_decode((string) $s['to_list'], true) ?: [], json_decode((string) $s['cc_list'], true) ?: []) as $a) {
                $e = strtolower((string) ($a['email'] ?? ''));
                if ($e === '' || isset($own[$e]) || self::isAutomated($e) || !AddressParser::isValidEmail($e)) {
                    continue;
                }
                $data[$e] ??= ['name' => '', 'sent' => 0, 'recv' => 0, 'last' => null];
                $data[$e]['sent']++;
                if ((string) ($a['name'] ?? '') !== '') {
                    $data[$e]['name'] = (string) $a['name'];
                }
                if ($data[$e]['last'] === null || $s['received_at'] > $data[$e]['last']) {
                    $data[$e]['last'] = $s['received_at'];
                }
            }
        }
        $now = $db->now();
        foreach ($data as $e => $c) {
            $db->query(
                'INSERT INTO #__contacts (email, name, sent_count, received_count, last_seen, created_at, updated_at)
                 VALUES (:e, :n, :s, :r, :l, :c, :u)
                 ON DUPLICATE KEY UPDATE sent_count = GREATEST(sent_count, VALUES(sent_count)), received_count = GREATEST(received_count, VALUES(received_count))',
                ['e' => mb_substr($e, 0, 255), 'n' => mb_substr(trim($c['name'], " \"'"), 0, 255), 's' => $c['sent'], 'r' => $c['recv'], 'l' => $c['last'], 'c' => $now, 'u' => $now]
            );
        }
        Settings::set('contacts_backfilled', true);
    }
}
