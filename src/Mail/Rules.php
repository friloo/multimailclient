<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Database;
use App\Core\Log;

/**
 * Filterregeln: werden auf neu eingegangene Nachrichten im Posteingang angewendet
 * (und auf Wunsch einmalig auf den vorhandenen Posteingang).
 */
final class Rules
{
    public const FIELDS = ['from' => 'Absender', 'to' => 'Empfänger (An/Cc)', 'subject' => 'Betreff', 'list' => 'Verteiler (List-Id)'];
    public const OPS = ['contains' => 'enthält', 'not_contains' => 'enthält nicht', 'equals' => 'ist genau', 'ends_with' => 'endet auf'];
    public const MAX_RULES = 200;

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
            if ($value === '') {
                continue;
            }
            if (!isset(self::FIELDS[$field]) || !isset(self::OPS[$op])) {
                throw new \InvalidArgumentException('Ungültige Bedingung.');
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
        $actions = [
            'move' => $move !== '' ? $move : null,
            'mark_read' => filter_var($a['mark_read'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'flag' => filter_var($a['flag'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
        if ($actions['move'] === null && !$actions['mark_read'] && !$actions['flag']) {
            throw new \InvalidArgumentException('Bitte mindestens eine Aktion wählen.');
        }
        if ($name === '') {
            $c = $conditions[0];
            $name = self::FIELDS[$c['field']] . ' ' . self::OPS[$c['op']] . ' „' . $c['value'] . '“';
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
        $plan = ['seen' => [], 'flag' => [], 'move' => [], 'hits' => [], 'matched' => 0];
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
        return $plan;
    }

    private static function loadMessages(array $ids): array
    {
        $db = Database::get();
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            [$in, $params] = $db->in($chunk, 'id');
            foreach ($db->all("SELECT id, account_id, folder_id, subject, from_name, from_email, to_list, cc_list, list_id, seen, flagged FROM #__messages WHERE id IN {$in}", $params) as $r) {
                $out[] = $r;
            }
        }
        return $out;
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
