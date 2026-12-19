<?php
declare(strict_types=1);

namespace App\Ai;

/**
 * Client für Dienste mit OpenAI-kompatibler Schnittstelle (POST {basis}/chat/completions):
 * OpenAI, Mistral, Google Gemini, OpenRouter, Ollama, LM Studio und andere.
 *
 * Wie Claude ein einzelner HTTPS-Aufruf ohne SDK. Strukturierte Antworten werden über
 * response_format angefordert und zusätzlich im Systemtext beschrieben; lehnt ein Dienst
 * Zusatzfelder ab (HTTP 400), wird einmal mit der schlichten Anfrage wiederholt.
 */
final class OpenAiCompatible implements Model
{
    /** @var callable(string, string, array, ?string): array{status:int, body:string} */
    private $transport;

    /**
     * @param string $jsonMode 'schema' (response_format json_schema), 'object' (json_object) oder 'none'
     * @param string $tokenParam 'max_tokens' oder 'max_completion_tokens'
     */
    public function __construct(
        private string $label,
        private string $baseUrl,
        private string $apiKey,
        private string $model,
        private string $jsonMode = 'object',
        private string $tokenParam = 'max_tokens',
        ?callable $transport = null,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->transport = $transport ?? [Claude::class, 'curl'];
    }

    public function model(): string
    {
        return $this->model;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function headers(): array
    {
        $h = ['content-type: application/json', 'accept: application/json'];
        if ($this->apiKey !== '') {
            $h[] = 'authorization: Bearer ' . $this->apiKey;
        }
        return $h;
    }

    /** Anfragekörper; $plain lässt alle optionalen Felder weg. */
    public function buildRequest(string $system, string $user, int $maxTokens = 8000, string $effort = 'low', ?array $schema = null, bool $plain = false): array
    {
        if ($schema !== null) {
            $system .= "\n\nAntworte ausschließlich mit einem JSON-Objekt nach diesem JSON-Schema – ohne Code-Zäune, ohne Text davor oder danach:\n"
                . json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $body = [
            'model' => $this->model,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
            // Denkende Modelle verbrauchen einen Teil des Budgets für ihre Überlegungen.
            $this->tokenParam => min(32000, $maxTokens * 3),
        ];
        if ($plain) {
            return $body;
        }
        if ($schema !== null && $this->jsonMode === 'schema') {
            $body['response_format'] = ['type' => 'json_schema', 'json_schema' => ['name' => 'antwort', 'schema' => $schema]];
        } elseif ($schema !== null && $this->jsonMode === 'object') {
            $body['response_format'] = ['type' => 'json_object'];
        }
        if ($this->tokenParam === 'max_completion_tokens' && in_array($effort, ['low', 'medium', 'high'], true)) {
            $body['reasoning_effort'] = $effort;
        }
        return $body;
    }

    public function complete(string $system, string $user, int $maxTokens = 8000, string $effort = 'low', ?array $schema = null): string
    {
        $body = $this->buildRequest($system, $user, $maxTokens, $effort, $schema);
        $res = $this->post($body);
        if ($res['status'] === 400 && (isset($body['response_format']) || isset($body['reasoning_effort']))) {
            $res = $this->post($this->buildRequest($system, $user, $maxTokens, $effort, $schema, true));
        }
        return $this->parseMessage($res['status'], $res['body']);
    }

    public function models(): array
    {
        $res = ($this->transport)('GET', $this->baseUrl . '/models', $this->headers(), null);
        if ($res['status'] !== 200) {
            throw $this->httpError($res['status'], $res['body']);
        }
        $data = json_decode($res['body'], true);
        $list = is_array($data) ? ($data['data'] ?? $data['models'] ?? []) : [];
        $out = [];
        foreach ((array) $list as $m) {
            $id = is_array($m) ? ($m['id'] ?? $m['name'] ?? null) : $m;
            if (is_string($id) && $id !== '') {
                $out[] = preg_replace('#^models/#', '', $id) ?? $id;
            }
        }
        sort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return array_values(array_unique($out));
    }

    public function test(): array
    {
        try {
            $models = $this->models();
        } catch (AiException $e) {
            $models = null;
            // Manche Server kennen /models nicht – dann eine winzige Probeanfrage.
            $res = $this->post($this->buildRequest('Antworte nur mit OK.', 'Test', 16, 'low', null, true));
            $this->parseMessage($res['status'], $res['body'], true);
        }
        if ($models !== null && $models !== [] && !in_array($this->model, $models, true)) {
            throw new AiException('Die Verbindung steht, aber das Modell „' . $this->model . '“ bietet ' . $this->label . ' nicht an. Mit „Modelle laden“ sehen Sie die verfügbaren.');
        }
        return ['model' => $this->model, 'name' => $this->model . ' (' . $this->label . ')'];
    }

    /** @return array{status:int, body:string} */
    private function post(array $body): array
    {
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return ($this->transport)('POST', $this->baseUrl . '/chat/completions', $this->headers(), $json);
    }

    public function parseMessage(int $status, string $raw, bool $allowShort = false): string
    {
        if ($status !== 200) {
            throw $this->httpError($status, $raw);
        }
        $data = json_decode($raw, true);
        $choice = is_array($data) ? ($data['choices'][0] ?? null) : null;
        if (!is_array($choice)) {
            $err = is_array($data) ? self::errorDetail($data) : '';
            throw new AiException('Unerwartete Antwort von ' . $this->label . ($err !== '' ? ': ' . $err : '.'));
        }
        $finish = (string) ($choice['finish_reason'] ?? '');
        $content = $choice['message']['content'] ?? '';
        if (is_array($content)) {
            $content = implode('', array_map(static fn ($p) => is_array($p) ? (string) ($p['text'] ?? '') : (string) $p, $content));
        }
        // Überlegungen mancher Modelle (z. B. über Ollama) gehören nicht in die Antwort.
        $text = trim(preg_replace('#<think>.*?</think>#s', '', (string) $content) ?? (string) $content);
        if ($finish === 'content_filter' || ($choice['message']['refusal'] ?? null)) {
            throw new AiException($this->label . ' hat diese Anfrage abgelehnt. Der Text wurde nicht verändert.');
        }
        if ($finish === 'length' && !$allowShort) {
            throw new AiException('Der Text ist zu lang für eine Umformulierung. Bitte einen kürzeren Abschnitt markieren.');
        }
        if ($text === '' && !$allowShort) {
            throw new AiException($this->label . ' hat keinen Text geliefert.');
        }
        return $text;
    }

    public function httpError(int $status, string $raw): AiException
    {
        $data = json_decode($raw, true);
        $detail = is_array($data) ? self::errorDetail($data) : '';
        $l = $this->label;
        $msg = match (true) {
            $status === 0 => $l . ' ist nicht erreichbar' . ($detail !== '' ? ': ' . $detail : '.'),
            $status === 401 => 'Der API-Schlüssel wurde abgelehnt. Bitte in den Einstellungen prüfen.',
            $status === 403 => 'Der API-Schlüssel hat keine Berechtigung für diese Anfrage.',
            $status === 404 => 'Adresse oder Modell nicht gefunden. Bitte Server-Adresse und Modell prüfen.',
            $status === 413 => 'Der Text ist zu lang.',
            $status === 429 => 'Zu viele Anfragen oder Kontingent erschöpft. Bitte später erneut versuchen.',
            $status === 503, $status === 529 => $l . ' ist gerade überlastet. Bitte gleich noch einmal versuchen.',
            $status >= 500 => 'Fehler bei ' . $l . ' (HTTP ' . $status . '). Bitte später erneut versuchen.',
            default => 'Anfrage an ' . $l . ' fehlgeschlagen (HTTP ' . $status . ')' . ($detail !== '' ? ': ' . $detail : '.'),
        };
        return new AiException($msg);
    }

    private static function errorDetail(array $data): string
    {
        $e = $data['error'] ?? $data['message'] ?? $data['detail'] ?? '';
        if (is_array($e)) {
            $e = $e['message'] ?? '';
        }
        return mb_substr(trim(is_string($e) ? $e : ''), 0, 300);
    }
}
