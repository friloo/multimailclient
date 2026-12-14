<?php
declare(strict_types=1);

namespace App\Mail;

use App\Calendar\Calendar;
use App\Core\Audit;
use App\Core\Database;
use App\Core\Log;
use App\Mail\Mime\AddressParser;

/**
 * Automatische Antworten je Postfach – verschickt von MultiMailClient selbst (Cron bzw. Hintergrundaufgaben),
 * also auch bei Anbietern ohne Sieve-Abwesenheitsnotiz.
 *
 * Schutz vor Antwortschleifen und Spam (RFC 3834): nur neue Nachrichten seit dem Einschalten, nie auf automatisch
 * erzeugte Mails, Newsletter, Mailinglisten, Spam oder eigene Adressen, je Absender höchstens einmal in N Tagen und
 * insgesamt höchstens MAX_PER_HOUR Antworten je Stunde und Postfach.
 */
final class AutoReply
{
    public const MAX_PER_HOUR = 30;
    /** Nur auf Nachrichten antworten, die höchstens so alt sind (falls der Cron länger nicht lief). */
    private const MAX_AGE = 3 * 86400;
    private const DEFAULT_SUBJECT = 'Automatische Antwort: {betreff}';

    /** Konfiguration eines Postfachs (mit Vorgaben, falls noch nie gespeichert). */
    public static function config(int $accountId): array
    {
        $r = Database::get()->one('SELECT * FROM #__auto_replies WHERE account_id = :a', ['a' => $accountId]);
        return $r ?? [
            'account_id' => $accountId, 'enabled' => 0, 'subject' => self::DEFAULT_SUBJECT, 'body' => '',
            'start_at' => null, 'end_at' => null, 'start_date' => '', 'end_date' => '', 'days' => 4,
            'only_known' => 0, 'only_direct' => 1, 'enabled_at' => null, 'updated_at' => null,
        ];
    }

    public static function toPublic(array $c): array
    {
        $now = gmdate('Y-m-d H:i:s');
        $state = 'off';
        if ((int) $c['enabled']) {
            $state = 'active';
            if ($c['start_at'] !== null && $c['start_at'] > $now) {
                $state = 'scheduled';
            } elseif ($c['end_at'] !== null && $c['end_at'] <= $now) {
                $state = 'ended';
            }
        }
        $db = Database::get();
        $log = $db->all(
            "SELECT address, subject, status, reason, created_at FROM #__auto_reply_log
             WHERE account_id = :a AND status IN ('sent', 'failed') ORDER BY id DESC LIMIT 10",
            ['a' => (int) $c['account_id']]
        );
        return [
            'enabled' => (bool) $c['enabled'],
            'state' => $state,
            'subject' => (string) $c['subject'],
            'body' => (string) ($c['body'] ?? ''),
            'start' => (string) $c['start_date'],
            'end' => (string) $c['end_date'],
            'days' => (int) $c['days'],
            'only_known' => (bool) $c['only_known'],
            'only_direct' => (bool) $c['only_direct'],
            'enabled_at' => MailService::iso($c['enabled_at']),
            'sent_count' => (int) $db->value(
                "SELECT COUNT(*) FROM #__auto_reply_log WHERE account_id = :a AND status = 'sent' AND created_at >= :s",
                ['a' => (int) $c['account_id'], 's' => (string) ($c['enabled_at'] ?? '9999-12-31')]
            ),
            'recent' => array_map(static fn ($l) => [
                'address' => $l['address'], 'subject' => $l['subject'], 'status' => $l['status'],
                'reason' => $l['reason'], 'at' => MailService::iso($l['created_at']),
            ], $log),
        ];
    }

