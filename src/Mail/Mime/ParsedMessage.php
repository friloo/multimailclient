<?php
declare(strict_types=1);

namespace App\Mail\Mime;

/** Aufbereitete Nachricht: Kopfzeilen, Text-/HTML-Inhalt und Anhänge. */
final class ParsedMessage
{
    public string $subject = '';
    public array $from = ['name' => '', 'email' => ''];
    public array $to = [];
    public array $cc = [];
    public array $replyTo = [];
    public ?string $date = null;
    public ?string $messageId = null;
    public ?string $inReplyTo = null;
    public string $references = '';
    public ?string $text = null;
    public ?string $html = null;
    /** @var array<int, array{part: string, filename: string, mime: string, size: int, cid: ?string, inline: bool}> */
    public array $attachments = [];
    /** @var array<string,string> cid => partId */
    public array $cidMap = [];
    public ?string $listUnsubscribe = null;
    public ?string $listUnsubscribePost = null;
    public ?string $listId = null;
    public MimePart $root;

    public static function fromRaw(string $raw): self
    {
        $root = MimeParser::parse($raw);
        $m = new self();
        $m->root = $root;
        $m->subject = HeaderDecoder::decode((string) $root->header('subject'));
        $m->from = AddressParser::first($root->header('from'));
        $m->to = AddressParser::parse(implode(', ', $root->headerAll('to')));
        $m->cc = AddressParser::parse(implode(', ', $root->headerAll('cc')));
        $m->replyTo = AddressParser::parse($root->header('reply-to'));
        $m->date = HeaderDecoder::parseDate($root->header('date'));
        $m->messageId = self::idHeader($root->header('message-id'));
        $m->inReplyTo = self::idHeader($root->header('in-reply-to'));
        $m->references = trim(preg_replace('/\s+/', ' ', (string) $root->header('references')) ?? '');
        $m->listUnsubscribe = $root->header('list-unsubscribe');
        $m->listUnsubscribePost = $root->header('list-unsubscribe-post');
        $m->listId = $root->header('list-id') !== null ? HeaderDecoder::decode((string) $root->header('list-id')) : null;

        $m->collectBodies($root);

        foreach ($root->leaves() as $leaf) {
            if ($leaf->isMultipart()) {
                continue;
            }
            if ($leaf === $m->textPart || $leaf === $m->htmlPart) {
                continue;
            }
            $cid = $leaf->contentId();
            $inline = false;
            if ($cid !== null && $m->html !== null && stripos($m->html, 'cid:' . $cid) !== false) {
                $inline = true;
                $m->cidMap[$cid] = $leaf->partId;
            }
            $name = $leaf->filename();
            if ($name === null) {
                $ext = self::extensionFor($leaf->contentType);
                $name = $leaf->contentType === 'message/rfc822' ? 'Weitergeleitete-Nachricht.eml' : 'Anhang-' . $leaf->partId . $ext;
            }
            $m->attachments[] = [
                'part' => $leaf->partId,
                'filename' => $name,
                'mime' => $leaf->contentType,
                'size' => $leaf->size(),
                'cid' => $cid,
                'inline' => $inline,
            ];
        }
        return $m;
    }

    private ?MimePart $textPart = null;
    private ?MimePart $htmlPart = null;

    private function collectBodies(MimePart $root): void
    {
        $this->walk($root);
        if ($this->textPart !== null) {
            $this->text = $this->textPart->text();
        }
        if ($this->htmlPart !== null) {
            $this->html = $this->htmlPart->text();
        }
    }

    private function walk(MimePart $part): void
    {
        if ($part->isMultipart()) {
            foreach ($part->parts as $child) {
                $this->walk($child);
            }
            return;
        }
        if ($part->isAttachment() || ($part->filename() !== null && $part->disposition !== 'inline')) {
            return;
        }
        if ($part->contentType === 'text/plain' && $this->textPart === null) {
            $this->textPart = $part;
        } elseif ($part->contentType === 'text/html' && $this->htmlPart === null) {
            $this->htmlPart = $part;
        }
    }

    public function part(string $partId): ?MimePart
    {
        return $this->root->find($partId);
    }

    public function hasRemoteContent(): bool
    {
        return $this->html !== null && (bool) preg_match('/(src|background)\s*=\s*["\']?\s*https?:|url\(\s*["\']?\s*https?:/i', $this->html);
    }

    /** Kurzvorschau aus Text oder HTML. */
    public function snippet(int $length = 200): string
    {
        $text = $this->text ?? ($this->html !== null ? \App\Mail\HtmlToText::convert($this->html) : '');
        return self::makeSnippet($text, $length);
    }

    public static function makeSnippet(string $text, int $length = 200): string
    {
        $lines = array_filter(explode("\n", $text), static fn ($l) => !str_starts_with(ltrim($l), '>'));
        $s = trim(preg_replace('/\s+/u', ' ', implode(' ', $lines)) ?? '');
        return mb_substr($s, 0, $length);
    }

    private static function idHeader(?string $v): ?string
    {
        if ($v === null) {
            return null;
        }
        if (preg_match('/<([^>]+)>/', $v, $m)) {
            return trim($m[1]);
        }
        $v = trim($v);
        return $v !== '' ? $v : null;
    }

    private static function extensionFor(string $mime): string
    {
        return match ($mime) {
            'text/plain' => '.txt',
            'text/html' => '.html',
            'text/calendar' => '.ics',
            'image/png' => '.png',
            'image/jpeg' => '.jpg',
            'image/gif' => '.gif',
            'application/pdf' => '.pdf',
            'message/delivery-status' => '.txt',
            default => '.bin',
        };
    }
}
