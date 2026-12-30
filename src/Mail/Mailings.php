<?php
declare(strict_types=1);

namespace App\Mail;

use App\Contacts\AddressBook;
use App\Contacts\VcardDoc;
use App\Core\Audit;
use App\Core\Database;
use App\Core\Log;
use App\Core\Settings;
use App\Mail\Mime\AddressParser;

/**
 * Serienmails: Betreff und Text mit Platzhaltern wie {Vorname} oder {Vorname|zusammen} (mit Ersatztext),
 * je Empfänger eine eigene Mail. Versendet wird gedrosselt (höchstens per_hour Mails pro Stunde) über den
 * normalen Versandweg – vom geöffneten Browser und vom Cronjob aus. Gestartet wird nur ausdrücklich durch den Nutzer.
 */
final class Mailings
{
    public const MAX_RECIPIENTS = 2000;
    private const STANDARD_VARS = ['email', 'e-mail', 'vorname', 'nachname', 'name', 'firma', 'anrede'];

    /**
     * Empfänger aus Adressbuch-Einträgen (erste Adresse je Eintrag).
     * @return list<array{email: string, name: string, vars: array<string, string>}>
     */
    public static function fromCards(array $ids): array
    {
        $out = [];
        foreach (array_slice(array_values(array_unique(array_map('intval', $ids))), 0, self::MAX_RECIPIENTS) as $id) {
            $row = AddressBook::find($id);
            if ($row === null) {
                continue;
            }
            $f = VcardDoc::parse($row['vcard'])->fields();
            $email = $f['emails'][0]['value'] ?? '';
            if ($email === '') {
                continue;
            }
            $out[] = ['email' => $email, 'name' => $f['fn'], 'vars' => [
                'vorname' => $f['given'], 'nachname' => $f['family'], 'name' => $f['fn'], 'firma' => $f['org'],
            ]];
        }
        return $out;
    }

    /**
     * Empfänger aus einer eingefügten Liste: eine Adresse je Zeile („Name <adresse>“ geht auch)
     * oder CSV mit Kopfzeile (Trennzeichen ; , oder Tab). Jede Spalte wird zum Platzhalter.
     * @return list<array{email: string, name: string, vars: array<string, string>}>
     */
    public static function fromText(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", trim(preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? ''));
        if ($text === '') {
            return [];
        }
        $lines = array_values(array_filter(explode("\n", $text), static fn ($l) => trim($l) !== ''));
        $first = $lines[0];
        $sep = null;
        foreach (["\t", ';', ','] as $s) {
            if (substr_count($first, $s) > 0) {
                $sep = $s;
                break;
            }
        }
        $out = [];
        $header = $sep !== null ? array_map(static fn ($h) => mb_strtolower(trim($h)), str_getcsv($first, $sep, '"', '')) : [];
        $emailCol = null;
        foreach ($header as $i => $h) {
            if (in_array($h, ['email', 'e-mail', 'mail', 'e-mail-adresse', 'emailadresse', 'adresse'], true)) {
                $emailCol = $i;
                break;
            }
        }
        if ($sep !== null && $emailCol !== null) {
            foreach (array_slice($lines, 1) as $line) {
                $cells = str_getcsv($line, $sep, '"', '');
                $email = trim((string) ($cells[$emailCol] ?? ''));
                $vars = [];
                foreach ($header as $i => $h) {
                    if ($h !== '') {
                        $vars[$h] = trim((string) ($cells[$i] ?? ''));
                    }
                }
                $name = trim(($vars['vorname'] ?? '') . ' ' . ($vars['nachname'] ?? '')) ?: ($vars['name'] ?? '');
                $out[] = ['email' => $email, 'name' => $name, 'vars' => $vars];
            }
            return $out;
        }
        // Keine Kopfzeile: Adressen, getrennt durch Zeilen, Kommas oder Semikolons
        foreach (AddressParser::parse(str_replace(["\n", ';'], ',', $text)) as $a) {
            $out[] = ['email' => $a['email'], 'name' => $a['name'] ?? '', 'vars' => ['name' => $a['name'] ?? '']];
        }
        return $out;
    }

