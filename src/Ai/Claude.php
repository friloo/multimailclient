<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Config;
use App\Core\Crypto;
use App\Core\Settings;

/**
 * Schlanker Client für die Claude Messages API (POST /v1/messages).
 *
 * Bewusst ohne SDK: Die Anwendung hat keine Laufzeit-Abhängigkeiten (kein vendor/ auf dem
 * Server, vendor/ ist zudem vor dem Updater geschützt). Der Aufruf ist ein einzelner HTTPS-POST.
 */
final class Claude implements Model
{
    public const API_VERSION = '2026-10-21';
    public const DEFAULT_MODEL = 'claude-opus-5-5';
    public const FALLBACK_BETA = 'server-side-fallback-2026-07-01';
    /** Modelle, für die serverseitige Ausweichmodelle bei Ablehnungen angeboten werden. */
    private const FALLBACK_MODELS = ['claude-opus-5-5', 'claude-opus-5', 'claude-fable-5-2', 'claude-fable-5-1', 'claude-sonnet-5-5'];

    /** @var callable(string, string, array, ?string): array{status:int, body:string} */
    private $transport;

    public function __construct(
        private string $apiKey,
        private string $model = self::DEFAULT_MODEL,
        ?callable $transport = null,
        private string $baseUrl = 'https://api.anthropic.com',
    ) {
        $this->transport = $transport ?? [self::class, 'curl'];
    }

    /** Client aus den gespeicherten Einstellungen; null, wenn kein Schlüssel hinterlegt ist. */
    public static function fromSettings(): ?self
    {
        $enc = (string) Settings::get('anthropic_api_key', '');
        if ($enc === '') {
            return null;
        }
        try {
            $key = Crypto::fromConfig()->decrypt($enc);
        } catch (\Throwable) {
            throw new AiException('Der gespeicherte API-Schlüssel lässt sich nicht entschlüsseln. Bitte in den Einstellungen neu eingeben.');
        }
        $model = (string) Settings::get('ai_model', self::DEFAULT_MODEL) ?: self::DEFAULT_MODEL;
        $base = rtrim((string) Config::get('anthropic_base_url', 'https://api.anthropic.com'), '/');
        return new self($key, $model, null, $base);
    }

    public static function validModel(string $m): bool
    {
        return (bool) preg_match('/^claude-[a-z0-9][a-z0-9.\-]{1,60}$/', $m);
    }

    public function model(): string
    {
        return $this->model;
    }

    public function label(): string
    {
        return 'Claude';
    }

    /** Modelle des Kontos (GET /v1/models), neueste zuerst. */
    public function models(): array
    {
        $res = ($this->transport)('GET', $this->baseUrl . '/v1/models?limit=100', $this->headers(false), null);
        if ($res['status'] !== 200) {
            throw self::httpError($res['status'], $res['body']);
        }
        $data = json_decode($res['body'], true);
        $out = [];
        foreach ((array) ($data['data'] ?? []) as $m) {
            if (is_array($m) && is_string($m['id'] ?? null)) {
                $out[] = $m['id'];
            }
        }
        return $out;
    }

