<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\BlindIndex;
use App\Core\Database;
use App\Core\Log;
use App\Core\Settings;
use App\Mail\Imap\ImapClient;
use App\Mail\Mime\ParsedMessage;

/**
 * Suchindex für die Volltextsuche: je Nachricht Betreff, Absender, Empfänger und Text (ohne Zitate, gekürzt)
 * in einer Tabelle mit FULLTEXT-Index. Wird im Hintergrund nachgetragen – neueste Nachrichten zuerst.
 *
 * Mit Verschlüsselung (Stufe 2) stehen dort statt der Wörter nur Blind-Index-Kennungen (BlindIndex). Die Art
 * der Zeile (kind): 0 = Klartext (ohne Verschlüsselung), 1 = nur Kopfzeilen, 2 = vollständig. Kopfzeilen kommen
 * beim Abgleich sofort hinein – so bleiben Betreff und Absender suchbar, auch wenn sie verschlüsselt sind.
 */
final class SearchIndex
{
    public const MAX_CHARS = 8000;
    private const FETCH_BYTES = 262144;
    private const BATCH = 25;
    private static ?bool $available = null;

    public const KIND_PLAIN = 0;
    public const KIND_HEAD = 1;
    public const KIND_FULL = 2;

    /** Volltext (Nachrichtentext) indexieren? */
    public static function enabled(): bool
    {
        return (bool) Settings::get('search_fulltext', true);
    }

    /** Blind-Index statt Klartext (sobald ein Schlüssel eingerichtet ist). */
    public static function hashed(): bool
    {
        return BlindIndex::enabled();
    }

    /**
     * Passt der Index zum aktuellen Schlüssel? Nach einem Schlüsselwechsel (Umzug) wird er neu aufgebaut –
     * alte Kennungen würden nichts mehr finden.
     */
    public static function checkKey(): void
    {
        $want = self::hashed() ? BlindIndex::keyId() : '';
        $have = (string) Settings::get('search_key_id', '');
        if ($want === $have) {
            return;
        }
        $db = Database::get();
        if ($have !== '') {
            // Mit altem Schlüssel erstellte Kennungen verwerfen (Klartext-Zeilen bleiben und werden umgewandelt)
            $db->query('DELETE FROM #__message_text WHERE kind <> 0');
        }
        Settings::set('search_key_id', $want);
    }

    /** Kopfzeilen (Felder des Blind-Index) einer Nachricht. @return array<string, string> */
    public static function headFields(array $msg, array $attachmentNames = []): array
    {
        $to = [];
        foreach (['to_list', 'cc_list'] as $k) {
            foreach (json_decode((string) ($msg[$k] ?? ''), true) ?: [] as $a) {
                $to[] = trim(($a['name'] ?? '') . ' ' . ($a['email'] ?? ''));
            }
        }
        return [
            's' => (string) ($msg['subject'] ?? ''),
            'f' => trim(($msg['from_name'] ?? '') . ' ' . ($msg['from_email'] ?? '')),
            't' => implode(' ', $to),
            'a' => implode(' ', $attachmentNames),
        ];
    }

    /** Beim Abgleich: Kopfzeilen sofort in den Blind-Index (nur mit Verschlüsselung). */
    public static function storeHeaders(array $msg): void
    {
        if (!self::hashed()) {
            return;
        }
        $db = Database::get();
        $doc = BlindIndex::document(self::headFields($msg, self::storedAttachmentNames((int) $msg['id'])));
        $verb = $db->driver() === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        $db->query(
            "{$verb} INTO #__message_text (message_id, content, indexed_at, kind) VALUES (:id, :c, :n, :k)",
            ['id' => (int) $msg['id'], 'c' => $doc, 'n' => $db->now(), 'k' => self::KIND_HEAD]
        );
    }

    /** Gibt es den FULLTEXT-Index (nicht auf jedem Server anlegbar)? */
    public static function available(): bool
    {
        if (self::$available === null) {
            try {
                $db = Database::get();
                self::$available = (int) $db->value(
                    "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = 'ft_message_text'",
                    ['t' => $db->prefix() . 'message_text']
                ) > 0;
            } catch (\Throwable) {
                self::$available = false;
            }
        }
        return self::$available;
    }

    /** Für Tests. */
    public static function setAvailable(?bool $v): void
    {
        self::$available = $v;
    }

