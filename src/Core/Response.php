<?php
declare(strict_types=1);

namespace App\Core;

final class Response
{
    /** Standard-CSP der Anwendung: keine Inline-Skripte, nichts Fremdes. */
    public const APP_CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; "
        . "img-src 'self' data: blob: https:; font-src 'self' data:; connect-src 'self'; frame-src 'self'; "
        . "object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'self'";

    private array $headers = [];
    private ?string $file = null;
    private bool $deleteFileAfterSend = false;

    public function __construct(private string $body = '', private int $status = 200, array $headers = [])
    {
        foreach ($headers as $k => $v) {
            $this->header($k, $v);
        }
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($html, $status, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function json(mixed $data, int $status = 200): self
    {
        $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return new self((string) $body, $status, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public static function error(string $message, int $status = 400, array $extra = []): self
    {
        return self::json(['ok' => false, 'error' => $message] + $extra, $status);
    }

    public static function redirect(string $url, int $status = 302): self
    {
        return new self('', $status, ['Location' => $url]);
    }

    public static function text(string $text, int $status = 200): self
    {
        return new self($text, $status, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public static function file(string $path, string $contentType, ?string $downloadName = null, bool $inline = false, bool $deleteAfter = false): self
    {
        $r = new self('', 200, [
            'Content-Type' => $contentType,
            'Content-Length' => (string) Vault::plainSize($path),
            'Cache-Control' => 'private, no-store',
        ]);
        if ($downloadName !== null) {
            $r->header('Content-Disposition', self::disposition($inline ? 'inline' : 'attachment', $downloadName));
        }
        $r->file = $path;
        $r->deleteFileAfterSend = $deleteAfter;
        return $r;
    }

    public static function disposition(string $type, string $filename): string
    {
        $ascii = preg_replace('/[^\x20-\x7e]|["\\\\]/', '_', $filename) ?: 'download';
        return $type . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($filename);
    }

    public function header(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    public function getHeader(string $name): ?string
    {
        return $this->headers[$name] ?? null;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            $defaults = [
                'X-Content-Type-Options' => 'nosniff',
                'Referrer-Policy' => 'no-referrer',
                'X-Frame-Options' => 'SAMEORIGIN',
                'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
                'Cross-Origin-Opener-Policy' => 'same-origin',
            ];
            $ct = $this->headers['Content-Type'] ?? 'text/html; charset=utf-8';
            if (str_starts_with($ct, 'text/html') && !isset($this->headers['Content-Security-Policy'])) {
                $defaults['Content-Security-Policy'] = self::APP_CSP;
            }
            foreach ($defaults + $this->headers as $k => $v) {
                header($k . ': ' . $v);
            }
        }
        if ($this->file !== null) {
            Vault::output($this->file);
            if ($this->deleteFileAfterSend) {
                @unlink($this->file);
            }
            return;
        }
        echo $this->body;
    }
}
