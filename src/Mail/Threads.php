<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Database;

/**
 * Verlauf: Nachrichten einer Unterhaltung teilen sich einen Schlüssel – die Message-ID der ersten Nachricht.
 * Die steht in Antworten als erster Eintrag in „References“ (RFC 5322), sonst in „In-Reply-To“.
 */
final class Threads
{
    public static function key(?string $messageId, ?string $inReplyTo, ?string $references): ?string
    {
        $root = null;
        if ($references !== null && preg_match('/<([^<>\s]+)>/', $references, $m)) {
            $root = $m[1];
        } elseif ($inReplyTo !== null && trim($inReplyTo, " <>\t\r\n") !== '') {
            $root = trim($inReplyTo, " <>\t\r\n");
        } elseif ($messageId !== null && trim($messageId, " <>\t\r\n") !== '') {
            $root = trim($messageId, " <>\t\r\n");
        }
        if ($root === null) {
            return null;
        }
        $root = strtolower($root);
        return strlen($root) > 180 ? 'h:' . sha1($root) : $root;
    }

    /** Nachrichten derselben Unterhaltung (ohne Papierkorb/Spam), je Message-ID nur einmal, älteste zuerst. */
    public static function messages(array $msg, int $limit = 50): array
    {
        $key = $msg['thread_key'] ?? null;
        $own = $msg['message_id'] ? strtolower(trim((string) $msg['message_id'], '<> ')) : null;
        if ($key === null || $key === '') {
            return [];
        }
        $rows = Database::get()->all(
            "SELECT m.id, m.message_id, m.subject, m.from_name, m.from_email, m.snippet, m.sent_at, m.received_at, m.seen,
                    m.has_attachments, m.account_id, f.role AS folder_role, f.name AS folder_name
             FROM #__messages m JOIN #__folders f ON f.id = m.folder_id JOIN #__accounts a ON a.id = m.account_id
             WHERE a.enabled = 1 AND (m.thread_key = :k" . ($own !== null ? ' OR m.thread_key = :own' : '') . ")
               AND (f.role IS NULL OR f.role NOT IN ('trash', 'junk'))
             ORDER BY COALESCE(m.sent_at, m.received_at) ASC, m.id ASC LIMIT " . max(1, min(200, $limit)),
            $own !== null ? ['k' => $key, 'own' => $own] : ['k' => $key]
        );
        $seen = [];
        $out = [];
        foreach ($rows as $r) {
            $mid = $r['message_id'] ? strtolower(trim((string) $r['message_id'], '<> ')) : 'id:' . $r['id'];
            // Dieselbe Nachricht in mehreren Ordnern (z. B. Gmail-Labels): die geöffnete bevorzugen
            if (isset($seen[$mid])) {
                if ((int) $r['id'] === (int) $msg['id']) {
                    $out[$seen[$mid]]['id'] = (int) $r['id'];
                }
                continue;
            }
            $seen[$mid] = count($out);
            $out[] = [
                'id' => (int) $r['id'],
                'subject' => $r['subject'],
                'from_name' => $r['from_name'],
                'from_email' => $r['from_email'],
                'snippet' => $r['snippet'],
                'date' => MailService::iso($r['sent_at'] ?? $r['received_at']),
                'seen' => (bool) $r['seen'],
                'has_attachments' => (bool) $r['has_attachments'],
                'folder_role' => $r['folder_role'],
                'folder_name' => $r['folder_name'],
            ];
        }
        return $out;
    }

    /** Schlüssel für ältere Nachrichten nachtragen – in kleinen Portionen (Cron und Hintergrundaufgaben). */
    public static function backfill(int $limit = 2000): int
    {
        $db = Database::get();
        $rows = $db->all('SELECT id, message_id, in_reply_to, references_header FROM #__messages WHERE thread_key IS NULL AND (message_id IS NOT NULL OR in_reply_to IS NOT NULL) LIMIT ' . max(1, $limit));
        foreach ($rows as $r) {
            $k = self::key($r['message_id'], $r['in_reply_to'], $r['references_header']);
            $db->update('messages', ['thread_key' => $k ?? ''], 'id = :id', ['id' => (int) $r['id']]);
        }
        return count($rows);
    }
}
