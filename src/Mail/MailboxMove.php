<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Audit;
use App\Core\Database;
use App\Core\Log;
use App\Core\Paths;
use App\Mail\Imap\ImapClient;

/**
 * Postfach-Umzug: kopiert alle Ordner eines Kontos per IMAP in ein anderes Konto.
 * Läuft in kleinen Schritten im Cron (und im Browser-Takt), merkt sich je Ordner die
 * zuletzt kopierte UID und kann deshalb jederzeit unterbrochen und fortgesetzt werden.
 * Das Quellpostfach wird nur gelesen (EXAMINE, BODY.PEEK) – dort ändert sich nichts.
 */
final class MailboxMove
{
    private const BATCH = 10;
    private const MAX_MESSAGE_BYTES = 40 * 1024 * 1024;
    private const MAX_ERRORS = 8;
    private const SYSTEM_FLAGS = ['\\seen' => '\\Seen', '\\answered' => '\\Answered', '\\flagged' => '\\Flagged', '\\draft' => '\\Draft'];

    public static function all(): array
    {
        return Database::get()->all('SELECT * FROM #__mailbox_moves ORDER BY id DESC LIMIT 20');
    }

    public static function find(int $id): ?array
    {
        return Database::get()->one('SELECT * FROM #__mailbox_moves WHERE id = :id', ['id' => $id]);
    }

    public static function toPublic(array $m): array
    {
        $state = json_decode((string) ($m['state'] ?? ''), true) ?: [];
        $folders = [];
        foreach ($state['folders'] ?? [] as $f) {
            $folders[] = ['source' => ImapClient::decodeName((string) $f['src']), 'target' => ImapClient::decodeName((string) $f['dst']), 'done' => !empty($f['done']), 'copied' => (int) ($f['copied'] ?? 0), 'total' => (int) ($f['total'] ?? 0), 'error' => $f['error'] ?? null];
        }
        $src = Accounts::find((int) $m['source_account_id']);
        $dst = Accounts::find((int) $m['target_account_id']);
        return [
            'id' => (int) $m['id'],
            'source' => ['id' => (int) $m['source_account_id'], 'name' => $src['name'] ?? 'gelöschtes Konto', 'email' => $src['email'] ?? ''],
            'target' => ['id' => (int) $m['target_account_id'], 'name' => $dst['name'] ?? 'gelöschtes Konto', 'email' => $dst['email'] ?? ''],
            'status' => (string) $m['status'],
            'copied' => (int) $m['copied'],
            'skipped' => (int) $m['skipped'],
            'failed' => (int) $m['failed'],
            'bytes' => (int) $m['bytes'],
            'total' => (int) $m['total'],
            'current_folder' => ImapClient::decodeName((string) $m['current_folder']),
            'last_error' => $m['last_error'],
            'folders' => $folders,
            'created_at' => $m['created_at'],
            'updated_at' => $m['updated_at'],
            'finished_at' => $m['finished_at'],
        ];
    }

    public static function start(int $sourceId, int $targetId): array
    {
        if ($sourceId === $targetId) {
            throw new \InvalidArgumentException('Quelle und Ziel müssen verschiedene Konten sein.');
        }
        $src = Accounts::find($sourceId);
        $dst = Accounts::find($targetId);
        if ($src === null || $dst === null) {
            throw new \InvalidArgumentException('Konto nicht gefunden.');
        }
        $db = Database::get();
        $busy = $db->value(
            "SELECT COUNT(*) FROM #__mailbox_moves WHERE status IN ('pending','running') AND (source_account_id IN (:a, :b) OR target_account_id IN (:c, :d))",
            ['a' => $sourceId, 'b' => $targetId, 'c' => $sourceId, 'd' => $targetId]
        );
        if ((int) $busy > 0) {
            throw new \InvalidArgumentException('Für eines der Konten läuft bereits ein Umzug.');
        }
        $now = $db->now();
        $id = $db->insert('mailbox_moves', [
            'source_account_id' => $sourceId, 'target_account_id' => $targetId, 'status' => 'pending',
            'state' => '{}', 'created_at' => $now, 'updated_at' => $now,
        ]);
        Audit::log('mailbox_move.start', ['source' => $src['email'], 'target' => $dst['email']]);
        return self::toPublic((array) self::find($id));
    }

