<?php
declare(strict_types=1);

namespace App\Mail;

/**
 * Baut eine MIME-Nachricht: multipart/mixed( multipart/related( multipart/alternative(text, html), Bilder ), Anhänge ).
 */
final class MessageBuilder
{
    public array $from = ['name' => '', 'email' => ''];
    public array $to = [];
    public array $cc = [];
    public array $bcc = [];
    public array $replyTo = [];
    public string $subject = '';
    public ?string $html = null;
    public string $text = '';
    public ?string $inReplyTo = null;
    public string $references = '';
    public array $extraHeaders = [];
    /** @var array<int, array{filename: string, mime: string, data: string, cid?: ?string}> */
    public array $attachments = [];
    /** @var array<int, array{filename: string, mime: string, data: string, cid: string}> */
    public array $inline = [];
    /** Kalenderteil für Einladungen/Antworten: ['method' => 'REQUEST'|'REPLY'|'CANCEL', 'ics' => string] */
    public ?array $calendar = null;
    private ?string $messageId = null;

    public function messageId(): string
    {
        if ($this->messageId === null) {
            $domain = substr(strrchr($this->from['email'], '@') ?: '@localhost', 1);
            $domain = preg_replace('/[^A-Za-z0-9.-]/', '', $domain) ?: 'localhost';
            $this->messageId = bin2hex(random_bytes(12)) . '.' . time() . '@' . $domain;
        }
        return $this->messageId;
    }

    /** Ersetzt data:-Bilder im HTML durch cid-Verweise (eingebettete Bilder). */
    public function embedDataImages(): void
    {
        if ($this->html === null) {
            return;
        }
        $this->html = preg_replace_callback(
            '#(<img\b[^>]*\bsrc=)(["\'])data:(image/(?:png|jpe?g|gif|webp));base64,([A-Za-z0-9+/=\s]+)\2#i',
            function ($m) {
                $cid = bin2hex(random_bytes(8)) . '@mmc';
                $ext = explode('/', strtolower($m[3]))[1];
                $this->inline[] = [
                    'filename' => 'bild-' . (count($this->inline) + 1) . '.' . ($ext === 'jpeg' ? 'jpg' : $ext),
                    'mime' => strtolower($m[3]),
                    'data' => (string) base64_decode(preg_replace('/\s+/', '', $m[4]) ?? '', true),
                    'cid' => $cid,
                ];
                return $m[1] . $m[2] . 'cid:' . $cid . $m[2];
            },
            $this->html
        );
    }

    public function build(): string
    {
        $h = [];
        $h[] = 'Date: ' . date('r');
        $h[] = 'From: ' . self::formatAddress($this->from);
        if ($this->to) {
            $h[] = 'To: ' . self::formatList($this->to);
        }
        if ($this->cc) {
            $h[] = 'Cc: ' . self::formatList($this->cc);
        }
        if ($this->replyTo) {
            $h[] = 'Reply-To: ' . self::formatList($this->replyTo);
        }
        $h[] = 'Subject: ' . self::encodeHeader($this->subject, 9);
        $h[] = 'Message-ID: <' . $this->messageId() . '>';
        if ($this->inReplyTo) {
            $h[] = 'In-Reply-To: <' . trim($this->inReplyTo, '<> ') . '>';
        }
        if (trim($this->references) !== '') {
            $h[] = 'References: ' . self::foldIds($this->references);
        }
        foreach ($this->extraHeaders as $name => $value) {
            if (preg_match('/^[A-Za-z0-9-]+$/', (string) $name)) {
                $h[] = $name . ': ' . self::encodeHeader((string) $value, strlen((string) $name) + 2);
            }
        }
        $h[] = 'MIME-Version: 1.0';

        $text = $this->text !== '' ? $this->text : ($this->html !== null ? HtmlToText::convert($this->html) : '');
        $body = $this->textPart('text/plain', $text);
        $attachments = $this->attachments;
        if ($this->html !== null || $this->calendar !== null) {
            $altParts = [$body];
            if ($this->html !== null) {
                $altParts[] = $this->textPart('text/html', $this->html);
            }
            if ($this->calendar !== null) {
                // Wie Outlook/Google: text/calendar als Alternative, zusätzlich invite.ics als Anhang
                $method = preg_replace('/[^A-Z]/', '', strtoupper((string) $this->calendar['method'])) ?: 'REQUEST';
                $altParts[] = "Content-Type: text/calendar; charset=UTF-8; method={$method}\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                    . rtrim(chunk_split(base64_encode((string) $this->calendar['ics']), 76, "\r\n"));
                $attachments[] = ['filename' => $method === 'REPLY' ? 'antwort.ics' : 'invite.ics', 'mime' => 'application/ics', 'data' => (string) $this->calendar['ics']];
            }
            $alt = $this->multipart('alternative', $altParts);
            $body = $alt;
            if ($this->inline) {
                $parts = [$alt];
                foreach ($this->inline as $img) {
                    $parts[] = $this->binaryPart($img['mime'], $img['filename'], $img['data'], 'inline', $img['cid']);
                }
                $body = $this->multipart('related', $parts);
            }
        }
        if ($attachments) {
            $parts = [$body];
            foreach ($attachments as $a) {
                $parts[] = $this->binaryPart($a['mime'], $a['filename'], $a['data'], 'attachment', $a['cid'] ?? null);
            }
            $body = $this->multipart('mixed', $parts);
        }

        return implode("\r\n", $h) . "\r\n" . $body;
    }