    /** Suchtext einer Nachricht: Kopfzeilen und Text, Zitate früherer Nachrichten entfernt. */
    public static function content(array $msg, ?ParsedMessage $p): string
    {
        $head = [(string) $msg['subject'], (string) $msg['from_name'], (string) $msg['from_email']];
        foreach (['to_list', 'cc_list'] as $k) {
            foreach (json_decode((string) ($msg[$k] ?? ''), true) ?: [] as $a) {
                $head[] = trim(($a['name'] ?? '') . ' ' . ($a['email'] ?? ''));
            }
        }
        $text = '';
        if ($p !== null) {
            $text = trim((string) $p->text);
            if ($text === '' && $p->html !== null) {
                $text = HtmlToText::convert($p->html, false);
            }
            foreach ($p->attachments ?? [] as $att) {
                $name = is_array($att) ? ($att['filename'] ?? $att['name'] ?? '') : '';
                if ($name !== '') {
                    $head[] = (string) $name;
                }
            }
        } else {
            $text = (string) ($msg['snippet'] ?? '');
        }
        return mb_substr(implode("\n", array_filter($head)) . "\n" . self::stripQuotes($text), 0, self::MAX_CHARS);
    }

    public static function stripQuotes(string $text): string
    {
        $text = str_replace("\r", '', $text);
        // Ab der Zitatzeile („Am … schrieb …“, „On … wrote:“, „-----Original …“) ist der Rest Verlauf.
        $text = preg_replace('/\n(Am .{5,160} schrieb .{1,200}:|On .{5,160} wrote:|-{3,}\s*(Original|Ursprüngliche)[^\n]*|_{10,}\nVon:)[\s\S]*$/u', '', "\n" . $text) ?? $text;
        $lines = array_filter(explode("\n", $text), static fn ($l) => !str_starts_with(ltrim($l), '>'));
        $text = implode("\n", $lines);
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
        return trim(preg_replace("/\n{2,}/", "\n", $text) ?? $text);
    }

    /** Nachrichtentext für den Index (ohne Zitate, gekürzt). */
    public static function bodyText(?ParsedMessage $p, array $msg): string
    {
        if ($p === null) {
            return (string) ($msg['snippet'] ?? '');
        }
        $text = trim((string) $p->text);
        if ($text === '' && $p->html !== null) {
            $text = HtmlToText::convert($p->html, false);
        }
        return mb_substr(self::stripQuotes($text), 0, self::MAX_CHARS);
    }

    /** @return list<string> Anhangnamen aus der Anhänge-Übersicht */
    private static function storedAttachmentNames(int $id): array
    {
        return array_map('strval', array_column(Database::get()->all('SELECT filename FROM #__attachments WHERE message_id = :id', ['id' => $id]), 'filename'));
    }

    /** @return list<string> */
    private static function attachmentNames(?ParsedMessage $p): array
    {
        $out = [];
        foreach ($p?->attachments ?? [] as $att) {
            $name = is_array($att) ? ($att['filename'] ?? $att['name'] ?? '') : '';
            if ($name !== '') {
                $out[] = (string) $name;
            }
        }
        return $out;
    }

    public static function store(array $msg, ?ParsedMessage $p): void
    {
        if (!self::enabled()) {
            return;
        }
        if (self::hashed()) {
            $names = $p !== null ? self::attachmentNames($p) : self::storedAttachmentNames((int) $msg['id']);
            self::write((int) $msg['id'], BlindIndex::document(self::headFields($msg, $names), self::bodyText($p, $msg)), self::KIND_FULL);
            return;
        }
        self::write((int) $msg['id'], self::content($msg, $p), self::KIND_PLAIN);
    }

    private static function write(int $id, string $content, int $kind): void
    {
        $db = Database::get();
        if ($db->driver() !== 'mysql') {
            $db->query('DELETE FROM #__message_text WHERE message_id = :id', ['id' => $id]);
            $db->query('INSERT INTO #__message_text (message_id, content, indexed_at, kind) VALUES (:id, :c, :n, :k)', ['id' => $id, 'c' => $content, 'n' => $db->now(), 'k' => $kind]);
            return;
        }
        $db->query(
            'INSERT INTO #__message_text (message_id, content, indexed_at, kind) VALUES (:id, :c, :n, :k)
             ON DUPLICATE KEY UPDATE content = VALUES(content), indexed_at = VALUES(indexed_at), kind = VALUES(kind)',
            ['id' => $id, 'c' => $content, 'n' => $db->now(), 'k' => $kind]
        );
    }

