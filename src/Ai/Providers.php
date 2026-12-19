<?php
declare(strict_types=1);

namespace App\Ai;

use App\Core\Config;
use App\Core\Crypto;
use App\Core\Settings;

/**
 * Welche KI die Funktionen im Postfach bedient: Claude (Standard) oder ein Dienst mit
 * OpenAI-kompatibler Schnittstelle. Schlüssel, Modell und Adresse merkt sich jeder Anbieter
 * für sich, damit ein Wechsel nichts überschreibt.
 */
final class Providers
{
    public const DEFAULT = 'anthropic';

    /**
     * id => [Name, Kurzname, Basisadresse, Adresse änderbar, Schlüssel nötig, JSON-Modus, Token-Feld, Hinweis zum Schlüssel, Beispielmodell]
     */
    public const LIST = [
        'anthropic' => ['name' => 'Claude (Anthropic)', 'short' => 'Claude', 'base' => 'https://api.anthropic.com', 'editable' => false, 'key' => true,
            'key_hint' => 'Einen Schlüssel erstellen Sie in der Claude Console (console.anthropic.com → API Keys). Ein Claude-Abo (Pro/Max) oder ein Claude-Code-Zugang lässt sich hier nicht verwenden.',
            'model_hint' => 'claude-opus-5-5'],
        'openai' => ['name' => 'OpenAI (ChatGPT)', 'short' => 'OpenAI', 'base' => 'https://api.openai.com/v1', 'editable' => false, 'key' => true,
            'json' => 'schema', 'tokens' => 'max_completion_tokens',
            'key_hint' => 'Einen Schlüssel erstellen Sie unter platform.openai.com → API keys. Ein ChatGPT-Abo (Plus/Pro) lässt sich hier nicht verwenden.',
            'model_hint' => 'z. B. gpt-5-mini'],
        'mistral' => ['name' => 'Mistral AI (Frankreich)', 'short' => 'Mistral', 'base' => 'https://api.mistral.ai/v1', 'editable' => false, 'key' => true,
            'json' => 'object', 'tokens' => 'max_tokens',
            'key_hint' => 'Einen Schlüssel erstellen Sie unter console.mistral.ai → API Keys.',
            'model_hint' => 'z. B. mistral-large-latest'],
        'gemini' => ['name' => 'Google Gemini', 'short' => 'Gemini', 'base' => 'https://generativelanguage.googleapis.com/v1beta/openai', 'editable' => false, 'key' => true,
            'json' => 'schema', 'tokens' => 'max_tokens',
            'key_hint' => 'Einen Schlüssel erstellen Sie in Google AI Studio (aistudio.google.com → API-Schlüssel).',
            'model_hint' => 'z. B. gemini-2.5-flash'],
        'openrouter' => ['name' => 'OpenRouter (viele Modelle)', 'short' => 'OpenRouter', 'base' => 'https://openrouter.ai/api/v1', 'editable' => false, 'key' => true,
            'json' => 'object', 'tokens' => 'max_tokens',
            'key_hint' => 'Einen Schlüssel erstellen Sie unter openrouter.ai → Keys. Über OpenRouter erreichen Sie Modelle vieler Anbieter mit einem Schlüssel.',
            'model_hint' => 'anbieter/modell, z. B. mistralai/mistral-small'],
        'ollama' => ['name' => 'Ollama (eigener Rechner)', 'short' => 'Ollama', 'base' => 'http://localhost:11434/v1', 'editable' => true, 'key' => false,
            'json' => 'object', 'tokens' => 'max_tokens',
            'key_hint' => 'Ollama braucht keinen Schlüssel. Die Adresse muss vom Webserver aus erreichbar sein – bei gemietetem Webspace ist das ein eigener Server im Internet, nicht Ihr PC.',
            'model_hint' => 'z. B. llama3.3'],
        'custom' => ['name' => 'Eigene Adresse (OpenAI-kompatibel)', 'short' => 'KI', 'base' => '', 'editable' => true, 'key' => false,
            'json' => 'object', 'tokens' => 'max_tokens',
            'key_hint' => 'Für jeden Dienst mit OpenAI-kompatibler Schnittstelle, z. B. LM Studio, vLLM, LocalAI oder Anbieter in Europa. Schlüssel nur, wenn der Dienst einen verlangt.',
            'model_hint' => 'Name des Modells beim Dienst'],
    ];

    public static function current(): string
    {
        $p = (string) Settings::get('ai_provider', self::DEFAULT);
        return isset(self::LIST[$p]) ? $p : self::DEFAULT;
    }

    public static function exists(string $id): bool
    {
        return isset(self::LIST[$id]);
    }

