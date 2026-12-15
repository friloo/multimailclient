<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Mail\Drafts;
use App\Mail\HtmlToText;
use PHPUnit\Framework\TestCase;

final class SignatureTest extends TestCase
{
    public function testParagraphsGetNoMargin(): void
    {
        self::assertSame(
            '<p style="margin:0">a</p><p style="margin:0;text-align: center">b</p><p style="margin:4px">c</p><pre>x</pre>',
            Drafts::tightParagraphs('<p>a</p><p style="text-align: center">b</p><p style="margin:4px">c</p><pre>x</pre>')
        );
    }

    public function testEditorSpacesAndBlankLinesSurviveSending(): void
    {
        // Quill: Leerzeichen als &nbsp;, Leerzeile als leerer Absatz
        $in = "<p>Guten&nbsp;Tag,</p><p></p><p>wir\u{00A0}entwickeln&nbsp;&nbsp;&nbsp;Kolibill.</p><p> </p><pre>a&nbsp;&nbsp;b</pre>";
        self::assertSame(
            '<p style="margin:0">Guten Tag,</p><p style="margin:0"><br></p><p style="margin:0">wir entwickeln &nbsp;&nbsp;Kolibill.</p>'
            . '<p style="margin:0"><br></p><pre>a&nbsp;&nbsp;b</pre>',
            Drafts::tightParagraphs($in)
        );
        // Einrückungen und Attribute bleiben unberührt
        self::assertSame('<div title="a&nbsp;b">  <b>x</b>  </div>', Drafts::editorSpacing('<div title="a&nbsp;b">  <b>x</b>  </div>'));
    }

    public function testNumberedListsKeepNumbersInTextPart(): void
    {
        self::assertSame("1. A\n2. B\n\n- C", HtmlToText::convert('<ol><li>A</li><li>B</li></ol><ul><li>C</li></ul>'));
    }

    public function testEmptySignatureAddsNothing(): void
    {
        self::assertSame('', Drafts::signatureBlock(''));
        self::assertSame('', Drafts::signatureBlock('<p><br></p>'));
        self::assertStringContainsString('-- <br><p>Lena</p>', Drafts::signatureBlock('<p>Lena</p>'));
        // Nur ein Logo ist auch eine Signatur
        self::assertNotSame('', Drafts::signatureBlock('<img src="data:image/png;base64,AAAA">'));
    }

    public function testSignatureKeepsLogoTableAndLinkButDropsScript(): void
    {
        $html = '<table cellpadding="0"><tr><td><a href="https://firma.example"><img src="data:image/png;base64,iVBORw0KGgo=" width="120" alt="Logo"></a></td>'
            . '<td style="font-family: Georgia; color: #333"><b>Lena</b><script>alert(1)</script></td></tr></table><img src="x" onerror="alert(1)">';
        $out = Drafts::cleanSignature($html);
        self::assertStringContainsString('<table', $out);
        self::assertStringContainsString('src="data:image/png;base64,iVBORw0KGgo="', $out);
        self::assertStringContainsString('width="120"', $out);
        self::assertStringContainsString('href="https://firma.example"', $out);
        self::assertStringNotContainsString('script', $out);
        self::assertStringNotContainsString('onerror', $out);
    }

    public function testOversizedSignatureRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Drafts::cleanSignature(str_repeat('a', Drafts::SIGNATURE_MAX + 1));
    }
}