    /**
     * Mit Verschlüsselung: fehlende Kopfzeilen nachtragen und alte Klartext-Einträge in Kennungen umwandeln –
     * beides ohne Mailserver, aus der Datenbank. Läuft auch, wenn der Volltext ausgeschaltet ist.
     */
    public static function convert(float $deadline): int
    {
        if (!self::hashed()) {
            return 0;
        }
        self::checkKey();
        $db = Database::get();
        if ((int) $db->value('SELECT COUNT(*) FROM #__message_text WHERE kind = 0') > 0) {
            self::cleanup(); // Einträge gelöschter Nachrichten (Klartext) nicht erst umwandeln
        }
        $n = 0;
        while (microtime(true) < $deadline) {
            // Klartext-Zeilen: Text bleibt erhalten, wird aber nur noch als Kennungen gespeichert
            $rows = $db->all(
                'SELECT m.*, t.content AS plain_content FROM #__message_text t JOIN #__messages m ON m.id = t.message_id WHERE t.kind = 0 ORDER BY t.message_id DESC LIMIT 100'
            );
            $missing = false;
            if (!$rows) {
                $missing = true;
                $rows = $db->all(
                    'SELECT m.* FROM #__messages m LEFT JOIN #__message_text t ON t.message_id = m.id WHERE t.message_id IS NULL ORDER BY m.id DESC LIMIT 200'
                );
            }
            if (!$rows) {
                break;
            }
            foreach ($rows as $m) {
                if ($missing) {
                    self::storeHeaders($m);
                } else {
                    self::write((int) $m['id'], BlindIndex::document(self::headFields($m, self::storedAttachmentNames((int) $m['id'])), (string) $m['plain_content']), self::enabled() ? self::KIND_FULL : self::KIND_HEAD);
                }
                $n++;
            }
        }
        return $n;
    }

    /** Fehlende Nachrichten nachtragen, neueste zuerst. Liefert die Anzahl. */
    public static function backfill(float $deadline): int
    {
        // Mehrere Durchgänge bis zur Zeitgrenze – bei 100 000 Mails sonst viele Stunden bis zum vollständigen Index
        $total = 0;
        do {
            $n = self::backfillBatch($deadline);
            $total += $n;
        } while ($n > 0 && microtime(true) + 1 < $deadline);
        return $total;
    }

    private static function backfillBatch(float $deadline): int
    {
        if (!self::enabled() || microtime(true) > $deadline) {
            return 0;
        }
        $db = Database::get();
        $rows = $db->all(
            "SELECT m.*, f.path AS folder_path FROM #__messages m
             JOIN #__folders f ON f.id = m.folder_id JOIN #__accounts a ON a.id = m.account_id AND a.enabled = 1
             LEFT JOIN #__message_text t ON t.message_id = m.id
             WHERE (t.message_id IS NULL OR t.kind = " . self::KIND_HEAD . ") ORDER BY m.id DESC LIMIT 200"
        );
        if (!$rows) {
            return 0;
        }
        $n = 0;
        $byFolder = [];
        foreach ($rows as $m) {
            $raw = MessageCache::get((int) $m['id']);
            if ($raw !== null) {
                self::storeRaw($m, $raw);
                $n++;
                continue;
            }
            $byFolder[(int) $m['folder_id']][] = $m;
        }
        $connections = [];
        try {
            foreach ($byFolder as $msgs) {
                $accountId = (int) $msgs[0]['account_id'];
                if (microtime(true) > $deadline) {
                    break;
                }
                try {
                    $imap = $connections[$accountId] ??= Accounts::imap(Accounts::findOrFail($accountId));
                    $imap->select($msgs[0]['folder_path'], true);
                } catch (\Throwable $e) {
                    // Konto gerade nicht erreichbar: nur mit Kopfzeilen indexieren, später nicht erneut versuchen
                    Log::warning('Suchindex: ' . $e->getMessage());
                    continue;
                }
                foreach (array_chunk($msgs, self::BATCH) as $chunk) {
                    if (microtime(true) > $deadline) {
                        break 2;
                    }
                    $byUid = [];
                    foreach ($chunk as $m) {
                        $byUid[(int) $m['uid']] = $m;
                    }
                    $fetched = $imap->uidFetch(ImapClient::uidSet(array_keys($byUid)), '(UID BODY.PEEK[]<0.' . self::FETCH_BYTES . '>)');
                    foreach ($byUid as $uid => $m) {
                        $raw = $fetched[$uid]['BODY'] ?? null;
                        if (is_string($raw) && $raw !== '') {
                            self::storeRaw($m, $raw);
                        } else {
                            self::store($m, null); // auf dem Server nicht (mehr) vorhanden: Kopfzeilen und Vorschau
                        }
                        $n++;
                    }
                }
            }
        } finally {
            foreach ($connections as $c) {
                try {
                    $c->logout();
                } catch (\Throwable) {
                }
            }
        }
        return $n;
    }

