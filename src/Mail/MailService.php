<?php
declare(strict_types=1);

namespace App\Mail;

use App\Calendar\Calendar;
use App\Core\BlindIndex;
use App\Core\Database;
use App\Core\Log;
use App\Core\Settings;
use App\Mail\Imap\ImapClient;
use App\Mail\Mime\ParsedMessage;

/** Lesen, Auflisten und Bearbeiten von Nachrichten (für Oberfläche und KI). */
final class MailService
{
    /** @var array<int, ImapClient> */
    private array $connections = [];
    private Database $db;

    public function __construct()
    {
        $this->db = Database::get();
    }

    public function __destruct()
    {
        foreach ($this->connections as $c) {
            try {
                $c->logout();
            } catch (\Throwable) {
            }
        }
    }

    public function imap(int $accountId): ImapClient
    {
        if (!isset($this->connections[$accountId])) {
            $this->connections[$accountId] = Accounts::imap(Accounts::findOrFail($accountId));
        }
        return $this->connections[$accountId];
    }

    /**
     * Nachrichtenliste.
     * $view: inbox | unread | flagged | waiting | newsletters | sent | all | folder:<id>
     * @return array{items: array, total: int}
     */
    /** „Wartet auf mich“ betrachtet Mails der letzten so vielen Tage. */
    public const WAITING_DAYS = 30;
    /** „Wartet auf andere“: gesendete Mails, die mindestens so lange ohne Antwort sind. */
    public const AWAITING_HOURS = 24;

