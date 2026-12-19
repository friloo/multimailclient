<?php
declare(strict_types=1);

namespace Tests\Unit\Ai;

use App\Ai\AiException;
use App\Ai\Assistant;
use App\Ai\Claude;
use App\Ai\OpenAiCompatible;
use App\Ai\Providers;
use App\Ai\Rewriter;
use App\Core\Config;
use App\Core\Crypto;
use App\Core\Settings;
use Tests\TestCase;

/** Andere KI-Anbieter: OpenAI-kompatible Schnittstelle und Auswahl in den Einstellungen. */
final class OpenAiCompatibleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->sqlite();
        $db->exec('CREATE TABLE t_settings ("key" TEXT PRIMARY KEY, "value" TEXT)');
        Config::set(['app_key' => Crypto::generateKey()]);
        Settings::reset();
    }

    protected function tearDown(): void
    {
        Settings::reset();
        Config::set([]);
        parent::tearDown();
    }

    /** @param list<array{0:int,1:array|string}> $responses */
    private function fake(array $responses, string $json = 'object', string $tokens = 'max_tokens', string $key = 'sk-test'): array
    {
        $calls = new \ArrayObject();
        $transport = function (string $method, string $url, array $headers, ?string $body) use ($calls, &$responses) {
            $calls[] = compact('method', 'url', 'headers', 'body');
            [$status, $resp] = array_shift($responses) ?? [500, '{}'];
            return ['status' => $status, 'body' => is_string($resp) ? $resp : json_encode($resp)];
        };
        return [new OpenAiCompatible('Mistral', 'https://api.mistral.ai/v1/', $key, 'mistral-large-latest', $json, $tokens, $transport), $calls];
    }

    private static function chat(string $text, string $finish = 'stop'): array
    {
        return ['choices' => [['index' => 0, 'finish_reason' => $finish, 'message' => ['role' => 'assistant', 'content' => $text]]]];
    }

    public function testRequestShape(): void
    {
        [$m, $calls] = $this->fake([[200, self::chat('<p>Hallo</p>')]]);
        self::assertSame('<p>Hallo</p>', $m->complete('sys', 'user', 1000));
        $c = $calls[0];
        self::assertSame('https://api.mistral.ai/v1/chat/completions', $c['url']);
        self::assertContains('authorization: Bearer sk-test', $c['headers']);
        $body = json_decode($c['body'], true);
        self::assertSame('mistral-large-latest', $body['model']);
        self::assertSame([['role' => 'system', 'content' => 'sys'], ['role' => 'user', 'content' => 'user']], $body['messages']);
        self::assertSame(3000, $body['max_tokens']);
        self::assertArrayNotHasKey('response_format', $body);
        self::assertArrayNotHasKey('reasoning_effort', $body);
    }

    public function testNoKeyNoAuthorization(): void
    {
        [$m, $calls] = $this->fake([[200, self::chat('ok')]], 'object', 'max_tokens', '');
        $m->complete('s', 'u');
        self::assertEmpty(array_filter($calls[0]['headers'], fn ($h) => stripos($h, 'authorization') === 0));
    }

    public function testSchemaModesAndReasoning(): void
    {
        $schema = ['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => ['a']];
        [$m, $calls] = $this->fake([[200, self::chat('{"a":"x"}')]], 'schema', 'max_completion_tokens');
        $m->complete('sys', 'u', 2000, 'low', $schema);
        $body = json_decode($calls[0]['body'], true);
        self::assertSame('json_schema', $body['response_format']['type']);
        self::assertSame($schema, $body['response_format']['json_schema']['schema']);
        self::assertSame(6000, $body['max_completion_tokens']);
        self::assertSame('low', $body['reasoning_effort']);
        self::assertStringContainsString('JSON-Schema', $body['messages'][0]['content']);

        [$m, $calls] = $this->fake([[200, self::chat('{"a":"x"}')]]);
        $m->complete('sys', 'u', 2000, 'low', $schema);
        self::assertSame(['type' => 'json_object'], json_decode($calls[0]['body'], true)['response_format']);
    }

    public function testRetriesWithoutExtrasOn400(): void
    {
        [$m, $calls] = $this->fake([[400, ['error' => ['message' => 'response_format not supported']]], [200, self::chat('{"a":1}')]]);
        self::assertSame('{"a":1}', $m->complete('s', 'u', 500, 'low', ['type' => 'object']));
        self::assertCount(2, $calls);
        self::assertArrayNotHasKey('response_format', json_decode($calls[1]['body'], true));
    }

    public function testParsingAndErrors(): void
    {
        [$m] = $this->fake([[200, self::chat("<think>hm</think>\nAntwort")]]);
        self::assertSame('Antwort', $m->complete('s', 'u'));
        [$m] = $this->fake([[200, ['choices' => [['finish_reason' => 'stop', 'message' => ['content' => [['type' => 'text', 'text' => 'Teil 1 '], ['type' => 'text', 'text' => 'Teil 2']]]]]]]]);
        self::assertSame('Teil 1 Teil 2', $m->complete('s', 'u'));
        $cases = [
            [[200, self::chat('', 'length')], 'zu lang'],
            [[200, self::chat('', 'content_filter')], 'abgelehnt'],
            [[200, self::chat('')], 'keinen Text'],
            [[401, ['error' => ['message' => 'bad key']]], 'abgelehnt'],
            [[404, ['error' => 'model not found']], 'nicht gefunden'],
            [[0, ['error' => ['message' => 'Connection refused']]], 'Mistral ist nicht erreichbar: Connection refused'],
            [[422, ['detail' => 'Ungültig']], 'HTTP 422'],
        ];
        foreach ($cases as [$resp, $expect]) {
            [$m] = $this->fake([$resp]);
            try {
                $m->complete('s', 'u');
                self::fail('Ausnahme erwartet: ' . $expect);
            } catch (AiException $e) {
                self::assertStringContainsString($expect, $e->getMessage());
            }
        }
    }

    public function testModelsAndTest(): void
    {
        [$m, $calls] = $this->fake([[200, ['data' => [['id' => 'models/zeta'], ['id' => 'mistral-large-latest'], ['id' => 'alpha']]]]]);
        self::assertSame(['alpha', 'mistral-large-latest', 'zeta'], $m->models());
        self::assertSame('https://api.mistral.ai/v1/models', $calls[0]['url']);

        [$m] = $this->fake([[200, ['data' => [['id' => 'mistral-large-latest']]]]]);
        self::assertSame('mistral-large-latest', $m->test()['model']);

        [$m] = $this->fake([[200, ['data' => [['id' => 'anderes']]]]]);
        $this->expectException(AiException::class);
        $m->test();
    }

    public function testTestFallsBackToProbeWithoutModelList(): void
    {
        [$m, $calls] = $this->fake([[404, '{}'], [200, self::chat('OK')]]);
        self::assertSame('mistral-large-latest', $m->test()['model']);
        self::assertStringEndsWith('/chat/completions', $calls[1]['url']);
    }

    public function testAssistantAndRewriterWorkWithOtherProvider(): void
    {
        [$m] = $this->fake([[200, self::chat("```json\n{\"summary\":\"Kurz\",\"points\":[\"A\"],\"todos\":[],\"deadline\":\"\"}\n```")]]);
        $r = (new Assistant($m))->summarize(['subject' => 'S', 'from' => 'a@b', 'date' => '', 'text' => 'Text']);
        self::assertSame('Kurz', $r['summary']);
        [$m] = $this->fake([[200, self::chat('Hallo Welt')]]);
        self::assertStringContainsString('Hallo Welt', (new Rewriter($m))->rewrite('<p>hallo welt</p>', 'fix')['html']);
    }

    public function testProvidersFromSettings(): void
    {
        self::assertSame('anthropic', Providers::current());
        self::assertNull(Providers::fromSettings(), 'ohne Schlüssel nicht eingerichtet');
        Settings::set('anthropic_api_key', Crypto::fromConfig()->encrypt('sk-ant-x'));
        self::assertInstanceOf(Claude::class, Providers::fromSettings());
        self::assertSame(Claude::DEFAULT_MODEL, Providers::fromSettings()->model());

        Settings::set('ai_provider', 'mistral');
        self::assertNull(Providers::fromSettings(), 'Mistral ohne Schlüssel und Modell');
        Settings::set('ai_key_mistral', Crypto::fromConfig()->encrypt('mk'));
        self::assertNull(Providers::fromSettings(), 'Mistral ohne Modell');
        Settings::set('ai_model_mistral', 'mistral-small-latest');
        $m = Providers::fromSettings();
        self::assertInstanceOf(OpenAiCompatible::class, $m);
        self::assertSame('Mistral', $m->label());
        self::assertSame('api.mistral.ai', Providers::host());

        // Ollama braucht keinen Schlüssel, die Adresse ist änderbar
        Settings::set('ai_provider', 'ollama');
        Settings::set('ai_model_ollama', 'llama3.3');
        self::assertTrue(Providers::configured());
        self::assertSame('http://localhost:11434/v1', Providers::baseUrl('ollama'));
        Settings::set('ai_base_ollama', 'https://ki.example.org/v1');
        self::assertSame('ki.example.org', Providers::host());

        // Unbekannter Anbieter fällt auf Claude zurück
        Settings::set('ai_provider', 'gibtsnicht');
        self::assertSame('anthropic', Providers::current());
    }

    public function testValidation(): void
    {
        self::assertSame('https://x.example/v1', Providers::cleanBaseUrl(' https://x.example/v1/ '));
        self::assertSame('http://10.0.0.5:11434/v1', Providers::cleanBaseUrl('http://10.0.0.5:11434/v1'));
        foreach (['ftp://x', 'javascript:alert(1)', 'https://user:pw@x.example', 'https://x.example/v1?x=1', 'x.example/v1', ''] as $bad) {
            self::assertNull(Providers::cleanBaseUrl($bad), $bad);
        }
        self::assertTrue(Providers::validModel('openrouter', 'mistralai/mistral-small'));
        self::assertTrue(Providers::validModel('ollama', 'llama3.3:70b'));
        self::assertFalse(Providers::validModel('openai', 'a b'));
        self::assertFalse(Providers::validModel('anthropic', 'gpt-5'));
    }
}