    public static function cancel(int $id): array
    {
        $m = self::find($id);
        if ($m === null) {
            throw new \InvalidArgumentException('Umzug nicht gefunden.');
        }
        if (in_array($m['status'], ['pending', 'running', 'failed'], true)) {
            $db = Database::get();
            $db->update('mailbox_moves', ['status' => 'cancelled', 'updated_at' => $db->now(), 'finished_at' => $db->now()], 'id = :id', ['id' => $id]);
            Audit::log('mailbox_move.cancel', ['id' => $id]);
        }
        return self::toPublic((array) self::find($id));
    }

    /** Einen abgebrochenen oder fehlgeschlagenen Umzug fortsetzen – bereits Kopiertes wird übersprungen. */
    public static function resume(int $id): array
    {
        $m = self::find($id);
        if ($m === null) {
            throw new \InvalidArgumentException('Umzug nicht gefunden.');
        }
        if (in_array($m['status'], ['failed', 'cancelled'], true)) {
            $db = Database::get();
            $db->update('mailbox_moves', ['status' => 'running', 'last_error' => null, 'finished_at' => null, 'updated_at' => $db->now()], 'id = :id', ['id' => $id]);
        }
        return self::toPublic((array) self::find($id));
    }

    public static function remove(int $id): void
    {
        Database::get()->delete('mailbox_moves', "id = :id AND status NOT IN ('pending','running')", ['id' => $id]);
    }