    private static function storeRaw(array $m, string $raw): void
    {
        try {
            $p = ParsedMessage::fromRaw($raw);
        } catch (\Throwable) {
            $p = null;
        }
        self::store($m, $p);
    }

    /** Verwaiste Einträge (gelöschte oder verschobene Nachrichten) entfernen. */
    public static function cleanup(): int
    {
        return Database::get()->query('DELETE t FROM #__message_text t LEFT JOIN #__messages m ON m.id = t.message_id WHERE m.id IS NULL')->rowCount();
    }

    /** Index leeren (beim Ausschalten). */
    public static function clear(): void
    {
        // Mit Verschlüsselung bleiben Betreff und Absender suchbar: die Kopfzeilen werden gleich neu eingetragen
        Database::get()->exec('TRUNCATE TABLE #__message_text');
    }

    /** @return array{enabled: bool, available: bool, indexed: int, total: int, mb: float} */
    public static function stats(): array
    {
        $db = Database::get();
        $mb = 0.0;
        try {
            $mb = (float) $db->value(
                'SELECT (DATA_LENGTH + INDEX_LENGTH) / 1048576 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t',
                ['t' => $db->prefix() . 'message_text']
            );
        } catch (\Throwable) {
        }
        return [
            'enabled' => self::enabled(),
            'available' => self::available(),
            'indexed' => (int) $db->value('SELECT COUNT(*) FROM #__message_text WHERE kind <> ' . self::KIND_HEAD),
            'total' => (int) $db->value('SELECT COUNT(*) FROM #__messages'),
            'mb' => round($mb, 1),
        ];
    }

    /**
     * SQL-Bedingung „Nachricht m passt zu diesen Kennungs-Gruppen“ (Blind-Index). Ohne FULLTEXT-Index per LIKE –
     * langsamer, aber es findet dasselbe.
     * @param list<list<string>> $groups
     * @return array{0: string, 1: array<string, string>}
     */
    public static function blindCondition(array $groups, string $key): array
    {
        $groups = array_values(array_filter($groups));
        if (!$groups) {
            return ['1 = 1', []];
        }
        if (self::available()) {
            return [
                "m.id IN (SELECT {$key}t.message_id FROM #__message_text {$key}t WHERE MATCH({$key}t.content) AGAINST(:{$key} IN BOOLEAN MODE))",
                [$key => (string) BlindIndex::booleanQuery($groups)],
            ];
        }
        $and = [];
        $params = [];
        foreach ($groups as $gi => $g) {
            $or = [];
            foreach ($g as $ti => $tok) {
                $k = "{$key}_{$gi}_{$ti}";
                $or[] = "{$key}t.content LIKE :{$k}";
                $params[$k] = '%' . $tok . '%';
            }
            $and[] = '(' . implode(' OR ', $or) . ')';
        }
        return ["m.id IN (SELECT {$key}t.message_id FROM #__message_text {$key}t WHERE " . implode(' AND ', $and) . ')', $params];
    }

    /**
     * Suchausdruck für MATCH … AGAINST (BOOLEAN MODE): jedes Wort muss vorkommen, Wortanfänge zählen.
     * Liefert null, wenn kein Wort lang genug für den Index ist.
     */
    public static function booleanQuery(array $words): ?string
    {
        if (self::hashed()) {
            $groups = [];
            foreach ($words as $w) {
                array_push($groups, ...BlindIndex::queryGroups((string) $w, BlindIndex::HEAD_FIELDS, true));
            }
            return BlindIndex::booleanQuery($groups);
        }
        $parts = [];
        foreach ($words as $w) {
            // Nur Buchstaben/Ziffern – Operatoren des Boolean Mode sind so ausgeschlossen
            foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($w)) ?: [] as $tok) {
                if (mb_strlen($tok) >= 3) {
                    $parts[] = '+' . $tok . '*';
                }
            }
        }
        return $parts ? implode(' ', array_unique($parts)) : null;
    }
}
