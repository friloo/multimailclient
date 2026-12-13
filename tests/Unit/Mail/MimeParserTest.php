<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Mail\HtmlToText;
use App\Mail\MessageBuilder;
use App\Mail\Mime\AddressParser;
use App\Mail\Mime\HeaderDecoder;
use App\Mail\Mime\ParsedMessage;
use PHPUnit\Framework\TestCase;

final class MimeParserTest extends TestCase
{
    public function testMultipartWithAttachmentsAndEncodings(): void
    {
        $raw = implode("\r\n", [
            'From: =?UTF-8?B?SsO8cmdlbiBNw7xsbGVy?= <juergen@example.de>',
            'To: "Doe, Jane" <jane@example.org>, bob@example.org',
            'Subject: =?ISO-8859-1?Q?Gr=FC=DFe?= =?ISO-8859-1?Q?_aus_K=F6ln?=',
            'Date: Sat, 12 Dec 2026 10:00:00 +0100',
            'Message-ID: <abc@example.de>',
            'List-Unsubscribe: <mailto:unsub@example.de?subject=stop>, <https://example.de/u?id=1>',
            'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="AAA"',
            '',
            '--AAA',
            'Content-Type: multipart/alternative; boundary="BBB"',
            '',
            '--BBB',
            'Content-Type: text/plain; charset=iso-8859-1',
            'Content-Transfer-Encoding: quoted-printable',
            '',
            'Sch=F6ne Gr=FC=DFe',
            '--BBB',
            'Content-Type: text/html; charset=utf-8',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode('<p>Schöne <b>Grüße</b></p><img src="cid:img1">'),
            '--BBB--',
            '--AAA',
            'Content-Type: image/png; name="bild.png"',
            'Content-ID: <img1>',
            'Content-Disposition: inline; filename="bild.png"',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode('PNGDATA'),
            '--AAA',
            'Content-Type: application/pdf',
            "Content-Disposition: attachment; filename*=UTF-8''Rechnung%20M%C3%A4rz.pdf",
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode('%PDF-1.4'),
            '--AAA--',
            '',
        ]);
        $m = ParsedMessage::fromRaw($raw);
        $this->assertSame('Grüße aus Köln', $m->subject);
        $this->assertSame(['name' => 'Jürgen Müller', 'email' => 'juergen@example.de'], $m->from);
        $this->assertSame('Doe, Jane', $m->to[0]['name']);
        $this->assertSame('bob@example.org', $m->to[1]['email']);
        $this->assertSame('Schöne Grüße', trim((string) $m->text));
        $this->assertStringContainsString('<b>Grüße</b>', (string) $m->html);
        $this->assertSame('abc@example.de', trim((string) $m->messageId, '<>'));
        $this->assertSame('2026-12-12 09:00:00', $m->date);
        $this->assertNotNull($m->listUnsubscribe);

        $names = array_column($m->attachments, 'filename');
        $this->assertContains('Rechnung März.pdf', $names);
        $this->assertArrayHasKey('img1', $m->cidMap);
    }

    public function testBrokenInputDoesNotCrash(): void
    {
        foreach (["", "Subject: nur Kopf", "\r\n\r\nnur Text", "Content-Type: multipart/mixed; boundary=X\r\n\r\n--X\r\n--X--", str_repeat("Content-Type: multipart/mixed; boundary=X\r\n\r\n--X\r\n", 50)] as $raw) {
            $m = ParsedMessage::fromRaw($raw);
            $this->assertInstanceOf(ParsedMessage::class, $m);
        }
    }

