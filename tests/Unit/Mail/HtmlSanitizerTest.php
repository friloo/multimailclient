<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Mail\HtmlSanitizer;
use PHPUnit\Framework\TestCase;

final class HtmlSanitizerTest extends TestCase
{
    private function clean(string $html, array $opts = []): array
    {
        return (new HtmlSanitizer())->sanitize($html, $opts);
    }

    /** @dataProvider attacks */
    public function testDangerousContentIsRemoved(string $html): void
    {
        $r = $this->clean($html);
        $out = strtolower($r['html']);
        foreach (['<script', 'javascript:', 'onerror', 'onload', 'onclick', 'onmouseover', '<iframe', '<object', '<embed', '<svg', '<form', '<input', '<meta', '<base', 'expression(', 'vbscript:', 'data:text/html', '<math', 'formaction', 'srcdoc', '<link', '<style'] as $needle) {
            $this->assertStringNotContainsString($needle, $out, "Gefunden: {$needle} in {$out}");
        }
        // CSS landet in einem <style>-Block: darf weder Tags noch gefährliche Konstrukte enthalten
        $css = strtolower($r['css']);
        foreach (['<', '>', 'javascript:', 'expression(', '@import', 'behavior', '-moz-binding'] as $needle) {
            $this->assertStringNotContainsString($needle, $css, "Im CSS gefunden: {$needle} in {$css}");
        }
        // Gesamtdokument im Browser-Sinn: kein Element mit on*-Attribut
        $doc = new \DOMDocument();
        @$doc->loadHTML('<meta charset="utf-8"><style>' . $r['css'] . '</style>' . $r['html']);
        foreach ((new \DOMXPath($doc))->query('//@*') as $attr) {
            $this->assertStringStartsNotWith('on', strtolower($attr->nodeName), 'Ereignis-Attribut übrig');
        }
    }

    public static function attacks(): array
    {
        return [
            ['<script>alert(1)</script><p>x</p>'],
            ['<img src=x onerror=alert(1)>'],
            ['<a href="javascript:alert(1)">x</a>'],
            ['<a href="  JaVaScRiPt:alert(1)">x</a>'],
            ['<a href="jav&#x09;ascript:alert(1)">x</a>'],
            ['<a href="&#106;avascript:alert(1)">x</a>'],
            ['<body onload=alert(1)>'],
            ['<svg><script>alert(1)</script></svg>'],
            ['<svg onload=alert(1)>'],
            ['<iframe src="https://evil"></iframe>'],
            ['<object data="x"></object><embed src="x">'],
            ['<form action="https://evil"><input name=pw><button formaction="x">ok</button></form>'],
            ['<meta http-equiv="refresh" content="0;url=https://evil">'],
            ['<base href="https://evil/">'],
            ['<div style="width: expression(alert(1))">x</div>'],
            ['<div style="background:url(javascript:alert(1))">x</div>'],
            ['<style>@import url(https://evil/x.css); p{color:red}</style>'],
            ['<a href="vbscript:msgbox(1)">x</a>'],
            ['<a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">x</a>'],
            ['<math><mtext><table><mglyph><style><img src=x onerror=alert(1)>'],
            ['<noscript><p title="</noscript><img src=x onerror=alert(1)>">'],
            ['<!--[if gte mso 9]><script>alert(1)</script><![endif]--><p>x</p>'],
            ['<iframe srcdoc="<script>alert(1)</script>"></iframe>'],
            ['<link rel=stylesheet href=https://evil/x.css>'],
            ['<div onmouseover="alert(1)" style="position:fixed;top:0">x</div>'],
            ['<scr<script>ipt>alert(1)</script>'],
            ['<a href="#" onclick="alert(1)">x</a>'],
        ];
    }

    public function testSafeContentSurvives(): void
    {
        $r = $this->clean('<table border="1"><tr><td style="color: red; font-weight: bold">Hallo <b>Welt</b></td></tr></table><a href="https://example.org/a?b=1&amp;c=2">Link</a> <a href="mailto:a@b.de">M</a>');
        $this->assertStringContainsString('<table border="1">', $r['html']);
        $this->assertStringContainsString('color: red', $r['html']);
        $this->assertStringContainsString('<b>Welt</b>', $r['html']);
        $this->assertStringContainsString('href="https://example.org/a?b=1&amp;c=2"', $r['html']);
        $this->assertStringContainsString('href="mailto:a@b.de"', $r['html']);
        $this->assertStringContainsString('noopener', $r['html']);
    }

