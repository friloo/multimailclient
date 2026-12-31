<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Audit;
use App\Core\Database;
use App\Core\Log;
use App\Core\Paths;
use App\Core\Vault;
use App\Mail\Mime\AddressParser;

/**
 * Entwürfe und Versand. KI-Entwürfe tragen den Status "pending_approval" und werden
 * ausschließlich über die angemeldete Oberfläche gesendet – nie über die MCP-Schnittstelle.
 */
final class Drafts
{
    public const MAX_ATTACHMENT_TOTAL = 25 * 1024 * 1024;

    public static function find(int $id): ?array
    {
        return Database::get()->one('SELECT * FROM #__drafts WHERE id = :id', ['id' => $id]);
    }

    public static function findOrFail(int $id): array
    {
        $d = self::find($id);
        if ($d === null) {
            throw new \InvalidArgumentException('Entwurf nicht gefunden.');
        }
        return $d;
    }

    public static function list(?array $statuses = null): array
    {
        $db = Database::get();
        if ($statuses) {
            [$in, $params] = $db->in($statuses, 's');
            $rows = $db->all("SELECT * FROM #__drafts WHERE status IN {$in} ORDER BY updated_at DESC", $params);
        } else {
            $rows = $db->all('SELECT * FROM #__drafts ORDER BY updated_at DESC');
        }
        return array_map([self::class, 'toPublic'], $rows);
    }

    public static function toPublic(array $d, bool $withBody = false): array
    {
        $out = [
            'id' => (int) $d['id'],
            'account_id' => $d['account_id'] !== null ? (int) $d['account_id'] : null,
            'from_email' => $d['from_email'] ?? null,
            'to' => json_decode((string) $d['to_list'], true) ?: [],
            'cc' => json_decode((string) $d['cc_list'], true) ?: [],
            'bcc' => json_decode((string) $d['bcc_list'], true) ?: [],
            'subject' => $d['subject'],
            'ref_message_id' => $d['ref_message_id'] !== null ? (int) $d['ref_message_id'] : null,
            'ref_mode' => $d['ref_mode'],
            'include_quote' => (bool) $d['include_quote'],
            'status' => $d['status'],
            'source' => $d['source'],
            'ai_note' => $d['ai_note'],
            'error' => $d['error'],
            'created_at' => MailService::iso($d['created_at']),
            'updated_at' => MailService::iso($d['updated_at']),
            'sent_at' => MailService::iso($d['sent_at']),
            'send_at' => MailService::iso($d['send_at'] ?? null),
            'suggested_send_at' => MailService::iso($d['suggested_send_at'] ?? null),
            'followup_at' => MailService::iso($d['followup_at'] ?? null),
            'signature_id' => isset($d['signature_id']) ? (int) $d['signature_id'] : null,
            'smime_sign' => (bool) ($d['smime_sign'] ?? false),
            'smime_encrypt' => (bool) ($d['smime_encrypt'] ?? false),
            'pgp_encrypt' => (bool) ($d['pgp_encrypt'] ?? false),
            'attachments' => self::attachments((int) $d['id']),
            'preview' => mb_substr(HtmlToText::convert((string) $d['body_html'], false), 0, 200),
        ];
        if ($withBody) {
            $out['body_html'] = (string) $d['body_html'];
            $out['signature_html'] = (string) ($d['signature_html'] ?? '');
        }
        return $out;
    }

    public static function attachments(int $draftId): array
    {
        return array_map(static fn ($a) => [
            'id' => (int) $a['id'],
            'filename' => $a['filename'],
            'mime' => $a['mime'],
            'size' => (int) $a['size'],
            'as_link' => (bool) ($a['as_link'] ?? false),
        ], Database::get()->all('SELECT * FROM #__draft_attachments WHERE draft_id = :d ORDER BY id', ['d' => $draftId]));
    }