    /** Teile bestehen aus "Kopfzeilen\r\n\r\nRumpf". */
    private function textPart(string $type, string $content): string
    {
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        $content = str_replace("\n", "\r\n", $content);
        $encoded = quoted_printable_encode($content);
        return "Content-Type: {$type}; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n" . $encoded;
    }

    private function binaryPart(string $mime, string $filename, string $data, string $disposition, ?string $cid): string
    {
        $mime = preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $mime) ? $mime : 'application/octet-stream';
        if (strtolower($mime) === 'message/rfc822') {
            // Eingebettete Nachricht möglichst unverändert (7bit); sonst Base64, das alle gängigen Programme lesen
            $data = preg_replace("/\r?\n/", "\r\n", $data) ?? $data;
            if (!preg_match('/[^\x00-\x7f]/', $data) && !preg_match('/[^\r\n]{999,}/', $data)) {
                return "Content-Type: message/rfc822\r\nContent-Disposition: {$disposition}; " . self::paramValue('filename', $filename) . "\r\n\r\n" . rtrim($data, "\r\n");
            }
        }
        $name = self::paramValue('name', $filename);
        $fname = self::paramValue('filename', $filename);
        $head = "Content-Type: {$mime}; {$name}\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: {$disposition}; {$fname}\r\n";
        if ($cid !== null) {
            $head .= 'Content-ID: <' . $cid . ">\r\n";
        }
        return $head . "\r\n" . rtrim(chunk_split(base64_encode($data), 76, "\r\n"));
    }

    private function multipart(string $subtype, array $parts): string
    {
        $boundary = '=_mmc_' . bin2hex(random_bytes(12));
        $out = "Content-Type: multipart/{$subtype}; boundary=\"{$boundary}\"\r\n\r\n";
        foreach ($parts as $p) {
            $out .= '--' . $boundary . "\r\n" . $p . "\r\n";
        }
        return $out . '--' . $boundary . "--\r\n";
    }

    private static function paramValue(string $key, string $value): string
    {
        $value = str_replace(["\r", "\n", '"', '\\'], ['', '', "'", '_'], $value);
        if (preg_match('/^[\x20-\x7e]*$/', $value)) {
            return $key . '="' . $value . '"';
        }
        return $key . "*=UTF-8''" . rawurlencode($value);
    }

    public static function formatAddress(array $a): string
    {
        $email = str_replace(["\r", "\n", '<', '>', ','], '', trim($a['email']));
        $name = trim(str_replace(["\r", "\n"], ' ', (string) ($a['name'] ?? '')));
        if ($name === '') {
            return $email;
        }
        if (preg_match('/^[\x20-\x7e]*$/', $name)) {
            return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $name) . '" <' . $email . '>';
        }
        return mb_encode_mimeheader($name, 'UTF-8', 'B', "\r\n ", 6) . ' <' . $email . '>';
    }

    public static function formatList(array $list): string
    {
        return implode(",\r\n ", array_map([self::class, 'formatAddress'], $list));
    }

    public static function encodeHeader(string $value, int $offset = 0): string
    {
        $value = trim(str_replace(["\r", "\n"], ' ', $value));
        if (preg_match('/^[\x20-\x7e]*$/', $value) && strlen($value) + $offset < 78) {
            return $value;
        }
        if (preg_match('/^[\x20-\x7e]*$/', $value)) {
            return wordwrap($value, 76 - $offset, "\r\n ", false);
        }
        return mb_encode_mimeheader($value, 'UTF-8', 'B', "\r\n ", $offset);
    }

    private static function foldIds(string $refs): string
    {
        preg_match_all('/<[^>]+>/', $refs, $m);
        $ids = array_slice($m[0], -20);
        return implode("\r\n ", $ids);
    }
}
