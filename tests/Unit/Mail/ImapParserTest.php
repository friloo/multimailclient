<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Mail\Imap\ImapParser;
use App\Mail\Imap\ImapClient;
use App\Mail\Unsubscriber;
use PHPUnit\Framework\TestCase;

final class ImapParserTest extends TestCase
{
    public function testListResponse(): void
    {
        $t = ImapParser::parse('* LIST (\HasNoChildren \Sent) "/" "Gesendete Objekte"');
        $this->assertSame('*', $t[0]);
        $this->assertSame('LIST', $t[1]);
        $this->assertSame(['\HasNoChildren', '\Sent'], $t[2]);
        $this->assertSame('/', $t[3]);
        $this->assertSame('Gesendete Objekte', $t[4]);
    }

    public function testNilAndNested(): void
    {
        $t = ImapParser::parse('* 1 FETCH (UID 42 FLAGS (\Seen) X NIL)');
        $this->assertSame('FETCH', $t[2]);
        $this->assertSame(['UID', '42', 'FLAGS', ['\Seen'], 'X', null], $t[3]);
    }

    public function testModifiedUtf7(): void
    {
        $this->assertSame('Entwürfe', ImapClient::decodeName('Entw&APw-rfe'));
        $this->assertSame('Entw&APw-rfe', ImapClient::encodeName('Entwürfe'));
        $this->assertSame('A&-B', ImapClient::decodeName('A&--B'));
    }

    public function testUnsubscribeParsing(): void
    {
        $p = Unsubscriber::parse('<mailto:u@example.de?subject=stop>, <https://example.de/u?x=1>', 'List-Unsubscribe=One-Click');
        $this->assertSame('https://example.de/u?x=1', $p['one_click']);
        $this->assertSame('mailto:u@example.de?subject=stop', $p['mailto']);
        $this->assertNull(Unsubscriber::parse('<http://example.de/u>', 'List-Unsubscribe=One-Click')['one_click'], 'One-Click nur über HTTPS');
        $this->assertNull(Unsubscriber::parse('', null));
        $m = Unsubscriber::parseMailto("mailto:u@example.de?subject=stop%0D%0ABcc:x@y.de");
        $this->assertStringNotContainsString("\n", $m['subject']);
        $this->assertNull(Unsubscriber::parseMailto('mailto:kaputt'));
    }
}