    /** Neuen Entwurf anlegen, optional als Antwort/Weiterleitung. */
    public static function create(array $in, string $source = 'user', ?int $tokenId = null): int
    {
        $db = Database::get();
        // Nachfassen: Antwort auf eine eigene gesendete Mail – an deren Empfänger statt an sich selbst
        $followup = ($in['mode'] ?? null) === 'followup';
        $mode = $followup ? 'reply' : (in_array($in['mode'] ?? null, ['reply', 'reply_all', 'forward'], true) ? $in['mode'] : null);
        $refId = isset($in['ref_message_id']) ? (int) $in['ref_message_id'] : null;
        $data = [
            'account_id' => isset($in['account_id']) ? (int) $in['account_id'] : null,
            'to_list' => '[]',
            'cc_list' => '[]',
            'bcc_list' => '[]',
            'subject' => '',
            'body_html' => '',
            'ref_message_id' => $mode !== null ? $refId : null,
            'ref_mode' => $mode,
            'include_quote' => 1,
            'status' => $source === 'ai' ? 'pending_approval' : 'draft',
            'source' => $source,
            'ai_note' => $in['ai_note'] ?? null,
            'suggested_send_at' => $source === 'ai' && !empty($in['suggested_send_at']) ? $in['suggested_send_at'] : null,
            'token_id' => $tokenId,
            'created_at' => $db->now(),
            'updated_at' => $db->now(),
        ];

        $forwardAttachments = [];
        if ($mode !== null && $refId) {
            $svc = new MailService();
            $msg = $svc->findOrFail($refId);
            $p = $svc->parsed($msg);
            $data['account_id'] ??= (int) $msg['account_id'];
            $account = Accounts::find((int) $data['account_id']);
            $own = strtolower((string) ($account['email'] ?? ''));
            $ownAll = [$own => true];
            foreach ($account !== null ? Accounts::aliases($account) : [] as $al) {
                $ownAll[strtolower($al['email'])] = true;
            }
            // Antwort von der Adresse, an die die Nachricht ging (Alias)
            foreach (array_merge($p->to, $p->cc) as $addr) {
                $e = strtolower($addr['email']);
                if ($e !== $own && isset($ownAll[$e])) {
                    $data['from_email'] = $addr['email'];
                    break;
                }
            }
            $subject = $p->subject;
            if ($mode === 'forward') {
                $data['subject'] = preg_match('/^(fwd?|wg):/i', $subject) ? $subject : 'WG: ' . $subject;
                foreach ($p->attachments as $a) {
                    $part = $p->part($a['part']);
                    if ($part !== null) {
                        $forwardAttachments[] = [$a['filename'], $a['mime'], $part->decodedBody()];
                    }
                }
            } else {
                $data['subject'] = preg_match('/^(re|aw|antw):/i', $subject) ? $subject : 'AW: ' . $subject;
                $to = $followup ? $p->to : ($p->replyTo ?: [$p->from]);
                $cc = $followup ? $p->cc : [];
                if ($mode === 'reply_all') {
                    foreach (array_merge($p->to, $p->cc) as $addr) {
                        $cc[] = $addr;
                    }
                }
                $seen = [];
                $clean = static function (array $list) use (&$seen, $ownAll) {
                    $out = [];
                    foreach ($list as $a) {
                        $e = strtolower($a['email']);
                        if ($e === '' || isset($ownAll[$e]) || isset($seen[$e])) {
                            continue;
                        }
                        $seen[$e] = true;
                        $out[] = $a;
                    }
                    return $out;
                };
                $toList = $clean($to);
                if (!$toList && $to) {
                    $toList = $to; // Antwort an sich selbst
                }
                $data['to_list'] = json_encode($toList, JSON_UNESCAPED_UNICODE);
                $data['cc_list'] = json_encode($clean($cc), JSON_UNESCAPED_UNICODE);
            }
        }

        foreach (['to' => 'to_list', 'cc' => 'cc_list', 'bcc' => 'bcc_list'] as $k => $col) {
            if (isset($in[$k]) && $in[$k] !== '' && $in[$k] !== []) {
                $data[$col] = json_encode(self::parseRecipients($in[$k]), JSON_UNESCAPED_UNICODE);
            }
        }
        if (isset($in['subject']) && $in['subject'] !== '') {
            $data['subject'] = mb_substr(trim((string) $in['subject']), 0, 998);
        }
        if (isset($in['body_html'])) {
            $data['body_html'] = self::cleanHtml((string) $in['body_html']);
        }
        if ($data['account_id'] === null) {
            $first = Accounts::all(true)[0] ?? null;
            $data['account_id'] = $first !== null ? (int) $first['id'] : null;
        }
        if ($data['account_id'] !== null && ($acc = Accounts::find((int) $data['account_id'])) !== null) {
            [$data['signature_id'], $data['signature_html']] = Signatures::pick($acc, $mode);
            $smime = Smime::identity((int) $acc['id']);
            if ($smime !== null && (int) $smime['sign_default'] === 1) {
                $data['smime_sign'] = 1;
            }
        }

        $id = $db->insert('drafts', $data);
        foreach ($forwardAttachments as [$name, $mime, $bytes]) {
            self::addAttachmentData($id, $name, $mime, $bytes);
        }
        return $id;
    }