    public static function run(float $deadline): void
    {
        $m = Database::get()->one("SELECT * FROM #__mailbox_moves WHERE status IN ('pending','running') ORDER BY id LIMIT 1");
        if ($m === null) {
            return;
        }
        $lock = self::lock((int) $m['id']);
        if ($lock === null) {
            return;
        }
        try {
            (new self($m))->step($deadline);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    // --- Ablauf -----------------------------------------------------------------------------

    private array $state;
    private Database $db;

    private function __construct(private array $move)
    {
        $this->db = Database::get();
        $this->state = json_decode((string) ($move['state'] ?? ''), true) ?: [];
    }

    private function step(float $deadline): void
    {
        $src = Accounts::find((int) $this->move['source_account_id']);
        $dst = Accounts::find((int) $this->move['target_account_id']);
        if ($src === null || $dst === null) {
            $this->finish('failed', 'Eines der Konten wurde gelöscht.');
            return;
        }
        try {
            $from = Accounts::imap($src);
            $to = Accounts::imap($dst);
        } catch (\Throwable $e) {
            $this->error('Verbindung fehlgeschlagen: ' . $e->getMessage());
            return;
        }
        try {
            if (empty($this->state['folders'])) {
                $this->plan($from, $to, (int) $dst['id']);
                $this->save(['status' => 'running']);
            }
            while (microtime(true) < $deadline) {
                $i = $this->nextFolder();
                if ($i === null) {
                    $this->finish('done', null);
                    Audit::log('mailbox_move.done', ['id' => (int) $this->move['id'], 'copied' => (int) $this->move['copied']]);
                    return;
                }
                $this->copyFolder($from, $to, $i, $deadline);
            }
            $this->state['errors'] = 0;
            $this->save([]);
        } catch (\Throwable $e) {
            Log::warning('Postfach-Umzug: ' . $e->getMessage());
            $this->error($e->getMessage());
        } finally {
            try {
                $from->logout();
                $to->logout();
            } catch (\Throwable) {
            }
        }
    }

    /** Ordnerliste der Quelle mit Zielpfaden; fehlende Zielordner werden angelegt. */
    private function plan(ImapClient $from, ImapClient $to, int $targetId): void
    {
        $targetFolders = $to->listFolders();
        $targetPaths = array_column($targetFolders, 'path');
        $targetDelim = null;
        $targetRoles = [];
        foreach ($targetFolders as $f) {
            $targetDelim ??= $f['delimiter'];
            $role = Folders::detectRole($f['path'], $f['flags'], $f['delimiter']);
            if ($role !== null && !isset($targetRoles[$role]) && !in_array('\\noselect', $f['flags'], true)) {
                $targetRoles[$role] = $f['path'];
            }
        }
        $targetDelim = $targetDelim ?: '/';
        $folders = [];
        $total = 0;
        foreach ($from->listFolders() as $f) {
            if (in_array('\\noselect', $f['flags'], true) || in_array('\\nonexistent', $f['flags'], true)) {
                continue;
            }
            $role = Folders::detectRole($f['path'], $f['flags'], $f['delimiter']);
            if ($role === 'all') {
                continue; // Gmail „Alle Nachrichten“ wäre eine zweite Kopie von allem
            }
            if ($role !== null && isset($targetRoles[$role])) {
                $dstPath = $targetRoles[$role];
            } else {
                $parts = ($f['delimiter'] !== null && $f['delimiter'] !== '') ? explode($f['delimiter'], ImapClient::decodeName($f['path'])) : [ImapClient::decodeName($f['path'])];
                $parts = array_map(static fn ($p) => str_replace($targetDelim, '-', $p), $parts);
                $dstPath = ImapClient::encodeName(implode($targetDelim, $parts));
            }
            if (!in_array($dstPath, $targetPaths, true)) {
                try {
                    $to->create($dstPath);
                    $targetPaths[] = $dstPath;
                } catch (\Throwable $e) {
                    throw new \RuntimeException('Zielordner „' . ImapClient::decodeName($dstPath) . '“ ließ sich nicht anlegen: ' . $e->getMessage());
                }
            }
            $count = 0;
            try {
                $count = $from->status($f['path'])['messages'];
            } catch (\Throwable) {
            }
            $total += $count;
            $folders[] = ['src' => $f['path'], 'dst' => $dstPath, 'uidvalidity' => 0, 'last_uid' => 0, 'copied' => 0, 'total' => $count, 'done' => false];
        }
        // Posteingang zuerst, dann wie geliefert
        usort($folders, static fn ($a, $b) => (strtoupper($b['src']) === 'INBOX') <=> (strtoupper($a['src']) === 'INBOX'));
        $this->state = ['folders' => $folders, 'errors' => 0];
        $this->move['total'] = $total;
        $this->save(['total' => $total]);
        // Die Ordnerliste des Zielkontos beim nächsten Abruf neu einlesen lassen
        $this->db->query('UPDATE #__accounts SET last_folder_list_at = NULL WHERE id = :id', ['id' => $targetId]);
    }

    private function nextFolder(): ?int
    {
        foreach ($this->state['folders'] as $i => $f) {
            if (empty($f['done'])) {
                return $i;
            }
        }
        return null;
    }

    private function copyFolder(ImapClient $from, ImapClient $to, int $i, float $deadline): void
    {
        $f = &$this->state['folders'][$i];
        try {
            $info = $from->select($f['src'], true);
        } catch (\App\Mail\Imap\ImapException $e) {
            // Ein einzelner Ordner, den der alte Server nicht öffnen kann, hält den Umzug nicht auf.
            $f['done'] = true;
            $f['error'] = mb_substr($e->getMessage(), 0, 200);
            $this->move['last_error'] = mb_substr('Ordner „' . ImapClient::decodeName($f['src']) . '“ ließ sich nicht öffnen und wurde übersprungen: ' . $e->getMessage(), 0, 480);
            $this->save(['last_error' => $this->move['last_error']]);
            return;
        }
        if ($f['uidvalidity'] && $info['uidvalidity'] && (int) $f['uidvalidity'] !== (int) $info['uidvalidity']) {
            // Der Server hat die UIDs neu vergeben – ohne erneutes Kopieren nicht sicher fortsetzbar.
            $f['done'] = true;
            $this->move['last_error'] = 'Ordner „' . ImapClient::decodeName($f['src']) . '“ wurde auf dem alten Server neu nummeriert und nicht vollständig kopiert.';
            $this->save(['last_error' => $this->move['last_error']]);
            return;
        }
        $f['uidvalidity'] = (int) $info['uidvalidity'];
        $this->move['current_folder'] = $f['src'];
        if ($info['exists'] === 0) {
            $f['done'] = true;
            $this->save(['current_folder' => $f['src']]);
            return;
        }
        $uids = array_values(array_filter($from->uidSearch('UID ' . ((int) $f['last_uid'] + 1) . ':*'), static fn ($u) => $u > (int) $f['last_uid']));
        sort($uids);
        if ($uids === []) {
            $f['done'] = true;
            $this->save(['current_folder' => $f['src']]);
            return;
        }
        foreach (array_chunk($uids, self::BATCH) as $chunk) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $sizes = $from->uidFetch(ImapClient::uidSet($chunk), '(UID RFC822.SIZE FLAGS)');
            $small = [];
            foreach ($chunk as $uid) {
                $size = (int) ($sizes[$uid]['RFC822.SIZE'] ?? 0);
                $flags = array_map(static fn ($x) => strtolower((string) $x), (array) ($sizes[$uid]['FLAGS'] ?? []));
                if (!isset($sizes[$uid]) || in_array('\\deleted', $flags, true) || $size > self::MAX_MESSAGE_BYTES) {
                    $this->move['skipped']++;
                    continue;
                }
                $small[] = $uid;
            }
            $rows = $small ? $from->uidFetch(ImapClient::uidSet($small), '(UID FLAGS INTERNALDATE BODY.PEEK[])') : [];
            foreach ($chunk as $uid) {
                if (in_array($uid, $small, true)) {
                    $r = $rows[$uid] ?? null;
                    $raw = is_string($r['BODY'] ?? null) ? $r['BODY'] : null;
                    if ($raw === null || $raw === '') {
                        $this->move['failed']++;
                    } else {
                        try {
                            $to->append($f['dst'], $raw, self::flags((array) ($r['FLAGS'] ?? [])), is_string($r['INTERNALDATE'] ?? null) ? $r['INTERNALDATE'] : null);
                            $this->move['copied']++;
                            $this->move['bytes'] += strlen($raw);
                            $f['copied'] = (int) ($f['copied'] ?? 0) + 1;
                        } catch (\App\Mail\Imap\ImapException $e) {
                            $this->move['failed']++;
                            $this->move['last_error'] = mb_substr('Nachricht in „' . ImapClient::decodeName($f['src']) . '“: ' . $e->getMessage(), 0, 480);
                        }
                    }
                }
                $f['last_uid'] = $uid;
            }
            $this->save([
                'copied' => $this->move['copied'], 'skipped' => $this->move['skipped'], 'failed' => $this->move['failed'],
                'bytes' => $this->move['bytes'], 'current_folder' => $f['src'], 'last_error' => $this->move['last_error'] ?? null,
            ]);
        }
        if ((int) $f['last_uid'] >= (int) end($uids)) {
            $f['done'] = true;
            $this->save([]);
        }
    }

    /** @param array<int, mixed> $flags */
    public static function flags(array $flags): array
    {
        $out = [];
        foreach ($flags as $flag) {
            $flag = (string) $flag;
            $lower = strtolower($flag);
            if (isset(self::SYSTEM_FLAGS[$lower])) {
                $out[] = self::SYSTEM_FLAGS[$lower];
            } elseif ($flag !== '' && $flag[0] !== '\\' && preg_match('/^[A-Za-z0-9$_.\-]{1,60}$/', $flag)) {
                $out[] = $flag; // Schlagworte wie $label1 oder eigene Keywords
            }
        }
        return array_values(array_unique($out));
    }

    private function error(string $message): void
    {
        $this->state['errors'] = (int) ($this->state['errors'] ?? 0) + 1;
        $message = mb_substr($message, 0, 480);
        if ($this->state['errors'] >= self::MAX_ERRORS) {
            $this->finish('failed', $message);
            return;
        }
        $this->save(['last_error' => $message]);
    }

    private function finish(string $status, ?string $error): void
    {
        $this->save(['status' => $status, 'last_error' => $error ?? ($this->move['last_error'] ?? null), 'finished_at' => $this->db->now(), 'current_folder' => '']);
    }

    private function save(array $fields): void
    {
        $this->db->update('mailbox_moves', $fields + ['state' => json_encode($this->state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updated_at' => $this->db->now()], 'id = :id', ['id' => (int) $this->move['id']]);
    }

    private static function lock(int $id)
    {
        $dir = Paths::storage('locks');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $fh = @fopen($dir . '/move-' . $id . '.lock', 'c');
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
