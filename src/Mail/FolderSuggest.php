<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Database;

/**
 * „Wohin damit?“ – Ordner für eine Nachricht vorschlagen.
 * Grundlage ohne KI: wo frühere Mails desselben Absenders (bzw. derselben Domain oder Unterhaltung) liegen.
 */
final class FolderSuggest
{
    /** Ordner, in die abgelegt werden kann (ohne Posteingang, Gesendet, Entwürfe, Papierkorb, Spam). */
    public static function candidates(int $accountId): array
    {
        $out = [];
        foreach (Folders::forAccount($accountId) as $f) {
            if (!(int) $f['selectable'] || in_array($f['role'], ['inbox', 'sent', 'drafts', 'trash', 'junk', 'all', 'flagged_virtual'], true)) {
                continue;
            }
            $p = Folders::toPublic($f);
            $out[(int) $f['id']] = ['id' => (int) $f['id'], 'path' => self::displayPath($f), 'label' => $p['label'], 'role' => $f['role']];
        }
        return $out;
    }

    private static function displayPath(array $f): string
    {
        if (($f['role'] ?? null) === 'archive') {
            return 'Archiv';
        }
        $d = (string) ($f['delimiter'] ?? '/');
        return $d !== '' && $d !== '/' ? str_replace($d, '/', (string) $f['name']) : (string) $f['name'];
    }

    /**
     * Bisherige Ablagen: Anzahl je Ordner für Absender, Domain und Unterhaltung.
     * @return array<int, array{sender: int, domain: int, thread: int}>
     */
    public static function history(array $msg, array $candidates): array
    {
        if (!$candidates) {
            return [];
        }
        $db = Database::get();
        [$in, $p] = $db->in(array_keys($candidates), 'f');
        $out = [];
        $add = static function (array $rows, string $key) use (&$out): void {
            foreach ($rows as $r) {
                $out[(int) $r['folder_id']] ??= ['sender' => 0, 'domain' => 0, 'thread' => 0];
                $out[(int) $r['folder_id']][$key] = (int) $r['n'];
            }
        };
        $email = strtolower((string) $msg['from_email']);
        if ($email !== '') {
            $add($db->all("SELECT folder_id, COUNT(*) n FROM #__messages WHERE from_email = :e AND folder_id IN {$in} GROUP BY folder_id", ['e' => $email] + $p), 'sender');
            $domain = substr($email, (int) strrpos($email, '@') + 1);
            if ($domain !== '' && !self::isFreemail($domain)) {
                $add($db->all("SELECT folder_id, COUNT(*) n FROM #__messages WHERE from_email LIKE :d AND folder_id IN {$in} GROUP BY folder_id", ['d' => '%@' . $domain] + $p), 'domain');
            }
        }
        if (!empty($msg['thread_key'])) {
            $add($db->all("SELECT folder_id, COUNT(*) n FROM #__messages WHERE thread_key = :t AND folder_id IN {$in} GROUP BY folder_id", ['t' => $msg['thread_key']] + $p), 'thread');
        }
        return $out;
    }

    /** Bester Ordner nur aus der Ablage-Geschichte (oder null). */
    public static function fromHistory(array $history): ?int
    {
        $best = null;
        $bestScore = 0;
        foreach ($history as $fid => $h) {
            $score = $h['thread'] * 5 + $h['sender'] * 3 + $h['domain'];
            if ($score > $bestScore) {
                $best = $fid;
                $bestScore = $score;
            }
        }
        return $bestScore >= 2 ? $best : null;
    }

    public static function isFreemail(string $domain): bool
    {
        return in_array($domain, ['gmail.com', 'googlemail.com', 'gmx.de', 'gmx.net', 'gmx.at', 'gmx.ch', 'web.de', 'outlook.com', 'outlook.de', 'hotmail.com', 'hotmail.de',
            'live.com', 'live.de', 'yahoo.com', 'yahoo.de', 'icloud.com', 'me.com', 'mac.com', 'aol.com', 't-online.de', 'freenet.de', 'posteo.de', 'mailbox.org', 'proton.me', 'protonmail.com'], true);
    }

    public static function historyText(array $history, array $candidates): string
    {
        $lines = [];
        foreach ($history as $fid => $h) {
            if (!isset($candidates[$fid])) {
                continue;
            }
            $parts = [];
            if ($h['thread']) {
                $parts[] = $h['thread'] . ' aus derselben Unterhaltung';
            }
            if ($h['sender']) {
                $parts[] = $h['sender'] . ' vom selben Absender';
            }
            if ($h['domain']) {
                $parts[] = $h['domain'] . ' von derselben Domain';
            }
            if ($parts) {
                $lines[] = '- ' . $candidates[$fid]['path'] . ' (id ' . $fid . '): ' . implode(', ', $parts);
            }
        }
        return $lines ? implode("\n", $lines) : '(keine früheren Ablagen bekannt)';
    }
}
