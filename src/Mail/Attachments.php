<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Database;
use App\Core\Log;
use App\Core\Settings;
use App\Mail\Imap\BodyStructure;
use App\Mail\Imap\ImapClient;

/**
 * Übersicht aller Anhänge über alle Konten. Die Liste stammt aus der BODYSTRUCTURE, die beim Abrufen ohnehin
 * geladen wird – ältere Nachrichten werden im Hintergrund nachgetragen.
 */
final class Attachments
{
    public const TYPES = [
        'pdf' => ['PDF', ["a.mime = 'application/pdf'"]],
        'image' => ['Bilder', ["a.mime LIKE 'image/%'"]],
        'office' => ['Office', ["a.mime LIKE 'application/vnd.openxmlformats%'", "a.mime LIKE 'application/vnd.ms-%'", "a.mime LIKE 'application/msword%'", "a.mime LIKE 'application/vnd.oasis.opendocument%'"]],
        'archive' => ['Archive', ["a.mime IN ('application/zip', 'application/x-zip-compressed', 'application/x-7z-compressed', 'application/x-rar-compressed', 'application/vnd.rar', 'application/gzip', 'application/x-tar')"]],
    ];

    /** @return array{total: int, items: array, pending: int} */
    public static function list(string $q = '', string $type = '', ?int $accountId = null, int $limit = 50, int $offset = 0): array
    {
        $db = Database::get();
        $where = ["acc.enabled = 1", "(f.role IS NULL OR f.role NOT IN ('trash', 'junk'))"];
        $params = [];
        if (isset(self::TYPES[$type])) {
            $where[] = '(' . implode(' OR ', self::TYPES[$type][1]) . ')';
        }
        if ($accountId !== null) {
            $where[] = 'm.account_id = :acc';
            $params['acc'] = $accountId;
        }
        $q = trim($q);
        if ($q !== '') {
            $esc = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            if (SearchIndex::hashed()) {
                // Betreff und Name sind verschlüsselt: über den Blind-Index (Dateinamen und Adressen im Klartext)
                [$bc, $bp] = SearchIndex::blindCondition(\App\Core\BlindIndex::queryGroups($q, ['s', 'f'], false), 'aq');
                $where[] = "(a.filename LIKE :q1 OR m.from_email LIKE :q4 OR {$bc})";
                $params += ['q1' => $esc, 'q4' => $esc] + $bp;
            } else {
                $where[] = '(a.filename LIKE :q1 OR m.subject LIKE :q2 OR m.from_name LIKE :q3 OR m.from_email LIKE :q4)';
                $params += ['q1' => $esc, 'q2' => $esc, 'q3' => $esc, 'q4' => $esc];
            }
        }
        $sqlWhere = implode(' AND ', $where);
        $from = '#__attachments a JOIN #__messages m ON m.id = a.message_id JOIN #__folders f ON f.id = m.folder_id JOIN #__accounts acc ON acc.id = m.account_id';
        $total = (int) $db->value("SELECT COUNT(*) FROM {$from} WHERE {$sqlWhere}", $params);
        $rows = $db->all(
            "SELECT a.id, a.message_id, a.part, a.filename, a.mime, a.size, m.subject, m.from_name, m.from_email, m.received_at, m.account_id, m.folder_id, f.name AS folder, f.role AS folder_role
             FROM {$from} WHERE {$sqlWhere} ORDER BY m.received_at DESC, a.id
             LIMIT " . max(1, min(200, $limit)) . ' OFFSET ' . max(0, $offset),
            $params
        );
        $items = array_map(static fn ($r) => [
            'id' => (int) $r['id'],
            'message_id' => (int) $r['message_id'],
            'part' => $r['part'],
            'filename' => $r['filename'] !== '' ? $r['filename'] : 'anhang-' . $r['part'],
            'mime' => $r['mime'],
            'size' => (int) $r['size'],
            'subject' => $r['subject'],
            'from' => ['name' => $r['from_name'], 'email' => $r['from_email']],
            'date' => MailService::iso($r['received_at']),
            'account_id' => (int) $r['account_id'],
            'folder_id' => (int) $r['folder_id'],
            'folder' => $r['folder'], 'folder_role' => $r['folder_role'],
        ], $rows);
        $pending = (int) $db->value('SELECT COUNT(*) FROM #__messages WHERE has_attachments = 1 AND att_indexed = 0');
        return ['total' => $total, 'items' => $items, 'pending' => $pending];
    }