    /** Einstellungsschlüssel des API-Schlüssels (Claude behält seinen bisherigen Namen). */
    public static function keySetting(string $id): string
    {
        return $id === 'anthropic' ? 'anthropic_api_key' : 'ai_key_' . $id;
    }

    public static function modelSetting(string $id): string
    {
        return $id === 'anthropic' ? 'ai_model' : 'ai_model_' . $id;
    }

    public static function hasKey(string $id): bool
    {
        return (string) Settings::get(self::keySetting($id), '') !== '';
    }

    public static function model(string $id): string
    {
        $m = trim((string) Settings::get(self::modelSetting($id), ''));
        return $m !== '' ? $m : ($id === 'anthropic' ? Claude::DEFAULT_MODEL : '');
    }

    public static function baseUrl(string $id): string
    {
        $p = self::LIST[$id];
        if ($id === 'anthropic') {
            return rtrim((string) Config::get('anthropic_base_url', $p['base']), '/');
        }
        if ($p['editable']) {
            $b = trim((string) Settings::get('ai_base_' . $id, ''));
            return rtrim($b !== '' ? $b : $p['base'], '/');
        }
        return $p['base'];
    }

    /** Ist der gewählte (oder angegebene) Anbieter vollständig eingerichtet? */
    public static function configured(?string $id = null): bool
    {
        $id ??= self::current();
        $p = self::LIST[$id];
        if ($p['key'] && !self::hasKey($id)) {
            return false;
        }
        return self::model($id) !== '' && self::baseUrl($id) !== '';
    }

    /** Kurzname des gewählten Anbieters für Hinweise („von Claude“, „von Mistral“). */
    public static function label(?string $id = null): string
    {
        return self::LIST[$id ?? self::current()]['short'];
    }

    /** Rechnername, an den Inhalte gehen – für den Datenschutzhinweis. */
    public static function host(?string $id = null): string
    {
        return (string) (parse_url(self::baseUrl($id ?? self::current()), PHP_URL_HOST) ?: '');
    }

    /** Client des gewählten Anbieters; null, wenn er nicht eingerichtet ist. */
    public static function fromSettings(): ?Model
    {
        return self::make(self::current());
    }

    /** @param string|null $model anderes Modell (z. B. nur zum Abfragen der Modellliste) */
    public static function make(string $id, ?string $model = null): ?Model
    {
        if ($model === null ? !self::configured($id) : ((self::LIST[$id]['key'] && !self::hasKey($id)) || self::baseUrl($id) === '')) {
            return null;
        }
        $model ??= self::model($id);
        $key = '';
        $enc = (string) Settings::get(self::keySetting($id), '');
        if ($enc !== '') {
            try {
                $key = Crypto::fromConfig()->decrypt($enc);
            } catch (\Throwable) {
                throw new AiException('Der gespeicherte API-Schlüssel lässt sich nicht entschlüsseln. Bitte in den Einstellungen neu eingeben.');
            }
        }
        if ($id === 'anthropic') {
            return new Claude($key, $model, null, self::baseUrl($id));
        }
        $p = self::LIST[$id];
        return new OpenAiCompatible($p['short'], self::baseUrl($id), $key, $model, $p['json'], $p['tokens']);
    }

    public static function validModel(string $id, string $m): bool
    {
        if ($id === 'anthropic') {
            return Claude::validModel($m);
        }
        return (bool) preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/@+\-]{0,150}$#', $m);
    }

    /** Prüft eine eingegebene Server-Adresse; liefert sie bereinigt oder null. */
    public static function cleanBaseUrl(string $url): ?string
    {
        $url = rtrim(trim($url), '/');
        if ($url === '' || strlen($url) > 300 || preg_match('/\s/', $url)) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }
        return $url;
    }

    /** Für die Oberfläche: Liste der Anbieter mit dem Stand ihrer Einrichtung (nie Schlüssel). */
    public static function publicList(): array
    {
        $out = [];
        foreach (self::LIST as $id => $p) {
            $out[] = [
                'id' => $id, 'name' => $p['name'], 'short' => $p['short'],
                'base' => self::baseUrl($id), 'base_default' => $p['base'], 'editable' => $p['editable'],
                'key_required' => $p['key'], 'has_key' => self::hasKey($id),
                'model' => trim((string) Settings::get(self::modelSetting($id), '')) ?: ($id === 'anthropic' ? Claude::DEFAULT_MODEL : ''),
                'key_hint' => $p['key_hint'], 'model_hint' => $p['model_hint'],
                'configured' => self::configured($id),
            ];
        }
        return $out;
    }
}