    public static function update(int $id, array $in): void
    {
        $d = self::findOrFail($id);
        if (in_array($d['status'], ['sent', 'sending'], true)) {
            throw new \InvalidArgumentException('Dieser Entwurf wurde bereits gesendet.');
        }
        if ($d['status'] === 'scheduled') {
            throw new \InvalidArgumentException('Diese Nachricht ist zum Senden geplant. Bitte die Planung zuerst aufheben.');
        }
        $upd = ['updated_at' => gmdate('Y-m-d H:i:s')];
        if (array_key_exists('account_id', $in)) {
            $upd['account_id'] = (int) $in['account_id'];
        }
        if (array_key_exists('from_email', $in)) {
            $fe = trim((string) $in['from_email']);
            $upd['from_email'] = $fe !== '' && AddressParser::isValidEmail($fe) ? mb_substr($fe, 0, 255) : null;
        }
        foreach (['to' => 'to_list', 'cc' => 'cc_list', 'bcc' => 'bcc_list'] as $k => $col) {
            if (array_key_exists($k, $in)) {
                $upd[$col] = json_encode(self::parseRecipients($in[$k]), JSON_UNESCAPED_UNICODE);
            }
        }
        if (array_key_exists('subject', $in)) {
            $upd['subject'] = mb_substr(trim((string) $in['subject']), 0, 998);
        }
        if (array_key_exists('body_html', $in)) {
            $upd['body_html'] = self::cleanHtml((string) $in['body_html']);
        }
        if (array_key_exists('signature_html', $in)) {
            $upd['signature_html'] = self::cleanSignature((string) $in['signature_html']);
        }
        if (array_key_exists('include_quote', $in)) {
            $upd['include_quote'] = filter_var($in['include_quote'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        }
        if (array_key_exists('signature_id', $in)) {
            $upd['signature_id'] = $in['signature_id'] ? (int) $in['signature_id'] : null;
        }
        foreach (['smime_sign', 'smime_encrypt', 'pgp_encrypt'] as $k) {
            if (array_key_exists($k, $in)) {
                $upd[$k] = filter_var($in[$k], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
            }
        }
        if (array_key_exists('followup_at', $in)) {
            $ts = $in['followup_at'] ? strtotime((string) $in['followup_at']) : false;
            if ($ts !== false && ($ts < time() || $ts > time() + 366 * 86400)) {
                throw new \InvalidArgumentException('Die Erinnerung muss in der Zukunft liegen (höchstens ein Jahr).');
            }
            $upd['followup_at'] = $ts !== false ? gmdate('Y-m-d H:i:s', $ts) : null;
        }
        Database::get()->update('drafts', $upd, 'id = :id', ['id' => $id]);
    }

    public static function delete(int $id): void
    {
        foreach (Database::get()->all('SELECT * FROM #__draft_attachments WHERE draft_id = :d', ['d' => $id]) as $a) {
            @unlink(self::attachmentPath($id, $a['storage_name']));
        }
        @rmdir(Paths::storage('uploads/' . $id));
        Database::get()->delete('draft_attachments', 'draft_id = :d', ['d' => $id]);
        Database::get()->delete('drafts', 'id = :id', ['id' => $id]);
    }

    public static function reject(int $id): void
    {
        $d = self::findOrFail($id);
        Audit::log('ai.draft.rejected', ['draft_id' => $id, 'subject' => $d['subject']]);
        if ($d['source'] !== 'ai') {
            self::delete($id);
            return;
        }
        // KI-Entwürfe bleiben als "abgelehnt" sichtbar, damit die KI den Ausgang erfährt.
        foreach (Database::get()->all('SELECT * FROM #__draft_attachments WHERE draft_id = :d', ['d' => $id]) as $a) {
            @unlink(self::attachmentPath($id, $a['storage_name']));
        }
        Database::get()->delete('draft_attachments', 'draft_id = :d', ['d' => $id]);
        Database::get()->update('drafts', ['status' => 'rejected', 'updated_at' => gmdate('Y-m-d H:i:s')], 'id = :id', ['id' => $id]);
    }

    /** @param string|array $value "a@b, Name <c@d>" oder Liste von {name,email} */
    public static function parseRecipients(mixed $value): array
    {
        $list = [];
        if (is_array($value)) {
            foreach ($value as $v) {
                if (is_array($v) && isset($v['email'])) {
                    $list[] = ['name' => trim((string) ($v['name'] ?? '')), 'email' => trim((string) $v['email'])];
                } elseif (is_string($v)) {
                    array_push($list, ...AddressParser::parse($v));
                }
            }
        } else {
            $list = AddressParser::parse((string) $value);
        }
        foreach ($list as $a) {
            if (!AddressParser::isValidEmail($a['email'])) {
                throw new \InvalidArgumentException('Ungültige E-Mail-Adresse: ' . $a['email']);
            }
        }
        return $list;
    }

    /** Größe einer Signatur samt eingebettetem Logo (data:-Bild) begrenzen. */
    public const SIGNATURE_MAX = 1048576;

    public static function cleanSignature(string $html): string
    {
        if (strlen($html) > self::SIGNATURE_MAX) {
            throw new \InvalidArgumentException('Die Signatur ist zu groß (höchstens 1 MB samt Logo).');
        }
        return trim((new HtmlSanitizer())->sanitize($html, ['allow_remote' => true])['html']);
    }

    /**
     * Der Editor schreibt jede Zeile als <p> ohne Abstand. Mail-Programme setzen sonst eine Leerzeile
     * dazwischen – daher margin:0 direkt an jeden Absatz (Inline-Stile verstehen alle Programme).
     */
    public static function tightParagraphs(string $html): string
    {
        $html = self::editorSpacing($html);
        return preg_replace_callback('/<p\b([^>]*)>/i', static function ($m) {
            $attrs = $m[1];
            if (preg_match('/\sstyle\s*=\s*"([^"]*)"/i', $attrs, $st)) {
                if (preg_match('/(^|;)\s*margin(-top|-bottom)?\s*:/i', $st[1])) {
                    return $m[0];
                }
                $style = rtrim(trim($st[1]), ';');
                return '<p' . str_replace($st[0], ' style="margin:0' . ($style !== '' ? ';' . $style : '') . '"', $attrs) . '>';
            }
            return '<p style="margin:0"' . $attrs . '>';
        }, $html) ?? $html;
    }

    /**
     * Was der Editor (Quill) liefert, für den Versand richten:
     * - Leerzeichen kommen als geschützte Leerzeichen (&nbsp;). Damit darf nirgends zwischen Wörtern umbrochen
     *   werden – beim Empfänger bricht der Text dann nur an Bindestrichen oder mitten im Wort. Einzelne werden
     *   wieder normale Leerzeichen; bei mehreren hintereinander bleibt je eins geschützt, damit sie sichtbar bleiben.
     * - Leerzeilen kommen als leerer Absatz <p></p>. Ohne Inhalt (und mit margin:0) hätte er keine Höhe –
     *   die Leerzeile verschwände. Daher ein <br> hinein.
     */
    public static function editorSpacing(string $html): string
    {
        $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        $inPre = 0;
        foreach ($parts as $i => $part) {
            if ($part === '') {
                continue;
            }
            if ($part[0] === '<') {
                if (preg_match('#^<(/?)pre\b#i', $part, $m)) {
                    $inPre += $m[1] === '/' ? -1 : 1;
                }
                continue;
            }
            if ($inPre > 0) {
                continue;
            }
            $parts[$i] = preg_replace_callback('/(?:&nbsp;|&#160;|&#xa0;|\x{00A0}| )+/iu', static function ($m) {
                if (!preg_match('/&nbsp;|&#160;|&#xa0;|\x{00A0}/iu', $m[0])) {
                    return $m[0]; // gewöhnliche Leerzeichen bleiben, wie sie sind
                }
                $n = preg_match_all('/&nbsp;|&#160;|&#xa0;|\x{00A0}| /iu', $m[0]);
                return $n <= 1 ? ' ' : ' ' . str_repeat('&nbsp;', $n - 1);
            }, $part) ?? $part;
        }
        $html = implode('', $parts);
        return preg_replace('#<p\b([^>]*)>(\s|&nbsp;)*</p>#i', '<p$1><br></p>', $html) ?? $html;
    }

    /** Signatur unter dem Text, mit dem üblichen Trenner „-- “. */
    public static function signatureBlock(string $sig, bool $delimiter = true): string
    {
        if (trim(HtmlToText::convert($sig, false)) === '' && !str_contains($sig, '<img')) {
            return '';
        }
        return '<br><div class="mmc-signature">' . ($delimiter ? '-- <br>' : '') . $sig . '</div>';
    }

    private static function cleanHtml(string $html): string
    {
        $res = (new HtmlSanitizer())->sanitize($html, ['allow_remote' => true]);
        $out = $res['html'];
        // Quill-Einrückungen in Inline-Stile wandeln (E-Mail-Programme kennen die Klassen nicht)
        $out = preg_replace_callback('/class="([^"]*)"/', static function ($m) {
            if (preg_match('/ql-indent-(\d)/', $m[1], $i)) {
                return 'style="padding-left: ' . ((int) $i[1] * 2) . 'em"';
            }
            return '';
        }, $out) ?? $out;
        return $out;
    }

    public static function attachmentPath(int $draftId, string $storageName): string
    {
        return Paths::storage('uploads/' . $draftId . '/' . basename($storageName));
    }

    public static function addAttachmentData(int $draftId, string $filename, string $mime, string $bytes): array
    {
        $db = Database::get();
        if (self::attachedTotal($draftId) + strlen($bytes) > self::MAX_ATTACHMENT_TOTAL) {
            throw new \InvalidArgumentException('Anhänge dürfen zusammen höchstens 25 MB groß sein.');
        }
        $filename = trim(str_replace(['/', '\\', "\0", "\r", "\n"], '_', $filename)) ?: 'anhang';
        $mime = preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $mime) ? strtolower($mime) : 'application/octet-stream';
        $storage = bin2hex(random_bytes(16)) . '.bin';
        $path = self::attachmentPath($draftId, $storage);
        Paths::ensureDir(dirname($path));
        if (!Vault::writeFile($path, $bytes)) {
            throw new \RuntimeException('Anhang kann nicht gespeichert werden – Schreibrechte für storage/ prüfen.');
        }
        $id = $db->insert('draft_attachments', [
            'draft_id' => $draftId,
            'filename' => mb_substr($filename, 0, 255),
            'mime' => $mime,
            'size' => strlen($bytes),
            'storage_name' => $storage,
            'created_at' => $db->now(),
        ]);
        return ['id' => $id, 'filename' => $filename, 'mime' => $mime, 'size' => strlen($bytes)];
    }

    /** Größe der echten Anhänge (ohne die, die als Download-Link gehen). */
    private static function attachedTotal(int $draftId, bool $asLink = false): int
    {
        return (int) Database::get()->value(
            'SELECT COALESCE(SUM(size), 0) FROM #__draft_attachments WHERE draft_id = :d AND as_link = :l',
            ['d' => $draftId, 'l' => $asLink ? 1 : 0]
        );
    }

    /**
     * Hochgeladene Datei übernehmen, ohne sie in den Speicher zu lesen. Große Dateien (ab der Schwelle in den
     * Einstellungen, oder wenn sie die 25 MB sprengen würden) gehen als Download-Link statt als Anhang.
     * $asLink: true/false erzwingt, null entscheidet nach Größe.
     */
    public static function addAttachmentFile(int $draftId, string $filename, string $mime, string $tmpPath, ?bool $asLink = null): array
    {
        $db = Database::get();
        $size = (int) @filesize($tmpPath);
        $tooBig = self::attachedTotal($draftId) + $size > self::MAX_ATTACHMENT_TOTAL;
        if ($asLink === null) {
            $threshold = SharedFiles::threshold();
            $asLink = $tooBig || ($threshold > 0 && $size >= $threshold);
        }
        if (!$asLink && $tooBig) {
            throw new \InvalidArgumentException('Anhänge dürfen zusammen höchstens 25 MB groß sein – größere Dateien als Download-Link senden.');
        }
        if ($asLink) {
            SharedFiles::baseUrl(); // gleich melden, wenn Links nicht gehen
            if (self::attachedTotal($draftId, true) + $size > SharedFiles::MAX_LINK_TOTAL) {
                throw new \InvalidArgumentException('Download-Links dürfen zusammen höchstens 2 GB groß sein.');
            }
        }
        $filename = trim(str_replace(['/', '\\', "\0", "\r", "\n"], '_', $filename)) ?: 'anhang';
        $mime = preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $mime) ? strtolower($mime) : 'application/octet-stream';
        $storage = bin2hex(random_bytes(16)) . '.bin';
        $path = self::attachmentPath($draftId, $storage);
        Paths::ensureDir(dirname($path));
        $ok = is_uploaded_file($tmpPath) ? @move_uploaded_file($tmpPath, $path) : @copy($tmpPath, $path);
        if (!$ok) {
            throw new \RuntimeException('Anhang kann nicht gespeichert werden – Schreibrechte für storage/ prüfen.');
        }
        Vault::encryptFileInPlace($path);
        $id = $db->insert('draft_attachments', [
            'draft_id' => $draftId,
            'filename' => mb_substr($filename, 0, 255),
            'mime' => $mime,
            'size' => $size,
            'storage_name' => $storage,
            'as_link' => $asLink ? 1 : 0,
            'created_at' => $db->now(),
        ]);
        return ['id' => $id, 'filename' => $filename, 'mime' => $mime, 'size' => $size, 'as_link' => $asLink];
    }

    /** Anhang auf Download-Link umstellen oder zurück. */
    public static function setAttachmentLink(int $draftId, int $attId, bool $on): array
    {
        $db = Database::get();
        $a = $db->one('SELECT * FROM #__draft_attachments WHERE id = :id AND draft_id = :d', ['id' => $attId, 'd' => $draftId]);
        if ($a === null) {
            throw new \InvalidArgumentException('Anhang nicht gefunden.');
        }
        if ((bool) $a['as_link'] !== $on) {
            if ($on) {
                SharedFiles::baseUrl();
            } elseif (self::attachedTotal($draftId) + (int) $a['size'] > self::MAX_ATTACHMENT_TOTAL) {
                throw new \InvalidArgumentException('Als Anhang wären es mehr als 25 MB – diese Datei bleibt ein Download-Link.');
            }
            $db->update('draft_attachments', ['as_link' => $on ? 1 : 0], 'id = :id', ['id' => $attId]);
        }
        return self::attachments($draftId);
    }

    public static function removeAttachment(int $draftId, int $attId): void
    {
        $a = Database::get()->one('SELECT * FROM #__draft_attachments WHERE id = :id AND draft_id = :d', ['id' => $attId, 'd' => $draftId]);
        if ($a) {
            @unlink(self::attachmentPath($draftId, $a['storage_name']));
            Database::get()->delete('draft_attachments', 'id = :id', ['id' => $attId]);
        }
    }

    /** Zitierblock der Ursprungsnachricht für Antwort/Weiterleitung. */
    public static function quoteHtml(array $draft): string
    {
        if (!$draft['ref_message_id'] || !$draft['include_quote']) {
            return '';
        }
        $svc = new MailService();
        $msg = $svc->find((int) $draft['ref_message_id']);
        if ($msg === null) {
            return '';
        }
        $p = $svc->parsed($msg);
        if ($p->html !== null && trim($p->html) !== '') {
            $san = (new HtmlSanitizer())->sanitize($p->html, ['allow_remote' => true]);
            $inner = $san['html'];
        } else {
            $inner = nl2br(htmlspecialchars((string) $p->text, ENT_QUOTES, 'UTF-8'));
        }
        $date = $p->date ? (new \DateTimeImmutable($p->date . ' UTC'))->setTimezone(new \DateTimeZone((string) \App\Core\Settings::get('timezone', 'Europe/Berlin')))->format('d.m.Y \u\m H:i') : '';
        $from = htmlspecialchars(AddressParser::format($p->from), ENT_QUOTES, 'UTF-8');
        if ($draft['ref_mode'] === 'forward') {
            $to = htmlspecialchars(implode(', ', array_map([AddressParser::class, 'format'], $p->to)), ENT_QUOTES, 'UTF-8');
            $head = '<p>---------- Weitergeleitete Nachricht ----------<br>Von: ' . $from . '<br>Datum: ' . htmlspecialchars($date, ENT_QUOTES, 'UTF-8')
                . '<br>Betreff: ' . htmlspecialchars($p->subject, ENT_QUOTES, 'UTF-8') . '<br>An: ' . $to . '</p>';
            return '<br>' . $head . '<div>' . $inner . '</div>';
        }
        return '<br><p>Am ' . htmlspecialchars($date, ENT_QUOTES, 'UTF-8') . ' schrieb ' . $from . ':</p>'
            . '<blockquote type="cite" style="margin:0 0 0 .8ex;border-left:2px solid #ccc;padding-left:1ex">' . $inner . '</blockquote>';
    }

    /** Sendet einen Entwurf. Nur aus der angemeldeten Oberfläche aufrufen. */
    public static function send(int $id, string $actor, bool $claimed = false): array
    {
        $db = Database::get();
        $d = self::findOrFail($id);
        if ($d['status'] === 'sent') {
            throw new \InvalidArgumentException('Dieser Entwurf wurde bereits gesendet.');
        }
        $account = Accounts::findOrFail((int) $d['account_id']);
        $to = json_decode((string) $d['to_list'], true) ?: [];
        $cc = json_decode((string) $d['cc_list'], true) ?: [];
        $bcc = json_decode((string) $d['bcc_list'], true) ?: [];
        if (!$to && !$cc && !$bcc) {
            throw new \InvalidArgumentException('Bitte mindestens einen Empfänger angeben.');
        }

        if (!$claimed) {
            // Atomar übernehmen – nie zweimal senden (Doppelklick, geplanter Versand parallel)
            $n = $db->query("UPDATE #__drafts SET status = 'sending', error = NULL, updated_at = :u WHERE id = :id AND status NOT IN ('sent', 'sending')", ['u' => $db->now(), 'id' => $id])->rowCount();
            if ($n !== 1) {
                throw new \InvalidArgumentException('Diese Nachricht wird bereits gesendet.');
            }
        }
        $shares = [];
        try {
            $b = new MessageBuilder();
            $b->from = Accounts::sender($account, $d['from_email'] ?? null);
            $b->to = $to;
            $b->cc = $cc;
            $b->bcc = $bcc;
            $b->subject = (string) $d['subject'];
            $body = (string) $d['body_html'];
            // Große Anhänge als Download-Link: Datei freigeben, Link in die Mail statt Anhang
            $rcptList = array_values(array_unique(array_map(static fn ($a) => $a['email'], array_merge($to, $cc, $bcc))));
            foreach ($db->all('SELECT * FROM #__draft_attachments WHERE draft_id = :d AND as_link = 1 ORDER BY id', ['d' => $id]) as $a) {
                $shares[] = SharedFiles::create(self::attachmentPath($id, $a['storage_name']), $a['filename'], $a['mime'], (string) $d['subject'], $rcptList);
            }
            $body .= SharedFiles::linkBlockHtml($shares);
            $b->html = '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><div style="font-family: Arial, Helvetica, sans-serif; font-size: 14px; line-height: 1.5;">'
                . self::tightParagraphs($body . self::signatureBlock((string) ($d['signature_html'] ?? ''), Signatures::wantsDelimiter(isset($d['signature_id']) ? (int) $d['signature_id'] : null))) . self::quoteHtml($d) . '</div></body></html>';
            $b->embedDataImages();

            if ($d['ref_message_id']) {
                $ref = (new MailService())->find((int) $d['ref_message_id']);
                if ($ref !== null && $d['ref_mode'] !== 'forward' && $ref['message_id']) {
                    $b->inReplyTo = $ref['message_id'];
                    $b->references = trim((string) $ref['references_header'] . ' <' . $ref['message_id'] . '>');
                }
            }
            foreach ($db->all('SELECT * FROM #__draft_attachments WHERE draft_id = :d AND as_link = 0 ORDER BY id', ['d' => $id]) as $a) {
                $data = Vault::readFile(self::attachmentPath($id, $a['storage_name']));
                if ($data === null) {
                    throw new \RuntimeException('Anhang fehlt: ' . $a['filename']);
                }
                $b->attachments[] = ['filename' => $a['filename'], 'mime' => $a['mime'], 'data' => $data];
            }
            $rcpts = array_values(array_unique(array_map(static fn ($a) => $a['email'], array_merge($to, $cc, $bcc))));
            if (!empty($d['pgp_encrypt'])) {
                if (!empty($d['smime_sign']) || !empty($d['smime_encrypt'])) {
                    throw new \InvalidArgumentException('Bitte entweder PGP oder S/MIME verwenden, nicht beides.');
                }
                $raw = Pgp::protect($b->build(), $rcpts, (string) $account['email']);
            } else {
                $raw = Smime::protect($b->build(), (int) $account['id'], (bool) ($d['smime_sign'] ?? false), (bool) ($d['smime_encrypt'] ?? false), $rcpts);
            }

            Accounts::smtp($account)->send($account['email'], $rcpts, $raw);

            $warning = null;
            if ((int) $account['save_sent'] === 1) {
                $sent = Folders::byRole((int) $account['id'], 'sent');
                if ($sent !== null) {
                    try {
                        $svc = new MailService();
                        $svc->imap((int) $account['id'])->append($sent['path'], $raw, ['\\Seen']);
                    } catch (\Throwable $e) {
                        $warning = 'Gesendet, aber Ablage im Ordner „Gesendet“ fehlgeschlagen: ' . $e->getMessage();
                    }
                }
            }
            if ($d['ref_message_id'] && $d['ref_mode'] !== 'forward') {
                try {
                    (new MailService())->setFlag([(int) $d['ref_message_id']], 'answered', true);
                } catch (\Throwable) {
                }
            }

            $db->update('drafts', ['status' => 'sent', 'sent_at' => $db->now(), 'send_at' => null, 'updated_at' => $db->now(), 'sent_message_id' => mb_substr($b->messageId(), 0, 255)], 'id = :id', ['id' => $id]);
            try {
                Contacts::touchRecipients(array_merge($to, $cc, $bcc));
            } catch (\Throwable) {
            }
            foreach ($db->all('SELECT * FROM #__draft_attachments WHERE draft_id = :d', ['d' => $id]) as $a) {
                @unlink(self::attachmentPath($id, $a['storage_name']));
            }
            $db->delete('draft_attachments', 'draft_id = :d', ['d' => $id]);
            Audit::log('mail.sent', [
                'draft_id' => $id,
                'account' => $account['email'],
                'to' => $rcpts,
                'subject' => $d['subject'],
                'source' => $d['source'],
            ], $actor);
            return ['ok' => true, 'warning' => $warning];
        } catch (\Throwable $e) {
            // Nicht gesendet → Freigaben wieder entfernen (beim nächsten Versuch gibt es neue Links)
            foreach ($shares as $sh) {
                try {
                    SharedFiles::revoke((int) $sh['id']);
                } catch (\Throwable) {
                }
            }
            $db->update('drafts', [
                'status' => $d['source'] === 'ai' ? 'pending_approval' : 'draft',
                'send_at' => null,
                'error' => mb_substr($e->getMessage(), 0, 1000),
            ], 'id = :id', ['id' => $id]);
            throw $e;
        }
    }

    /** Höchstens so weit im Voraus planen. */
    public const SCHEDULE_MAX_DAYS = 366;

    /**
     * Versand planen – auch für „Senden rückgängig“ (dann wenige Sekunden in der Zukunft).
     * Bei KI-Entwürfen ist das die Freigabe durch den Menschen.
     */
    public static function schedule(int $id, int $sendAt, string $actor): array
    {
        $db = Database::get();
        $d = self::findOrFail($id);
        if (!in_array($d['status'], ['draft', 'pending_approval', 'scheduled'], true)) {
            throw new \InvalidArgumentException('Diese Nachricht kann nicht mehr geplant werden.');
        }
        Accounts::findOrFail((int) $d['account_id']);
        $rcpts = array_merge(json_decode((string) $d['to_list'], true) ?: [], json_decode((string) $d['cc_list'], true) ?: [], json_decode((string) $d['bcc_list'], true) ?: []);
        if (!$rcpts) {
            throw new \InvalidArgumentException('Bitte mindestens einen Empfänger angeben.');
        }
        if ($sendAt > time() + self::SCHEDULE_MAX_DAYS * 86400) {
            throw new \InvalidArgumentException('Höchstens ein Jahr im Voraus planen.');
        }
        $sendAt = max(time(), $sendAt);
        $db->update('drafts', [
            'status' => 'scheduled',
            'send_at' => gmdate('Y-m-d H:i:s', $sendAt),
            'scheduled_by' => mb_substr($actor, 0, 100),
            'error' => null,
            'updated_at' => $db->now(),
        ], 'id = :id', ['id' => $id]);
        Audit::log('mail.scheduled', ['draft_id' => $id, 'send_at' => gmdate('c', $sendAt), 'subject' => $d['subject'], 'source' => $d['source']], $actor);
        return ['send_at' => MailService::iso(gmdate('Y-m-d H:i:s', $sendAt))];
    }

    /** Geplanten Versand zurücknehmen – solange die Nachricht noch nicht unterwegs ist. */
    public static function unschedule(int $id): void
    {
        $d = self::findOrFail($id);
        $n = Database::get()->query(
            "UPDATE #__drafts SET status = :s, send_at = NULL, updated_at = :u WHERE id = :id AND status = 'scheduled'",
            ['s' => $d['source'] === 'ai' ? 'pending_approval' : 'draft', 'u' => Database::get()->now(), 'id' => $id]
        )->rowCount();
        if ($n !== 1) {
            throw new \InvalidArgumentException($d['status'] === 'sent' || $d['status'] === 'sending'
                ? 'Zu spät – die Nachricht ist schon unterwegs.'
                : 'Diese Nachricht ist nicht geplant.');
        }
    }

    /**
     * Fällige geplante Nachrichten senden (Cron, Webcron und Hintergrundaufgabe der Oberfläche).
     * @return array<int, array{id: int, subject: string, ok: bool, error?: string}>
     */
    public static function processDue(float $deadline): array
    {
        $db = Database::get();
        $out = [];
        $due = $db->all("SELECT id, subject, scheduled_by FROM #__drafts WHERE status = 'scheduled' AND send_at <= :n ORDER BY send_at LIMIT 20", ['n' => $db->now()]);
        foreach ($due as $r) {
            if (microtime(true) > $deadline) {
                break;
            }
            $id = (int) $r['id'];
            $claimed = $db->query("UPDATE #__drafts SET status = 'sending', updated_at = :u WHERE id = :id AND status = 'scheduled'", ['u' => $db->now(), 'id' => $id])->rowCount() === 1;
            if (!$claimed) {
                continue;
            }
            try {
                $res = self::send($id, trim((string) $r['scheduled_by']) . ' (geplant)', true);
                $out[] = ['id' => $id, 'subject' => (string) $r['subject'], 'ok' => true] + (!empty($res['warning']) ? ['warning' => $res['warning']] : []);
            } catch (\Throwable $e) {
                Log::exception($e, 'Geplanter Versand');
                // Fehler vor dem eigentlichen Versand (z. B. Konto gelöscht): nicht in „sending“ hängen lassen
                $db->query("UPDATE #__drafts SET status = 'draft', send_at = NULL, error = :e WHERE id = :id AND status = 'sending'", ['e' => mb_substr($e->getMessage(), 0, 1000), 'id' => $id]);
                $out[] = ['id' => $id, 'subject' => (string) $r['subject'], 'ok' => false, 'error' => $e->getMessage()];
            }
        }
        return $out;
    }

    /**
     * „Erinnern, falls keine Antwort kommt“: Sobald die gesendete Nachricht im Ordner „Gesendet“ angekommen ist,
     * wird sie bis zum gewählten Zeitpunkt zurückgestellt – mit der Bedingung „nur ohne Antwort“.
     */
    public static function applyFollowups(): int
    {
        $db = Database::get();
        $n = 0;
        foreach ($db->all("SELECT id, followup_at, sent_message_id, sent_at FROM #__drafts WHERE status = 'sent' AND followup_at IS NOT NULL AND sent_message_id IS NOT NULL LIMIT 50") as $d) {
            $msgId = $db->value("SELECT m.id FROM #__messages m JOIN #__folders f ON f.id = m.folder_id WHERE m.message_id = :mid AND f.role = 'sent' ORDER BY m.id DESC LIMIT 1", ['mid' => $d['sent_message_id']]);
            if ($msgId === null || $msgId === false) {
                // nach drei Tagen ohne Ablage im Ordner „Gesendet“ aufgeben
                if ($d['sent_at'] < gmdate('Y-m-d H:i:s', time() - 3 * 86400)) {
                    $db->update('drafts', ['followup_at' => null], 'id = :id', ['id' => (int) $d['id']]);
                }
                continue;
            }
            $at = max(strtotime($d['followup_at'] . ' UTC'), time() + 90);
            Snooze::set([(int) $msgId], gmdate('c', $at), true);
            $db->update('drafts', ['followup_at' => null], 'id = :id', ['id' => (int) $d['id']]);
            $n++;
        }
        return $n;
    }

    /** Alte, gesendete oder leere Entwürfe aufräumen. */
    public static function cleanup(): void
    {
        $db = Database::get();
        $old = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
        foreach ($db->all("SELECT id FROM #__drafts WHERE (status = 'sent' AND sent_at < :d) OR (status = 'rejected' AND updated_at < :d2)", ['d' => $old, 'd2' => $old]) as $r) {
            self::delete((int) $r['id']);
        }
        // Abgebrochener Versand (Absturz mitten im Senden): nach 30 Minuten wieder als Entwurf zeigen
        $db->query(
            "UPDATE #__drafts SET status = IF(source = 'ai', 'pending_approval', 'draft'), send_at = NULL,
                error = 'Der Versand wurde unterbrochen. Bitte prüfen, ob die Nachricht im Ordner „Gesendet“ liegt, bevor Sie erneut senden.'
             WHERE status = 'sending' AND updated_at < :d",
            ['d' => gmdate('Y-m-d H:i:s', time() - 1800)]
        );
        $day = gmdate('Y-m-d H:i:s', time() - 86400);
        foreach ($db->all("SELECT id FROM #__drafts WHERE status = 'draft' AND subject = '' AND (body_html = '' OR body_html IS NULL) AND to_list = '[]' AND updated_at < :d", ['d' => $day]) as $r) {
            if (!self::attachments((int) $r['id'])) {
                self::delete((int) $r['id']);
            }
        }
    }
}
