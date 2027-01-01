<?php
declare(strict_types=1);

namespace App\Contacts;

use App\Core\Audit;
use App\Core\Database;
use App\Core\Settings;
use App\Mail\Mime\AddressParser;

/**
 * Kontakte (echte Adressbuch-Einträge, auch für iPhone & Co. per CardDAV). Gespeichert wird die vollständige vCard;
 * Name, Adressen usw. stehen zusätzlich in eigenen Spalten zum Suchen und Sortieren.
 * Davon getrennt bleibt die selbstlernende Liste der Mailadressen (Contacts) – die dient nur den Vorschlägen beim Schreiben.
 */
final class AddressBook
{
    public const MAX_CARD_BYTES = 2 * 1024 * 1024;
    public const MAX_PHOTO_BYTES = 1024 * 1024;

    /** Ändert sich bei jeder Änderung am Adressbuch (für den Abgleich mit Telefonen). */
    public static function ctag(): string
    {
        return (string) Settings::get('cards_ctag', '0');
    }

    private static function bump(): void
    {
        Settings::set('cards_ctag', (string) ((int) Settings::get('cards_ctag', '0') + 1));
    }

    /** Spalten zum Suchen/Sortieren aus der vCard. */
    private static function columns(VcardDoc $doc, string $raw): array
    {
        $f = $doc->fields();
        $sort = trim(($f['family'] !== '' ? $f['family'] . ' ' . $f['given'] : $f['fn']));
        if ($sort === '') {
            $sort = $f['org'];
        }
        return [
            'fn' => mb_substr($f['fn'], 0, 255),
            'sort_key' => mb_substr(mb_strtolower($sort), 0, 255),
            'org' => mb_substr($f['org'], 0, 255),
            'emails' => mb_substr(implode(' ', array_map(static fn ($e) => mb_strtolower($e['value']), $f['emails'])), 0, 2000),
            // Telefonnummern enthalten Leerzeichen – deshalb ein eigenes Trennzeichen
            'phones' => mb_substr(implode(' | ', array_map(static fn ($p) => $p['value'], $f['phones'])), 0, 1000),
            'birthday' => $f['birthday'],
            'has_photo' => $f['has_photo'] ? 1 : 0,
            'etag' => md5($raw),
        ];
    }

    public static function find(int $id): ?array
    {
        return Database::get()->one('SELECT * FROM #__address_cards WHERE id = :id', ['id' => $id]);
    }

    public static function findOrFail(int $id): array
    {
        return self::find($id) ?? throw new \InvalidArgumentException('Kontakt nicht gefunden.');
    }

    public static function findByUri(string $uri): ?array
    {
        return Database::get()->one('SELECT * FROM #__address_cards WHERE uri = :u', ['u' => $uri]);
    }

    /** Höchstzahl gelesener Kontakte je Suche (Namen und Adressen sind verschlüsselt gespeichert). */
    private const SCAN_LIMIT = 20000;

    /**
     * Alle Kontakte für Liste und Suche – entschlüsselt, gefiltert und sortiert in PHP, weil Name, Firma und
     * Adressen verschlüsselt in der Datenbank stehen. Adressbücher sind klein genug dafür.
     * @return list<array>
     */
    private static function rows(string $q = ''): array
    {
        $rows = Database::get()->all(
            'SELECT id, uid, fn, sort_key, org, emails, phones, birthday, has_photo, etag, updated_at FROM #__address_cards ORDER BY id LIMIT ' . self::SCAN_LIMIT
        );
        $ql = mb_strtolower(trim($q));
        if ($ql !== '') {
            $rows = array_values(array_filter($rows, static function ($r) use ($ql) {
                foreach (['fn', 'org', 'emails', 'phones'] as $c) {
                    if (str_contains(mb_strtolower((string) $r[$c]), $ql)) {
                        return true;
                    }
                }
                return false;
            }));
        }
        usort($rows, static fn ($a, $b) => [(string) $a['sort_key'] === '', self::collate((string) $a['sort_key']), (int) $a['id']]
            <=> [(string) $b['sort_key'] === '', self::collate((string) $b['sort_key']), (int) $b['id']]);
        return $rows;
    }

