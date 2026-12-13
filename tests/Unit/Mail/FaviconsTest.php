<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Mail\Favicons;
use PHPUnit\Framework\TestCase;

final class FaviconsTest extends TestCase
{
    public function testDomain(): void
    {
        self::assertSame('druckerei.de', Favicons::domain('Rechnung@Druckerei.DE'));
        self::assertSame('news.firma.de', Favicons::domain('news.firma.de'));
        self::assertNull(Favicons::domain('max@gmail.com'));
        self::assertNull(Favicons::domain('x@gmx.de'));
        self::assertNull(Favicons::domain('admin@localhost'));
        self::assertNull(Favicons::domain('a@192.168.0.1'));
        self::assertNull(Favicons::domain('a@server.local'));
        self::assertNull(Favicons::domain('a@exa_mple.de'));
        self::assertNull(Favicons::domain('../../etc'));
    }

    public function testCandidates(): void
    {
        self::assertSame(['news.firma.de', 'firma.de'], Favicons::candidates('news.firma.de'));
        self::assertSame(['firma.de'], Favicons::candidates('firma.de'));
        self::assertSame(['mail.shop.co.uk', 'shop.co.uk'], Favicons::candidates('mail.shop.co.uk'));
        self::assertSame(['mailing.gmx.de'], Favicons::candidates('mailing.gmx.de'));
    }

    public function testIconLinksPreferTouchIconAndSkipSvg(): void
    {
        $html = '<head><link rel="icon" href="/fav.svg" type="image/svg+xml">'
            . '<link rel="shortcut icon" href="favicon.ico">'
            . "<link rel='icon' sizes='32x32' href='//cdn.firma.de/i32.png'>"
            . '<link href="http://firma.de/apple.png" rel="apple-touch-icon">'
            . '<link rel="stylesheet" href="/s.css"><link rel="icon" href="javascript:alert(1)"></head>';
        self::assertSame([
            'https://firma.de/apple.png',
            'https://cdn.firma.de/i32.png',
            'https://www.firma.de/de/favicon.ico',
        ], Favicons::iconLinks($html, 'https://www.firma.de/de/start'));
    }

    public function testSniffAcceptsOnlyRasterImages(): void
    {
        self::assertSame('image/png', Favicons::sniff("\x89PNG\r\n\x1a\n" . str_repeat("\0", 20)));
        self::assertSame('image/x-icon', Favicons::sniff("\x00\x00\x01\x00" . str_repeat("\0", 20)));
        self::assertSame('image/webp', Favicons::sniff('RIFF' . "\0\0\0\0" . 'WEBPVP8 ' . str_repeat("\0", 8)));
        self::assertNull(Favicons::sniff('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'));
        self::assertNull(Favicons::sniff('<!DOCTYPE html><html><body>Not found</body></html>'));
    }
}
