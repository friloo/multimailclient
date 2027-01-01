<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Database;
use App\Core\Log;
use App\Core\Paths;
use App\Mail\Imap\BodyStructure;
use App\Mail\Imap\ImapClient;
use App\Mail\Mime\AddressParser;
use App\Mail\Mime\HeaderDecoder;
use App\Mail\Mime\ParsedMessage;

/**
 * Gleicht Ordner und Nachrichtenköpfe der IMAP-Konten mit der lokalen Datenbank ab.
 * Arbeitet mit Zeitbudget, damit Webanfragen auf Sharehosting nicht abbrechen –
 * was nicht fertig wird, setzt der nächste Lauf fort.
 */
final class Sync
{
    private const HEADER_FIELDS = 'FROM TO CC REPLY-TO SUBJECT DATE MESSAGE-ID IN-REPLY-TO REFERENCES LIST-UNSUBSCRIBE LIST-UNSUBSCRIBE-POST LIST-ID PRECEDENCE CONTENT-TYPE CONTENT-TRANSFER-ENCODING AUTO-SUBMITTED X-AUTO-RESPONSE-SUPPRESS RETURN-PATH X-AUTOREPLY X-AUTORESPOND';
    private const CHUNK = 50;
    private const FOLDER_LIST_INTERVAL = 900;

    private Database $db;

