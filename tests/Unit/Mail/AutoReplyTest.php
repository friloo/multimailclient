<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Mail\AutoReply;
use App\Mail\Mime\HeaderDecoder;
use PHPUnit\Framework\TestCase;

final class AutoReplyTest extends TestCase
{
    private static function headers(string $block): array
    {
        return HeaderDecoder::parseBlock($block);
    }

    public function testDetectsAutomatedMail(): void
    {
        $this->assertTrue(AutoReply::isAutomatedHeaders(self::headers("Auto-Submitted: auto-replied\r\nFrom: a@b.de")));
        $this->assertTrue(AutoReply::isAutomatedHeaders(self::headers("Auto-Submitted: auto-generated; foo=bar")));
        $this->assertTrue(AutoReply::isAutomatedHeaders(self::headers("Precedence: bulk")));
        $this->assertTrue(AutoReply::isAutomatedHeaders(self::headers("Precedence: junk")));
        $this->assertTrue(AutoReply::isAutomatedHeaders(self::headers("X-Auto-Response-Suppress: DR, OOF, AutoReply")));
        $this->assertTrue(AutoReply::isAutomatedHeaders(self::headers("Return-Path: <>")));
        $this->assertTrue(AutoReply::isAutomatedHeaders(self::headers("X-Autoreply: yes")));
    }

    public function testNormalMailIsNotAutomated(): void
    {
        $this->assertFalse(AutoReply::isAutomatedHeaders(self::headers("Auto-Submitted: no\r\nFrom: a@b.de\r\nReturn-Path: <a@b.de>")));
        $this->assertFalse(AutoReply::isAutomatedHeaders(self::headers("X-Auto-Response-Suppress: DR, RN")));
        $this->assertFalse(AutoReply::isAutomatedHeaders([]));
    }

    private static function msg(array $over = []): array
    {
        return $over + [
            'from_email' => 'kunde@example.org',
            'to_list' => json_encode([['name' => 'Lena', 'email' => 'Lena@Firma.example']]),
            'cc_list' => '[]',
            'auto_submitted' => 0,
            'is_newsletter' => 0,
            'list_id' => null,
        ];
    }

    private static function reason(array $msg, array $cfg = [], bool $known = true, int $recent = 0): ?string
    {
        $cfg += ['only_direct' => 1, 'only_known' => 0];
        $own = ['lena@firma.example' => true, 'privat@example.net' => true];
        return AutoReply::skipReason($msg, $cfg, $own, ['lena@firma.example' => true], $known, $recent);
    }

    public function testRepliesToOrdinaryMail(): void
    {
        $this->assertNull(self::reason(self::msg()));
    }

    public function testSkipReasons(): void
    {
        $this->assertSame('eigene Adresse', self::reason(self::msg(['from_email' => 'privat@example.net'])));
        $this->assertSame('automatisch erzeugt', self::reason(self::msg(['auto_submitted' => 1])));
        $this->assertSame('Newsletter oder Mailingliste', self::reason(self::msg(['is_newsletter' => 1])));
        $this->assertSame('Newsletter oder Mailingliste', self::reason(self::msg(['list_id' => 'liste.example.org'])));
        $this->assertSame('automatischer Absender', self::reason(self::msg(['from_email' => 'noreply@shop.example'])));
        $this->assertSame('automatischer Absender', self::reason(self::msg(['from_email' => 'mailer-daemon@mx.example'])));
        $this->assertSame('kein Absender', self::reason(self::msg(['from_email' => ''])));
        $this->assertSame('nicht direkt adressiert', self::reason(self::msg(['to_list' => json_encode([['email' => 'team@firma.example']])])));
        $this->assertNull(self::reason(self::msg(['to_list' => '[]', 'cc_list' => json_encode([['email' => 'lena@firma.example']])])));
        $this->assertNull(self::reason(self::msg(['to_list' => '[]']), ['only_direct' => 0]));
        $this->assertSame('unbekannter Absender', self::reason(self::msg(), ['only_known' => 1], false));
        $this->assertSame('bereits geantwortet', self::reason(self::msg(), [], true, 1));
    }

    public function testSubjectTemplate(): void
    {
        $this->assertSame('Automatische Antwort: Angebot', AutoReply::subjectFor('Automatische Antwort: {betreff}', 'Angebot'));
        $this->assertSame('Abwesend (Re: Angebot)', AutoReply::subjectFor('Abwesend (Re: {Betreff})', "Angebot"));
        $this->assertSame('Automatische Antwort: (ohne Betreff)', AutoReply::subjectFor('', ' '));
        $this->assertSame('Bin im Urlaub', AutoReply::subjectFor('Bin im Urlaub', 'Egal'));
    }
}
