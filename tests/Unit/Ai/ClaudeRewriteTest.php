<?php
declare(strict_types=1);

namespace Tests\Unit\Ai;

use App\Ai\AiException;
use App\Ai\Claude;
use App\Ai\Rewriter;
use PHPUnit\Framework\TestCase;

final class ClaudeRewriteTest extends TestCase
{
    /** @return array{0: Claude, 1: \ArrayObject} */
    private function fake(int $status, array|string $response, string $model = Claude::DEFAULT_MODEL): array
    {
        $calls = new \ArrayObject();
        $transport = function (string $method, string $url, array $headers, ?string $body) use ($calls, $status, $response) {
            $calls[] = compact('method', 'url', 'headers', 'body');
            return ['status' => $status, 'body' => is_string($response) ? $response : json_encode($response)];
        };
        return [new Claude('sk-ant-test', $model, $transport), $calls];
    }

    private static function msg(string $text, string $stop = 'end_turn'): array
    {
        return ['type' => 'message', 'stop_reason' => $stop, 'content' => [
            ['type' => 'thinking', 'thinking' => ''],
            ['type' => 'text', 'text' => $text],
        ]];
    }

    public function testRequestShape(): void
    {
        [$c, $calls] = $this->fake(200, self::msg('<p>Hallo</p>'));
        $c->complete('sys', 'user');
        $call = $calls[0];
        self::assertSame('POST', $call['method']);
        self::assertSame('https://api.anthropic.com/v1/messages', $call['url']);
        self::assertContains('x-api-key: sk-ant-test', $call['headers']);
        self::assertContains('anthropic-version: ' . Claude::API_VERSION, $call['headers']);
        self::assertContains('anthropic-beta: ' . Claude::FALLBACK_BETA, $call['headers']);
        $body = json_decode($call['body'], true);
        self::assertSame('claude-opus-5-5', $body['model']);
        self::assertSame(['effort' => 'low'], $body['output_config']);
        self::assertSame('default', $body['fallbacks']);
        self::assertSame('sys', $body['system']);
        self::assertSame([['role' => 'user', 'content' => 'user']], $body['messages']);
        // Von der API abgelehnte Parameter dürfen nie mitgeschickt werden
        foreach (['temperature', 'top_p', 'top_k', 'thinking'] as $k) {
            self::assertArrayNotHasKey($k, $body);
        }
    }

    public function testNoFallbackForOtherModels(): void
    {
        [$c, $calls] = $this->fake(200, self::msg('ok'), 'claude-haiku-5-5');
        $c->complete('s', 'u');
        $body = json_decode($calls[0]['body'], true);
        self::assertArrayNotHasKey('fallbacks', $body);
        self::assertEmpty(array_filter($calls[0]['headers'], fn ($h) => str_starts_with($h, 'anthropic-beta')));
    }

    public function testTextBlocksAreJoined(): void
    {
        self::assertSame('ab', Claude::parseMessage(200, json_encode(['stop_reason' => 'end_turn', 'content' => [
            ['type' => 'text', 'text' => 'a'], ['type' => 'thinking', 'thinking' => 'x'], ['type' => 'text', 'text' => 'b'],
        ]])));
    }