    /** Speichern. Beim Einschalten zählt nur Post, die ab jetzt eintrifft. */
    public static function save(array $account, array $in, string $actor): array
    {
        $accountId = (int) $account['id'];
        $old = self::config($accountId);
        $enabled = filter_var($in['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $subject = trim(preg_replace('/[\r\n\t]+/', ' ', (string) ($in['subject'] ?? '')) ?? '');
        $body = trim(str_replace("\r\n", "\n", (string) ($in['body'] ?? '')));
        if ($subject === '') {
            $subject = self::DEFAULT_SUBJECT;
        }
        if (mb_strlen($subject) > 300) {
            throw new \InvalidArgumentException('Der Betreff ist zu lang (höchstens 300 Zeichen).');
        }
        if (mb_strlen($body) > 20000) {
            throw new \InvalidArgumentException('Der Text ist zu lang.');
        }
        if ($enabled && $body === '') {
            throw new \InvalidArgumentException('Bitte einen Antworttext eingeben.');
        }
        $startDate = self::date((string) ($in['start'] ?? ''), 'Beginn');
        $endDate = self::date((string) ($in['end'] ?? ''), 'Ende');
        if ($startDate !== '' && $endDate !== '' && $endDate < $startDate) {
            throw new \InvalidArgumentException('Das Ende liegt vor dem Beginn.');
        }
        $tz = new \DateTimeZone(Calendar::timezone());
        $utc = new \DateTimeZone('UTC');
        $startAt = $startDate !== '' ? (new \DateTimeImmutable($startDate . ' 00:00:00', $tz))->setTimezone($utc)->format('Y-m-d H:i:s') : null;
        // „bis einschließlich“: Ende des Tages
        $endAt = $endDate !== '' ? (new \DateTimeImmutable($endDate . ' 00:00:00', $tz))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s') : null;
        if ($enabled && $endAt !== null && $endAt <= gmdate('Y-m-d H:i:s')) {
            throw new \InvalidArgumentException('Der Zeitraum ist bereits vorbei.');
        }
        $days = max(1, min(30, (int) ($in['days'] ?? 4)));

        $db = Database::get();
        $now = $db->now();
        $row = [
            'enabled' => $enabled ? 1 : 0,
            'subject' => $subject,
            'body' => $body,
            'start_at' => $startAt,
            'end_at' => $endAt,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'days' => $days,
            'only_known' => filter_var($in['only_known'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            'only_direct' => filter_var($in['only_direct'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            // Beim (Wieder-)Einschalten neu setzen, damit ältere Post keine Antwort bekommt.
            'enabled_at' => $enabled ? ((int) $old['enabled'] && $old['enabled_at'] !== null ? $old['enabled_at'] : $now) : null,
            'updated_at' => $now,
        ];
        if ($old['updated_at'] === null) {
            $db->insert('auto_replies', ['account_id' => $accountId] + $row);
        } else {
            $db->update('auto_replies', $row, 'account_id = :a', ['a' => $accountId]);
        }
        if ((bool) $old['enabled'] !== $enabled || $enabled) {
            Audit::log($enabled ? 'auto_reply.enabled' : 'auto_reply.disabled', [
                'account' => $account['email'], 'start' => $startDate ?: null, 'end' => $endDate ?: null,
            ], $actor);
        }
        return self::toPublic(self::config($accountId));
    }

    private static function date(string $v, string $label): string
    {
        $v = trim($v);
        if ($v === '') {
            return '';
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        if ($d === false || $d->format('Y-m-d') !== $v) {
            throw new \InvalidArgumentException("{$label}: ungültiges Datum.");
        }
        return $v;
    }

    // ------------------------------------------------------------------ Erkennung

    /**
     * Ist die Nachricht automatisch erzeugt (oder bittet sie darum, nicht automatisch zu antworten)?
     * $h: Kopfzeilen wie HeaderDecoder::parseBlock() sie liefert (Name klein → Liste von Werten).
     */
    public static function isAutomatedHeaders(array $h): bool
    {
        $get = static fn (string $n): string => strtolower(trim((string) ($h[$n][0] ?? '')));
        $auto = $get('auto-submitted');
        if ($auto !== '' && $auto !== 'no') {
            return true;
        }
        if (in_array($get('precedence'), ['bulk', 'list', 'junk'], true)) {
            return true;
        }
        $suppress = $get('x-auto-response-suppress');
        if ($suppress !== '' && preg_match('/\b(all|oof|autoreply)\b/', $suppress)) {
            return true;
        }
        if (isset($h['return-path']) && preg_match('/^<\s*>$/', $get('return-path'))) {
            return true; // Unzustellbarkeits- und Empfangsbestätigungen
        }
        foreach (['x-autoreply', 'x-autorespond', 'x-autoresponder', 'x-mailer-autoreply'] as $n) {
            if (isset($h[$n])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Soll auf diese Nachricht geantwortet werden? Gibt null (ja) oder einen Grund (nein) zurück.
     *
     * @param array<string, true> $own eigene Adressen (alle Konten), klein geschrieben
     * @param array<string, true> $accountOwn Adressen dieses Kontos (Hauptadresse und Aliase)
     */
    public static function skipReason(array $msg, array $cfg, array $own, array $accountOwn, bool $isKnown, int $recentToSender): ?string
    {
        $from = strtolower((string) $msg['from_email']);
        if ($from === '' || !AddressParser::isValidEmail($from)) {
            return 'kein Absender';
        }
        if (isset($own[$from])) {
            return 'eigene Adresse';
        }
        if ((int) ($msg['auto_submitted'] ?? 0)) {
            return 'automatisch erzeugt';
        }
        if ((int) ($msg['is_newsletter'] ?? 0) || !empty($msg['list_id'])) {
            return 'Newsletter oder Mailingliste';
        }
        if (Contacts::isAutomated($from) || preg_match('/^(no-?reply|noreply|do-?not-?reply|bounce|mailer-daemon|postmaster)/i', $from)) {
            return 'automatischer Absender';
        }
        if ((int) $cfg['only_direct']) {
            $direct = false;
            foreach (['to_list', 'cc_list'] as $k) {
                foreach (json_decode((string) ($msg[$k] ?? '[]'), true) ?: [] as $a) {
                    if (isset($accountOwn[strtolower((string) ($a['email'] ?? ''))])) {
                        $direct = true;
                    }
                }
            }
            if (!$direct) {
                return 'nicht direkt adressiert';
            }
        }
        if ((int) $cfg['only_known'] && !$isKnown) {
            return 'unbekannter Absender';
        }
        if ($recentToSender > 0) {
            return 'bereits geantwortet';
        }
        return null;
    }

    /** Betreff aus der Vorlage; {betreff} wird durch den Betreff der eingegangenen Nachricht ersetzt. */
    public static function subjectFor(string $template, string $original): string
    {
        $original = trim($original) !== '' ? trim($original) : '(ohne Betreff)';
        $s = str_ireplace('{betreff}', $original, $template !== '' ? $template : self::DEFAULT_SUBJECT);
        return mb_substr(trim(preg_replace('/\s+/', ' ', $s) ?? $s), 0, 500);
    }

    // ------------------------------------------------------------------ Versand

    /** Fällige Antworten verschicken. Gibt die Zahl der versandten Antworten zurück. */
    public static function run(float $deadline): int
    {
        $db = Database::get();
        $configs = $db->all('SELECT * FROM #__auto_replies WHERE enabled = 1');
        if (!$configs) {
            return 0;
        }
        $own = Sync::ownAddresses();
        $now = time();
        $nowSql = gmdate('Y-m-d H:i:s', $now);
        $sent = 0;
        foreach ($configs as $cfg) {
            if (microtime(true) > $deadline) {
                break;
            }
            if (($cfg['start_at'] !== null && $cfg['start_at'] > $nowSql) || ($cfg['end_at'] !== null && $cfg['end_at'] <= $nowSql)) {
                continue;
            }
            $account = Accounts::find((int) $cfg['account_id']);
            if ($account === null || !(int) $account['enabled']) {
                continue;
            }
            $since = max((string) $cfg['enabled_at'], (string) ($cfg['start_at'] ?? ''), gmdate('Y-m-d H:i:s', $now - self::MAX_AGE));
            $msgs = $db->all(
                "SELECT m.* FROM #__messages m JOIN #__folders f ON f.id = m.folder_id
                 WHERE m.account_id = :a AND m.received_at >= :s AND m.is_draft = 0
                   AND (f.role IS NULL OR f.role NOT IN ('junk', 'trash', 'sent', 'drafts'))
                   AND NOT EXISTS (SELECT 1 FROM #__auto_reply_log l WHERE l.account_id = m.account_id
                        AND l.msg_ref = COALESCE(NULLIF(m.message_id, ''), CONCAT('#', m.id)))
                 ORDER BY m.received_at ASC LIMIT 25",
                ['a' => (int) $account['id'], 's' => $since]
            );
            $accountOwn = Calendar::ownAddresses($account);
            foreach ($msgs as $m) {
                if (microtime(true) > $deadline) {
                    break 2;
                }
                $sent += self::handle($account, $cfg, $m, $own, $accountOwn) ? 1 : 0;
            }
        }
        return $sent;
    }

    private static function handle(array $account, array $cfg, array $m, array $own, array $accountOwn): bool
    {
        $db = Database::get();
        $accountId = (int) $account['id'];
        $ref = mb_substr(($m['message_id'] ?? '') !== '' ? (string) $m['message_id'] : '#' . $m['id'], 0, 255);
        $from = strtolower((string) $m['from_email']);
        // Antwortadresse: Reply-To, sonst Absender
        $target = ['name' => (string) $m['from_name'], 'email' => $from];
        foreach (json_decode((string) ($m['reply_to'] ?? '[]'), true) ?: [] as $r) {
            $e = strtolower((string) ($r['email'] ?? ''));
            if ($e !== '' && AddressParser::isValidEmail($e) && !isset($own[$e]) && !Contacts::isAutomated($e)) {
                $target = ['name' => (string) ($r['name'] ?? ''), 'email' => $e];
                break;
            }
        }
        // Eintrag zuerst anlegen: verhindert doppelte Antworten, wenn Cron und Browser gleichzeitig laufen.
        $now = $db->now();
        $claimed = $db->query(
            'INSERT IGNORE INTO #__auto_reply_log (account_id, msg_ref, message_id, address, subject, status, created_at)
             VALUES (:a, :r, :m, :e, :s, :st, :c)',
            ['a' => $accountId, 'r' => $ref, 'm' => (int) $m['id'], 'e' => mb_substr($target['email'], 0, 255),
             's' => mb_substr((string) $m['subject'], 0, 500), 'st' => 'pending', 'c' => $now]
        )->rowCount() === 1;
        if (!$claimed) {
            return false;
        }
        $logId = (int) $db->value('SELECT id FROM #__auto_reply_log WHERE account_id = :a AND msg_ref = :r', ['a' => $accountId, 'r' => $ref]);
        $finish = static fn (string $status, string $reason = '') => $db->update(
            'auto_reply_log', ['status' => $status, 'reason' => mb_substr($reason, 0, 255)], 'id = :id', ['id' => $logId]
        );
        try {
            return self::decideAndSend($account, $cfg, $m, $own, $accountOwn, $target, $from, $finish);
        } catch (\Throwable $e) {
            $finish('failed', $e->getMessage());
            Log::exception($e, 'Automatische Antwort');
            return false;
        }
    }

    private static function decideAndSend(array $account, array $cfg, array $m, array $own, array $accountOwn, array $target, string $from, \Closure $finish): bool
    {
        $db = Database::get();
        $accountId = (int) $account['id'];

        $since = gmdate('Y-m-d H:i:s', time() - (int) $cfg['days'] * 86400);
        $recent = (int) $db->value(
            "SELECT COUNT(*) FROM #__auto_reply_log WHERE account_id = :a AND address = :e AND status = 'sent' AND created_at >= :s",
            ['a' => $accountId, 'e' => $target['email'], 's' => $since]
        );
        $known = (int) $cfg['only_known']
            ? (int) $db->value('SELECT COUNT(*) FROM #__contacts WHERE email IN (:e1, :e2) AND sent_count > 0', ['e1' => $from, 'e2' => $target['email']]) > 0
            : true;
        $reason = self::skipReason($m, $cfg, $own, $accountOwn, $known, $recent);
        if ($reason === null && isset($own[$target['email']])) {
            $reason = 'eigene Adresse';
        }
        if ($reason === null) {
            $hour = (int) $db->value(
                "SELECT COUNT(*) FROM #__auto_reply_log WHERE account_id = :a AND status = 'sent' AND created_at >= :s",
                ['a' => $accountId, 's' => gmdate('Y-m-d H:i:s', time() - 3600)]
            );
            if ($hour >= self::MAX_PER_HOUR) {
                $reason = 'Stundenlimit erreicht';
            }
        }
        if ($reason !== null) {
            $finish('skipped', $reason);
            return false;
        }

        // Absender: die eigene Adresse (oder der Alias), an die die Nachricht ging
        $via = null;
        foreach (['to_list', 'cc_list'] as $k) {
            foreach (json_decode((string) ($m[$k] ?? '[]'), true) ?: [] as $a) {
                $e = strtolower((string) ($a['email'] ?? ''));
                if (isset($accountOwn[$e])) {
                    $via ??= $e;
                }
            }
        }
        try {
            $b = new MessageBuilder();
            $b->from = Accounts::sender($account, $via);
            $b->to = [$target];
            $b->subject = self::subjectFor((string) $cfg['subject'], (string) $m['subject']);
            $b->text = (string) $cfg['body'];
            $b->html = '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><div style="font-family: Arial, Helvetica, sans-serif; font-size: 14px; line-height: 1.5">'
                . TextToHtml::convert((string) $cfg['body']) . '</div></body></html>';
            if (($m['message_id'] ?? '') !== '') {
                $b->inReplyTo = (string) $m['message_id'];
                $b->references = trim(((string) ($m['references_header'] ?? '')) . ' <' . $m['message_id'] . '>');
            }
            $b->extraHeaders = ['Auto-Submitted' => 'auto-replied', 'X-Auto-Response-Suppress' => 'All'];
            $raw = $b->build();
            Accounts::smtp($account)->send((string) $account['email'], [$target['email']], $raw);
        } catch (\Throwable $e) {
            $finish('failed', $e->getMessage());
            Log::warning('Automatische Antwort an ' . $target['email'] . ' fehlgeschlagen: ' . $e->getMessage());
            return false;
        }
        $finish('sent');
        Audit::log('auto_reply.sent', ['account' => $account['email'], 'to' => $target['email'], 'subject' => $b->subject]);
        return true;
    }
}
