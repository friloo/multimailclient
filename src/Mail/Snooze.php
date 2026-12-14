<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Database;
use App\Core\Log;

/**
 * Zurückstellen: Die Nachricht verschwindet bis zum gewählten Zeitpunkt aus allen Ansichten und taucht dann
 * ungelesen ganz oben wieder auf. Rein lokal – auf dem Mailserver bleibt sie, wo sie ist.
 */
final class Snooze
{
    public const MAX_DAYS = 366;

    /** @param int[] $ids */
    public static function set(array $ids, ?string $untilIso, bool $onlyWithoutReply = false): int
    {
        $db = Database::get();
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return 0;
        }
        [$in, $params] = $db->in($ids, 'id');
        if ($untilIso === null) {
            return $db->query("UPDATE #__messages SET snoozed_until = NULL, snooze_no_reply = 0 WHERE id IN {$in}", $params)->rowCount();
        }
        $ts = strtotime($untilIso);
        if ($ts === false || $ts <= time() + 30) {
            throw new \InvalidArgumentException('Bitte einen Zeitpunkt in der Zukunft wählen.');
        }
        if ($ts > time() + self::MAX_DAYS * 86400) {
            throw new \InvalidArgumentException('Höchstens ein Jahr zurückstellen.');
        }
        return $db->query(
            "UPDATE #__messages SET snoozed_until = :u, resurfaced_at = NULL, sort_at = received_at, snooze_no_reply = :nr WHERE id IN {$in}",
            ['u' => gmdate('Y-m-d H:i:s', $ts), 'nr' => $onlyWithoutReply ? 1 : 0] + $params
        )->rowCount();
    }

    public static function count(): int
    {
        return (int) Database::get()->value(
            'SELECT COUNT(*) FROM #__messages m JOIN #__accounts a ON a.id = m.account_id WHERE a.enabled = 1 AND m.snoozed_until > :n',
            ['n' => gmdate('Y-m-d H:i:s')]
        );
    }

    /** Fällige Nachrichten aufwecken: als ungelesen markieren, Zeitpunkt fürs Einsortieren merken. */
    public static function wake(): int
    {
        $db = Database::get();
        $rows = $db->all('SELECT id, seen, snoozed_until, snooze_no_reply, thread_key, message_id, received_at FROM #__messages WHERE snoozed_until IS NOT NULL AND snoozed_until <= :n LIMIT 200', ['n' => gmdate('Y-m-d H:i:s')]);
        if (!$rows) {
            return 0;
        }
        $own = null;
        foreach ($rows as $i => $r) {
            if ((int) $r['snooze_no_reply'] === 1) {
                $own ??= array_keys(Sync::ownAddresses());
                if (self::hasReply($r, $own)) {
                    // Antwort ist da – Erinnerung erledigt sich von selbst
                    $db->update('messages', ['snoozed_until' => null, 'snooze_no_reply' => 0], 'id = :id', ['id' => (int) $r['id']]);
                    unset($rows[$i]);
                    continue;
                }
            }
            $db->update('messages', ['resurfaced_at' => $r['snoozed_until'], 'sort_at' => max((string) $r['snoozed_until'], (string) $r['received_at']), 'snoozed_until' => null, 'snooze_no_reply' => 0], 'id = :id', ['id' => (int) $r['id']]);
        }
        $unseen = array_map(static fn ($r) => (int) $r['id'], array_filter($rows, static fn ($r) => (int) $r['seen'] === 1));
        if ($unseen) {
            try {
                (new MailService())->setFlag($unseen, 'seen', false);
            } catch (\Throwable $e) {
                Log::exception($e, 'Zurückgestellte Nachrichten als ungelesen markieren');
            }
        }
        return count($rows);
    }

    /** Kam nach dieser Nachricht in derselben Unterhaltung etwas von jemand anderem? */
    public static function hasReply(array $msg, array $ownAddresses): bool
    {
        $mid = strtolower(trim((string) ($msg['message_id'] ?? ''), '<> '));
        $keys = array_values(array_unique(array_filter([(string) ($msg['thread_key'] ?? ''), $mid])));
        if (!$keys) {
            return false;
        }
        $db = Database::get();
        [$in, $params] = $db->in($keys, 'k');
        $where = "thread_key IN {$in} AND received_at > :r AND id <> :id";
        $params += ['r' => $msg['received_at'], 'id' => (int) $msg['id']];
        if ($ownAddresses) {
            [$oin, $op] = $db->in($ownAddresses, 'o');
            $where .= " AND from_email NOT IN {$oin}";
            $params += $op;
        }
        return (int) $db->value("SELECT COUNT(*) FROM #__messages WHERE {$where}", $params) > 0;
    }
}
