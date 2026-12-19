<?php
declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\MorningMail;
use PHPUnit\Framework\TestCase;

final class MorningMailTest extends TestCase
{
    private static function cfg(array $o = []): array
    {
        return $o + ['enabled' => true, 'time' => '07:00', 'weekend' => false, 'ai' => false, 'account_id' => null, 'last' => null];
    }

    private static function at(string $s): \DateTimeImmutable
    {
        return new \DateTimeImmutable($s, new \DateTimeZone('Europe/Berlin'));
    }

    public function testDueOncePerWorkdayWithinWindow(): void
    {
        $this->assertFalse(MorningMail::due(self::at('2026-12-14 06:59'), self::cfg()), 'vor der Uhrzeit');
        $this->assertTrue(MorningMail::due(self::at('2026-12-14 07:00'), self::cfg()));
        $this->assertTrue(MorningMail::due(self::at('2026-12-14 10:30'), self::cfg()));
        $this->assertFalse(MorningMail::due(self::at('2026-12-14 11:01'), self::cfg()), 'zu spät – Cron war aus');
        $this->assertFalse(MorningMail::due(self::at('2026-12-14 08:00'), self::cfg(['last' => '2026-12-14'])), 'schon verschickt');
        $this->assertFalse(MorningMail::due(self::at('2026-12-14 08:00'), self::cfg(['enabled' => false])));
    }

    public function testWeekendOnlyWhenWanted(): void
    {
        $sat = self::at('2026-12-19 08:00');
        $this->assertFalse(MorningMail::due($sat, self::cfg()));
        $this->assertTrue(MorningMail::due($sat, self::cfg(['weekend' => true])));
    }

    public function testRenderWithoutAiListsEventsAndMail(): void
    {
        $now = self::at('2026-12-14 07:05');
        $mail = ['id' => 5, 'subject' => 'Angebot <bitte>', 'from_name' => 'Anna', 'from_email' => 'anna@x.example', 'is_newsletter' => false];
        $news = ['id' => 6, 'subject' => 'Newsletter', 'from_name' => 'Shop', 'from_email' => 'n@x.example', 'is_newsletter' => true];
        $data = [
            'list' => ['total' => 2, 'items' => [$mail, $news]],
            'mails' => [],
            'events' => [
                ['when' => 'Mo. 10:00–11:00', 'summary' => 'Kundentermin', 'location' => 'Büro', 'status' => '', 'start' => '2026-12-14T09:00:00Z'],
                ['when' => 'Di. ganztägig', 'summary' => 'Messe', 'location' => '', 'status' => '', 'start' => '2026-12-15'],
            ],
        ];
        $r = MorningMail::render($now, $data, null, 1, [5 => $mail, 6 => $news]);
        $this->assertStringContainsString('Guten Morgen – Montag, 14.12.2026', $r['text']);
        $this->assertStringContainsString('Kundentermin', $r['text']);
        $this->assertStringContainsString('MORGEN', $r['text']);
        $this->assertStringContainsString('Messe', $r['text']);
        $this->assertStringContainsString('Anna: Angebot <bitte>', $r['text']);
        $this->assertStringNotContainsString('Shop: Newsletter', $r['text'], 'Newsletter nicht einzeln');
        $this->assertStringContainsString('Ein KI-Entwurf wartet', $r['text']);
        $this->assertStringContainsString('Angebot &lt;bitte&gt;', $r['html']);
        $this->assertStringNotContainsString('<bitte>', $r['html']);
    }

    public function testRenderWithAiUsesSelectionAndTodos(): void
    {
        $now = self::at('2026-12-14 07:05');
        $mail = ['id' => 5, 'subject' => 'Frist', 'from_name' => '', 'from_email' => 'amt@x.example', 'is_newsletter' => false];
        $data = ['list' => ['total' => 9, 'items' => [$mail]], 'mails' => [], 'events' => []];
        $ai = ['overview' => 'Heute ist ruhig.', 'important' => [['id' => 5, 'why' => 'Frist morgen'], ['id' => 99, 'why' => 'gibt es nicht']], 'todos' => ['Formular abschicken'], 'by' => 'Mistral'];
        $r = MorningMail::render($now, $data, $ai, 0, [5 => $mail]);
        $this->assertStringContainsString('Heute ist ruhig.', $r['text']);
        $this->assertStringContainsString('amt@x.example: Frist – Frist morgen', $r['text']);
        $this->assertStringContainsString('… und 8 weitere', $r['text']);
        $this->assertStringContainsString('Formular abschicken', $r['text']);
        $this->assertStringContainsString('Zusammenfassung von Mistral', $r['text']);
        $this->assertStringNotContainsString('KI-Entwurf', $r['text']);
    }
}
