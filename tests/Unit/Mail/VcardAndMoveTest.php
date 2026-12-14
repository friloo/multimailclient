<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Ai\Assistant;
use App\Mail\MailboxMove;
use App\Mail\Vcard;
use PHPUnit\Framework\TestCase;

final class VcardAndMoveTest extends TestCase
{
    public function testParsesVcard3WithFoldingAndSeveralAddresses(): void
    {
        $vcf = "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Jana Krüger\r\nN:Krüger;Jana;;;\r\nitem1.EMAIL;type=INTERNET;type=pref:Jana.Krueger@Example.org\r\n"
            . "EMAIL;TYPE=WORK:j.krueger@firma.examp\r\n le\r\nEND:VCARD\r\n"
            . "BEGIN:VCARD\r\nVERSION:3.0\r\nN:Meier;Tom;;Dr.;\r\nEMAIL:tom@meier.example\r\nEND:VCARD\r\n"
            . "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Ohne Adresse\r\nTEL:123\r\nEND:VCARD\r\n";
        $cards = Vcard::parse($vcf);
        $this->assertCount(2, $cards);
        $this->assertSame('Jana Krüger', $cards[0]['name']);
        $this->assertSame(['jana.krueger@example.org', 'j.krueger@firma.example'], $cards[0]['emails']);
        $this->assertSame('Dr. Tom Meier', $cards[1]['name']);
    }

    public function testParsesVcard21QuotedPrintable(): void
    {
        $vcf = "BEGIN:VCARD\nVERSION:2.1\nFN;CHARSET=UTF-8;ENCODING=QUOTED-PRINTABLE:J=C3=BCrgen M=C3=BC=\nller\nEMAIL;INTERNET:juergen@example.de\nEND:VCARD\n";
        $cards = Vcard::parse($vcf);
        $this->assertSame('Jürgen Müller', $cards[0]['name']);
        $this->assertSame(['juergen@example.de'], $cards[0]['emails']);
    }

    public function testEscapesAndInvalidAddresses(): void
    {
        $vcf = "BEGIN:VCARD\nFN:Müller\\, Anna\nEMAIL:kein-mail\nEMAIL:mailto:anna@example.de\nEND:VCARD";
        $cards = Vcard::parse($vcf);
        $this->assertSame('Müller, Anna', $cards[0]['name']);
        $this->assertSame(['anna@example.de'], $cards[0]['emails']);
    }

    public function testMoveKeepsOnlySafeFlags(): void
    {
        $this->assertSame(['\\Seen', '\\Flagged', '$label1', 'Wichtig'], MailboxMove::flags(['\\Seen', '\\Recent', '\\Flagged', '\\Deleted', '$label1', 'Wichtig', 'bad flag', '(x)']));
        $this->assertSame(['\\Answered', '\\Draft'], MailboxMove::flags(['\\ANSWERED', '\\draft']));
    }

    public function testEventSuggestionIsNormalized(): void
    {
        $e = Assistant::normalizeEvent(['found' => true, 'summary' => "Abstimmung\n Website", 'start' => '2026-12-15T10:00:00', 'end' => '', 'all_day' => false, 'location' => 'Büro', 'description' => 'x', 'note' => '']);
        $this->assertTrue($e['found']);
        $this->assertSame('Abstimmung Website', $e['summary']);
        $this->assertSame('2026-12-15T10:00', $e['start']);
        $this->assertSame('2026-12-15T11:00', $e['end']);

        $d = Assistant::normalizeEvent(['found' => true, 'summary' => 'Frist', 'start' => '2026-12-20', 'end' => '2026-12-19', 'all_day' => true, 'location' => '', 'description' => '', 'note' => '']);
        $this->assertTrue($d['all_day']);
        $this->assertSame('2026-12-20', $d['end']);

        $n = Assistant::normalizeEvent(['found' => true, 'summary' => 'x', 'start' => 'nächste Woche', 'end' => '', 'all_day' => false]);
        $this->assertFalse($n['found']);
        $this->assertSame('', $n['start']);
    }
}
