<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Database;

/**
 * Postfach aufräumen: wer belegt am meisten Platz, welche Nachrichten sind am größten, wie viel ist alt.
 * Gezählt wird, was MultiMailClient abgeglichen hat – ohne Papierkorb und Spam.
 */
final class Cleanup
{
    public static function overview(?int $accountId = null, string $sort = 'size'): array
    {
        $db = Database::get();
        $where = "a.enabled = 1 AND (f.role IS NULL OR f.role NOT IN ('trash', 'junk'))";
        $params = [];
        if ($accountId !== null) {
            $where .= ' AND m.account_id = :acc';
            $params['acc'] = $accountId;
        }
        $from = '#__messages m JOIN #__folders f ON f.id = m.folder_id JOIN #__accounts a ON a.id = m.account_id';
        // Gesamt und Altersstufen in einem Durchgang (große Postfächer)
        $cut = static fn (int $days) => gmdate('Y-m-d H:i:s', time() - $days * 86400);
        $totals = $db->one(
            "SELECT COUNT(*) AS n, COALESCE(SUM(m.size), 0) AS bytes,
                    SUM(m.received_at < :d1) AS n1y, COALESCE(SUM(CASE WHEN m.received_at < :d1b THEN m.size END), 0) AS b1y,
                    SUM(m.received_at < :d2) AS n2y, COALESCE(SUM(CASE WHEN m.received_at < :d2b THEN m.size END), 0) AS b2y,
                    SUM(m.received_at < :d5) AS n5y, COALESCE(SUM(CASE WHEN m.received_at < :d5b THEN m.size END), 0) AS b5y
             FROM {$from} WHERE {$where}",
            $params + ['d1' => $cut(365), 'd1b' => $cut(365), 'd2' => $cut(730), 'd2b' => $cut(730), 'd5' => $cut(1825), 'd5b' => $cut(1825)]
        );
        $age = [];
        foreach (['1y', '2y', '5y'] as $key) {
            $age[$key] = ['count' => (int) $totals['n' . $key], 'bytes' => (int) $totals['b' . $key]];
        }
        $order = $sort === 'count' ? 'n DESC, bytes DESC' : 'bytes DESC, n DESC';
        $senders = array_map(static fn ($r) => [
            'email' => $r['from_email'],
            'name' => (string) $r['name'],
            'count' => (int) $r['n'],
            'bytes' => (int) $r['bytes'],
            'unread' => (int) $r['unread'],
            'newsletter' => (int) $r['nl'] > 0,
            'last' => $r['last'] ? gmdate('c', strtotime($r['last'] . ' UTC')) : null,
        ], $db->all(
            "SELECT m.from_email, MAX(m.from_name) AS name, COUNT(*) AS n, COALESCE(SUM(m.size), 0) AS bytes, SUM(m.seen = 0) AS unread,
                    SUM(m.is_newsletter) AS nl, MAX(m.received_at) AS last
             FROM {$from} WHERE {$where} AND m.from_email <> '' AND (f.role IS NULL OR f.role NOT IN ('sent', 'drafts')) GROUP BY m.from_email ORDER BY {$order} LIMIT 20",
            $params
        ));
        $largest = array_map(static fn ($r) => [
            'id' => (int) $r['id'],
            'subject' => (string) $r['subject'],
            'from' => ['name' => (string) $r['from_name'], 'email' => (string) $r['from_email']],
            'size' => (int) $r['size'],
            'date' => gmdate('c', strtotime($r['received_at'] . ' UTC')),
            'folder' => (string) $r['folder_name'],
            'account_id' => (int) $r['account_id'],
            'has_attachments' => (bool) $r['has_attachments'],
        ], $db->all(
            "SELECT m.id, m.subject, m.from_name, m.from_email, m.size, m.received_at, m.account_id, m.has_attachments, f.name AS folder_name
             FROM {$from} WHERE {$where} ORDER BY m.size DESC LIMIT 20",
            $params
        ));
        return [
            'total' => ['count' => (int) $totals['n'], 'bytes' => (int) $totals['bytes']],
            'age' => $age,
            'senders' => $senders,
            'largest' => $largest,
        ];
    }

    /** Suchausdruck für „ältere Nachrichten“ – passt zu MailService::searchFilter. */
    public static function oldQuery(int $months, bool $onlyRead, bool $keepFlagged): string
    {
        $months = max(1, min(240, $months));
        $q = 'older_than:' . $months . 'm';
        if ($onlyRead) {
            $q .= ' is:read';
        }
        if ($keepFlagged) {
            $q .= ' is:unflagged';
        }
        return $q;
    }
}
