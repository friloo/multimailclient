<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Audit;
use App\Core\Database;
use App\Core\Settings;
use App\Support\SafeHttp;

/**
 * Abmeldung von Newslettern über List-Unsubscribe (RFC 2369) und One-Click (RFC 8058).
 * Reihenfolge: One-Click-POST → Abmelde-Mail → Link zur manuellen Abmeldung.
 */
final class Unsubscriber
{
    /** @return array{one_click: ?string, http: ?string, mailto: ?string}|null */
    public static function parse(?string $header, ?string $post): ?array
    {
        if ($header === null || trim($header) === '') {
            return null;
        }
        $out = ['one_click' => null, 'http' => null, 'mailto' => null];
        preg_match_all('/<([^>]+)>/', $header, $m);
        $candidates = $m[1] ?: array_map('trim', explode(',', $header));
        foreach ($candidates as $c) {
            $c = trim(preg_replace('/\s+/', '', $c) ?? $c);
            if ($out['mailto'] === null && stripos($c, 'mailto:') === 0) {
                $out['mailto'] = $c;
            } elseif ($out['http'] === null && stripos($c, 'https://') === 0) {
                $out['http'] = $c;
            } elseif ($out['http'] === null && stripos($c, 'http://') === 0) {
                $out['http'] = $c;
            }
        }
        if ($out['http'] !== null && stripos($out['http'], 'https://') === 0 && $post !== null && stripos($post, 'List-Unsubscribe=One-Click') !== false) {
            $out['one_click'] = $out['http'];
        }
        return ($out['http'] || $out['mailto']) ? $out : null;
    }

    /** Für die Oberfläche: was ist möglich? */
    public static function describe(?string $header, ?string $post): ?array
    {
        $p = self::parse($header, $post);
        if ($p === null) {
            return null;
        }
        return [
            'one_click' => $p['one_click'] !== null,
            'mailto' => $p['mailto'] !== null,
            'url' => $p['http'],
            'automatic' => $p['one_click'] !== null || $p['mailto'] !== null,
        ];
    }

    /**
     * Abmelden. $viaAi: von der KI ausgelöst (Abmelde-Mails ggf. nur nach Freigabe).
     * @return array{status: string, method: ?string, message: string, url?: ?string, draft_id?: int}
     */
    public static function unsubscribe(int $messageId, string $actor, bool $viaAi = false, ?int $tokenId = null): array
    {
        $svc = new MailService();
        $msg = $svc->findOrFail($messageId);
        $header = $msg['list_unsubscribe'];
        $post = $msg['list_unsubscribe_post'];
        if ($header === null) {
            $p = $svc->parsed($msg);
            $header = $p->listUnsubscribe;
            $post = $p->listUnsubscribePost;
        }
        $opts = self::parse($header, $post);
        $sender = (string) $msg['from_email'];
        if ($opts === null) {
            return self::record($messageId, $sender, $msg['list_id'], null, 'unavailable', 'Diese Nachricht enthält keine Abmeldemöglichkeit (List-Unsubscribe fehlt).', $actor);
        }

        if ($opts['one_click'] !== null) {
            try {
                $res = SafeHttp::request('POST', $opts['one_click'], 'List-Unsubscribe=One-Click', ['Content-Type: application/x-www-form-urlencoded']);
                if ($res['status'] >= 200 && $res['status'] < 300) {
                    return self::record($messageId, $sender, $msg['list_id'], 'one_click', 'done', 'Abmeldung per One-Click durchgeführt.', $actor);
                }
                $err = 'Gegenstelle antwortete mit Status ' . $res['status'] . '.';
            } catch (\Throwable $e) {
                $err = $e->getMessage();
            }
            if ($opts['mailto'] === null) {
                return self::record($messageId, $sender, $msg['list_id'], 'one_click', 'failed', 'One-Click-Abmeldung fehlgeschlagen: ' . $err, $actor, $opts['http']);
            }
        }

        if ($opts['mailto'] !== null) {
            $mail = self::parseMailto($opts['mailto']);
            if ($mail === null) {
                return self::record($messageId, $sender, $msg['list_id'], 'mailto', 'failed', 'Abmeldeadresse ist ungültig.', $actor, $opts['http']);
            }
            if ($viaAi && !Settings::get('ai_unsubscribe_mailto', false)) {
                $draftId = Drafts::create([
                    'account_id' => (int) $msg['account_id'],
                    'to' => $mail['to'],
                    'subject' => $mail['subject'],
                    'body_html' => \App\Mail\TextToHtml::convert($mail['body']),
                    'ai_note' => 'Abmeldung vom Newsletter von ' . $sender,
                ], 'ai', $tokenId);
                $r = self::record($messageId, $sender, $msg['list_id'], 'mailto', 'pending', 'Abmelde-Mail wartet auf Ihre Freigabe.', $actor);
                return $r + ['draft_id' => $draftId];
            }
            try {
                $account = Accounts::findOrFail((int) $msg['account_id']);
                $b = new MessageBuilder();
                $b->from = ['name' => $account['display_name'] ?: '', 'email' => $account['email']];
                $b->to = [['name' => '', 'email' => $mail['to']]];
                $b->subject = $mail['subject'];
                $b->text = $mail['body'];
                Accounts::smtp($account)->send($account['email'], [$mail['to']], $b->build());
                return self::record($messageId, $sender, $msg['list_id'], 'mailto', 'done', 'Abmelde-Mail an ' . $mail['to'] . ' gesendet.', $actor);
            } catch (\Throwable $e) {
                return self::record($messageId, $sender, $msg['list_id'], 'mailto', 'failed', 'Abmelde-Mail fehlgeschlagen: ' . $e->getMessage(), $actor, $opts['http']);
            }
        }

        return self::record($messageId, $sender, $msg['list_id'], 'link', 'manual', 'Dieser Absender bietet nur eine Abmeldeseite an. Bitte den Link öffnen und die Abmeldung dort bestätigen.', $actor, $opts['http']);
    }

    /** @return array{to: string, subject: string, body: string}|null */
    public static function parseMailto(string $mailto): ?array
    {
        $rest = substr($mailto, 7);
        [$addr, $query] = array_pad(explode('?', $rest, 2), 2, '');
        $addr = rawurldecode($addr);
        if (!filter_var($addr, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        parse_str($query, $q);
        $q = array_change_key_case($q, CASE_LOWER);
        $subject = trim(str_replace(["\r", "\n"], ' ', (string) ($q['subject'] ?? 'unsubscribe')));
        return [
            'to' => $addr,
            'subject' => $subject !== '' ? mb_substr($subject, 0, 200) : 'unsubscribe',
            'body' => mb_substr((string) ($q['body'] ?? 'unsubscribe'), 0, 2000),
        ];
    }

    private static function record(int $messageId, string $sender, ?string $listId, ?string $method, string $status, string $message, string $actor, ?string $url = null): array
    {
        $db = Database::get();
        $db->insert('unsubscribes', [
            'message_id' => $messageId,
            'sender' => mb_substr($sender, 0, 255),
            'list_id' => $listId,
            'method' => $method ?? 'none',
            'status' => $status,
            'detail' => $message,
            'actor' => mb_substr($actor, 0, 100),
            'created_at' => $db->now(),
        ]);
        Audit::log('newsletter.unsubscribe', ['message_id' => $messageId, 'sender' => $sender, 'method' => $method, 'status' => $status], $actor);
        return ['status' => $status, 'method' => $method, 'message' => $message, 'url' => $url];
    }
}