    /** Baut den Anfragekörper. Bewusst ohne temperature/top_p/top_k und ohne „thinking: disabled“ – beides lehnt die API ab. */
    public function buildRequest(string $system, string $user, int $maxTokens = 8000, string $effort = 'low', ?array $schema = null): array
    {
        $body = [
            'model' => $this->model,
            'max_tokens' => $maxTokens,
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $user]],
            'output_config' => ['effort' => $effort],
        ];
        if ($schema !== null) {
            $body['output_config']['format'] = ['type' => 'json_schema', 'schema' => $schema];
        }
        if (in_array($this->model, self::FALLBACK_MODELS, true)) {
            $body['fallbacks'] = 'default';
        }
        return $body;
    }

    public function headers(bool $withFallback): array
    {
        $h = [
            'x-api-key: ' . $this->apiKey,
            'anthropic-version: ' . self::API_VERSION,
            'content-type: application/json',
            'accept: application/json',
        ];
        if ($withFallback) {
            $h[] = 'anthropic-beta: ' . self::FALLBACK_BETA;
        }
        return $h;
    }

    /** Sendet eine Nachricht und liefert den Antworttext. */
    public function complete(string $system, string $user, int $maxTokens = 8000, string $effort = 'low', ?array $schema = null): string
    {
        $body = $this->buildRequest($system, $user, $maxTokens, $effort, $schema);
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $res = ($this->transport)('POST', $this->baseUrl . '/v1/messages', $this->headers(isset($body['fallbacks'])), $json);
        return self::parseMessage($res['status'], $res['body']);
    }

    /** Prüft Schlüssel und Modell, ohne Tokens zu verbrauchen (GET /v1/models/{id}). */
    public function test(): array
    {
        $res = ($this->transport)('GET', $this->baseUrl . '/v1/models/' . rawurlencode($this->model), $this->headers(false), null);
        if ($res['status'] !== 200) {
            throw self::httpError($res['status'], $res['body']);
        }
        $data = json_decode($res['body'], true);
        return ['model' => (string) ($data['id'] ?? $this->model), 'name' => (string) ($data['display_name'] ?? $this->model)];
    }

    public static function parseMessage(int $status, string $raw): string
    {
        if ($status !== 200) {
            throw self::httpError($status, $raw);
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['content']) || !is_array($data['content'])) {
            throw new AiException('Unerwartete Antwort von Claude.');
        }
        $stop = (string) ($data['stop_reason'] ?? '');
        if ($stop === 'refusal') {
            throw new AiException('Claude hat diese Anfrage abgelehnt. Der Text wurde nicht verändert.');
        }
        $text = '';
        foreach ($data['content'] as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text .= (string) ($block['text'] ?? '');
            }
        }
        if ($stop === 'max_tokens') {
            throw new AiException('Der Text ist zu lang für eine Umformulierung. Bitte einen kürzeren Abschnitt markieren.');
        }
        if (trim($text) === '') {
            throw new AiException('Claude hat keinen Text geliefert.');
        }
        return $text;
    }

    public static function httpError(int $status, string $raw): AiException
    {
        $data = json_decode($raw, true);
        $detail = is_array($data) ? (string) ($data['error']['message'] ?? '') : '';
        $detail = mb_substr(trim($detail), 0, 300);
        $msg = match (true) {
            $status === 0 => 'Claude ist nicht erreichbar' . ($detail !== '' ? ': ' . $detail : '.'),
            $status === 401 => 'Der API-Schlüssel wurde abgelehnt. Bitte in den Einstellungen prüfen.',
            $status === 403 => 'Der API-Schlüssel hat keine Berechtigung für diese Anfrage.',
            $status === 404 => 'Das eingestellte Modell ist nicht verfügbar.',
            $status === 413 => 'Der Text ist zu lang.',
            $status === 429 => 'Zu viele Anfragen oder Kontingent erschöpft. Bitte später erneut versuchen.',
            $status === 529, $status === 503 => 'Claude ist gerade überlastet. Bitte gleich noch einmal versuchen.',
            $status >= 500 => 'Fehler bei Anthropic (HTTP ' . $status . '). Bitte später erneut versuchen.',
            default => 'Anfrage an Claude fehlgeschlagen (HTTP ' . $status . ')' . ($detail !== '' ? ': ' . $detail : '.'),
        };
        return new AiException($msg);
    }

    /** @return array{status: int, body: string} */
    public static function curl(string $method, string $url, array $headers, ?string $body): array
    {
        if (!function_exists('curl_init')) {
            throw new AiException('Die PHP-Erweiterung „curl“ fehlt auf dem Server.');
        }
        $ch = curl_init($url);
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 110,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => 'MultiMailClient',
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($resp === false) {
            return ['status' => 0, 'body' => json_encode(['error' => ['message' => $err]])];
        }
        return ['status' => $status, 'body' => (string) $resp];
    }
}