    /** Ältere Nachrichten nachtragen und Einträge gelöschter Nachrichten entfernen. */
    public static function backfill(float $deadline): void
    {
        $db = Database::get();
        $db->query('UPDATE #__messages SET att_indexed = 1 WHERE att_indexed = 0 AND has_attachments = 0');

        $last = (int) Settings::get('attachments_cleanup_at', 0);
        if (time() - $last > 6 * 3600) {
            $db->query('DELETE FROM #__attachments WHERE NOT EXISTS (SELECT 1 FROM #__messages m WHERE m.id = #__attachments.message_id)');
            Settings::set('attachments_cleanup_at', time());
        }

        $folders = $db->all(
            'SELECT m.folder_id, COUNT(*) AS n FROM #__messages m JOIN #__accounts acc ON acc.id = m.account_id
             WHERE m.has_attachments = 1 AND m.att_indexed = 0 AND acc.enabled = 1 GROUP BY m.folder_id ORDER BY n DESC LIMIT 5'
        );
        $clients = [];
        foreach ($folders as $row) {
            if (microtime(true) > $deadline) {
                break;
            }
            $folder = $db->one('SELECT * FROM #__folders WHERE id = :id', ['id' => (int) $row['folder_id']]);
            if (!$folder) {
                continue;
            }
            $accId = (int) $folder['account_id'];
            try {
                if (!isset($clients[$accId])) {
                    $account = Accounts::find($accId);
                    if (!$account) {
                        continue;
                    }
                    $clients[$accId] = Accounts::imap($account);
                }
                self::backfillFolder($clients[$accId], $folder, $deadline);
            } catch (\Throwable $e) {
                Log::warning('Anhänge nachtragen (Ordner ' . $folder['path'] . '): ' . $e->getMessage());
                // Nicht endlos wiederholen: Nachrichten dieses Ordners als erledigt markieren
                $db->query('UPDATE #__messages SET att_indexed = 1 WHERE folder_id = :f AND att_indexed = 0', ['f' => (int) $folder['id']]);
            }
        }
        foreach ($clients as $c) {
            try {
                $c->logout();
            } catch (\Throwable) {
            }
        }
    }

    private static function backfillFolder(ImapClient $imap, array $folder, float $deadline): void
    {
        $db = Database::get();
        $imap->select($folder['path'], true);
        while (microtime(true) < $deadline) {
            $rows = $db->all('SELECT id, uid FROM #__messages WHERE folder_id = :f AND has_attachments = 1 AND att_indexed = 0 ORDER BY uid DESC LIMIT 100', ['f' => (int) $folder['id']]);
            if (!$rows) {
                return;
            }
            $byUid = [];
            foreach ($rows as $r) {
                $byUid[(int) $r['uid']] = (int) $r['id'];
            }
            $fetched = $imap->uidFetch(ImapClient::uidSet(array_keys($byUid)), '(UID BODYSTRUCTURE)');
            foreach ($byUid as $uid => $id) {
                $db->delete('attachments', 'message_id = :m', ['m' => $id]);
                foreach (array_slice(BodyStructure::attachments($fetched[$uid]['BODYSTRUCTURE'] ?? null), 0, 50) as $a) {
                    $db->insert('attachments', [
                        'message_id' => $id, 'part' => $a['part'], 'filename' => mb_substr($a['filename'], 0, 255),
                        'mime' => mb_substr($a['type'], 0, 255), 'size' => $a['size'],
                    ]);
                }
                $db->update('messages', ['att_indexed' => 1], 'id = :id', ['id' => $id]);
            }
        }
    }
}