    /**
     * Prüft und bereinigt Empfänger: ungültige und doppelte Adressen fallen heraus.
     * @return array{items: list<array>, invalid: list<string>, duplicates: int}
     */
    public static function clean(array $rcpts): array
    {
        $seen = [];
        $items = [];
        $invalid = [];
        $dups = 0;
        foreach ($rcpts as $r) {
            $email = trim((string) ($r['email'] ?? ''));
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                if ($email !== '') {
                    $invalid[] = mb_substr($email, 0, 100);
                }
                continue;
            }
            $key = mb_strtolower($email);
            if (isset($seen[$key])) {
                $dups++;
                continue;
            }
            $seen[$key] = true;
            $vars = [];
            foreach ((array) ($r['vars'] ?? []) as $k => $v) {
                $vars[mb_strtolower(trim((string) $k))] = mb_substr(trim((string) $v), 0, 500);
            }
            $vars['email'] = $email;
            $vars['e-mail'] = $email;
            $vars['name'] ??= (string) ($r['name'] ?? '');
            $items[] = ['email' => $email, 'name' => mb_substr((string) ($r['name'] ?? ''), 0, 255), 'vars' => $vars];
        }
        return ['items' => array_slice($items, 0, self::MAX_RECIPIENTS), 'invalid' => array_slice($invalid, 0, 20), 'duplicates' => $dups];
    }

    /** Ersetzt {Platzhalter} und {Platzhalter|Ersatztext}. Unbekannte ohne Ersatztext werden leer. */
    /** Englische Namen der Standard-Platzhalter (für die englische Oberfläche) */
    private const ALIASES = ['firstname' => 'vorname', 'first name' => 'vorname', 'lastname' => 'nachname', 'last name' => 'nachname',
        'company' => 'firma', 'email' => 'e-mail', 'mail' => 'e-mail'];

    /** Platzhalter-Name → Schlüssel in den Empfänger-Werten (kleingeschrieben, englische Namen übersetzt) */
    public static function key(string $name): string
    {
        $k = mb_strtolower(trim($name));
        return self::ALIASES[$k] ?? $k;
    }

    public static function render(string $tpl, array $vars): string
    {
        return (string) preg_replace_callback('/\{([^{}|\n]{1,60})(?:\|([^{}\n]{0,200}))?\}/u', static function ($m) use ($vars) {
            $k = mb_strtolower(trim($m[1]));
            $v = trim((string) ($vars[$k] ?? $vars[self::key($k)] ?? ''));
            return $v !== '' ? $v : (string) ($m[2] ?? '');
        }, $tpl);
    }

    /** @return list<string> Namen der Platzhalter im Text (kleingeschrieben) */
    public static function placeholders(string $tpl): array
    {
        preg_match_all('/\{([^{}|\n]{1,60})(\|[^{}\n]{0,200})?\}/u', $tpl, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $x) {
            $out[self::key($x[1])] = isset($x[2]) && $x[2] !== '';
        }
        // nur Platzhalter ohne Ersatztext – nur dort fehlt sonst etwas
        return array_keys(array_filter($out, static fn ($hasDefault) => !$hasDefault));
    }

    /**
     * Vorschau: die ersten Mails fertig eingesetzt und Hinweise auf fehlende Werte.
     * @return array{count: int, invalid: list<string>, duplicates: int, previews: list<array>, missing: array<string, int>}
     */
    public static function preview(string $subject, string $body, array $rcpts): array
    {
        $c = self::clean($rcpts);
        $need = array_unique(array_merge(self::placeholders($subject), self::placeholders($body)));
        $missing = [];
        foreach ($c['items'] as $r) {
            foreach ($need as $k) {
                if (trim((string) ($r['vars'][$k] ?? '')) === '') {
                    $missing[$k] = ($missing[$k] ?? 0) + 1;
                }
            }
        }
        $previews = [];
        foreach (array_slice($c['items'], 0, 3) as $r) {
            $previews[] = ['to' => $r['email'], 'name' => $r['name'], 'subject' => self::render($subject, $r['vars']), 'html' => TextToHtml::convert(self::render($body, $r['vars']))];
        }
        return ['count' => count($c['items']), 'invalid' => $c['invalid'], 'duplicates' => $c['duplicates'], 'previews' => $previews, 'missing' => $missing];
    }

    /** Legt eine Serienmail an und startet sie. */
    public static function start(int $accountId, ?string $fromEmail, string $subject, string $body, array $rcpts, int $perHour): int
    {
        $db = Database::get();
        Accounts::findOrFail($accountId);
        $subject = trim($subject);
        if ($subject === '' || trim($body) === '') {
            throw new \InvalidArgumentException('Bitte Betreff und Text eingeben.');
        }
        $c = self::clean($rcpts);
        if (!$c['items']) {
            throw new \InvalidArgumentException('Keine gültigen Empfänger.');
        }
        $perHour = max(10, min(1000, $perHour));
        $id = $db->insert('mailings', [
            'account_id' => $accountId,
            'from_email' => $fromEmail !== null && $fromEmail !== '' ? mb_substr($fromEmail, 0, 320) : null,
            'subject' => mb_substr($subject, 0, 998),
            'body_text' => $body,
            'per_hour' => $perHour,
            'status' => 'sending',
            'total' => count($c['items']),
            'created_at' => $db->now(),
        ]);
        foreach ($c['items'] as $r) {
            $db->insert('mailing_recipients', ['mailing_id' => $id, 'email' => $r['email'], 'name' => $r['name'], 'vars' => json_encode($r['vars'], JSON_UNESCAPED_UNICODE)]);
        }
        Settings::set('mailings_used', 1);
        Audit::log('mailing.start', ['id' => $id, 'count' => count($c['items']), 'subject' => $subject]);
        return $id;
    }

    public static function find(int $id): ?array
    {
        return Database::get()->one('SELECT * FROM #__mailings WHERE id = :id', ['id' => $id]);
    }

    public static function toPublic(array $m, bool $withRecipients = false): array
    {
        $out = [
            'id' => (int) $m['id'],
            'account_id' => (int) $m['account_id'],
            'subject' => $m['subject'],
            'status' => $m['status'],
            'per_hour' => (int) $m['per_hour'],
            'total' => (int) $m['total'],
            'sent' => (int) $m['sent'],
            'failed' => (int) $m['failed'],
            'last_error' => $m['last_error'],
            'created_at' => MailService::iso($m['created_at']),
            'finished_at' => MailService::iso($m['finished_at']),
        ];
        if ($withRecipients) {
            $out['body'] = $m['body_text'];
            $out['recipients'] = array_map(static fn ($r) => [
                'email' => $r['email'], 'name' => $r['name'], 'status' => $r['status'], 'error' => $r['error'], 'sent_at' => MailService::iso($r['sent_at']),
            ], Database::get()->all('SELECT email, name, status, error, sent_at FROM #__mailing_recipients WHERE mailing_id = :m ORDER BY id LIMIT 2000', ['m' => (int) $m['id']]));
        }
        return $out;
    }

    /** @return list<array> */
    public static function list(): array
    {
        return array_map([self::class, 'toPublic'], Database::get()->all('SELECT * FROM #__mailings ORDER BY id DESC LIMIT 50'));
    }

    public static function setStatus(int $id, string $status): void
    {
        $db = Database::get();
        $m = self::find($id) ?? throw new \InvalidArgumentException('Serienmail nicht gefunden.');
        $allowed = ['pause' => ['sending'], 'resume' => ['paused'], 'cancel' => ['sending', 'paused']];
        $to = ['pause' => 'paused', 'resume' => 'sending', 'cancel' => 'cancelled'];
        if (!isset($allowed[$status]) || !in_array($m['status'], $allowed[$status], true)) {
            throw new \InvalidArgumentException('Das geht in diesem Zustand nicht.');
        }
        $db->update('mailings', ['status' => $to[$status], 'last_error' => $status === 'resume' ? null : $m['last_error'],
            'finished_at' => $status === 'cancel' ? $db->now() : null], 'id = :id', ['id' => $id]);
        Audit::log('mailing.' . $status, ['id' => $id]);
    }

    /**
     * Versendet, was die Drosselung gerade erlaubt. Vom Browser (solange die Serienmail offen ist) und vom Cron.
     * @return int gesendete Mails
     */
    public static function process(float $deadline, ?int $onlyId = null): int
    {
        $db = Database::get();
        if (!(int) Settings::get('mailings_used', 0)) {
            return 0;
        }
        $sent = 0;
        // Hängengebliebene („sending“ seit über 10 Minuten, etwa nach einem Abbruch): nicht erneut senden, sondern als unklar melden
        $db->query("UPDATE #__mailing_recipients SET status = 'failed', error = :e WHERE status = 'sending' AND sent_at < :old", [
            'e' => 'Versand wurde unterbrochen – die Mail ist möglicherweise trotzdem angekommen.',
            'old' => gmdate('Y-m-d H:i:s', time() - 600),
        ]);
        $rows = $db->all("SELECT * FROM #__mailings WHERE status = 'sending'" . ($onlyId !== null ? ' AND id = :id' : '') . ' ORDER BY id', $onlyId !== null ? ['id' => $onlyId] : []);
        foreach ($rows as $m) {
            $id = (int) $m['id'];
            $perHour = max(1, (int) $m['per_hour']);
            $hourCount = (int) $db->value("SELECT COUNT(*) FROM #__mailing_recipients WHERE status = 'sent' AND sent_at > :h", ['h' => gmdate('Y-m-d H:i:s', time() - 3600)]);
            $last = $m['last_sent_at'] ? (int) strtotime($m['last_sent_at'] . ' UTC') : 0;
            // Gleichmäßig verteilen: so viele, wie seit der letzten Mail „fällig“ sind (höchstens 20 auf einmal)
            $budget = $last === 0 ? 1 : (int) floor((time() - $last) * $perHour / 3600);
            $budget = min($budget, 20, $perHour - $hourCount);
            $fails = 0;
            while ($budget-- > 0 && microtime(true) < $deadline) {
                $r = $db->one("SELECT * FROM #__mailing_recipients WHERE mailing_id = :m AND status = 'pending' ORDER BY id LIMIT 1", ['m' => $id]);
                if ($r === null) {
                    break;
                }
                // Atomar übernehmen – parallel laufende Aufrufe senden nie doppelt
                if ($db->query("UPDATE #__mailing_recipients SET status = 'sending', sent_at = :n WHERE id = :id AND status = 'pending'", ['n' => $db->now(), 'id' => (int) $r['id']])->rowCount() !== 1) {
                    continue;
                }
                try {
                    $msgId = self::sendOne($m, $r);
                    $db->update('mailing_recipients', ['status' => 'sent', 'sent_at' => $db->now(), 'message_id' => $msgId, 'error' => null], 'id = :id', ['id' => (int) $r['id']]);
                    $db->query('UPDATE #__mailings SET sent = sent + 1, last_sent_at = :n WHERE id = :id', ['n' => $db->now(), 'id' => $id]);
                    $sent++;
                    $fails = 0;
                } catch (\Throwable $e) {
                    $msg = mb_substr($e->getMessage(), 0, 500);
                    $db->update('mailing_recipients', ['status' => 'failed', 'error' => $msg], 'id = :id', ['id' => (int) $r['id']]);
                    $db->query('UPDATE #__mailings SET failed = failed + 1, last_error = :e, last_sent_at = :n WHERE id = :id', ['e' => $msg, 'n' => $db->now(), 'id' => $id]);
                    Log::warning("Serienmail {$id}: " . $msg);
                    // Dreimal hintereinander gescheitert (z. B. Versandgrenze des Anbieters): anhalten statt weiterzuprobieren
                    if (++$fails >= 3) {
                        $db->update('mailings', ['status' => 'paused', 'last_error' => 'Angehalten nach drei Fehlern in Folge: ' . $msg], 'id = :id', ['id' => $id]);
                        break;
                    }
                }
            }
            $db->query("UPDATE #__mailings SET sent = (SELECT COUNT(*) FROM #__mailing_recipients WHERE mailing_id = :a AND status = 'sent'),
                failed = (SELECT COUNT(*) FROM #__mailing_recipients WHERE mailing_id = :b AND status = 'failed') WHERE id = :c", ['a' => $id, 'b' => $id, 'c' => $id]);
            $left = (int) $db->value("SELECT COUNT(*) FROM #__mailing_recipients WHERE mailing_id = :m AND status IN ('pending', 'sending')", ['m' => $id]);
            if ($left === 0) {
                $db->query("UPDATE #__mailings SET status = 'done', finished_at = :n WHERE id = :id AND status = 'sending'", ['n' => $db->now(), 'id' => $id]);
            }
        }
        return $sent;
    }

    /** Eine Mail über den normalen Versandweg (Signatur, Gesendet-Ordner, Protokoll). */
    private static function sendOne(array $m, array $r): ?string
    {
        $vars = json_decode((string) $r['vars'], true) ?: [];
        $draftId = Drafts::create([
            'account_id' => (int) $m['account_id'],
            'to' => [['name' => (string) $r['name'], 'email' => (string) $r['email']]],
            'subject' => self::render((string) $m['subject'], $vars),
            'body_html' => TextToHtml::convert(self::render((string) $m['body_text'], $vars)),
        ], 'user');
        $db = Database::get();
        if (!empty($m['from_email'])) {
            $db->update('drafts', ['from_email' => $m['from_email']], 'id = :id', ['id' => $draftId]);
        }
        try {
            Drafts::send($draftId, 'serienmail');
        } catch (\Throwable $e) {
            try {
                Drafts::delete($draftId);
            } catch (\Throwable) {
            }
            throw $e;
        }
        return Drafts::find($draftId)['sent_message_id'] ?? null;
    }
}
