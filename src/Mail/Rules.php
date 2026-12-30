<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Database;
use App\Core\Log;
use App\Core\Audit;

/**
 * Filterregeln: werden auf neu eingegangene Nachrichten im Posteingang angewendet
 * (und auf Wunsch einmalig auf den vorhandenen Posteingang).
 */
final class Rules
{
    public const FIELDS = ['from' => 'Absender', 'to' => 'Empfänger (An/Cc)', 'subject' => 'Betreff', 'list' => 'Verteiler (List-Id)',
        'has_attachment' => 'Anhang', 'size' => 'Größe'];
    public const OPS = ['contains' => 'enthält', 'not_contains' => 'enthält nicht', 'equals' => 'ist genau', 'ends_with' => 'endet auf',
        'yes' => 'vorhanden', 'no' => 'nicht vorhanden', 'larger' => 'größer als', 'smaller' => 'kleiner als'];
    /** Welche Vergleiche zu welchem Feld passen. */
    public const FIELD_OPS = [
        'has_attachment' => ['yes', 'no'],
        'size' => ['larger', 'smaller'],
        '*' => ['contains', 'not_contains', 'equals', 'ends_with'],
    ];
    public const MAX_RULES = 200;
    /** Weiterleitungen je Stunde (Schutz vor Schleifen und Massenversand). */
    public const MAX_FORWARDS_PER_HOUR = 60;

    // ---------------------------------------------------------------- Verwaltung

    public static function all(): array
    {
        return array_map([self::class, 'toPublic'], Database::get()->all('SELECT * FROM #__rules ORDER BY position, id'));
    }

    public static function find(int $id): ?array
    {
        return Database::get()->one('SELECT * FROM #__rules WHERE id = :id', ['id' => $id]);
    }

