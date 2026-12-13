<?php
declare(strict_types=1);

namespace App\Core;

final class Request
{
    public array $params = [];
    private ?array $json = null;

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly string $basePath,
        public readonly array $query,
        public readonly array $post,
        public readonly array $headers,
        public readonly array $server,
        public readonly array $files = [],
        private readonly string $rawBody = '',
    ) {
    }

    public static function fromGlobals(): self
    {
        $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php');
        $base = rtrim(str_replace('\\', '/', dirname($script)), '/');
        if ($base === '.' || $base === '/') {
            $base = '';
        }
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
        }
        if (str_starts_with($path, '/index.php')) {
            $path = substr($path, strlen('/index.php'));
        }
        $path = '/' . trim($path, '/');

        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = (string) $v;
            }
        }
        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $k => $h) {
            if (isset($_SERVER[$k])) {
                $headers[$h] = (string) $_SERVER[$k];
            }
        }
        if (!isset($headers['authorization'])) {
            foreach (['REDIRECT_HTTP_AUTHORIZATION', 'HTTP_AUTHORIZATION'] as $k) {
                if (!empty($_SERVER[$k])) {
                    $headers['authorization'] = (string) $_SERVER[$k];
                    break;
                }
            }
        }

        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            $path,
            $base,
            $_GET,
            $_POST,
            $headers,
            $_SERVER,
            $_FILES,
            (string) file_get_contents('php://input'),
        );
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function isJson(): bool
    {
        return str_contains((string) $this->header('content-type'), 'application/json');
    }

    public function json(): array
    {
        if ($this->json === null) {
            $data = json_decode($this->rawBody, true);
            $this->json = is_array($data) ? $data : [];
        }
        return $this->json;
    }

    public function rawBody(): string
    {
        return $this->rawBody;
    }

    /** Eingabe aus JSON-Body, Formular oder Query. */
    public function input(string $key, mixed $default = null): mixed
    {
        if ($this->isJson()) {
            $j = $this->json();
            if (array_key_exists($key, $j)) {
                return $j[$key];
            }
        }
        return $this->post[$key] ?? $this->query[$key] ?? $default;
    }

    public function all(): array
    {
        return array_merge($this->query, $this->post, $this->isJson() ? $this->json() : []);
    }

    public function param(string $key): ?string
    {
        return isset($this->params[$key]) ? (string) $this->params[$key] : null;
    }

    public function ip(): string
    {
        return (string) ($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public function isHttps(): bool
    {
        $https = strtolower((string) ($this->server['HTTPS'] ?? ''));
        if ($https !== '' && $https !== 'off') {
            return true;
        }
        if ((string) ($this->server['SERVER_PORT'] ?? '') === '443') {
            return true;
        }
        return strtolower((string) $this->header('x-forwarded-proto')) === 'https';
    }

    public function host(): string
    {
        return (string) ($this->server['HTTP_HOST'] ?? $this->server['SERVER_NAME'] ?? 'localhost');
    }

    public function baseUrl(): string
    {
        return ($this->isHttps() ? 'https' : 'http') . '://' . $this->host() . $this->basePath;
    }

    public function url(string $path = '/'): string
    {
        return $this->basePath . '/' . ltrim($path, '/');
    }

    public function wantsJson(): bool
    {
        return str_starts_with($this->path, '/api/') || str_starts_with($this->path, '/admin/update/')
            || str_contains((string) $this->header('accept'), 'application/json');
    }
}
