<?php
declare(strict_types=1);

namespace App\Mail\Mime;

/** Ein Teil einer MIME-Nachricht (oder die Nachricht selbst). */
final class MimePart
{
    /** @var MimePart[] */
    public array $parts = [];
    public string $contentType = 'text/plain';
    public array $ctParams = [];
    public ?string $disposition = null;
    public array $dispParams = [];
    public string $transferEncoding = '7bit';

    /** @param array<string,string[]> $headers */
    public function __construct(
        public string $partId,
        public array $headers,
        public string $rawBody,
    ) {
        [$this->contentType, $this->ctParams] = HeaderDecoder::parseParams($this->header('content-type') ?? 'text/plain');
        if ($this->contentType === '' || !str_contains($this->contentType, '/')) {
            $this->contentType = 'text/plain';
        }
        if (($cd = $this->header('content-disposition')) !== null) {
            [$disp, $this->dispParams] = HeaderDecoder::parseParams($cd);
            $this->disposition = $disp !== '' ? $disp : null;
        }
        $this->transferEncoding = strtolower(trim((string) ($this->header('content-transfer-encoding') ?? '7bit')));
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)][0] ?? null;
    }

    public function headerAll(string $name): array
    {
        return $this->headers[strtolower($name)] ?? [];
    }

    public function isMultipart(): bool
    {
        return str_starts_with($this->contentType, 'multipart/');
    }

    public function decodedBody(): string
    {
        return match ($this->transferEncoding) {
            'base64' => (string) base64_decode(preg_replace('/[^A-Za-z0-9+\/=]/', '', $this->rawBody) ?? '', false),
            'quoted-printable' => quoted_printable_decode(str_replace("\r\n", "\n", $this->rawBody)),
            default => $this->rawBody,
        };
    }

    /** Textinhalt in UTF-8 (format=flowed wird entfaltet). */
    public function text(): string
    {
        $text = Charset::toUtf8($this->decodedBody(), $this->ctParams['charset'] ?? null);
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if ($this->contentType === 'text/plain' && strtolower($this->ctParams['format'] ?? '') === 'flowed') {
            $text = self::unflow($text, strtolower($this->ctParams['delsp'] ?? '') === 'yes');
        }
        return $text;
    }

    public function filename(): ?string
    {
        $name = $this->dispParams['filename'] ?? $this->ctParams['name'] ?? null;
        if ($name === null || trim($name) === '') {
            return null;
        }
        $name = str_replace(['/', '\\', "\0"], '_', HeaderDecoder::clean($name));
        return trim($name);
    }

    public function contentId(): ?string
    {
        $cid = $this->header('content-id');
        return $cid !== null ? trim($cid, " \t<>") : null;
    }

    public function isAttachment(): bool
    {
        return $this->disposition === 'attachment';
    }

    /** Geschätzte Größe nach Dekodierung. */
    public function size(): int
    {
        return $this->transferEncoding === 'base64' ? (int) floor(strlen($this->rawBody) * 3 / 4) : strlen($this->rawBody);
    }

    /** @return MimePart[] alle Blätter in Reihenfolge */
    public function leaves(): array
    {
        if (!$this->parts) {
            return [$this];
        }
        $out = [];
        foreach ($this->parts as $p) {
            array_push($out, ...$p->leaves());
        }
        return $out;
    }

    public function find(string $partId): ?MimePart
    {
        if ($this->partId === $partId) {
            return $this;
        }
        foreach ($this->parts as $p) {
            if (($f = $p->find($partId)) !== null) {
                return $f;
            }
        }
        return null;
    }

    private static function unflow(string $text, bool $delsp): string
    {
        $lines = explode("\n", $text);
        $out = [];
        $buf = null;
        foreach ($lines as $line) {
            $quote = '';
            if (preg_match('/^(>+)/', $line, $m)) {
                $quote = $m[1];
            }
            $content = substr($line, strlen($quote));
            if (str_starts_with($content, ' ')) {
                $content = substr($content, 1); // space-stuffing
            }
            $soft = str_ends_with($content, ' ') && $content !== '-- ';
            if ($soft && $delsp) {
                $content = substr($content, 0, -1);
            }
            if ($buf !== null && $buf[0] === $quote) {
                $buf[1] .= $content;
            } else {
                if ($buf !== null) {
                    $out[] = ($buf[0] !== '' ? $buf[0] . ' ' : '') . $buf[1];
                }
                $buf = [$quote, $content];
            }
            if (!$soft) {
                $out[] = ($buf[0] !== '' ? $buf[0] . ' ' : '') . $buf[1];
                $buf = null;
            }
        }
        if ($buf !== null) {
            $out[] = ($buf[0] !== '' ? $buf[0] . ' ' : '') . $buf[1];
        }
        return implode("\n", $out);
    }
}