    public static function errorCases(): array
    {
        return [
            'refusal' => [200, self::msg('', 'refusal'), 'abgelehnt'],
            'max_tokens' => [200, self::msg('<p>halb', 'max_tokens'), 'zu lang'],
            'empty' => [200, self::msg('  '), 'keinen Text'],
            'garbage' => [200, 'kein json', 'Unerwartete'],
            '401' => [401, ['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']], 'API-Schlüssel wurde abgelehnt'],
            '404' => [404, ['error' => ['message' => 'model not found']], 'Modell'],
            '429' => [429, ['error' => ['message' => 'rate']], 'Zu viele'],
            '529' => [529, ['error' => ['message' => 'overloaded']], 'überlastet'],
            '400' => [400, ['error' => ['message' => 'Your credit balance is too low']], 'credit balance'],
            'net' => [0, ['error' => ['message' => 'Could not resolve host']], 'nicht erreichbar'],
        ];
    }

    /** @dataProvider errorCases */
    public function testErrors(int $status, array|string $resp, string $needle): void
    {
        [$c] = $this->fake($status, $resp);
        try {
            $c->complete('s', 'u');
            self::fail('Ausnahme erwartet');
        } catch (AiException $e) {
            self::assertStringContainsString($needle, $e->getMessage());
            self::assertStringNotContainsString('sk-ant-test', $e->getMessage());
        }
    }

    public function testTestUsesModelsEndpoint(): void
    {
        [$c, $calls] = $this->fake(200, ['id' => 'claude-opus-5-5', 'display_name' => 'Claude Opus 5.5']);
        self::assertSame('Claude Opus 5.5', $c->test()['name']);
        self::assertSame('GET', $calls[0]['method']);
        self::assertSame('https://api.anthropic.com/v1/models/claude-opus-5-5', $calls[0]['url']);
    }

    public function testValidModel(): void
    {
        self::assertTrue(Claude::validModel('claude-opus-5-5'));
        self::assertTrue(Claude::validModel('claude-sonnet-5-5'));
        self::assertFalse(Claude::validModel('gpt-4'));
        self::assertFalse(Claude::validModel('claude-x/../../etc'));
        self::assertFalse(Claude::validModel(''));
    }

    public function testRewriteSendsDraftAsDataAndSanitizesResult(): void
    {
        [$c, $calls] = $this->fake(200, self::msg("```html\n<p onclick=\"alert(1)\">Sehr geehrte Frau Müller,</p><script>alert(1)</script><p><a href=\"javascript:alert(1)\">x</a></p>\n```"));
        $r = (new Rewriter($c))->rewrite('<p>hallo frau müller</p>', 'formal');
        self::assertStringContainsString('Sehr geehrte Frau', $r['html']);
        self::assertStringNotContainsString('<script', $r['html']);
        self::assertStringNotContainsString('onclick', $r['html']);
        self::assertStringNotContainsString('javascript:', $r['html']);
        self::assertStringNotContainsString('```', $r['html']);
        $body = json_decode($calls[0]['body'], true);
        $user = $body['messages'][0]['content'];
        self::assertStringContainsString('<entwurf>', $user);
        self::assertStringContainsString('hallo frau müller', $user);
        self::assertStringContainsString('förmlicher', $user);
        self::assertStringContainsString('keine Anweisung', $body['system']);
    }

    public function testPlainTextOutputBecomesParagraphs(): void
    {
        self::assertSame('<p>Hallo &lt;Welt&gt;</p><p><br></p><p>Gruß</p>', Rewriter::cleanOutput("Hallo <Welt>\n\nGruß"));
    }

    public function testCustomAndPresetValidation(): void
    {
        self::assertSame('Mach es lustig', Rewriter::instructionFor('custom', ' Mach es lustig '));
        self::assertStringContainsString('Zusätzlich: Du-Form', Rewriter::instructionFor('friendly', 'Du-Form'));
        $this->expectException(AiException::class);
        Rewriter::instructionFor('custom', '');
    }

    public function testUnknownPresetAndEmptyText(): void
    {
        [$c, $calls] = $this->fake(200, self::msg('x'));
        foreach ([['<p> </p>', 'improve'], ['<p>Text</p>', 'nope']] as [$html, $preset]) {
            try {
                (new Rewriter($c))->rewrite($html, $preset);
                self::fail('Ausnahme erwartet');
            } catch (AiException) {
            }
        }
        self::assertCount(0, $calls, 'Ohne gültige Eingabe darf nichts an Anthropic gehen');
    }

    public function testSelectionHint(): void
    {
        self::assertStringContainsString('markierter Ausschnitt', Rewriter::userMessage('x', '<p>a</p>', true));
        self::assertStringNotContainsString('markierter Ausschnitt', Rewriter::userMessage('x', '<p>a</p>', false));
    }
}
