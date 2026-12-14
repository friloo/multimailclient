<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Mail\SpamFilter;
use PHPUnit\Framework\TestCase;

final class SpamFilterTest extends TestCase
{
    public function testTokensCoverSenderSubjectAndPreview(): void
    {
        $t = SpamFilter::tokens([
            'from_email' => 'Winner12345@mail.lotto-gewinn.example',
            'from_name' => 'Lotto Team',
            'subject' => 'GEWINN!! Sie haben gewonnen',
            'snippet' => 'Klicken Sie hier https://claim.lotto-gewinn.example/x um 1000 Euro abzuholen',
            'list_id' => null,
            'has_attachments' => 1,
        ]);
        foreach (['d:mail.lotto-gewinn.example', 'd:lotto-gewinn.example', 'tld:example', 'f:digits', 'x:att', 'x:bang',
            's:gewinn', 's:gewonnen', 'n:lotto', 'b:klicken', 'u:claim.lotto-gewinn.example'] as $want) {
            $this->assertContains($want, $t, $want);
        }
        $this->assertNotContains('b:1000', $t, 'reine Zahlen zählen nicht');
        $this->assertSame(count($t), count(array_unique($t)));
    }

    public function testScoreSeparatesSpamFromHam(): void
    {
        $stats = [
            's:gewinn' => ['spam' => 9, 'ham' => 0],
            'b:klicken' => ['spam' => 8, 'ham' => 1],
            'd:lotto.example' => ['spam' => 10, 'ham' => 0],
            's:rechnung' => ['spam' => 0, 'ham' => 8],
            'b:anbei' => ['spam' => 1, 'ham' => 9],
            'd:kunde.example' => ['spam' => 0, 'ham' => 10],
        ];
        $spam = SpamFilter::score(['s:gewinn', 'b:klicken', 'd:lotto.example', 'unbekannt'], $stats, 10, 10);
        $ham = SpamFilter::score(['s:rechnung', 'b:anbei', 'd:kunde.example'], $stats, 10, 10);
        $this->assertGreaterThan(SpamFilter::THRESHOLD, $spam);
        $this->assertLessThan(0.1, $ham);
        $this->assertSame(0.5, SpamFilter::score(['nichts'], $stats, 10, 10), 'ohne Wissen keine Aussage');
        $this->assertSame(0.5, SpamFilter::score(['s:gewinn'], $stats, 0, 10), 'ohne Training keine Aussage');
    }

    public function testSingleWeakTokenIsNotEnough(): void
    {
        $stats = ['s:angebot' => ['spam' => 2, 'ham' => 1]];
        $this->assertLessThan(SpamFilter::THRESHOLD, SpamFilter::score(['s:angebot', 's:montag'], $stats, 10, 10));
    }
}
