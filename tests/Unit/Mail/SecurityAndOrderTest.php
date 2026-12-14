<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Mail\Imap\BodyStructure;
use App\Mail\Imap\ImapParser;
use App\Mail\Phishing;
use App\Mail\Sync;
use App\Mail\Tags;
use PHPUnit\Framework\TestCase;

final class SecurityAndOrderTest extends TestCase
{
    private static function bs(string $structure): array
    {
        $t = ImapParser::parse('* 1 FETCH (UID 7 BODYSTRUCTURE ' . $structure . ')');
        $list = $t[3];
        return $list[array_search('BODYSTRUCTURE', $list, true) + 1];
    }

    public function testAttachmentsFromBodyStructure(): void
    {
        $bs = self::bs('((("TEXT" "PLAIN" ("CHARSET" "utf-8") NIL NIL "7BIT" 20 1 NIL NIL NIL NIL)'
            . '("TEXT" "HTML" ("CHARSET" "utf-8") NIL NIL "7BIT" 40 1 NIL NIL NIL NIL) "ALTERNATIVE" NIL NIL NIL NIL)'
            . '("IMAGE" "PNG" ("NAME" "logo.png") "<logo@x>" NIL "BASE64" 300 NIL ("INLINE" NIL) NIL NIL)'
            . '("APPLICATION" "PDF" ("NAME" "Rechnung.pdf") NIL NIL "BASE64" 2000 NIL ("ATTACHMENT" ("FILENAME*" "utf-8\'\'Gr%C3%BC%C3%9Fe.pdf")) NIL NIL)'
            . '("TEXT" "CALENDAR" ("CHARSET" "utf-8" "METHOD" "REQUEST") NIL NIL "BASE64" 900 12 NIL NIL NIL NIL) "MIXED" NIL NIL NIL NIL)');
        $att = BodyStructure::attachments($bs);
        self::assertCount(1, $att);
        self::assertSame('3', $att[0]['part']);
        self::assertSame('Grüße.pdf', $att[0]['filename']);
        self::assertSame('application/pdf', $att[0]['type']);
        self::assertTrue(BodyStructure::hasCalendar($bs));
        self::assertFalse(BodyStructure::hasCalendar(self::bs('("TEXT" "PLAIN" ("CHARSET" "utf-8") NIL NIL "7BIT" 20 1 NIL NIL NIL NIL)')));
    }

    public function testAuthenticationResultsUsesTopHeader(): void
    {
        $r = Phishing::authResults([
            'mx.firma.example; spf=fail smtp.mailfrom=bank.example; dkim=none; dmarc=fail (p=REJECT) header.from=bank.example',
            'relay.example; spf=pass; dkim=pass; dmarc=pass',
        ]);
        self::assertSame(['spf' => 'fail', 'dkim' => 'none', 'dmarc' => 'fail'], $r);
    }

    public function testLookalikeDomains(): void
    {
        $known = ['sparkasse-kiel.de', 'nordlicht-design.example', 'gmx.de'];
        self::assertSame('sparkasse-kiel.de', Phishing::lookalike('sparkase-kiel.de', $known));
        self::assertSame('nordlicht-design.example', Phishing::lookalike('mail.nordllcht-design.example', $known));
        self::assertNull(Phishing::lookalike('sparkasse-kiel.de', $known));
        self::assertNull(Phishing::lookalike('ganz-anders.de', $known));
        self::assertNull(Phishing::lookalike('gmx.at', $known)); // zu kurz, um sinnvoll zu vergleichen
    }

    public function testDeceptiveLinks(): void
    {
        $html = '<p><a href="https://evil.example/login">www.sparkasse.de</a>'
            . '<a href="https://www.sparkasse.de/x">https://sparkasse.de</a>'
            . '<a href="https://click.mailer.example/abc">www.shop.de</a>'
            . '<a href="https://evil.example/">Hier klicken</a></p>';
        $bad = Phishing::deceptiveLinks($html);
        self::assertCount(1, $bad);
        self::assertSame('evil.example', $bad[0]['target']);
    }

    public function testTagKeywords(): void
    {
        self::assertSame('rechnung_offen', Tags::keywordFor('Rechnung offen'));
        self::assertSame('pruefen', Tags::keywordFor(' Prüfen! '));
        self::assertSame('strasse_42', Tags::keywordFor('Straße 42'));
        self::assertSame('', Tags::keywordFor('!!!'));
        self::assertSame(' rechnung pruefen ', Sync::keywords(['\\seen', 'rechnung', '$forwarded', 'pruefen', '\\flagged']));
    }

    public function testQuota(): void
    {
        self::assertSame([1024 * 500, 1024 * 1000], Sync::parseQuota(['* QUOTAROOT INBOX ""', '* QUOTA "" (STORAGE 500 1000)']));
        self::assertSame([null, null], Sync::parseQuota(['* QUOTA "" (MESSAGE 5 100)']));
        self::assertSame([null, null], Sync::parseQuota([]));
    }
}