    public function testUmlautsSurvive(): void
    {
        $r = $this->clean('<p>Grüße aus Köln – 😀</p>');
        $this->assertStringContainsString('Grüße aus Köln – 😀', html_entity_decode($r['html'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public function testRemoteImagesBlockedByDefault(): void
    {
        $r = $this->clean('<img src="https://tracker.example/p.gif" width="1"><img src="http://x.example/a.png">');
        $this->assertSame(2, $r['blocked_images']);
        $this->assertStringNotContainsString('src="https://tracker.example', $r['html']);
        $this->assertStringNotContainsString('src="http://x.example', $r['html']);

        $r = $this->clean('<img src="https://tracker.example/p.gif">', ['allow_remote' => true]);
        $this->assertSame(0, $r['blocked_images']);
        $this->assertStringContainsString('src="https://tracker.example/p.gif"', $r['html']);
    }

    public function testRemoteBackgroundsInCssAreBlocked(): void
    {
        $r = $this->clean('<div style="background-image:url(https://tracker.example/x.png); color: blue">x</div>');
        $this->assertStringNotContainsString('tracker.example', $r['html']);
        $this->assertStringContainsString('color: blue', $r['html']);
    }

    public function testCidImagesAreResolved(): void
    {
        $r = $this->clean('<img src="cid:logo@x">', ['cid_resolver' => fn ($cid) => $cid === 'logo@x' ? '/part/2' : null]);
        $this->assertStringContainsString('src="/part/2"', $r['html']);
    }

    public function testDataImagesAllowedButNotOtherDataUris(): void
    {
        $png = 'data:image/png;base64,iVBORw0KGgo=';
        $this->assertStringContainsString($png, $this->clean('<img src="' . $png . '">')['html']);
        $this->assertStringNotContainsString('data:image/svg', $this->clean('<img src="data:image/svg+xml;base64,PHN2Zz4=">')['html']);
    }

    public function testEmpty(): void
    {
        $this->assertSame(['html' => '', 'css' => '', 'blocked_images' => 0], $this->clean('   '));
    }

    public function testBlockedImagePlaceholder(): void
    {
        $html = '<img src="https://tracker.example/p.gif" alt="Logo" width="120" height="40">';
        $plain = $this->clean($html)['html'];
        $this->assertStringNotContainsString('src=', $plain);
        $this->assertStringContainsString('data-mmc-blocked', $plain);

        $ph = $this->clean($html, ['placeholder' => true])['html'];
        $this->assertStringContainsString('src="' . HtmlSanitizer::BLANK_GIF . '"', $ph);
        $this->assertStringContainsString('title="Bild blockiert: Logo"', $ph);
        $this->assertStringContainsString('width="120"', $ph);
        $this->assertStringNotContainsString('tracker.example', $ph);
    }

    public function testViewportHeightsAreDropped(): void
    {
        // 100vh bezöge sich im iframe auf dessen eigene, mitwachsende Höhe
        $css = (new HtmlSanitizer())->sanitizeCss('.wrap{min-height:100vh;height:50dvh;width:100vw;color:red} .x{max-height:none}');
        $this->assertStringNotContainsString('vh', $css);
        $this->assertStringContainsString('width: 100vw', $css);
        $this->assertStringContainsString('color: red', $css);
        $this->assertStringContainsString('max-height: none', $css);
    }

    public function testFixedNewsletterWidthsBecomeUpperLimits(): void
    {
        // Feste 600 px ragten auf dem Handy seitlich hinaus
        $html = $this->clean('<table width="600" style="background:#fff"><tr><td width="600">x</td><td width="30">y</td></tr></table>')['html'];
        $this->assertStringContainsString('width: 100%; max-width: 600px', $html);
        $this->assertStringNotContainsString('width="600"', $html);
        $this->assertStringContainsString('width="30"', $html);
        $html = $this->clean('<table style="width:640px;max-width:600px"><tr><td>x</td></tr></table>')['html'];
        $this->assertStringContainsString('max-width: 600px; width: 100%', $html);
        $this->assertStringNotContainsString('640', $html);
        // Prozentangaben und schmale Tabellen bleiben, wie sie sind
        $this->assertStringContainsString('width="100%"', $this->clean('<table width="100%"><tr><td>a</td></tr></table>')['html']);
        $this->assertStringContainsString('width="120"', $this->clean('<table width="120"><tr><td>a</td></tr></table>')['html']);
    }
}
