<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Database;
use App\Core\Log;
use App\Core\Settings;

/**
 * Lernender Spamfilter: Mit „Als Spam verschieben“ und „Kein Spam“ merkt er sich Absender und Merkmale
 * (Wörter aus Betreff, Vorschau und Absendername, Domains von Absender und Verteiler) und sortiert neue Post
 * im Posteingang selbst in den Spam-Ordner.
 *
 * Sicherheitsnetz gegen Fehlalarme:
 * - Absender, die Sie einmal mit „Kein Spam“ markiert oder selbst angeschrieben haben, landen nie im Spam.
 * - Inhaltlich entscheidet der Filter erst nach mindestens MIN_TRAINING Beispielen je Seite
 *   und nur bei sehr hoher Sicherheit (THRESHOLD).
 * - Eigene Adressen und Mails, die bereits eine Filterregel verschoben hat, bleiben unberührt.
 */
final class SpamFilter
{
    public const MIN_TRAINING = 10;
    public const THRESHOLD = 0.95;
    private const MAX_TOKENS = 400;
    private const INTERESTING = 20;

    public static function enabled(): bool
    {
        return (bool) Settings::get('spam_learning', true);
    }

    /**
     * Merkmale einer Nachricht.
     * @param array{from_email?: ?string, from_name?: ?string, subject?: ?string, snippet?: ?string, list_id?: ?string, has_attachments?: mixed, is_newsletter?: mixed} $m
     * @return list<string>
     */
    public static function tokens(array $m): array
    {
        $out = [];
        $from = strtolower(trim((string) ($m['from_email'] ?? '')));
        $domain = str_contains($from, '@') ? substr($from, strrpos($from, '@') + 1) : '';
        if ($domain !== '') {
            $out['d:' . $domain] = true;
            $parts = explode('.', $domain);
            if (count($parts) > 2) {
                $out['d:' . implode('.', array_slice($parts, -2))] = true;
            }
            $out['tld:' . end($parts)] = true;
        }
        $local = $from !== '' ? strstr($from, '@', true) : '';
        if ($local !== false && $local !== '' && preg_match('/\d{4,}/', $local)) {
            $out['f:digits'] = true;
        }
        if (!empty($m['list_id'])) {
            $out['list:' . mb_strtolower(mb_substr(trim((string) $m['list_id'], '<> '), 0, 60))] = true;
        }
        if (!empty($m['has_attachments'])) {
            $out['x:att'] = true;
        }
        if (!empty($m['is_newsletter'])) {
            $out['x:news'] = true;
        }
        $subject = (string) ($m['subject'] ?? '');
        if ($subject !== '' && mb_strtoupper($subject) === $subject && preg_match('/\p{L}{4,}/u', $subject)) {
            $out['x:caps'] = true;
        }
        if (preg_match('/[!?€$]{2,}/u', $subject)) {
            $out['x:bang'] = true;
        }
        foreach (['s' => $subject, 'n' => (string) ($m['from_name'] ?? ''), 'b' => (string) ($m['snippet'] ?? '')] as $p => $text) {
            if (preg_match_all('#https?://([a-z0-9.-]+)#i', $text, $mm)) {
                foreach ($mm[1] as $h) {
                    $out['u:' . strtolower($h)] = true;
                }
            }
            if (preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\'’-]{2,29}/u', mb_strtolower($text), $mm)) {
                foreach ($mm[0] as $w) {
                    if (!ctype_digit($w)) {
                        $out[$p . ':' . $w] = true;
                    }
                }
            }
        }
        $keys = array_keys($out);
        return array_slice(array_map('strval', $keys), 0, self::MAX_TOKENS);
    }

    /** Lernschlüssel je Nachricht, damit dieselbe Mail nicht doppelt zählt und ein Umentscheiden korrigiert wird. */
    private static function key(array $m): string
    {
        $mid = trim((string) ($m['message_id'] ?? ''));
        $basis = $mid !== '' ? $mid : ($m['from_email'] ?? '') . '|' . ($m['subject'] ?? '') . '|' . ($m['sent_at'] ?? '');
        return hash('sha256', strtolower($basis));
    }

    /**
     * Nachrichten als Spam (true) oder als erwünscht (false) lernen.
     * @param list<int> $ids
     */
    public static function train(array $ids, bool $spam): int
    {
        // Höchstens 500 je Aufruf: Lernen soll Massenaktionen nicht ausbremsen
        $ids = array_slice(array_values(array_unique(array_map('intval', $ids))), 0, 500);
        if (!$ids || !self::enabled()) {
            return 0;
        }
        $db = Database::get();
        [$in, $params] = $db->in($ids, 'm');
        $rows = $db->all("SELECT id, message_id, from_email, from_name, subject, snippet, list_id, has_attachments, is_newsletter, sent_at FROM #__messages WHERE id IN {$in}", $params);
        $own = Sync::ownAddresses();
        $n = 0;
        foreach ($rows as $m) {
            $email = strtolower((string) $m['from_email']);
            if ($email === '' || isset($own[$email])) {
                continue;
            }
            $key = self::key($m);
            $prev = $db->value('SELECT is_spam FROM #__spam_trained WHERE msg_key = :k', ['k' => $key]);
            if ($prev !== null && (bool) $prev === $spam) {
                self::sender($email, $spam, 0); // Absender-Urteil trotzdem auffrischen
                continue;
            }
            $tokens = self::tokens($m);
            if ($prev !== null) {
                self::count($tokens, (bool) $prev, -1); // Umentscheidung: alte Zählung zurücknehmen
                self::sender($email, (bool) $prev, -1);
            }
            self::count($tokens, $spam, 1);
            self::sender($email, $spam, 1);
            $db->query('INSERT INTO #__spam_trained (msg_key, is_spam, created_at) VALUES (:k, :s, :d) ON DUPLICATE KEY UPDATE is_spam = VALUES(is_spam), created_at = VALUES(created_at)',
                ['k' => $key, 's' => $spam ? 1 : 0, 'd' => $db->now()]);
            $n++;
        }
        return $n;
    }

    /** @param list<string> $tokens */
    private static function count(array $tokens, bool $spam, int $delta): void
    {
        $db = Database::get();
        $col = $spam ? 'spam' : 'ham';
        foreach (array_chunk($tokens, 100) as $chunk) {
            $vals = [];
            $params = [];
            foreach ($chunk as $i => $t) {
                $vals[] = "(:t{$i}, :v{$i}, :w{$i})";
                $params["t{$i}"] = mb_substr($t, 0, 80);
                $params["v{$i}"] = $spam ? max(0, $delta) : 0;
                $params["w{$i}"] = $spam ? 0 : max(0, $delta);
            }
            if ($delta > 0) {
                $db->query("INSERT INTO #__spam_tokens (token, spam, ham) VALUES " . implode(',', $vals)
                    . " ON DUPLICATE KEY UPDATE {$col} = {$col} + 1", $params);
            } else {
                [$in, $p] = $db->in(array_map(static fn ($t) => mb_substr($t, 0, 80), $chunk), 'tk');
                $db->query("UPDATE #__spam_tokens SET {$col} = GREATEST({$col} - 1, 0) WHERE token IN {$in}", $p);
            }
        }
        $key = $spam ? 'spam_trained_spam' : 'spam_trained_ham';
        Settings::set($key, max(0, (int) Settings::get($key, 0) + $delta));
    }

    private static function sender(string $email, bool $spam, int $delta): void
    {
        $db = Database::get();
        $col = $spam ? 'spam' : 'ham';
        $db->query("INSERT INTO #__spam_senders (email, spam, ham, updated_at) VALUES (:e, :s, :h, :d)
            ON DUPLICATE KEY UPDATE {$col} = GREATEST({$col} + :x, 0), updated_at = VALUES(updated_at)",
            ['e' => mb_substr($email, 0, 254), 's' => $spam ? max(0, $delta) : 0, 'h' => $spam ? 0 : max(0, $delta), 'd' => $db->now(), 'x' => $delta]);
    }

    /**
     * Wahrscheinlichkeit für Spam (0…1) aus Wortstatistik (Robinson/Fisher).
     * @param list<string> $tokens
     * @param array<string, array{spam: int, ham: int}> $stats
     */
    public static function score(array $tokens, array $stats, int $nSpam, int $nHam): float
    {
        if ($nSpam <= 0 || $nHam <= 0) {
            return 0.5;
        }
        $probs = [];
        foreach ($tokens as $t) {
            if (!isset($stats[$t])) {
                continue;
            }
            $s = min(1.0, $stats[$t]['spam'] / $nSpam);
            $h = min(1.0, $stats[$t]['ham'] / $nHam);
            $n = $stats[$t]['spam'] + $stats[$t]['ham'];
            if ($n === 0) {
                continue;
            }
            $p = $s / ($s + $h);
            $f = (0.5 + $n * $p) / (1 + $n); // Robinson: Stärke 1, Vorannahme 0,5
            $probs[] = max(0.0001, min(0.9999, $f));
        }
        if (!$probs) {
            return 0.5;
        }
        usort($probs, static fn ($a, $b) => abs($b - 0.5) <=> abs($a - 0.5));
        $probs = array_slice($probs, 0, self::INTERESTING);
        $n = count($probs);
        $lnS = 0.0;
        $lnH = 0.0;
        foreach ($probs as $p) {
            $lnS += log(1 - $p);
            $lnH += log($p);
        }
        $S = 1 - self::chi2Q(-2 * $lnS, 2 * $n);
        $H = 1 - self::chi2Q(-2 * $lnH, 2 * $n);
        return (1 + $S - $H) / 2;
    }

    /** Obere Wahrscheinlichkeit der Chi-Quadrat-Verteilung (gerade Freiheitsgrade). */
    private static function chi2Q(float $x2, int $v): float
    {
        $m = $x2 / 2;
        $sum = $term = exp(-$m);
        for ($i = 1; $i < intdiv($v, 2); $i++) {
            $term *= $m / $i;
            $sum += $term;
        }
        return min($sum, 1.0);
    }

    /**
     * Urteil für eine Nachricht: 'spam', 'ham' (sicher erwünscht) oder null (keine Aussage).
     * @param array<string, true> $own
     */
    public static function verdict(array $m, array $own): array
    {
        $db = Database::get();
        $email = strtolower((string) ($m['from_email'] ?? ''));
        if ($email === '' || isset($own[$email])) {
            return ['verdict' => null, 'reason' => 'own'];
        }
        $snd = $db->one('SELECT spam, ham FROM #__spam_senders WHERE email = :e', ['e' => $email]);
        if ($snd && (int) $snd['ham'] > 0) {
            return ['verdict' => 'ham', 'reason' => 'sender'];
        }
        if ((int) $db->value('SELECT sent_count FROM #__contacts WHERE email = :e', ['e' => $email]) > 0) {
            return ['verdict' => 'ham', 'reason' => 'contact'];
        }
        if ($snd && (int) $snd['spam'] > 0) {
            return ['verdict' => 'spam', 'reason' => 'sender'];
        }
        $nSpam = (int) Settings::get('spam_trained_spam', 0);
        $nHam = (int) Settings::get('spam_trained_ham', 0);
        if ($nSpam < self::MIN_TRAINING || $nHam < self::MIN_TRAINING) {
            return ['verdict' => null, 'reason' => 'untrained'];
        }
        $tokens = self::tokens($m);
        $stats = [];
        foreach (array_chunk($tokens, 200) as $chunk) {
            [$in, $p] = $db->in($chunk, 'tk');
            foreach ($db->all("SELECT token, spam, ham FROM #__spam_tokens WHERE token IN {$in}", $p) as $r) {
                $stats[(string) $r['token']] = ['spam' => (int) $r['spam'], 'ham' => (int) $r['ham']];
            }
        }
        $score = self::score($tokens, $stats, $nSpam, $nHam);
        return ['verdict' => $score >= self::THRESHOLD ? 'spam' : null, 'reason' => 'content', 'score' => round($score, 4)];
    }

    /**
     * Neue Post im Posteingang prüfen und Spam verschieben (nach den Filterregeln).
     * @param list<int> $ids
     */
    public static function apply(array $ids, ?MailService $svc = null): int
    {
        if (!$ids || !self::enabled()) {
            return 0;
        }
        $db = Database::get();
        [$in, $params] = $db->in(array_values(array_unique(array_map('intval', $ids))), 'm');
        $rows = $db->all("SELECT m.id, m.message_id, m.from_email, m.from_name, m.subject, m.snippet, m.list_id, m.has_attachments, m.is_newsletter, m.sent_at
            FROM #__messages m JOIN #__folders f ON f.id = m.folder_id WHERE m.id IN {$in} AND f.role = 'inbox'", $params);
        if (!$rows) {
            return 0;
        }
        $own = Sync::ownAddresses();
        $spam = [];
        foreach ($rows as $m) {
            if (self::verdict($m, $own)['verdict'] === 'spam') {
                $spam[] = (int) $m['id'];
            }
        }
        if (!$spam) {
            return 0;
        }
        $svc ??= new MailService();
        try {
            $svc->setFlag($spam, 'seen', true);
            try {
                $svc->setKeyword($spam, '$Junk', true); // Standard-Schlüsselwort, das auch andere Mailprogramme verstehen
            } catch (\Throwable) {
                // Server ohne eigene Schlüsselwörter: kein Problem
            }
            $n = $svc->moveToRole($spam, 'junk');
            Settings::set('spam_auto_count', (int) Settings::get('spam_auto_count', 0) + $n);
            Settings::set('spam_auto_last', $db->now());
            return $n;
        } catch (\Throwable $e) {
            Log::warning('Spamfilter: ' . $e->getMessage());
            return 0;
        }
    }

    /** @return array{spam: int, ham: int, senders_spam: int, senders_ham: int, auto: int, last: ?string, active: bool} */
    public static function stats(): array
    {
        $db = Database::get();
        $spam = (int) Settings::get('spam_trained_spam', 0);
        $ham = (int) Settings::get('spam_trained_ham', 0);
        return [
            'spam' => $spam,
            'ham' => $ham,
            'senders_spam' => (int) $db->value('SELECT COUNT(*) FROM #__spam_senders WHERE spam > 0 AND ham = 0'),
            'senders_ham' => (int) $db->value('SELECT COUNT(*) FROM #__spam_senders WHERE ham > 0'),
            'auto' => (int) Settings::get('spam_auto_count', 0),
            'last' => Settings::get('spam_auto_last') ?: null,
            'active' => $spam >= self::MIN_TRAINING && $ham >= self::MIN_TRAINING,
        ];
    }

    public static function reset(): void
    {
        $db = Database::get();
        $db->exec('DELETE FROM #__spam_tokens');
        $db->exec('DELETE FROM #__spam_senders');
        $db->exec('DELETE FROM #__spam_trained');
        foreach (['spam_trained_spam', 'spam_trained_ham', 'spam_auto_count', 'spam_auto_last'] as $k) {
            Settings::set($k, null);
        }
    }
}