    /** Vergleichsschlüssel wie die Datenbank-Sortierung: ohne Groß/klein, Umlaute wie Grundbuchstaben. */
    private static function collate(string $s): string
    {
        return strtr(mb_strtolower($s), ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'á' => 'a', 'à' => 'a']);
    }

    /** @return array{items: list<array>, total: int} */
    public static function list(string $q = '', int $limit = 200, int $offset = 0): array
    {
        $rows = self::rows($q);
        return [
            'items' => array_map([self::class, 'toListItem'], array_slice($rows, max(0, $offset), max(1, min(1000, $limit)))),
            'total' => count($rows),
        ];
    }

    /**
     * Kontakte mit allen Adressen und Nummern (für die KI-Schnittstelle).
     * @return list<array{name: string, firma: string, position: string, emails: list<string>, telefon: list<string>}>
     */
    public static function search(string $q, int $limit = 10): array
    {
        $out = [];
        foreach (self::list($q, $limit)['items'] as $item) {
            $row = self::find((int) $item['id']);
            if ($row === null) {
                continue;
            }
            $f = VcardDoc::parse($row['vcard'])->fields();
            $out[] = [
                'name' => $f['fn'],
                'firma' => $f['org'],
                'position' => $f['title'],
                'emails' => array_map(static fn ($e) => $e['value'], $f['emails']),
                'telefon' => array_map(static fn ($p) => $p['value'], $f['phones']),
            ];
        }
        return $out;
    }

    public static function toListItem(array $r): array
    {
        $emails = array_values(array_filter(explode(' ', (string) $r['emails'])));
        return [
            'id' => (int) $r['id'],
            'fn' => $r['fn'],
            'letter' => self::letter((string) ($r['sort_key'] ?? '')),
            'org' => $r['org'],
            'email' => $emails[0] ?? '',
            'phone' => trim(explode(' | ', (string) $r['phones'])[0] ?? ''),
            'has_photo' => (bool) $r['has_photo'],
            'etag' => $r['etag'],
        ];
    }

    /** Buchstabe für die Gliederung der Liste – passend zur Sortierung (Nachname zuerst, Ä wie A). */
    public static function letter(string $sortKey): string
    {
        $c = mb_strtoupper(mb_substr(trim($sortKey), 0, 1));
        $c = strtr($c, ['Ä' => 'A', 'Ö' => 'O', 'Ü' => 'U']);
        return preg_match('/^\p{L}$/u', $c) ? $c : '#';
    }

    /** Ein Kontakt mit allen Feldern für den Bearbeiten-Dialog. */
    public static function toPublic(array $r): array
    {
        $f = VcardDoc::parse($r['vcard'])->fields();
        return ['id' => (int) $r['id'], 'etag' => $r['etag'], 'updated_at' => $r['updated_at']] + $f;
    }

    /** Neuer Kontakt aus der Oberfläche. */
    public static function create(array $fields, ?array $photo = null): array
    {
        $doc = VcardDoc::create();
        self::validate($fields);
        $doc->applyFields($fields, $photo);
        $uid = $doc->uid();
        return self::insert($doc, self::uriFor($uid));
    }

    /** Kontakt aus der Oberfläche ändern. $etag: zuletzt gesehener Stand (sonst kein Überschreiben von Änderungen vom Telefon). */
    public static function update(int $id, array $fields, ?array $photo = null, ?string $etag = null): array
    {
        $row = self::findOrFail($id);
        if ($etag !== null && $etag !== '' && $etag !== $row['etag']) {
            throw new \InvalidArgumentException('Der Kontakt wurde inzwischen an anderer Stelle geändert (z. B. auf dem Telefon). Bitte neu öffnen.');
        }
        self::validate($fields);
        $doc = VcardDoc::parse($row['vcard']);
        $doc->applyFields($fields, $photo);
        $raw = $doc->serialize();
        $db = Database::get();
        $db->update('address_cards', ['vcard' => $raw, 'uid' => mb_substr($doc->uid(), 0, 255), 'updated_at' => $db->now()] + self::columns($doc, $raw), 'id = :id', ['id' => $id]);
        self::bump();
        return self::findOrFail($id);
    }

    public static function delete(int $id): void
    {
        $row = self::find($id);
        if ($row === null) {
            return;
        }
        Database::get()->delete('address_cards', 'id = :id', ['id' => $id]);
        self::bump();
        Audit::log('contact.deleted', ['name' => $row['fn']]);
    }

    private static function validate(array $f): void
    {
        foreach ((array) ($f['emails'] ?? []) as $e) {
            $v = trim((string) ($e['value'] ?? ''));
            if ($v !== '' && !AddressParser::isValidEmail($v)) {
                throw new \InvalidArgumentException('Ungültige E-Mail-Adresse: ' . mb_substr($v, 0, 80));
            }
        }
        $b = trim((string) ($f['birthday'] ?? ''));
        if ($b !== '' && !preg_match('/^(\d{4}|-)-\d{2}-\d{2}$/', $b)) {
            throw new \InvalidArgumentException('Geburtstag bitte als Datum angeben.');
        }
        $f += ['emails' => [], 'phones' => []];
        if (VcardDoc::displayName($f) === '' && trim((string) ($f['fn'] ?? '')) === '') {
            throw new \InvalidArgumentException('Bitte einen Namen, eine Firma, eine E-Mail-Adresse oder eine Telefonnummer angeben.');
        }
    }

    private static function insert(VcardDoc $doc, string $uri): array
    {
        $raw = $doc->serialize();
        if (strlen($raw) > self::MAX_CARD_BYTES) {
            throw new \InvalidArgumentException('Der Kontakt ist zu groß (höchstens 2 MB).');
        }
        $db = Database::get();
        $id = $db->insert('address_cards', [
            'uid' => mb_substr($doc->uid(), 0, 255),
            'uri' => $uri,
            'vcard' => $raw,
            'created_at' => $db->now(),
            'updated_at' => $db->now(),
        ] + self::columns($doc, $raw));
        self::bump();
        return self::findOrFail($id);
    }

    public static function uriFor(string $uid): string
    {
        $base = preg_match('/^[A-Za-z0-9@._-]{1,200}$/', $uid) ? $uid : sha1($uid);
        $uri = $base . '.vcf';
        if (self::findByUri($uri) !== null) {
            $uri = $base . '-' . bin2hex(random_bytes(3)) . '.vcf';
        }
        return $uri;
    }

    /**
     * Ablegen per CardDAV (PUT): legt an oder ersetzt die vCard unverändert.
     * @return array{row: array, created: bool}
     */
    public static function putRaw(string $uri, string $data): array
    {
        if (strlen($data) > self::MAX_CARD_BYTES) {
            throw new \LengthException('Der Kontakt ist zu groß.');
        }
        $doc = VcardDoc::parse($data);
        if ($doc->uid() === '') {
            $doc->ensureUid();
            $data = $doc->serialize();
        }
        $db = Database::get();
        $existing = self::findByUri($uri);
        $cols = ['vcard' => $data, 'uid' => mb_substr($doc->uid(), 0, 255), 'updated_at' => $db->now()] + self::columns($doc, $data);
        if ($existing !== null) {
            $db->update('address_cards', $cols, 'id = :id', ['id' => (int) $existing['id']]);
            self::bump();
            return ['row' => self::findOrFail((int) $existing['id']), 'created' => false];
        }
        $id = $db->insert('address_cards', $cols + ['uri' => $uri, 'created_at' => $db->now()]);
        self::bump();
        return ['row' => self::findOrFail($id), 'created' => true];
    }

    public static function photo(int $id): ?array
    {
        $row = self::find($id);
        return $row === null ? null : VcardDoc::parse($row['vcard'])->photo();
    }

    /** Aus einer selbst gelernten Adresse (Vorschläge) einen Kontakt machen – gibt es die Adresse schon, den vorhandenen. */
    public static function fromAddress(string $email, string $name): array
    {
        $email = mb_strtolower(trim($email));
        if (!AddressParser::isValidEmail($email)) {
            throw new \InvalidArgumentException('Ungültige E-Mail-Adresse.');
        }
        $existing = self::findByEmail($email);
        if ($existing !== null) {
            return $existing;
        }
        $name = trim($name);
        $parts = preg_split('/\s+/', $name) ?: [];
        $family = count($parts) > 1 ? (string) array_pop($parts) : '';
        $given = count($parts) > 0 ? implode(' ', $parts) : '';
        return self::create(['fn' => $name, 'given' => $given, 'family' => $family, 'emails' => [['label' => 'other', 'value' => $email]]]);
    }

    public static function findByEmail(string $email): ?array
    {
        $email = mb_strtolower(trim($email));
        if ($email === '') {
            return null;
        }
        foreach (self::rows($email) as $r) {
            if (in_array($email, explode(' ', mb_strtolower((string) $r['emails'])), true)) {
                return self::find((int) $r['id']);
            }
        }
        return null;
    }

    /** Vorschläge fürs Empfängerfeld aus den Kontakten. @return list<array{email: string, name: string}> */
    public static function suggest(string $q, int $limit = 8): array
    {
        $q = trim($q);
        if ($q === '') {
            return [];
        }
        $out = [];
        $ql = mb_strtolower($q);
        $rows = array_values(array_filter(self::rows($q), static fn ($r) => (string) $r['emails'] !== ''));
        // Namen, die mit dem Suchwort beginnen, zuerst
        usort($rows, static fn ($a, $b) => (int) !str_starts_with(mb_strtolower((string) $a['fn']), $ql) <=> (int) !str_starts_with(mb_strtolower((string) $b['fn']), $ql));
        foreach ($rows as $r) {
            $nameHit = str_contains(mb_strtolower((string) $r['fn']), $ql);
            foreach (array_filter(explode(' ', (string) $r['emails'])) as $e) {
                if ($nameHit || str_contains($e, $ql)) {
                    $out[] = ['email' => $e, 'name' => (string) $r['fn']];
                }
            }
            if (count($out) >= $limit) {
                break;
            }
        }
        return array_slice($out, 0, $limit);
    }

    /**
     * vCard-Datei einlesen (auch mehrere Karten). Gleiche UID ersetzt den vorhandenen Kontakt.
     * @return array{created: int, updated: int, skipped: int}
     */
    public static function import(string $data): array
    {
        if (strlen($data) > 20 * 1024 * 1024) {
            throw new \InvalidArgumentException('Die Datei ist zu groß (höchstens 20 MB).');
        }
        if (stripos($data, 'BEGIN:VCARD') === false) {
            throw new \InvalidArgumentException('Das ist keine vCard-Datei (.vcf).');
        }
        $data = str_replace(["\r\n", "\r"], "\n", $data);
        preg_match_all('/^BEGIN:VCARD\s*$.*?^END:VCARD\s*$/ims', $data, $m);
        $out = ['created' => 0, 'updated' => 0, 'skipped' => 0];
        $db = Database::get();
        foreach (array_slice($m[0], 0, 20000) as $card) {
            try {
                $doc = VcardDoc::parse($card);
                if (stripos($card, 'VERSION:2.1') !== false) {
                    // vCard 2.1 (alte Telefone): Felder übernehmen und als 3.0 neu schreiben
                    $f = $doc->fields();
                    $new = VcardDoc::create();
                    $new->applyFields($f);
                    $doc = $new;
                }
                $uid = $doc->ensureUid();
                $raw = $doc->serialize();
                $existing = $db->one('SELECT id FROM #__address_cards WHERE uid = :u', ['u' => $uid]);
                if ($existing !== null) {
                    $db->update('address_cards', ['vcard' => $raw, 'updated_at' => $db->now()] + self::columns($doc, $raw), 'id = :id', ['id' => (int) $existing['id']]);
                    $out['updated']++;
                } else {
                    $db->insert('address_cards', ['uid' => mb_substr($uid, 0, 255), 'uri' => self::uriFor($uid), 'vcard' => $raw,
                        'created_at' => $db->now(), 'updated_at' => $db->now()] + self::columns($doc, $raw));
                    $out['created']++;
                }
            } catch (\Throwable) {
                $out['skipped']++;
            }
        }
        self::bump();
        Audit::log('contacts.imported', $out);
        return $out;
    }

    /** Alle Kontakte als eine .vcf-Datei. */
    public static function export(): string
    {
        $out = '';
        foreach (array_map(static fn ($r) => self::find((int) $r['id']), self::rows()) as $r) {
            if ($r === null) {
                continue;
            }
            $out .= rtrim((string) $r['vcard'], "\r\n") . "\r\n";
        }
        return $out;
    }

    /** Geburtstage der nächsten Tage (für Kalender/Tagesüberblick). @return list<array{id: int, fn: string, date: string, age: ?int}> */
    public static function birthdays(\DateTimeImmutable $from, int $days): array
    {
        $out = [];
        foreach (Database::get()->all("SELECT id, fn, birthday FROM #__address_cards WHERE birthday <> ''") as $r) {
            if (!preg_match('/^(\d{4}|-)-(\d{2})-(\d{2})$/', (string) $r['birthday'], $m)) {
                continue;
            }
            for ($y = (int) $from->format('Y'); $y <= (int) $from->format('Y') + 1; $y++) {
                if (!checkdate((int) $m[2], (int) $m[3], $y)) {
                    continue;
                }
                $d = $from->setDate($y, (int) $m[2], (int) $m[3])->setTime(0, 0);
                $diff = (int) $from->setTime(0, 0)->diff($d)->format('%r%a');
                if ($diff >= 0 && $diff < $days) {
                    $out[] = ['id' => (int) $r['id'], 'fn' => $r['fn'], 'date' => $d->format('Y-m-d'), 'age' => $m[1] !== '-' ? $y - (int) $m[1] : null];
                }
            }
        }
        usort($out, static fn ($a, $b) => strcmp($a['date'], $b['date']));
        return $out;
    }
}