    /** @var int[] neue Posteingangs-Nachrichten, auf die nach dem Abgleich die Filterregeln angewendet werden */
    private array $ruleQueue = [];

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::get();
    }

    /**
     * @param int[]|null $folderIds nur diese Ordner (sonst alle aktiven, Posteingang zuerst)
     * @return array{account: int, folders: int, new: int, complete: bool, error: ?string, skipped?: bool}
     */
    public function syncAccount(array $account, float $deadline, ?array $folderIds = null, bool $force = false): array
    {
        $id = (int) $account['id'];
        $stats = ['account' => $id, 'folders' => 0, 'new' => 0, 'complete' => true, 'error' => null];

        $lock = $this->lock($id);
        if ($lock === null) {
            return $stats + ['skipped' => true];
        }
        try {
            $imap = Accounts::imap($account);
            $lastList = $account['last_folder_list_at'] ? strtotime($account['last_folder_list_at'] . ' UTC') : 0;
            if ($force || time() - $lastList > self::FOLDER_LIST_INTERVAL || $this->folderCount($id) === 0) {
                $this->syncFolderList($imap, $account);
            }

            $this->checkQuota($imap, $account);

            $folders = $this->foldersToSync($id, $folderIds);
            foreach ($folders as $folder) {
                if (microtime(true) > $deadline) {
                    $stats['complete'] = false;
                    break;
                }
                try {
                    $r = $this->syncFolder($imap, $folder, $deadline, $force || $folderIds !== null);
                    $stats['folders']++;
                    $stats['new'] += $r['new'];
                    if (!$r['complete']) {
                        $stats['complete'] = false;
                    }
                } catch (Imap\ImapException $e) {
                    Log::warning("Sync Ordner {$folder['path']} (Konto {$id}): " . $e->getMessage());
                    if (str_contains($e->getMessage(), 'Verbindung') || str_contains($e->getMessage(), 'Zeitüberschreitung')) {
                        throw $e;
                    }
                }
            }
            $imap->logout();
            $this->applyRules();
            $this->db->update('accounts', ['last_sync_at' => $this->db->now(), 'last_error' => null], 'id = :id', ['id' => $id]);
        } catch (\Throwable $e) {
            $stats['error'] = $e->getMessage();
            $stats['complete'] = false;
            $this->db->update('accounts', ['last_error' => mb_substr($e->getMessage(), 0, 1000)], 'id = :id', ['id' => $id]);
            Log::warning("Sync Konto {$id}: " . $e->getMessage());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        return $stats;
    }

    /** Speicherplatz (RFC 2087) höchstens alle sechs Stunden abfragen. */
    private function checkQuota(ImapClient $imap, array $account): void
    {
        $checked = !empty($account['quota_checked_at']) ? strtotime($account['quota_checked_at'] . ' UTC') : 0;
        if (time() - $checked < 6 * 3600) {
            return;
        }
        $used = $total = null;
        try {
            if ($imap->hasCapability('QUOTA')) {
                $r = $imap->command('GETQUOTAROOT INBOX');
                [$used, $total] = self::parseQuota($r['untagged']);
            }
        } catch (Imap\ImapException $e) {
            Log::warning('Speicherplatz Konto ' . $account['id'] . ': ' . $e->getMessage());
        }
        $this->db->update('accounts', ['quota_used' => $used, 'quota_total' => $total, 'quota_checked_at' => $this->db->now()], 'id = :id', ['id' => (int) $account['id']]);
    }

    /**
     * „* QUOTA "" (STORAGE 1024 10240)“ → [Bytes belegt, Bytes gesamt]; ohne STORAGE-Angabe [null, null].
     * @param string[] $lines
     */
    public static function parseQuota(array $lines): array
    {
        foreach ($lines as $line) {
            if (preg_match('/^\* QUOTA\s.*\(([^)]*)\)/i', $line, $m) && preg_match('/\bSTORAGE\s+(\d+)\s+(\d+)/i', $m[1], $q) && (int) $q[2] > 0) {
                return [(int) $q[1] * 1024, (int) $q[2] * 1024];
            }
        }
        return [null, null];
    }

    /** Ordnerliste vom Server holen und Rollen bestimmen. */
    public function syncFolderList(ImapClient $imap, array $account): void
    {
        $id = (int) $account['id'];
        $remote = $imap->listFolders();
        $existing = [];
        foreach ($this->db->all('SELECT * FROM #__folders WHERE account_id = :a', ['a' => $id]) as $f) {
            $existing[$f['path']] = $f;
        }
        $seen = [];
        foreach ($remote as $r) {
            $path = $r['path'];
            if ($path === '' || isset($seen[$path])) {
                continue;
            }
            $seen[$path] = true;
            $role = Folders::detectRole($path, $r['flags'], $r['delimiter']);
            $selectable = !in_array('\\noselect', $r['flags'], true) && !in_array('\\nonexistent', $r['flags'], true);
            $name = ImapClient::decodeName($path);
            if (isset($existing[$path])) {
                $upd = ['name' => $name, 'delimiter' => $r['delimiter'], 'selectable' => $selectable ? 1 : 0];
                if ($existing[$path]['role'] === null && $role !== null) {
                    $upd['role'] = $role;
                }
                $this->db->update('folders', $upd, 'id = :id', ['id' => (int) $existing[$path]['id']]);
                continue;
            }
            $syncEnabled = !in_array($role, ['all', 'flagged_virtual'], true)
                && !in_array('\\all', $r['flags'], true) && !in_array('\\flagged', $r['flags'], true) && !in_array('\\important', $r['flags'], true);
            $this->db->insert('folders', [
                'account_id' => $id,
                'path' => $path,
                'name' => $name,
                'delimiter' => $r['delimiter'],
                'role' => in_array($role, ['all', 'flagged_virtual'], true) ? null : $role,
                'selectable' => $selectable ? 1 : 0,
                'sync_enabled' => $syncEnabled ? 1 : 0,
            ]);
        }
        // Auf dem Server entfernte Ordner lokal löschen
        foreach ($existing as $path => $f) {
            if (!isset($seen[$path])) {
                $this->purgeFolder((int) $f['id']);
                $this->db->delete('folders', 'id = :id', ['id' => (int) $f['id']]);
            }
        }
        $this->db->update('accounts', ['last_folder_list_at' => $this->db->now()], 'id = :id', ['id' => $id]);
    }

    /** @return array{new: int, complete: bool} */
    public function syncFolder(ImapClient $imap, array $folder, float $deadline, bool $force = false): array
    {
        $fid = (int) $folder['id'];
        $st = $imap->status($folder['path']);
        $dbCount = (int) $this->db->value('SELECT COUNT(*) FROM #__messages WHERE folder_id = :f', ['f' => $fid]);

        if ($folder['uidvalidity'] !== null && (int) $folder['uidvalidity'] !== $st['uidvalidity'] && $st['uidvalidity'] > 0) {
            // UIDVALIDITY geändert → lokaler Stand ungültig
            $this->purgeFolder($fid);
            $dbCount = 0;
            $folder['last_flag_sync_at'] = null;
            $folder['last_uid'] = 0;
        }
        $this->db->update('folders', [
            'uidvalidity' => $st['uidvalidity'] ?: null,
            'uidnext' => $st['uidnext'] ?: null,
            'total' => $st['messages'],
            'unread' => $st['unseen'],
        ], 'id = :id', ['id' => $fid]);

        $countChanged = $dbCount !== $st['messages'] || (int) ($folder['uidnext'] ?? 0) !== $st['uidnext'];
        $unreadChanged = (int) $folder['unread'] !== $st['unseen'];
        $lastFlag = $folder['last_flag_sync_at'] ? strtotime($folder['last_flag_sync_at'] . ' UTC') : 0;
        $flagDue = time() - $lastFlag > ($force ? 30 : 600);

        if (!$countChanged && !$unreadChanged && !$flagDue) {
            $this->db->update('folders', ['last_sync_at' => $this->db->now()], 'id = :id', ['id' => $fid]);
            return ['new' => 0, 'complete' => true];
        }

        $imap->select($folder['path'], true);
        $new = 0;
        $complete = true;

        if ($countChanged) {
            $serverUids = $st['messages'] > 0 ? $imap->uidSearch('ALL') : [];
            $dbUids = array_map('intval', array_column(
                $this->db->all('SELECT uid FROM #__messages WHERE folder_id = :f', ['f' => $fid]),
                'uid'
            ));
            $serverSet = array_flip($serverUids);
            $dbSet = array_flip($dbUids);

            $gone = array_values(array_filter($dbUids, static fn ($u) => !isset($serverSet[$u])));
            if ($gone) {
                $this->deleteUids($fid, $gone);
            }
            $missing = array_values(array_filter($serverUids, static fn ($u) => !isset($dbSet[$u])));
            rsort($missing);
            foreach (array_chunk($missing, self::CHUNK) as $chunk) {
                if (microtime(true) > $deadline) {
                    $complete = false;
                    break;
                }
                $new += $this->fetchHeaders($imap, $folder, $chunk);
            }
            if ($serverUids) {
                $this->db->update('folders', ['last_uid' => max($serverUids)], 'id = :id', ['id' => $fid]);
            } elseif ($st['uidnext'] > 1) {
                // leerer Ordner: Ausgangspunkt merken, damit die erste neue Nachricht als neu gilt
                $this->db->update('folders', ['last_uid' => $st['uidnext'] - 1], 'id = :id', ['id' => $fid]);
            }
        }

        if (($unreadChanged || $flagDue) && microtime(true) < $deadline) {
            $this->syncFlags($imap, $fid, $flagDue && time() - $lastFlag > 1800);
            $this->db->update('folders', ['last_flag_sync_at' => $this->db->now()], 'id = :id', ['id' => $fid]);
        }

        $this->db->update('folders', ['last_sync_at' => $this->db->now(), 'backfill_done' => $complete ? 1 : 0], 'id = :id', ['id' => $fid]);
        return ['new' => $new, 'complete' => $complete];
    }

    /** Kopfzeilen + Vorschau für UIDs holen und speichern. */
    private function fetchHeaders(ImapClient $imap, array $folder, array $uids): int
    {
        $items = '(UID FLAGS RFC822.SIZE INTERNALDATE BODYSTRUCTURE BODY.PEEK[HEADER.FIELDS (' . self::HEADER_FIELDS . ')] BODY.PEEK[TEXT]<0.2048>)';
        $rows = $imap->uidFetch(ImapClient::uidSet($uids), $items);
        $count = 0;
        foreach ($rows as $uid => $f) {
            $row = self::rowFromFetch($f);
            if ($row === null) {
                continue;
            }
            $row['account_id'] = (int) $folder['account_id'];
            $row['folder_id'] = (int) $folder['id'];
            $row['uid'] = (int) $uid;
            $row['created_at'] = $this->db->now();
            $newId = $this->insertIgnore($row);
            $count++;
            if ($newId > 0) {
                $this->touchContacts($folder, $row);
                try {
                    $this->indexAttachments($newId, $f['BODYSTRUCTURE'] ?? null);
                } catch (\Throwable $e) {
                    Log::warning('Anhänge-Übersicht: ' . $e->getMessage());
                }
                try {
                    SearchIndex::storeHeaders(['id' => $newId] + $row);
                } catch (\Throwable $e) {
                    Log::warning('Suchindex: ' . $e->getMessage());
                }
            }
            // Filterregeln nur für wirklich neu eingegangene Post – nicht beim ersten Abgleich eines Kontos
            if ($newId > 0 && ($folder['role'] ?? null) === 'inbox' && (int) ($folder['last_uid'] ?? 0) > 0 && (int) $uid > (int) $folder['last_uid']) {
                $this->ruleQueue[] = $newId;
            }
        }
        return $count;
    }

    /** Adressbuch: Absender empfangener und Empfänger gesendeter Mails vermerken. */
    private function touchContacts(array $folder, array $row): void
    {
        try {
            $role = $folder['role'] ?? null;
            if ($role === 'sent') {
                Contacts::touchRecipients(array_merge(json_decode((string) $row['to_list'], true) ?: [], json_decode((string) $row['cc_list'], true) ?: []), $row['received_at']);
            } elseif (!in_array($role, ['junk', 'trash', 'drafts'], true) && !(int) $row['is_newsletter'] && $row['from_email'] !== '') {
                $this->ownAddresses ??= self::ownAddresses();
                if (!isset($this->ownAddresses[$row['from_email']])) {
                    Contacts::touch($row['from_email'], $row['from_name'], 'received', $row['received_at']);
                }
            }
        } catch (\Throwable $e) {
            Log::exception($e, 'Adressbuch');
        }
    }

    /** @var array<string, true>|null */
    private ?array $ownAddresses = null;

    /** @return array<string, true> */
    public static function ownAddresses(): array
    {
        $own = [];
        foreach (Accounts::all() as $a) {
            $own[strtolower((string) $a['email'])] = true;
            foreach (Accounts::aliases($a) as $al) {
                $own[strtolower($al['email'])] = true;
            }
        }
        return $own;
    }

    /** Baut eine Datenbankzeile aus einer FETCH-Antwort. */
    public static function rowFromFetch(array $f): ?array
    {
        $headerBlock = (string) ($f['HEADER'] ?? '');
        $h = HeaderDecoder::parseBlock($headerBlock);
        $get = static fn (string $n) => $h[$n][0] ?? null;
        $flags = array_map('strtolower', is_array($f['FLAGS'] ?? null) ? array_map('strval', $f['FLAGS']) : []);
        $from = AddressParser::first($get('from'));
        $listUnsub = $get('list-unsubscribe');
        $precedence = strtolower((string) $get('precedence'));

        $snippet = '';
        if (isset($f['TEXT']) && is_string($f['TEXT'])) {
            try {
                $parsed = ParsedMessage::fromRaw(rtrim($headerBlock) . "\r\n\r\n" . $f['TEXT']);
                $snippet = $parsed->snippet(200);
            } catch (\Throwable) {
                $snippet = '';
            }
        }

        $internal = null;
        if (!empty($f['INTERNALDATE'])) {
            $dt = \DateTimeImmutable::createFromFormat('d-M-Y H:i:s O', trim((string) $f['INTERNALDATE']));
            if ($dt !== false) {
                $internal = $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
        }
        $sent = HeaderDecoder::parseDate($get('date'));
        $msgId = $get('message-id');
        if ($msgId !== null && preg_match('/<([^>]+)>/', $msgId, $m)) {
            $msgId = $m[1];
        }
        $inReplyTo = $get('in-reply-to');
        if ($inReplyTo !== null && preg_match('/<([^>]+)>/', $inReplyTo, $m)) {
            $inReplyTo = $m[1];
        }

        $refs = $get('references');
        return [
            'thread_key' => Threads::key($msgId, $inReplyTo, $refs !== null ? (string) $refs : null) ?? '',
            'message_id' => $msgId !== null ? mb_substr(mb_scrub(trim($msgId), 'UTF-8'), 0, 500) : null,
            'in_reply_to' => $inReplyTo !== null ? mb_substr(mb_scrub(trim($inReplyTo), 'UTF-8'), 0, 500) : null,
            'references_header' => $get('references') !== null ? mb_substr(mb_scrub((string) $get('references'), 'UTF-8'), 0, 20000) : null,
            'subject' => mb_substr(HeaderDecoder::decode((string) $get('subject')), 0, 1000),
            'from_name' => mb_substr($from['name'], 0, 255),
            'from_email' => mb_substr(strtolower($from['email']), 0, 255),
            'to_list' => self::addrJson(implode(', ', $h['to'] ?? [])),
            'cc_list' => self::addrJson(implode(', ', $h['cc'] ?? [])),
            'reply_to' => self::addrJson((string) $get('reply-to')),
            'sent_at' => $sent,
            'received_at' => $internal ?? $sent ?? gmdate('Y-m-d H:i:s'),
            'sort_at' => $internal ?? $sent ?? gmdate('Y-m-d H:i:s'),
            'size' => (int) ($f['RFC822.SIZE'] ?? 0),
            'seen' => in_array('\\seen', $flags, true) ? 1 : 0,
            'flagged' => in_array('\\flagged', $flags, true) ? 1 : 0,
            'answered' => in_array('\\answered', $flags, true) ? 1 : 0,
            'is_draft' => in_array('\\draft', $flags, true) ? 1 : 0,
            'has_attachments' => self::hasAttachments($f['BODYSTRUCTURE'] ?? null) ? 1 : 0,
            'has_calendar' => BodyStructure::hasCalendar($f['BODYSTRUCTURE'] ?? null) ? 1 : 0,
            'crypto' => BodyStructure::crypto($f['BODYSTRUCTURE'] ?? null),
            'keywords' => self::keywords($flags),
            'snippet' => mb_substr($snippet, 0, 400),
            'list_unsubscribe' => $listUnsub !== null ? mb_substr(mb_scrub($listUnsub, 'UTF-8'), 0, 5000) : null,
            'list_unsubscribe_post' => $get('list-unsubscribe-post') !== null ? mb_substr(mb_scrub((string) $get('list-unsubscribe-post'), 'UTF-8'), 0, 255) : null,
            'list_id' => $get('list-id') !== null ? mb_substr(HeaderDecoder::decode((string) $get('list-id')), 0, 255) : null,
            'is_newsletter' => ($listUnsub !== null || $get('list-id') !== null || in_array($precedence, ['bulk', 'list'], true)) ? 1 : 0,
            'auto_submitted' => AutoReply::isAutomatedHeaders($h) ? 1 : 0,
        ];
    }

    /**
     * Stellt die Vorschau eine Frage – vor dem zitierten Teil („… schrieb:“ / „… wrote:“)?
     * Für „Wartet auf andere“; gespeichert als eigenes Merkmal, weil die Vorschau verschlüsselt sein kann.
     */
    public static function asksQuestion(string $snippet): bool
    {
        $q = mb_strpos($snippet, '?');
        if ($q === false) {
            return false;
        }
        foreach ([' schrieb', ' wrote'] as $marker) {
            $m = mb_strpos($snippet, $marker);
            if ($m !== false && $m < $q) {
                return false;
            }
        }
        return true;
    }

    /** Adressliste als JSON – begrenzt (Massenmails) und UTF-8-sicher. */
    /** IMAP-Schlagworte (ohne Systemmarken) als „ wort1 wort2 “ – die Leerzeichen erlauben LIKE '% wort %'. */
    public static function keywords(array $flagsLower): string
    {
        $skip = ['$forwarded', '$mdnsent', '$junk', '$notjunk', 'junk', 'nonjunk', 'notjunk', '$phishing', '$submitpending', '$submitted', '$hasattachment', '$hasnoattachment', '$autojunk', '$autonotjunk', '$important'];
        $kw = [];
        foreach ($flagsLower as $f) {
            $f = (string) $f;
            if ($f === '' || $f[0] === '\\' || in_array($f, $skip, true) || !preg_match('/^[a-z0-9$_.\-]{1,60}$/', $f)) {
                continue;
            }
            $kw[$f] = true;
        }
        if (!$kw) {
            return '';
        }
        $out = ' ' . implode(' ', array_keys($kw)) . ' ';
        return strlen($out) > 500 ? '' : $out;
    }

    /** Anhänge einer neuen Nachricht für die Übersicht vermerken. */
    private function indexAttachments(int $messageId, mixed $bs): void
    {
        foreach (array_slice(BodyStructure::attachments($bs), 0, 50) as $a) {
            $this->db->insert('attachments', [
                'message_id' => $messageId, 'part' => $a['part'], 'filename' => $a['filename'],
                'mime' => mb_substr($a['type'], 0, 255), 'size' => $a['size'],
            ]);
        }
        $this->db->update('messages', ['att_indexed' => 1], 'id = :id', ['id' => $messageId]);
    }

    private static function addrJson(string $header): string
    {
        $list = array_slice(AddressParser::parse($header), 0, 200);
        return (string) json_encode($list, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** Heuristik über BODYSTRUCTURE: gibt es echte Anhänge? */
    public static function hasAttachments(mixed $bs): bool
    {
        if (!is_array($bs)) {
            return false;
        }
        if (isset($bs[0]) && is_string($bs[0]) && isset($bs[1]) && is_string($bs[1])) {
            $type = strtolower($bs[0]);
            $sub = strtolower($bs[1]);
            if ($type === 'application' && in_array($sub, ['pgp-signature', 'pkcs7-signature', 'x-pkcs7-signature', 'pgp-encrypted'], true)) {
                return false; // Signaturdatei – kein Anhang, auch wenn als „attachment“ markiert
            }
            if ($type === 'application' && $sub !== 'ms-tnef') {
                return true;
            }
        }
        foreach ($bs as $item) {
            if (is_string($item) && strtolower($item) === 'attachment') {
                return true;
            }
            if (is_array($item) && self::hasAttachments($item)) {
                return true;
            }
        }
        return false;
    }

    private function syncFlags(ImapClient $imap, int $fid, bool $full): void
    {
        if ($full) {
            $set = '1:*';
        } else {
            $uids = array_map('intval', array_column(
                $this->db->all('SELECT uid FROM #__messages WHERE folder_id = :f ORDER BY uid DESC LIMIT 500', ['f' => $fid]),
                'uid'
            ));
            if (!$uids) {
                return;
            }
            $set = ImapClient::uidSet($uids);
        }
        $rows = $imap->uidFetch($set, '(UID FLAGS)');
        if (!$rows) {
            return;
        }
        $local = [];
        // In Stücken: große Ordner (100 000 Mails) sprengen sonst die Platzhalter-Grenze von MySQL
        foreach (array_chunk(array_keys($rows), 1000) as $chunk) {
            [$in, $params] = $this->db->in($chunk, 'u');
            foreach ($this->db->all("SELECT id, uid, seen, flagged, answered, keywords FROM #__messages WHERE folder_id = :f AND uid IN {$in}", ['f' => $fid] + $params) as $r) {
                $local[(int) $r['uid']] = $r;
            }
        }
        foreach ($rows as $uid => $f) {
            if (!isset($local[$uid])) {
                continue;
            }
            $flags = array_map('strtolower', is_array($f['FLAGS'] ?? null) ? array_map('strval', $f['FLAGS']) : []);
            $new = [
                'seen' => in_array('\\seen', $flags, true) ? 1 : 0,
                'flagged' => in_array('\\flagged', $flags, true) ? 1 : 0,
                'answered' => in_array('\\answered', $flags, true) ? 1 : 0,
                'keywords' => self::keywords($flags),
            ];
            $l = $local[$uid];
            if ((int) $l['seen'] !== $new['seen'] || (int) $l['flagged'] !== $new['flagged'] || (int) $l['answered'] !== $new['answered'] || (string) $l['keywords'] !== $new['keywords']) {
                $this->db->update('messages', $new, 'id = :id', ['id' => (int) $l['id']]);
            }
        }
    }

    /** @return int neue ID, 0 wenn die Nachricht schon bekannt war */
    private function insertIgnore(array $row): int
    {
        $row['asks'] = self::asksQuestion((string) ($row['snippet'] ?? '')) ? 1 : 0;
        $row = \App\Core\Vault::sealData('messages', $row);
        $cols = array_keys($row);
        $verb = $this->db->driver() === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        $sql = $verb . ' INTO #__messages (' . implode(', ', $cols) . ') VALUES (:' . implode(', :', $cols) . ')';
        $st = $this->db->query($sql, $row);
        return $st->rowCount() > 0 ? (int) $this->db->pdo()->lastInsertId() : 0;
    }

    private function applyRules(): void
    {
        $ids = $this->ruleQueue;
        $this->ruleQueue = [];
        if (!$ids) {
            return;
        }
        try {
            Rules::apply($ids);
        } catch (\Throwable $e) {
            Log::warning('Filterregeln: ' . $e->getMessage());
        }
        // Danach der lernende Spamfilter – nur für Post, die noch im Posteingang liegt
        try {
            SpamFilter::apply($ids);
        } catch (\Throwable $e) {
            Log::warning('Spamfilter: ' . $e->getMessage());
        }
    }

    private function deleteUids(int $fid, array $uids): void
    {
        foreach (array_chunk($uids, 500) as $chunk) {
            [$in, $params] = $this->db->in($chunk, 'u');
            foreach ($this->db->all("SELECT id FROM #__messages WHERE folder_id = :f AND uid IN {$in}", ['f' => $fid] + $params) as $r) {
                MessageCache::forget((int) $r['id']);
            }
            $this->db->query("DELETE FROM #__messages WHERE folder_id = :f AND uid IN {$in}", ['f' => $fid] + $params);
        }
    }

    private function purgeFolder(int $fid): void
    {
        foreach ($this->db->all('SELECT id FROM #__messages WHERE folder_id = :f', ['f' => $fid]) as $r) {
            MessageCache::forget((int) $r['id']);
        }
        $this->db->delete('messages', 'folder_id = :f', ['f' => $fid]);
        $this->db->update('folders', ['last_uid' => 0, 'oldest_uid' => null, 'backfill_done' => 0, 'uidvalidity' => null], 'id = :id', ['id' => $fid]);
    }

    private function folderCount(int $accountId): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM #__folders WHERE account_id = :a', ['a' => $accountId]);
    }

    private function foldersToSync(int $accountId, ?array $folderIds): array
    {
        $rows = $this->db->all('SELECT * FROM #__folders WHERE account_id = :a AND selectable = 1', ['a' => $accountId]);
        if ($folderIds !== null) {
            return array_values(array_filter($rows, static fn ($f) => in_array((int) $f['id'], $folderIds, true)));
        }
        $rows = array_values(array_filter($rows, static fn ($f) => (int) $f['sync_enabled'] === 1));
        $prio = ['inbox' => 0, 'sent' => 2, 'drafts' => 3, 'archive' => 4, 'junk' => 5, 'trash' => 6];
        usort($rows, static function ($a, $b) use ($prio) {
            $pa = $prio[$a['role'] ?? ''] ?? 1;
            $pb = $prio[$b['role'] ?? ''] ?? 1;
            return $pa <=> $pb ?: strcmp((string) $a['last_sync_at'], (string) $b['last_sync_at']);
        });
        return $rows;
    }

    /** @return resource|null */
    private function lock(int $accountId)
    {
        $dir = Paths::storage('locks');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $fh = @fopen($dir . '/sync-' . $accountId . '.lock', 'c');
        if ($fh === false) {
            return null;
        }
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            return null;
        }
        return $fh;
    }
}