    public function testHeaderDecoder(): void
    {
        $this->assertSame('Hallo Welt', HeaderDecoder::decode('=?UTF-8?Q?Hallo?= =?UTF-8?Q?_Welt?='));
        $this->assertSame('a b', HeaderDecoder::decode('a b'));
        [$v, $p] = HeaderDecoder::parseParams('attachment; filename="a b.txt"; size=3');
        $this->assertSame('attachment', $v);
        $this->assertSame('a b.txt', $p['filename']);
        [, $p] = HeaderDecoder::parseParams("attachment; filename*0*=UTF-8''Rech; filename*1*=nung%20M%C3%A4rz.pdf");
        $this->assertSame('Rechnung März.pdf', $p['filename']);
        $this->assertNull(HeaderDecoder::parseDate('kein Datum'), 'Unlesbares Datum darf nicht „jetzt“ werden');
        $this->assertNull(HeaderDecoder::parseDate('n'));
        $this->assertSame('2026-06-01 08:00:00', HeaderDecoder::parseDate('Mon, 1 Jun 26 10:00 +0200'));
        $this->assertSame('1999-06-01 10:00:00', HeaderDecoder::parseDate('1 Jun 99 10:00:00 GMT'));
        $this->assertSame('2026-12-03 08:00:00', HeaderDecoder::parseDate('Thursday, 3 Dec 2026 08:00:00 +0000 (UTC)'));
    }

    public function testAddressParser(): void
    {
        $a = AddressParser::parse('"Müller, Hans" <hans@example.de>, undisclosed-recipients:;, x@y.de');
        $this->assertCount(2, $a);
        $this->assertSame('Müller, Hans', $a[0]['name']);
        $this->assertSame('x@y.de', $a[1]['email']);

        // Ganzer Eintrag als Encoded-Word (z. B. von Python-Mailern)
        $b = AddressParser::parse('=?utf-8?b?' . base64_encode('Büro <buero@firma.example>') . '?=');
        $this->assertSame([['name' => 'Büro', 'email' => 'buero@firma.example']], $b);
    }

    public function testTextToHtml(): void
    {
        $this->assertSame('<p>Hallo,</p><p><br></p><p>anbei &lt;b&gt;x&lt;/b&gt;<br>Zeile 2</p>', \App\Mail\TextToHtml::convert("Hallo,\r\n\r\nanbei <b>x</b>\nZeile 2\n"));
        $this->assertSame('', \App\Mail\TextToHtml::convert("  \n "));
        $s = [\App\Mail\TextToHtml::class, 'spaceParagraphs'];
        $this->assertSame('<p>a</p><p><br></p><p>b</p>', $s('<p>a</p><p>b</p>'));
        $this->assertSame('<p>a</p><p><br></p><p>b</p>', $s('<p>a</p><p><br></p><p>b</p>'), 'vorhandene Leerzeile nicht verdoppeln');
        $this->assertSame('<p>a</p><ul><li>x</li></ul><p>b</p>', $s('<p>a</p><ul><li>x</li></ul><p>b</p>'));
    }

    public function testBuilderRoundTrip(): void
    {
        $b = new MessageBuilder();
        $b->from = ['name' => 'Jürgen', 'email' => 'j@example.de'];
        $b->to = [['name' => 'Anna', 'email' => 'a@example.org']];
        $b->subject = 'Größenangabe – Test';
        $b->html = '<p>Hallo <b>Anna</b> äöü</p>';
        $b->text = HtmlToText::convert($b->html);
        $b->attachments[] = ['filename' => 'notiz.txt', 'mime' => 'text/plain', 'data' => 'Inhalt'];
        $raw = $b->build();
        $this->assertDoesNotMatchRegularExpression('/[^\x00-\x7F]/', $raw, 'Mail muss 7-Bit-sauber sein');

        $m = ParsedMessage::fromRaw($raw);
        $this->assertSame('Größenangabe – Test', $m->subject);
        $this->assertSame('j@example.de', $m->from['email']);
        $this->assertStringContainsString('<b>Anna</b> äöü', (string) $m->html);
        $this->assertStringContainsString('Hallo Anna äöü', (string) $m->text);
        $this->assertSame(['notiz.txt'], array_column($m->attachments, 'filename'));
    }

    public function testHeaderInjectionIsPrevented(): void
    {
        $b = new MessageBuilder();
        $b->from = ['name' => 'X', 'email' => 'x@example.de'];
        $b->to = [['name' => '', 'email' => 'a@example.org']];
        $b->subject = "Hallo\r\nBcc: opfer@example.org";
        $b->text = 'x';
        $this->assertDoesNotMatchRegularExpression('/^Bcc:/mi', $b->build());
    }
}
