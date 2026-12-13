<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Minimaler Router. Muster wie "/api/messages/{id:\d+}".
 * Optionen je Route: auth (Login nötig), admin, csrf (bei schreibenden Methoden standardmäßig an).
 */
final class Router
{
    private array $routes = [];

    public function add(string|array $methods, string $pattern, callable $handler, array $options = []): void
    {
        $regex = preg_replace_callback('/\{(\w+)(?::([^}]+))?\}/', static function ($m) {
            return '(?P<' . $m[1] . '>' . ($m[2] ?? '[^/]+') . ')';
        }, $pattern);
        foreach ((array) $methods as $method) {
            $this->routes[] = [
                'method' => strtoupper($method),
                'regex' => '#^' . $regex . '$#',
                'handler' => $handler,
                'options' => $options + ['auth' => true, 'admin' => false, 'csrf' => null],
            ];
        }
    }

    public function get(string $p, callable $h, array $o = []): void
    {
        $this->add('GET', $p, $h, $o);
    }

    public function post(string $p, callable $h, array $o = []): void
    {
        $this->add('POST', $p, $h, $o);
    }

    /** @return array{0: ?array, 1: bool} [Route oder null, Pfad existiert mit anderer Methode] */
    public function match(Request $req): array
    {
        $pathExists = false;
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $req->path, $m)) {
                continue;
            }
            $pathExists = true;
            $method = $req->method === 'HEAD' ? 'GET' : $req->method;
            if ($route['method'] !== $method) {
                continue;
            }
            $req->params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            return [$route, true];
        }
        return [null, $pathExists];
    }
}