    public function list(string $view, string $query = '', int $limit = 50, int $offset = 0, ?int $accountId = null, string $sort = 'date'): array
    {
        [$where, $params] = $this->viewFilter($view, $accountId);
        // Zurückgestellte Nachrichten tauchen erst zum gewählten Zeitpunkt wieder auf – außer in der eigenen
        // Ansicht und bei einer Suche (gesucht wird immer alles).
        if ($view !== 'snoozed' && trim($query) === '') {
            $where .= ' AND (m.snoozed_until IS NULL OR m.snoozed_until <= :snow)';
            $params['snow'] = $this->db->now();
        }
        $match = null;
        $order = match ($view) {
            'snoozed' => 'm.snoozed_until ASC',
            'waiting', 'awaiting' => 'm.sort_at ASC', // wer am längsten wartet, steht oben
            default => 'm.sort_at DESC',
        };
        if (trim($query) !== '') {
            [$qw, $qp, $match] = self::searchParts($query);
            $where .= ' AND ' . $qw;
            $params += $qp;
            if ($sort === 'relevance' && $match !== null) {
                // Treffer im Volltext nach Relevanz, nicht indexierte danach nach Datum
                $order = 'rt.message_id IS NULL, MATCH(rt.content) AGAINST(:ftr IN BOOLEAN MODE) DESC, ' . $order;
            }
        }
        // Ohne Joins zählen und sortieren (große Postfächer: der Index auf sort_at trägt), erst danach die Zeilen laden
        $total = (int) $this->db->value("SELECT COUNT(*) FROM #__messages m WHERE {$where}", $params);
        $listParams = $params;
        if (str_contains($order, ':ftr')) {
            $listParams['ftr'] = $match;
        }
        $join = str_contains($order, 'rt.') ? ' LEFT JOIN #__message_text rt ON rt.message_id = m.id' : '';
        $ids = array_map('intval', array_column($this->db->all(
            "SELECT m.id FROM #__messages m{$join} WHERE {$where} ORDER BY {$order}, m.id DESC LIMIT " . max(1, min(200, $limit)) . ' OFFSET ' . max(0, $offset),
            $listParams
        ), 'id'));
        $rows = [];
        if ($ids) {
            [$in, $ip] = $this->db->in($ids, 'li');
            foreach ($this->db->all(
                "SELECT m.*, f.role AS folder_role, f.name AS folder_name, a.color AS account_color, a.name AS account_name,
                        (SELECT COUNT(*) FROM #__messages t WHERE m.thread_key <> '' AND t.thread_key = m.thread_key) AS thread_count
                 FROM #__messages m JOIN #__folders f ON f.id = m.folder_id JOIN #__accounts a ON a.id = m.account_id
                 WHERE m.id IN {$in}",
                $ip
            ) as $r) {
                $rows[(int) $r['id']] = $r;
            }
            $rows = array_values(array_filter(array_map(static fn ($id) => $rows[$id] ?? null, $ids)));
        }
        return ['items' => array_map([self::class, 'toListItem'], $rows), 'total' => $total, 'fulltext' => ($match ?? null) !== null];
    }

    /** Alle IDs einer Ansicht/Suche (für Massenaktionen), höchstens 5000. */
    /** Anzahl Treffer einer Ansicht/Suche (für gespeicherte Suchen). */
    public function countMatching(string $view, string $query): int
    {
        [$where, $params] = $this->viewFilter($view, null);
        [$qw, $qp] = self::searchFilter($query);
        return (int) $this->db->value("SELECT COUNT(*) FROM #__messages m WHERE {$where} AND {$qw}", $params + $qp);
    }

    /** IMAP-Schlagwort setzen/entfernen. */
    public function setKeyword(array $ids, string $keyword, bool $on): int
    {
        $n = 0;
        foreach ($this->grouped($ids) as $g) {
            $imap = $this->imap($g['folder']['account_id']);
            $imap->select($g['folder']['path'], false);
            $uids = array_map(static fn ($m) => (int) $m['uid'], $g['msgs']);
            $imap->uidStore(ImapClient::uidSet($uids), ($on ? '+' : '-') . 'FLAGS.SILENT', [$keyword]);
            foreach ($g['msgs'] as $m) {
                $kw = array_filter(explode(' ', trim((string) ($m['keywords'] ?? ''))));
                $kw = $on ? array_values(array_unique([...$kw, $keyword])) : array_values(array_diff($kw, [$keyword]));
                $val = $kw ? ' ' . implode(' ', $kw) . ' ' : '';
                if (strlen($val) <= 500) {
                    $this->db->update('messages', ['keywords' => $val], 'id = :id', ['id' => (int) $m['id']]);
                    $n++;
                }
            }
        }
        return $n;
    }

    public function ids(string $view, string $query = '', ?int $accountId = null): array
    {
        [$where, $params] = $this->viewFilter($view, $accountId);
        if (trim($query) !== '') {
            [$qw, $qp] = self::searchFilter($query);
            $where .= ' AND ' . $qw;
            $params += $qp;
        } elseif ($view !== 'snoozed') {
            $where .= ' AND (m.snoozed_until IS NULL OR m.snoozed_until <= :snow)';
            $params['snow'] = $this->db->now();
        }
        return array_map('intval', array_column($this->db->all(
            "SELECT m.id FROM #__messages m WHERE {$where} LIMIT 5000",
            $params
        ), 'id'));
    }

    /**
     * Bedingung für eine Ansicht – nur über Spalten der Nachrichtentabelle (Ordner-IDs statt Join),
     * damit auch bei 100 000 Nachrichten der Index auf sort_at genutzt wird.
     */
    private function viewFilter(string $view, ?int $accountId): array
    {
        $folders = $this->viewFolders($accountId);
        $ids = static function (callable $keep) use ($folders): array {
            return array_keys(array_filter($folders, $keep));
        };
        $params = [];
        $n = 0;
        $inList = function (array $list) use (&$params, &$n): string {
            [$in, $p] = $this->db->in($list, 'vf' . $n++ . '_');
            $params += $p;
            return $in;
        };
        $role = static fn (string ...$roles) => static fn (?string $r) => in_array($r, $roles, true);
        $notRole = static fn (string ...$roles) => static fn (?string $r) => !in_array($r, $roles, true);
        switch (true) {
            case $view === 'inbox':
                // dazu: fällige Erinnerungen an eigene Nachrichten („falls keine Antwort kommt“), bis sie gelesen sind
                $where = '(m.folder_id IN ' . $inList($ids($role('inbox'))) . ' OR (m.folder_id IN ' . $inList($ids($role('sent'))) . ' AND m.resurfaced_at IS NOT NULL AND m.seen = 0))';
                break;
            case $view === 'unread':
                $where = 'm.seen = 0 AND m.folder_id IN ' . $inList($ids($notRole('trash', 'junk', 'sent', 'drafts')));
                break;
            case $view === 'flagged':
                $where = 'm.flagged = 1 AND m.folder_id IN ' . $inList($ids($notRole('trash')));
                break;
            case $view === 'newsletters':
                $where = 'm.is_newsletter = 1 AND m.folder_id IN ' . $inList($ids($role('inbox')));
                break;
            case $view === 'waiting':
                // „Wartet auf mich“: Mails von Menschen im Posteingang, auf die noch keine Antwort ging –
                // keine Newsletter, Verteiler, automatischen Mails oder eigenen Adressen; nur die jüngste
                // Nachricht eines Verlaufs (danach kam nichts mehr, auch keine eigene Antwort).
                $own = self::ownAddresses();
                $where = 'm.folder_id IN ' . $inList($ids($role('inbox')))
                    . " AND m.answered = 0 AND m.reply_dismissed = 0 AND m.is_newsletter = 0 AND m.auto_submitted = 0 AND COALESCE(m.list_id, '') = '' AND m.from_email <> ''"
                    . ' AND m.sort_at >= :wsince'
                    . ($own ? ' AND LOWER(m.from_email) NOT IN ' . $inList($own) : '')
                    . " AND LOWER(m.from_email) NOT LIKE 'no-reply%' AND LOWER(m.from_email) NOT LIKE 'noreply%' AND LOWER(m.from_email) NOT LIKE 'donotreply%'"
                    . " AND LOWER(m.from_email) NOT LIKE 'do-not-reply%' AND LOWER(m.from_email) NOT LIKE 'mailer-daemon%' AND LOWER(m.from_email) NOT LIKE 'postmaster@%'"
                    . " AND NOT EXISTS (SELECT 1 FROM #__messages t WHERE m.thread_key <> '' AND t.thread_key = m.thread_key"
                    . ' AND t.id <> m.id AND t.sort_at > m.sort_at AND t.folder_id IN ' . $inList($ids($notRole('trash', 'junk'))) . ')';
                $params['wsince'] = gmdate('Y-m-d H:i:s', time() - self::WAITING_DAYS * 86400);
                break;
            case $view === 'awaiting':
                // „Wartet auf andere“: eigene Mails ohne Antwort – neue Unterhaltungen, Antworten mit einer Frage
                // (vor dem zitierten Teil) und Mails mit „Erinnern, falls keine Antwort kommt“.
                // Danach kam im Verlauf nichts mehr – weder eine Antwort noch eine eigene Nachfrage.
                $where = 'm.folder_id IN ' . $inList($ids($role('sent')))
                    . " AND m.reply_dismissed = 0 AND m.auto_submitted = 0 AND m.has_calendar = 0 AND m.thread_key <> '' AND COALESCE(m.to_list, '') NOT IN ('', '[]')"
                    . ' AND m.sort_at >= :asince AND m.sort_at <= :auntil'
                    . " AND (COALESCE(m.in_reply_to, '') = '' OR m.snooze_no_reply = 1 OR m.asks = 1)"
                    . ' AND NOT EXISTS (SELECT 1 FROM #__messages t WHERE t.thread_key = m.thread_key'
                    . ' AND t.id <> m.id AND t.sort_at > m.sort_at AND t.folder_id IN ' . $inList($ids($notRole('trash', 'junk'))) . ')';
                if ((int) \App\Core\Settings::get('mailings_used', 0)) {
                    // Serienmails warten nicht auf Antwort
                    $where .= ' AND NOT EXISTS (SELECT 1 FROM #__mailing_recipients mr WHERE mr.message_id = m.message_id)';
                }
                $params['asince'] = gmdate('Y-m-d H:i:s', time() - self::WAITING_DAYS * 86400);
                $params['auntil'] = gmdate('Y-m-d H:i:s', time() - self::AWAITING_HOURS * 3600);
                break;
            case $view === 'sent':
                $where = 'm.folder_id IN ' . $inList($ids($role('sent')));
                break;
            case $view === 'snoozed':
                $where = 'm.snoozed_until > :snz AND m.folder_id IN ' . $inList(array_keys($folders));
                $params['snz'] = $this->db->now();
                break;
            case $view === 'all':
                $where = 'm.folder_id IN ' . $inList($ids($notRole('trash', 'junk')));
                break;
            case str_starts_with($view, 'folder:'):
                $fid = (int) substr($view, 7);
                $where = 'm.folder_id IN ' . $inList(array_key_exists($fid, $folders) ? [$fid] : []);
                break;
            default:
                throw new \InvalidArgumentException('Unbekannte Ansicht.');
        }
        return [$where, $params];
    }

    /** Anzahl Nachrichten einer Ansicht ohne Suche (zurückgestellte zählen nicht mit). */
    public function countView(string $view): int
    {
        [$where, $params] = $this->viewFilter($view, null);
        $params['snow'] = $this->db->now();
        return (int) $this->db->value("SELECT COUNT(*) FROM #__messages m WHERE {$where} AND (m.snoozed_until IS NULL OR m.snoozed_until <= :snow)", $params);
    }

    /** Eigene Adressen aller Konten samt Aliasen, klein geschrieben. @return list<string> */
    public static function ownAddresses(): array
    {
        $out = [];
        foreach (Accounts::all() as $a) {
            $out[] = strtolower(trim((string) $a['email']));
            foreach (Accounts::aliases($a) as $al) {
                $out[] = strtolower(trim((string) $al['email']));
            }
        }
        return array_values(array_unique(array_filter($out)));
    }

    /** @return array<int, ?string> Ordner-ID → Rolle, nur aktive Konten */
    private function viewFolders(?int $accountId): array
    {
        $sql = 'SELECT f.id, f.role FROM #__folders f JOIN #__accounts a ON a.id = f.account_id WHERE a.enabled = 1';
        $p = [];
        if ($accountId !== null) {
            $sql .= ' AND f.account_id = :acc';
            $p['acc'] = $accountId;
        }
        $out = [];
        foreach ($this->db->all($sql, $p) as $r) {
            $out[(int) $r['id']] = $r['role'] !== null && $r['role'] !== '' ? (string) $r['role'] : null;
        }
        return $out;
    }

    /**
     * Suche: Wörter (UND-verknüpft, auch im Nachrichtentext, sobald indexiert), Präfixe from:, to:, subject:,
     * is:unread, is:flagged, has:attachment, tag:, older_than:/newer_than: (30d, 6w, 3m, 1y), before:/after:
     * (JJJJ-MM-TT oder TT.MM.JJJJ), larger:/smaller: (500k, 5m).
     */
    public static function searchFilter(string $q): array
    {
        return array_slice(self::searchParts($q), 0, 2);
    }

    /** Ausdruck für die Sortierung nach Relevanz (oder null ohne freie Suchwörter / ohne Index). */
    public static function relevanceQuery(string $q): ?string
    {
        return self::searchParts($q)[2];
    }

    /** @return array{0: string, 1: array, 2: ?string} */
    private static function searchParts(string $q): array
    {
        $hashed = SearchIndex::hashed();
        $parts = [];
        $params = [];
        $free = [];
        $freeLike = [];
        preg_match_all('/([\p{L}\p{N}_]+:)?("[^"]*"|\S+)/u', $q, $m, PREG_SET_ORDER);
        $i = 0;
        foreach ($m as $t) {
            $prefix = mb_strtolower(rtrim($t[1] ?? '', ':'));
            $term = trim($t[2], '"');
            if ($term === '') {
                continue;
            }
            $k = 'q' . $i++;
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
            switch ($prefix) {
                case 'from':
                case 'von':
                    if ($hashed) {
                        // Name verschlüsselt: über den Blind-Index; die Adresse selbst steht im Klartext
                        [$bc, $bp] = SearchIndex::blindCondition(BlindIndex::queryGroups($term, ['f'], false), $k . 'x');
                        $parts[] = "(m.from_email LIKE :{$k}b OR {$bc})";
                        $params += $bp;
                    } else {
                        $parts[] = "(m.from_name LIKE :{$k} OR m.from_email LIKE :{$k}b)";
                        $params[$k] = $like;
                    }
                    $params[$k . 'b'] = $like;
                    break;
                case 'to':
                case 'an':
                    if ($hashed) {
                        [$bc, $bp] = SearchIndex::blindCondition(BlindIndex::queryGroups($term, ['t'], false), $k . 'x');
                        $parts[] = $bc;
                        $params += $bp;
                        break;
                    }
                    $parts[] = "(m.to_list LIKE :{$k} OR m.cc_list LIKE :{$k}b)";
                    $params[$k] = $like;
                    $params[$k . 'b'] = $like;
                    break;
                case 'sender':
                case 'absender':
                    // genau diese Adresse (für „Aufräumen“)
                    $parts[] = 'm.from_email = :' . $k;
                    $params[$k] = mb_strtolower($term);
                    break;
                case 'subject':
                case 'betreff':
                    if ($hashed) {
                        [$bc, $bp] = SearchIndex::blindCondition(BlindIndex::queryGroups($term, ['s'], false), $k . 'x');
                        $parts[] = $bc;
                        $params += $bp;
                        break;
                    }
                    $parts[] = "m.subject LIKE :{$k}";
                    $params[$k] = $like;
                    break;
                case 'is':
                case 'ist':
                    $parts[] = match (strtolower($term)) {
                        'unread', 'ungelesen' => 'm.seen = 0',
                        'read', 'gelesen' => 'm.seen = 1',
                        'flagged', 'markiert' => 'm.flagged = 1',
                        'unflagged', 'unmarkiert' => 'm.flagged = 0',
                        'newsletter' => 'm.is_newsletter = 1',
                        default => '1 = 1',
                    };
                    break;
                case 'has':
                case 'hat':
                    $parts[] = in_array(strtolower($term), ['termin', 'einladung', 'calendar', 'invite'], true) ? 'm.has_calendar = 1' : 'm.has_attachments = 1';
                    break;
                case 'older_than':
                case 'aelter_als':
                case 'älter_als':
                case 'newer_than':
                case 'neuer_als':
                    $secs = self::durationSeconds($term);
                    if ($secs === null) {
                        throw new \InvalidArgumentException("Unbekannte Zeitangabe „{$term}“ – z. B. 30d, 6w, 3m oder 1y.");
                    }
                    $op = in_array($prefix, ['newer_than', 'neuer_als'], true) ? '>=' : '<';
                    $parts[] = "m.received_at {$op} :{$k}";
                    $params[$k] = gmdate('Y-m-d H:i:s', time() - $secs);
                    break;
                case 'before':
                case 'vor':
                case 'after':
                case 'nach':
                    $date = self::parseDay($term);
                    if ($date === null) {
                        throw new \InvalidArgumentException("Unbekanntes Datum „{$term}“ – z. B. 2026-01-31 oder 31.01.2026.");
                    }
                    $op = in_array($prefix, ['before', 'vor'], true) ? '<' : '>=';
                    $parts[] = "m.received_at {$op} :{$k}";
                    $params[$k] = $date . ' 00:00:00';
                    break;
                case 'larger':
                case 'groesser':
                case 'größer':
                case 'smaller':
                case 'kleiner':
                    $bytes = self::sizeBytes($term);
                    if ($bytes === null) {
                        throw new \InvalidArgumentException("Unbekannte Größe „{$term}“ – z. B. 500k oder 5m.");
                    }
                    $op = in_array($prefix, ['larger', 'groesser', 'größer'], true) ? '>=' : '<';
                    $parts[] = "m.size {$op} :{$k}";
                    $params[$k] = $bytes;
                    break;
                case 'tag':
                case 'schlagwort':
                    $parts[] = "m.keywords LIKE :{$k}";
                    $params[$k] = '% ' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], Tags::keywordFor($term) ?: strtolower($term)) . ' %';
                    break;
                default:
                    // Wort mit unbekanntem Präfix (z. B. „Termin:“) als ganzes Wort suchen
                    $word = $prefix !== '' ? rtrim($t[1], ':') . ':' . $term : $term;
                    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $word) . '%';
                    $freeLike[] = "(m.subject LIKE :{$k} OR m.from_name LIKE :{$k}b OR m.from_email LIKE :{$k}c OR m.snippet LIKE :{$k}d OR m.to_list LIKE :{$k}e)";
                    foreach (['', 'b', 'c', 'd', 'e'] as $s) {
                        $params[$k . $s] = $like;
                    }
                    $free[] = $word;
            }
        }
        $match = null;
        if ($free && $hashed) {
            // Verschlüsselt: nur über den Blind-Index (Kopfzeilen werden beim Abgleich sofort eingetragen)
            foreach (self::likeKeys($freeLike) as $pk) {
                unset($params[substr($pk, 1)]);
            }
            $groups = [];
            foreach ($free as $w) {
                array_push($groups, ...BlindIndex::queryGroups($w, BlindIndex::HEAD_FIELDS, true));
            }
            [$bc, $bp] = SearchIndex::blindCondition($groups, 'ftq');
            $parts[] = $bc;
            $params += $bp;
            $match = SearchIndex::available() ? BlindIndex::booleanQuery($groups) : null;
        } elseif ($free) {
            $likeAll = '(' . implode(' AND ', $freeLike) . ')';
            $match = SearchIndex::available() && SearchIndex::enabled() ? SearchIndex::booleanQuery($free) : null;
            if ($match !== null) {
                // Indexierte Nachrichten über den Volltext, noch nicht indexierte über Kopfzeilen und Vorschau
                $parts[] = "(m.id IN (SELECT mt.message_id FROM #__message_text mt WHERE MATCH(mt.content) AGAINST(:ftq IN BOOLEAN MODE))
                    OR (NOT EXISTS (SELECT 1 FROM #__message_text mx WHERE mx.message_id = m.id) AND {$likeAll}))";
                $params['ftq'] = $match;
            } else {
                $parts[] = $likeAll;
            }
        }
        return [$parts ? implode(' AND ', $parts) : '1 = 1', $params, $match];
    }

    /** @return list<string> Platzhalter (:name) in LIKE-Ausdrücken */
    private static function likeKeys(array $likes): array
    {
        preg_match_all('/:[a-z0-9_]+/i', implode(' ', $likes), $m);
        return $m[0];
    }

    /** „30d“, „6w“, „3m“, „1y“ (auch t/j) in Sekunden. */
    public static function durationSeconds(string $t): ?int
    {
        if (!preg_match('/^(\d{1,4})\s*([dtwmyj])$/i', trim($t), $m)) {
            return null;
        }
        $n = (int) $m[1];
        return match (strtolower($m[2])) {
            'd', 't' => $n * 86400,
            'w' => $n * 7 * 86400,
            'm' => $n * 30 * 86400,
            default => $n * 365 * 86400,
        };
    }

    public static function parseDay(string $t): ?string
    {
        $t = trim($t);
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $t, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
        }
        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $t, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }
        return null;
    }

    public static function sizeBytes(string $t): ?int
    {
        if (!preg_match('/^(\d+(?:[.,]\d+)?)\s*(b|k|kb|m|mb)?$/i', trim($t), $m)) {
            return null;
        }
        $n = (float) str_replace(',', '.', $m[1]);
        $unit = strtolower($m[2] ?? 'b');
        return (int) round($n * match ($unit[0]) { 'k' => 1024, 'm' => 1048576, default => 1 });
    }

    public static function toListItem(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'account_id' => (int) $r['account_id'],
            'folder_id' => (int) $r['folder_id'],
            'folder_role' => $r['folder_role'] ?? null,
            'account_color' => $r['account_color'] ?? null,
            'account_name' => $r['account_name'] ?? null,
            'subject' => $r['subject'],
            'from_name' => $r['from_name'],
            'from_email' => $r['from_email'],
            'to' => json_decode((string) $r['to_list'], true) ?: [],
            'snippet' => $r['snippet'],
            'date' => self::iso($r['sent_at'] ?? $r['received_at']),
            'received_at' => self::iso($r['received_at']),
            'seen' => (bool) $r['seen'],
            'flagged' => (bool) $r['flagged'],
            'answered' => (bool) $r['answered'],
            'reply_dismissed' => !empty($r['reply_dismissed']),
            'has_attachments' => (bool) $r['has_attachments'],
            'is_newsletter' => (bool) $r['is_newsletter'],
            'size' => (int) $r['size'],
            'snoozed_until' => !empty($r['snoozed_until']) && $r['snoozed_until'] > gmdate('Y-m-d H:i:s') ? self::iso($r['snoozed_until']) : null,
            'resurfaced' => !empty($r['resurfaced_at']),
            'thread_count' => isset($r['thread_count']) ? (int) $r['thread_count'] : 0,
            'keywords' => array_values(array_filter(explode(' ', trim((string) ($r['keywords'] ?? ''))))),
            'has_calendar' => (bool) ($r['has_calendar'] ?? false),
            'crypto' => (int) ($r['crypto'] ?? 0),
        ];
    }

    private static function safely(callable $fn, mixed $fallback): mixed
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            Log::warning($e->getMessage());
            return $fallback;
        }
    }

    public static function iso(?string $dt): ?string
    {
        return $dt ? str_replace(' ', 'T', $dt) . 'Z' : null;
    }

    public function find(int $id): ?array
    {
        return $this->db->one(
            'SELECT m.*, f.role AS folder_role, f.path AS folder_path, f.name AS folder_name, a.color AS account_color, a.name AS account_name
             FROM #__messages m JOIN #__folders f ON f.id = m.folder_id JOIN #__accounts a ON a.id = m.account_id WHERE m.id = :id',
            ['id' => $id]
        );
    }

    public function findOrFail(int $id): array
    {
        $m = $this->find($id);
        if ($m === null) {
            throw new \InvalidArgumentException('Nachricht nicht gefunden (evtl. inzwischen verschoben oder gelöscht).');
        }
        return $m;
    }

    /** Rohnachricht (aus dem Cache oder vom Server). */
    public function raw(array $msg): string
    {
        $cached = MessageCache::get((int) $msg['id']);
        if ($cached !== null) {
            return $cached;
        }
        if ((int) $msg['size'] > 50 * 1024 * 1024) {
            throw new \RuntimeException('Die Nachricht ist zu groß für die Anzeige (über 50 MB).');
        }
        $imap = $this->imap((int) $msg['account_id']);
        $imap->select($msg['folder_path'], true);
        $rows = $imap->uidFetch((string) (int) $msg['uid'], '(UID BODY.PEEK[])');
        $raw = $rows[(int) $msg['uid']]['BODY'] ?? null;
        if (!is_string($raw)) {
            throw new \RuntimeException('Die Nachricht ist auf dem Server nicht mehr vorhanden.');
        }
        MessageCache::put((int) $msg['id'], $raw);
        return $raw;
    }

    public function parsed(array $msg): ParsedMessage
    {
        return ParsedMessage::fromRaw($this->readable($msg));
    }

    /** Rohnachricht, an dieses Konto verschlüsselte S/MIME-Mails entschlüsselt. */
    public function readable(array $msg, ?bool &$decrypted = null): string
    {
        $raw = $this->raw($msg);
        $plain = self::safely(static fn () => Smime::decrypt($raw, (int) $msg['account_id']), null);
        $decrypted = $plain !== null;
        return $plain ?? $raw;
    }

    /** Vollständige Nachricht für die Anzeige (Text wird im Browser escaped, HTML separat im iframe). */
    public function detail(int $id, bool $markRead): array
    {
        $msg = $this->findOrFail($id);
        $raw = $this->readable($msg, $decrypted);
        $p = ParsedMessage::fromRaw($raw);
        $crypto = self::safely(static fn () => Crypto::analyze($raw, $p), null);
        if ($decrypted) {
            $crypto = Crypto::decrypted($crypto, $p);
        }
        // Entschlüsselter Inhalt bleibt aus Suchindex und Vorschautext heraus – er soll nirgends im Klartext liegen
        try {
            if (!$decrypted) {
                SearchIndex::store($msg, $p);
            }
        } catch (\Throwable $e) {
            Log::warning('Suchindex: ' . $e->getMessage());
        }

        $snippet = $decrypted ? '' : $p->snippet(200);
        $upd = [];
        if ($msg['snippet'] === '' && $snippet !== '') {
            $upd['snippet'] = $snippet;
            $upd['asks'] = Sync::asksQuestion($snippet) ? 1 : 0;
        }
        // Signaturdateien (smime.p7s, signature.asc) sind keine Anhänge für den Nutzer
        $visible = array_values(array_filter($p->attachments, static fn ($a) => !$a['inline'] && !in_array($a['mime'], Crypto::SIGNATURE_TYPES, true)));
        if ((int) ($msg['crypto'] ?? 0) !== Crypto::level($crypto)) {
            $upd['crypto'] = Crypto::level($crypto);
        }
        if ((bool) $msg['has_attachments'] !== (count($visible) > 0)) {
            $upd['has_attachments'] = count($visible) > 0 ? 1 : 0;
        }
        if ($upd) {
            $this->db->update('messages', $upd, 'id = :id', ['id' => $id]);
        }
        if ($markRead && !(bool) $msg['seen']) {
            try {
                $this->setFlag([$id], 'seen', true);
                $msg['seen'] = 1;
            } catch (\Throwable) {
                // Anzeige darf am Markieren nicht scheitern
            }
        }

        $allowImages = Settings::get('images_default') === 'allow' || $this->senderAllowsImages($msg['from_email']);
        $calendar = null;
        try {
            $calendar = Calendar::processMessage($msg, $p);
            if ($calendar !== null && (!(int) ($msg['has_calendar'] ?? 0) || !(int) ($msg['calendar_done'] ?? 0))) {
                $this->db->update('messages', ['has_calendar' => 1, 'calendar_done' => 1], 'id = :id', ['id' => $id]);
            }
        } catch (\Throwable $e) {
            Log::warning('Kalender: ' . $e->getMessage());
        }
        return [
            'id' => $id,
            'account_id' => (int) $msg['account_id'],
            'folder_id' => (int) $msg['folder_id'],
            'folder_role' => $msg['folder_role'],
            'folder_name' => $msg['folder_name'],
            'account_name' => $msg['account_name'],
            'account_color' => $msg['account_color'],
            'subject' => $p->subject !== '' ? $p->subject : $msg['subject'],
            'from' => $p->from,
            'to' => $p->to,
            'cc' => $p->cc,
            'reply_to' => $p->replyTo,
            'date' => self::iso($p->date ?? $msg['received_at']),
            'message_id' => $p->messageId,
            'seen' => (bool) $msg['seen'],
            'flagged' => (bool) $msg['flagged'],
            'answered' => (bool) $msg['answered'],
            'reply_dismissed' => !empty($msg['reply_dismissed']),
            'text' => $p->text,
            'has_html' => $p->html !== null && trim($p->html) !== '',
            'has_remote_content' => $p->hasRemoteContent(),
            'images_allowed' => $allowImages,
            'attachments' => $visible,
            'unsubscribe' => Unsubscriber::describe($p->listUnsubscribe, $p->listUnsubscribePost),
            'list_id' => $p->listId,
            'size' => (int) $msg['size'],
            'snoozed_until' => !empty($msg['snoozed_until']) && $msg['snoozed_until'] > gmdate('Y-m-d H:i:s') ? self::iso($msg['snoozed_until']) : null,
            'snooze_no_reply' => (bool) ($msg['snooze_no_reply'] ?? false),
            'thread' => count($thread = Threads::messages($msg)) > 1 ? $thread : [],
            'calendar' => $calendar,
            'keywords' => array_values(array_filter(explode(' ', trim((string) ($msg['keywords'] ?? ''))))),
            'warnings' => self::safely(static fn () => Phishing::analyze($p, $msg), []),
            'crypto' => $crypto,
        ];
    }

    public function senderAllowsImages(string $email): bool
    {
        if ($email === '') {
            return false;
        }
        return (bool) $this->db->value('SELECT allow_images FROM #__sender_prefs WHERE email = :e', ['e' => strtolower($email)]);
    }

    public function allowImagesFor(string $email): void
    {
        $email = strtolower(trim($email));
        if ($this->db->driver() === 'mysql') {
            $this->db->query('INSERT INTO #__sender_prefs (email, allow_images, created_at) VALUES (:e, 1, :d) ON DUPLICATE KEY UPDATE allow_images = 1', ['e' => $email, 'd' => $this->db->now()]);
        } else {
            $this->db->query('INSERT OR REPLACE INTO #__sender_prefs (email, allow_images, created_at) VALUES (:e, 1, :d)', ['e' => $email, 'd' => $this->db->now()]);
        }
    }

    /**
     * „Keine Antwort nötig“: nimmt Mails aus „Wartet auf mich“, ohne sie zu verschieben. Nur lokal gespeichert.
     * Kommt im selben Verlauf eine neue Nachricht, steht diese wieder in der Ansicht.
     */
    public function setReplyDismissed(array $ids, bool $on): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return 0;
        }
        [$in, $params] = $this->db->in($ids, 'id');
        return $this->db->query("UPDATE #__messages SET reply_dismissed = :v WHERE id IN {$in}", ['v' => $on ? 1 : 0] + $params)->rowCount();
    }

    /** Nachrichten nach Konto+Ordner gruppieren. */
    private function grouped(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }
        [$in, $params] = $this->db->in($ids, 'id');
        $rows = $this->db->all("SELECT m.id, m.uid, m.account_id, m.folder_id, m.keywords, f.path, f.role FROM #__messages m JOIN #__folders f ON f.id = m.folder_id WHERE m.id IN {$in}", $params);
        $g = [];
        foreach ($rows as $r) {
            $g[(int) $r['folder_id']]['folder'] = ['id' => (int) $r['folder_id'], 'path' => $r['path'], 'role' => $r['role'], 'account_id' => (int) $r['account_id']];
            $g[(int) $r['folder_id']]['msgs'][] = $r;
        }
        return $g;
    }

    public function setFlag(array $ids, string $flag, bool $on): int
    {
        $imapFlag = match ($flag) {
            'seen' => '\\Seen',
            'flagged' => '\\Flagged',
            'answered' => '\\Answered',
            default => throw new \InvalidArgumentException('Unbekannte Markierung.'),
        };
        $n = 0;
        foreach ($this->grouped($ids) as $g) {
            $imap = $this->imap($g['folder']['account_id']);
            $imap->select($g['folder']['path'], false);
            $uids = array_map(static fn ($m) => (int) $m['uid'], $g['msgs']);
            $imap->uidStore(ImapClient::uidSet($uids), ($on ? '+' : '-') . 'FLAGS.SILENT', [$imapFlag]);
            [$in, $params] = $this->db->in(array_column($g['msgs'], 'id'), 'id');
            $n += $this->db->query("UPDATE #__messages SET {$flag} = :v WHERE id IN {$in}", ['v' => $on ? 1 : 0] + $params)->rowCount();
            if ($flag === 'seen') {
                $this->adjustUnread($g['folder']['id']);
            }
        }
        return $n;
    }

    private function adjustUnread(int $folderId): void
    {
        // Ungelesen-Zähler aus dem lokalen Stand, wenn vollständig synchronisiert; sonst grob nachführen
        $f = Folders::find($folderId);
        if ($f === null) {
            return;
        }
        $local = (int) $this->db->value('SELECT COUNT(*) FROM #__messages WHERE folder_id = :f AND seen = 0', ['f' => $folderId]);
        $localTotal = (int) $this->db->value('SELECT COUNT(*) FROM #__messages WHERE folder_id = :f', ['f' => $folderId]);
        if ($localTotal >= (int) $f['total']) {
            $this->db->update('folders', ['unread' => $local], 'id = :id', ['id' => $folderId]);
        }
    }

    /** @var list<array{from: int, to: int, mids: list<string>}> was move() zuletzt verschoben hat – für „Rückgängig“ */
    public array $moved = [];

    /** Verschieben in einen Ordner desselben Kontos. */
    public function move(array $ids, int $targetFolderId): int
    {
        $target = Folders::find($targetFolderId);
        if ($target === null) {
            throw new \InvalidArgumentException('Zielordner nicht gefunden.');
        }
        $n = 0;
        foreach ($this->grouped($ids) as $g) {
            if ($g['folder']['account_id'] !== (int) $target['account_id']) {
                throw new \InvalidArgumentException('Nachrichten können nur innerhalb desselben Kontos verschoben werden.');
            }
            if ($g['folder']['id'] === (int) $target['id']) {
                continue;
            }
            $imap = $this->imap($g['folder']['account_id']);
            $imap->select($g['folder']['path'], false);
            [$in, $params] = $this->db->in(array_column($g['msgs'], 'id'), 'id');
            $mids = array_values(array_filter(array_map('strval', array_column($this->db->all("SELECT message_id FROM #__messages WHERE id IN {$in}", $params), 'message_id'))));
            $imap->uidMove(ImapClient::uidSet(array_map(static fn ($m) => (int) $m['uid'], $g['msgs'])), $target['path']);
            if ($mids) {
                $this->moved[] = ['from' => $g['folder']['id'], 'to' => (int) $target['id'], 'mids' => $mids];
            }
            $n += $this->removeLocal(array_column($g['msgs'], 'id'));
            $this->adjustCounts($g['folder']['id']);
        }
        return $n;
    }

    /** In den Ordner mit der Rolle verschieben (archive, junk, trash, inbox). */
    public function moveToRole(array $ids, string $role): int
    {
        $n = 0;
        foreach ($this->grouped($ids) as $g) {
            $accountId = $g['folder']['account_id'];
            $target = Folders::byRole($accountId, $role);
            if ($target === null && $role === 'archive') {
                $target = $this->createFolder($accountId, 'Archive', 'archive');
            }
            if ($target === null && $role === 'junk') {
                // Manche Postfächer haben keinen Spam-Ordner – fürs Blockieren und „Als Spam“ einen anlegen
                $target = $this->createFolder($accountId, 'Junk', 'junk');
            }
            if ($target === null) {
                $labels = ['junk' => 'Spam', 'trash' => 'Papierkorb', 'inbox' => 'Posteingang'];
                throw new \RuntimeException('Für dieses Konto ist kein Ordner „' . ($labels[$role] ?? $role) . '“ bekannt.');
            }
            $n += $this->move(array_column($g['msgs'], 'id'), (int) $target['id']);
        }
        return $n;
    }

    /**
     * Macht ein Verschieben rückgängig: sucht die Mails im Zielordner über ihre Message-ID
     * und legt sie in den Ursprungsordner zurück. Danach werden beide Ordner abgeglichen.
     * @param list<array{from: int, to: int, mids: list<string>}> $moves
     */
    public function undoMoves(array $moves): int
    {
        $n = 0;
        $pushMark = (int) Settings::get('push_last_message_id', 0);
        $maxBefore = (int) $this->db->value('SELECT COALESCE(MAX(id), 0) FROM #__messages');
        foreach ($moves as $mv) {
            $from = Folders::find((int) ($mv['from'] ?? 0));
            $to = Folders::find((int) ($mv['to'] ?? 0));
            $mids = array_values(array_filter(array_map('strval', (array) ($mv['mids'] ?? []))));
            if ($from === null || $to === null || !$mids || (int) $from['account_id'] !== (int) $to['account_id']) {
                continue;
            }
            $imap = $this->imap((int) $to['account_id']);
            $imap->select($to['path'], false);
            $uids = [];
            foreach (array_chunk($mids, 20) as $chunk) {
                $uids = array_merge($uids, $imap->uidSearch($this->orChain($imap, $chunk)));
            }
            $uids = array_values(array_unique($uids));
            if (!$uids) {
                continue;
            }
            $imap->uidMove(ImapClient::uidSet($uids), $from['path']);
            $n += count($uids);
            $sync = new Sync($this->db);
            foreach ([$from, $to] as $f) {
                try {
                    $sync->syncFolder($imap, Folders::find((int) $f['id']) ?? $f, microtime(true) + 20, true);
                } catch (\Throwable $e) {
                    Log::warning('Rückgängig, Abgleich: ' . $e->getMessage());
                }
            }
        }
        // Zurückgeholte Mails sind nicht neu – keine Push-Meldung dafür
        if ($pushMark >= $maxBefore) {
            Settings::set('push_last_message_id', (int) $this->db->value('SELECT COALESCE(MAX(id), 0) FROM #__messages'));
        }
        return $n;
    }

    /** IMAP-Suche nach mehreren Message-IDs: OR ist zweistellig, also verschachteln. */
    private function orChain(ImapClient $imap, array $mids): string
    {
        $terms = array_map(static fn ($m) => 'HEADER Message-ID ' . $imap->quote((string) $m), $mids);
        $crit = array_pop($terms);
        while ($terms) {
            $crit = 'OR ' . array_pop($terms) . ' ' . $crit;
        }
        return (string) $crit;
    }

    /** Löschen: in den Papierkorb, bzw. endgültig, wenn schon im Papierkorb. */
    public function delete(array $ids, bool $permanent = false): int
    {
        $n = 0;
        foreach ($this->grouped($ids) as $g) {
            $accountId = $g['folder']['account_id'];
            $trash = Folders::byRole($accountId, 'trash');
            $msgIds = array_column($g['msgs'], 'id');
            if (!$permanent && $trash !== null && (int) $trash['id'] !== $g['folder']['id']) {
                $n += $this->move($msgIds, (int) $trash['id']);
                continue;
            }
            $imap = $this->imap($accountId);
            $imap->select($g['folder']['path'], false);
            $set = ImapClient::uidSet(array_map(static fn ($m) => (int) $m['uid'], $g['msgs']));
            $imap->uidStore($set, '+FLAGS.SILENT', ['\\Deleted']);
            $imap->expunge($set);
            $n += $this->removeLocal($msgIds);
            $this->adjustCounts($g['folder']['id']);
        }
        return $n;
    }

    public function createFolder(int $accountId, string $name, ?string $role = null, ?int $parentId = null): array
    {
        $name = trim($name);
        if ($name === '' || preg_match('/[\x00-\x1f*%]/', $name)) {
            throw new \InvalidArgumentException('Ungültiger Ordnername.');
        }
        $imap = $this->imap($accountId);
        $path = ImapClient::encodeName($name);
        if ($parentId !== null) {
            $parent = Folders::find($parentId);
            if ($parent !== null && (int) $parent['account_id'] === $accountId) {
                $path = $parent['path'] . ($parent['delimiter'] ?: '/') . $path;
            }
        }
        $imap->create($path);
        $id = $this->db->insert('folders', [
            'account_id' => $accountId,
            'path' => $path,
            'name' => ImapClient::decodeName($path),
            'delimiter' => '/',
            'role' => $role,
            'selectable' => 1,
            'sync_enabled' => 1,
        ]);
        // Trennzeichen vom Server übernehmen
        $this->db->update('accounts', ['last_folder_list_at' => null], 'id = :id', ['id' => $accountId]);
        return Folders::find($id) ?? [];
    }

    public function deleteFolder(int $folderId): void
    {
        $f = Folders::find($folderId);
        if ($f === null) {
            throw new \InvalidArgumentException('Ordner nicht gefunden.');
        }
        if ($f['role'] !== null) {
            throw new \InvalidArgumentException('Systemordner können nicht gelöscht werden.');
        }
        $this->imap((int) $f['account_id'])->deleteFolder($f['path']);
        foreach ($this->db->all('SELECT id FROM #__messages WHERE folder_id = :f', ['f' => $folderId]) as $r) {
            MessageCache::forget((int) $r['id']);
        }
        $this->db->delete('messages', 'folder_id = :f', ['f' => $folderId]);
        $this->db->delete('folders', 'id = :f', ['f' => $folderId]);
    }

    private function removeLocal(array $ids): int
    {
        if (!$ids) {
            return 0;
        }
        foreach ($ids as $id) {
            MessageCache::forget((int) $id);
        }
        [$in, $params] = $this->db->in($ids, 'id');
        return $this->db->query("DELETE FROM #__messages WHERE id IN {$in}", $params)->rowCount();
    }

    private function adjustCounts(int $folderId): void
    {
        $this->db->query(
            'UPDATE #__folders SET total = (SELECT COUNT(*) FROM #__messages WHERE folder_id = :a), unread = (SELECT COUNT(*) FROM #__messages WHERE folder_id = :b AND seen = 0) WHERE id = :c AND backfill_done = 1',
            ['a' => $folderId, 'b' => $folderId, 'c' => $folderId]
        );
    }
}
