<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Core\LoginSessions;
use App\Mail\Mailings;
use Tests\TestCase;

/** Serienmails: Platzhalter, Empfängerlisten; angemeldete Geräte: Beschreibung aus dem User-Agent. */
final class MailingsTest extends TestCase
{
    public function testRenderWithDefaultsAndUnknown(): void
    {
        $vars = ['vorname' => 'Anna', 'firma' => ''];
        self::assertSame('Hallo Anna,', Mailings::render('Hallo {Vorname},', $vars));
        self::assertSame('Hallo Anna!', Mailings::render('Hallo {vorname|zusammen}!', $vars));
        self::assertSame('Hallo zusammen!', Mailings::render('Hallo {Vorname|zusammen}!', []));
        self::assertSame('Grüße an ', Mailings::render('Grüße an {Firma}', $vars));
        // Englische Namen für die englische Oberfläche
        self::assertSame('Hello Anna, everyone', Mailings::render('Hello {FirstName}, {Company|everyone}', $vars));
    }

    public function testPlaceholdersOnlyWithoutDefault(): void
    {
        self::assertSame(['vorname', 'firma'], Mailings::placeholders('{Vorname} {Firma} {Nachname|} {Anrede|Hallo}'));
        self::assertSame(['vorname', 'e-mail'], Mailings::placeholders('{FirstName} {Email}'));
    }

    public function testCsvWithHeaderBecomesVariables(): void
    {
        $r = Mailings::fromText("E-Mail;Vorname;Nachname;Firma\r\nanna@example.org;Anna;Beispiel;Gartenbau GmbH\n\nbernd@example.org;Bernd;;\n");
        self::assertCount(2, $r);
        self::assertSame('anna@example.org', $r[0]['email']);
        self::assertSame('Anna Beispiel', $r[0]['name']);
        self::assertSame('Gartenbau GmbH', $r[0]['vars']['firma']);
        self::assertSame('Bernd', $r[1]['vars']['vorname']);
    }

    public function testPlainListOfAddresses(): void
    {
        $r = Mailings::fromText("anna@example.org\nBernd Muster <bernd@example.org>; clara@example.org");
        self::assertSame(['anna@example.org', 'bernd@example.org', 'clara@example.org'], array_column($r, 'email'));
        self::assertSame('Bernd Muster', $r[1]['name']);
    }

    public function testCleanDropsInvalidAndDuplicates(): void
    {
        $c = Mailings::clean([
            ['email' => 'anna@example.org', 'vars' => ['Vorname' => 'Anna']],
            ['email' => 'ANNA@example.org'],
            ['email' => 'kaputt'],
            ['email' => ''],
        ]);
        self::assertCount(1, $c['items']);
        self::assertSame(1, $c['duplicates']);
        self::assertSame(['kaputt'], $c['invalid']);
        self::assertSame('Anna', $c['items'][0]['vars']['vorname']);
        self::assertSame('anna@example.org', $c['items'][0]['vars']['e-mail']);
    }

    public function testDescribeUserAgents(): void
    {
        $d = LoginSessions::describe('Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1');
        self::assertSame(['browser' => 'Safari', 'os' => 'iPhone', 'mobile' => true], $d);
        $d = LoginSessions::describe('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36 Edg/130.0');
        self::assertSame('Edge', $d['browser']);
        self::assertSame('Windows', $d['os']);
        self::assertSame('Firefox', LoginSessions::describe('Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0')['browser']);
    }
}