    public static function toPublic(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'name' => $r['name'],
            'account_id' => $r['account_id'] !== null ? (int) $r['account_id'] : null,
            'match_all' => (bool) $r['match_all'],
            'conditions' => json_decode((string) $r['conditions'], true) ?: [],
            'actions' => json_decode((string) $r['actions'], true) ?: [],
            'enabled' => (bool) $r['enabled'],
            'forward_approved' => self::forwardApproved($r),
            'hits' => (int) $r['hits'],
            'last_hit_at' => $r['last_hit_at'] ? gmdate('c', strtotime($r['last_hit_at'] . ' UTC')) : null,
        ];
    }

    /** Prüft und normalisiert eine Regel aus der Oberfläche. */
    public static function validate(array $in): array
    {
        $name = trim(mb_substr((string) ($in['name'] ?? ''), 0, 100));
        $accountId = isset($in['account_id']) && $in['account_id'] !== '' && $in['account_id'] !== null ? (int) $in['account_id'] : null;
        if ($accountId !== null && Accounts::find($accountId) === null) {
            throw new \InvalidArgumentException('Konto nicht gefunden.');
        }

        $conditions = [];
        foreach (is_array($in['conditions'] ?? null) ? $in['conditions'] : [] as $c) {
            $field = (string) ($c['field'] ?? '');
            $op = (string) ($c['op'] ?? '');
            $value = trim(mb_substr((string) ($c['value'] ?? ''), 0, 200));
            if (!isset(self::FIELDS[$field]) || !in_array($op, self::FIELD_OPS[$field] ?? self::FIELD_OPS['*'], true)) {
                throw new \InvalidArgumentException('Ungültige Bedingung.');
            }
            if ($field === 'has_attachment') {
                $value = '';
            } elseif ($field === 'size') {
                if ($value === '') {
                    continue;
                }
                if (MailService::sizeBytes($value) === null) {
                    throw new \InvalidArgumentException("Unbekannte Größe „{$value}“ – z. B. 500k oder 5m.");
                }
                $value = strtolower(str_replace(' ', '', $value));
            } elseif ($value === '') {
                continue;
            }
            $conditions[] = ['field' => $field, 'op' => $op, 'value' => $value];
        }
        if (!$conditions) {
            throw new \InvalidArgumentException('Bitte mindestens eine Bedingung mit einem Suchbegriff angeben.');
        }
        if (count($conditions) > 10) {
            throw new \InvalidArgumentException('Höchstens 10 Bedingungen je Regel.');
        }

        $a = is_array($in['actions'] ?? null) ? $in['actions'] : [];
        $move = (string) ($a['move'] ?? '');
        if ($move !== '') {
            if (preg_match('/^role:(archive|trash|junk)$/', $move)) {
                // ok – funktioniert in jedem Konto
            } elseif (preg_match('/^folder:(\d+)$/', $move, $m)) {
                $folder = Folders::find((int) $m[1]);
                if ($folder === null) {
                    throw new \InvalidArgumentException('Zielordner nicht gefunden.');
                }
                if ($accountId === null || (int) $folder['account_id'] !== $accountId) {
                    throw new \InvalidArgumentException('Zum Verschieben in einen bestimmten Ordner muss die Regel auf dessen Konto beschränkt sein.');
                }
                if ($folder['role'] === 'inbox') {
                    throw new \InvalidArgumentException('Der Posteingang ist als Ziel nicht sinnvoll.');
                }
            } else {
                throw new \InvalidArgumentException('Ungültiges Ziel.');
            }
        }
        $tag = strtolower(trim((string) ($a['tag'] ?? '')));
        if ($tag !== '' && !Database::get()->one('SELECT id FROM #__tags WHERE keyword = :k', ['k' => $tag])) {
            throw new \InvalidArgumentException('Schlagwort nicht gefunden.');
        }
        $forward = strtolower(trim((string) ($a['forward'] ?? '')));
        if ($forward !== '') {
            if (!filter_var($forward, FILTER_VALIDATE_EMAIL) || strlen($forward) > 254) {
                throw new \InvalidArgumentException('Bitte eine gültige Adresse zum Weiterleiten angeben.');
            }
            foreach (Accounts::all() as $acc) {
                if (in_array($forward, array_map('strtolower', [$acc['email'], ...array_column(Accounts::aliases($acc), 'email')]), true)
                    && ($accountId === null || (int) $acc['id'] === $accountId)) {
                    throw new \InvalidArgumentException('Weiterleiten an dasselbe Postfach würde eine Schleife erzeugen.');
                }
            }
        }
        $actions = [
            'move' => $move !== '' ? $move : null,
            'mark_read' => filter_var($a['mark_read'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'flag' => filter_var($a['flag'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'tag' => $tag !== '' ? $tag : null,
            'forward' => $forward !== '' ? $forward : null,
        ];
        if ($actions['move'] === null && !$actions['mark_read'] && !$actions['flag'] && $actions['tag'] === null && $actions['forward'] === null) {
            throw new \InvalidArgumentException('Bitte mindestens eine Aktion wählen.');
        }
        if ($name === '') {
            $c = $conditions[0];
            $name = self::FIELDS[$c['field']] . ' ' . self::OPS[$c['op']] . ($c['value'] !== '' ? ' „' . $c['value'] . '“' : '');
            $name = mb_substr($name, 0, 100);
        }
        return [
            'name' => $name,
            'account_id' => $accountId,
            'match_all' => filter_var($in['match_all'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            'conditions' => json_encode($conditions, JSON_UNESCAPED_UNICODE),
            'actions' => json_encode($actions, JSON_UNESCAPED_UNICODE),
            'enabled' => filter_var($in['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
        ];
    }

    public static function save(?int $id, array $in): int
    {
        $db = Database::get();
        $data = self::validate($in) + ['updated_at' => $db->now()];
        if ($id === null) {
            if ((int) $db->value('SELECT COUNT(*) FROM #__rules') >= self::MAX_RULES) {
                throw new \InvalidArgumentException('Es sind bereits ' . self::MAX_RULES . ' Regeln angelegt.');
            }
            $data['position'] = (int) $db->value('SELECT COALESCE(MAX(position), 0) + 1 FROM #__rules');
            $data['created_at'] = $db->now();
            return $db->insert('rules', $data);
        }
        if (self::find($id) === null) {
            throw new \InvalidArgumentException('Regel nicht gefunden.');
        }
        $db->update('rules', $data, 'id = :id', ['id' => $id]);
        return $id;
    }

    public static function delete(int $id): void
    {
        Database::get()->delete('rules', 'id = :id', ['id' => $id]);
        Database::get()->delete('rule_forwards', "rule_id = :id AND status = 'pending'", ['id' => $id]);
    }

    // ---------------------------------------------------------------- Weiterleiten

    /** Ist die aktuelle Weiterleitungsadresse der Regel ausdrücklich freigegeben? */
    public static function forwardApproved(array $row): bool
    {
        $actions = is_array($row['actions']) ? $row['actions'] : (json_decode((string) $row['actions'], true) ?: []);
        $fwd = (string) ($actions['forward'] ?? '');
        return $fwd !== '' && strtolower((string) ($row['forward_approved'] ?? '')) === strtolower($fwd);
    }

    /** Freigabe der Weiterleitungsadresse – nur durch die angemeldete Person (mit Passwort), nie über MCP oder Import. */
    public static function approveForward(int $id): array
    {
        $row = self::find($id);
        if ($row === null) {
            throw new \InvalidArgumentException('Regel nicht gefunden.');
        }
        $fwd = (string) ((json_decode((string) $row['actions'], true) ?: [])['forward'] ?? '');
        if ($fwd === '') {
            throw new \InvalidArgumentException('Diese Regel leitet nicht weiter.');
        }
        $db = Database::get();
        $db->update('rules', ['forward_approved' => $fwd, 'forward_approved_at' => $db->now()], 'id = :id', ['id' => $id]);
        return ['rule' => $row['name'], 'forward' => $fwd];
    }

    /** Ausstehende Weiterleitungen verschicken (Hintergrundlauf). */
    public static function processForwards(float $deadline): int
    {
        $db = Database::get();
        $sent = 0;
        $rows = $db->all("SELECT * FROM #__rule_forwards WHERE status = 'pending' ORDER BY id LIMIT 20");
        if (!$rows) {
            return 0;
        }
        $svc = new MailService();
        foreach ($rows as $f) {
            if (microtime(true) > $deadline) {
                break;
            }
            $finish = static function (string $status, ?string $error = null) use ($db, $f): void {
                $db->update('rule_forwards', ['status' => $status, 'error' => $error !== null ? mb_substr($error, 0, 300) : null,
                    'sent_at' => $status === 'sent' ? $db->now() : null, 'attempts' => (int) $f['attempts'] + 1], 'id = :id', ['id' => (int) $f['id']]);
            };
            $rule = self::find((int) $f['rule_id']);
            if ($rule === null || !(int) $rule['enabled'] || !self::forwardApproved($rule)
                || strtolower((string) ((json_decode((string) $rule['actions'], true) ?: [])['forward'] ?? '')) !== strtolower((string) $f['target'])) {
                $finish('skipped', 'Regel geändert oder Freigabe fehlt');
                continue;
            }
            $hour = (int) $db->value("SELECT COUNT(*) FROM #__rule_forwards WHERE status = 'sent' AND sent_at >= :s", ['s' => gmdate('Y-m-d H:i:s', time() - 3600)]);
            if ($hour >= self::MAX_FORWARDS_PER_HOUR) {
                break; // später weiter
            }
            $msg = $db->one('SELECT * FROM #__messages WHERE id = :id', ['id' => (int) $f['message_id']]);
            if ($msg === null) {
                $finish('skipped', 'Nachricht nicht mehr vorhanden');
                continue;
            }
            try {
                $raw = $svc->raw($msg);
                if (self::autoSubmitted($raw)) {
                    $finish('skipped', 'automatisch erzeugte Nachricht');
                    continue;
                }
                $account = Accounts::findOrFail((int) $msg['account_id']);
                $b = new MessageBuilder();
                $b->from = Accounts::sender($account, null);
                $b->to = [['name' => '', 'email' => (string) $f['target']]];
                $b->subject = 'WG: ' . (string) $msg['subject'];
                $from = trim($msg['from_name'] . ' <' . $msg['from_email'] . '>');
                $b->text = "Automatisch weitergeleitet (Regel „{$rule['name']}“).\n\nVon: {$from}\nBetreff: {$msg['subject']}\n\nDie Originalnachricht hängt an.";
                $b->attachments[] = ['filename' => 'nachricht.eml', 'mime' => 'message/rfc822', 'data' => $raw];
                $b->extraHeaders = ['Auto-Submitted' => 'auto-forwarded', 'X-Auto-Response-Suppress' => 'All'];
                Accounts::smtp($account)->send((string) $account['email'], [(string) $f['target']], $b->build());
                $finish('sent');
                $sent++;
                Audit::log('rule.forwarded', ['rule' => $rule['name'], 'to' => $f['target'], 'subject' => $msg['subject']]);
            } catch (\Throwable $e) {
                $finish((int) $f['attempts'] + 1 >= 3 ? 'failed' : 'pending', $e->getMessage());
                Log::warning('Weiterleitung an ' . $f['target'] . ' fehlgeschlagen: ' . $e->getMessage());
            }
        }
        // Alte Einträge nicht ewig aufheben
        $db->delete('rule_forwards', "status <> 'pending' AND created_at < :d", ['d' => gmdate('Y-m-d H:i:s', time() - 90 * 86400)]);
        return $sent;
    }

    /** Trägt die Nachricht „Auto-Submitted“ (außer „no“)? Solche werden nie weitergeleitet – das verhindert Schleifen. */
    public static function autoSubmitted(string $raw): bool
    {
        $end = strpos($raw, "\r\n\r\n");
        $head = substr($raw, 0, $end === false ? min(strlen($raw), 65536) : $end);
        $head = preg_replace("/\r?\n[ \t]+/", ' ', $head) ?? $head;
        return (bool) preg_match('/^Auto-Submitted:\s*(?!no\b)\S/im', $head);
    }

    /** Die letzten Weiterleitungen (für die Einstellungen). */
    public static function recentForwards(int $limit = 20): array
    {
        return array_map(static fn ($r) => [
            'rule_id' => (int) $r['rule_id'], 'target' => $r['target'], 'status' => $r['status'], 'error' => $r['error'], 'subject' => $r['subject'],
            'created_at' => gmdate('c', strtotime($r['created_at'] . ' UTC')),
        ], Database::get()->all(
            'SELECT f.*, m.subject FROM #__rule_forwards f LEFT JOIN #__messages m ON m.id = f.message_id ORDER BY f.id DESC LIMIT ' . max(1, min(100, $limit))
        ));
    }

    /** @param int[] $ids */
    public static function order(array $ids): void
    {
        $db = Database::get();
        foreach (array_values($ids) as $i => $id) {
            $db->update('rules', ['position' => $i + 1], 'id = :id', ['id' => (int) $id]);
        }
    }

    // ---------------------------------------------------------------- Auswertung

    /** Trifft die Regel auf die Nachricht (Datenbankzeile) zu? */
    public static function matches(array $rule, array $msg): bool
    {
        if ($rule['account_id'] !== null && (int) $rule['account_id'] !== (int) $msg['account_id']) {
            return false;
        }
        $conds = $rule['conditions'];
        if (!$conds) {
            return false;
        }
        foreach ($conds as $c) {
            $hit = self::test(self::fieldValues($c['field'], $msg), $c['op'], (string) $c['value']);
            if ($rule['match_all'] && !$hit) {
                return false;
            }
            if (!$rule['match_all'] && $hit) {
                return true;
            }
        }
        return (bool) $rule['match_all'];
    }

    /** @return list<string> */
    private static function fieldValues(string $field, array $msg): array
    {
        $addrs = static function (?string $json): array {
            $out = [];
            foreach (json_decode((string) $json, true) ?: [] as $a) {
                $out[] = trim(($a['name'] ?? '') . ' <' . ($a['email'] ?? '') . '>');
            }
            return $out;
        };
        return match ($field) {
            'from' => [trim($msg['from_name'] . ' <' . $msg['from_email'] . '>')],
            'to' => array_merge($addrs($msg['to_list'] ?? null), $addrs($msg['cc_list'] ?? null)),
            'subject' => [(string) $msg['subject']],
            'list' => [(string) ($msg['list_id'] ?? '')],
            'has_attachment' => [(int) ($msg['has_attachments'] ?? 0) ? '1' : '0'],
            'size' => [(string) (int) ($msg['size'] ?? 0)],
            default => [],
        };
    }

    /** @param list<string> $values */
    private static function test(array $values, string $op, string $needle): bool
    {
        $needle = mb_strtolower($needle);
        $any = static function (callable $fn) use ($values): bool {
            foreach ($values as $v) {
                if ($fn(mb_strtolower($v))) {
                    return true;
                }
            }
            return false;
        };
        return match ($op) {
            'yes' => ($values[0] ?? '0') === '1',
            'no' => ($values[0] ?? '0') !== '1',
            'larger' => (int) ($values[0] ?? 0) > (int) MailService::sizeBytes($needle),
            'smaller' => (int) ($values[0] ?? 0) < (int) MailService::sizeBytes($needle),
            'contains' => $any(static fn ($v) => str_contains($v, $needle)),
            'not_contains' => !$any(static fn ($v) => str_contains($v, $needle)),
            // „ist genau“ vergleicht beim Absender/Empfänger auch die reine Adresse
            'equals' => $any(static fn ($v) => $v === $needle || (preg_match('/<([^>]*)>$/', $v, $m) && $m[1] === $needle)),
            'ends_with' => $any(static fn ($v) => str_ends_with(rtrim($v, '>'), $needle)),
            default => false,
        };
    }

    /**
     * Wendet alle aktiven Regeln auf die angegebenen Nachrichten an.
     * Markierungen aller zutreffenden Regeln werden gesetzt; verschoben wird nach der ersten Regel mit Ziel.
     * @param int[] $messageIds
     * @return array{matched: int, moved: int}
     */
    public static function apply(array $messageIds, ?MailService $svc = null): array
    {
        $stats = ['matched' => 0, 'moved' => 0];
        $messageIds = array_values(array_unique(array_map('intval', $messageIds)));
        if (!$messageIds) {
            return $stats;
        }
        $db = Database::get();
        $rules = array_values(array_filter(array_map([self::class, 'toPublic'], $db->all('SELECT * FROM #__rules WHERE enabled = 1 ORDER BY position, id'))));
        if (!$rules) {
            return $stats;
        }
        $plan = self::plan($rules, self::loadMessages($messageIds));
        $svc ??= new MailService();
        $now = $db->now();
        foreach ($plan['hits'] as $ruleId => $n) {
            $db->query('UPDATE #__rules SET hits = hits + :n, last_hit_at = :d WHERE id = :id', ['n' => $n, 'd' => $now, 'id' => $ruleId]);
        }
        $stats['matched'] = $plan['matched'];
        try {
            if ($plan['seen']) {
                $svc->setFlag($plan['seen'], 'seen', true);
            }
            if ($plan['flag']) {
                $svc->setFlag($plan['flag'], 'flagged', true);
            }
            foreach ($plan['tag'] as $kw => $ids) {
                $svc->setKeyword($ids, $kw, true);
            }
            foreach ($plan['forward'] as $ruleId => $f) {
                foreach ($f['ids'] as $mid) {
                    $db->query("INSERT IGNORE INTO #__rule_forwards (rule_id, message_id, target, status, created_at) VALUES (:r, :m, :t, 'pending', :n)",
                        ['r' => $ruleId, 'm' => $mid, 't' => $f['target'], 'n' => $now]);
                }
            }
            foreach ($plan['move'] as $target => $ids) {
                [$kind, $val] = explode(':', $target, 2);
                $stats['moved'] += $kind === 'role' ? $svc->moveToRole($ids, $val) : $svc->move($ids, (int) $val);
            }
        } catch (\Throwable $e) {
            Log::warning('Filterregeln: ' . $e->getMessage());
        }
        return $stats;
    }

    /**
     * Rein rechnerischer Teil: welche Aktionen auf welche Nachrichten?
     * @return array{seen: int[], flag: int[], move: array<string, int[]>, hits: array<int, int>, matched: int}
     */
    public static function plan(array $rules, array $messages): array
    {
        $plan = ['seen' => [], 'flag' => [], 'move' => [], 'tag' => [], 'forward' => [], 'hits' => [], 'matched' => 0];
        foreach ($messages as $m) {
            $moved = false;
            $hit = false;
            foreach ($rules as $r) {
                if (!self::matches($r, $m)) {
                    continue;
                }
                $hit = true;
                $plan['hits'][$r['id']] = ($plan['hits'][$r['id']] ?? 0) + 1;
                $a = $r['actions'];
                if (!empty($a['mark_read']) && !(int) $m['seen']) {
                    $plan['seen'][] = (int) $m['id'];
                }
                if (!empty($a['flag']) && !(int) $m['flagged']) {
                    $plan['flag'][] = (int) $m['id'];
                }
                if (!empty($a['tag']) && !str_contains(' ' . strtolower((string) ($m['keywords'] ?? '')) . ' ', ' ' . $a['tag'] . ' ')) {
                    $plan['tag'][$a['tag']][] = (int) $m['id'];
                }
                // Weitergeleitet wird nur mit Freigabe – und nie, was selbst schon automatisch weitergeleitet wurde
                if (!empty($a['forward']) && !empty($r['forward_approved'])) {
                    $plan['forward'][$r['id']]['target'] = $a['forward'];
                    $plan['forward'][$r['id']]['ids'][] = (int) $m['id'];
                }
                if (!$moved && !empty($a['move'])) {
                    $plan['move'][$a['move']][] = (int) $m['id'];
                    $moved = true;
                }
            }
            if ($hit) {
                $plan['matched']++;
            }
        }
        $plan['seen'] = array_values(array_unique($plan['seen']));
        $plan['flag'] = array_values(array_unique($plan['flag']));
        foreach ($plan['tag'] as $kw => $ids) {
            $plan['tag'][$kw] = array_values(array_unique($ids));
        }
        return $plan;
    }

    private static function loadMessages(array $ids): array
    {
        $db = Database::get();
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            [$in, $params] = $db->in($chunk, 'id');
            foreach ($db->all("SELECT id, account_id, folder_id, subject, from_name, from_email, to_list, cc_list, list_id, seen, flagged, keywords, has_attachments, size, sort_at FROM #__messages WHERE id IN {$in}", $params) as $r) {
                $out[] = $r;
            }
        }
        return $out;
    }

    /**
     * Testlauf: Welche vorhandenen Mails im Posteingang würde die (noch nicht gespeicherte) Regel treffen?
     * Ändert nichts. Aktionen sind für den Test egal – geprüft werden nur die Bedingungen.
     * @return array{checked: int, matched: int, items: list<array>}
     */
    public static function preview(array $in, int $limit = 2000, int $sample = 25): array
    {
        $a = is_array($in['actions'] ?? null) ? $in['actions'] : [];
        $in['actions'] = ['mark_read' => true, 'move' => $a['move'] ?? null];
        try {
            $v = self::validate($in);
        } catch (\InvalidArgumentException $e) {
            // Ein ungültiges Ziel stört den Test nicht – nur die Bedingungen zählen
            $in['actions'] = ['mark_read' => true];
            $v = self::validate($in);
        }
        $rule = ['account_id' => $v['account_id'], 'match_all' => (bool) $v['match_all'], 'conditions' => json_decode($v['conditions'], true)];
        $db = Database::get();
        $sql = "SELECT m.id FROM #__messages m JOIN #__folders f ON f.id = m.folder_id WHERE f.role = 'inbox'";
        $params = [];
        if ($v['account_id'] !== null) {
            $sql .= ' AND m.account_id = :a';
            $params['a'] = $v['account_id'];
        }
        $sql .= ' ORDER BY m.sort_at DESC LIMIT ' . max(1, $limit);
        $ids = array_map('intval', array_column($db->all($sql, $params), 'id'));
        $hits = [];
        foreach (self::loadMessages($ids) as $m) {
            if (self::matches($rule, $m)) {
                $hits[] = $m;
            }
        }
        usort($hits, static fn ($x, $y) => strcmp((string) $y['sort_at'], (string) $x['sort_at']));
        return [
            'checked' => count($ids),
            'matched' => count($hits),
            'items' => array_map(static fn ($m) => [
                'id' => (int) $m['id'], 'subject' => (string) $m['subject'], 'from_name' => (string) $m['from_name'], 'from_email' => (string) $m['from_email'],
                'date' => gmdate('c', (int) strtotime($m['sort_at'] . ' UTC')),
            ], array_slice($hits, 0, $sample)),
        ];
    }

    /** Einmalig auf den vorhandenen Posteingang anwenden (neueste zuerst, begrenzt). */
    public static function applyToInbox(?int $accountId = null, int $limit = 2000): array
    {
        $db = Database::get();
        $sql = "SELECT m.id FROM #__messages m JOIN #__folders f ON f.id = m.folder_id WHERE f.role = 'inbox'";
        $params = [];
        if ($accountId !== null) {
            $sql .= ' AND m.account_id = :a';
            $params['a'] = $accountId;
        }
        $sql .= ' ORDER BY m.received_at DESC LIMIT ' . max(1, $limit);
        return self::apply(array_map('intval', array_column($db->all($sql, $params), 'id')));
    }

    /**
     * Absender blockieren: Regel „Absender endet auf …“ → Spam (als gelesen), und vorhandene Post
     * dieses Absenders aus allen Posteingängen gleich mit verschieben.
     * @return array{rule_id: int, moved: int, created: bool}
     */
    public static function blockSender(string $email, string $scope): array
    {
        $email = strtolower(trim($email));
        $at = strrpos($email, '@');
        if ($at === false || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Ungültige Adresse.');
        }
        $domain = substr($email, $at + 1);
        if ($scope === 'domain' && isset(array_flip(array_map(static fn ($a) => substr((string) strrchr($a, '@'), 1), array_keys(Sync::ownAddresses())))[$domain])) {
            throw new \InvalidArgumentException('Die eigene Domain lässt sich nicht blockieren.');
        }
        $value = $scope === 'domain' ? '@' . $domain : $email;
        $db = Database::get();
        $existing = null;
        foreach (self::all() as $r) {
            $c = $r['conditions'];
            if (count($c) === 1 && $c[0]['field'] === 'from' && $c[0]['op'] === 'ends_with' && strtolower($c[0]['value']) === $value && ($r['actions']['move'] ?? null) === 'role:junk') {
                $existing = $r['id'];
            }
        }
        $created = false;
        if ($existing === null) {
            $existing = self::save(null, [
                'name' => 'Blockiert: ' . $value,
                'conditions' => [['field' => 'from', 'op' => 'ends_with', 'value' => $value]],
                'actions' => ['move' => 'role:junk', 'mark_read' => true],
                'match_all' => true,
            ]);
            $created = true;
        }
        $where = $scope === 'domain' ? 'm.from_email LIKE :v' : 'm.from_email = :v';
        $ids = array_map('intval', array_column($db->all(
            "SELECT m.id FROM #__messages m JOIN #__folders f ON f.id = m.folder_id WHERE f.role = 'inbox' AND {$where} LIMIT 2000",
            ['v' => $scope === 'domain' ? '%@' . $domain : $email]
        ), 'id'));
        $stats = $ids ? self::apply($ids) : ['moved' => 0];
        return ['rule_id' => (int) $existing, 'moved' => (int) $stats['moved'], 'created' => $created];
    }
}
