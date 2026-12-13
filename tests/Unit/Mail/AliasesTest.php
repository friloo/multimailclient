<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Mail\Accounts;
use PHPUnit\Framework\TestCase;

final class AliasesTest extends TestCase
{
    public function testParseLines(): void
    {
        $r = Accounts::parseAliases("Rechnungen <rechnung@firma.example>\n\n info@firma.example \nINFO@firma.example\nlena@firma.example", 'lena@firma.example');
        self::assertSame([
            ['name' => 'Rechnungen', 'email' => 'rechnung@firma.example'],
            ['name' => '', 'email' => 'info@firma.example'],
        ], $r);
    }

    public function testInvalidAliasRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Accounts::parseAliases('kein-alias');
    }

    public function testSenderOnlyFromKnownAddresses(): void
    {
        $acc = ['email' => 'lena@firma.example', 'display_name' => 'Lena Schmidt',
            'aliases' => json_encode([['name' => 'Rechnungen', 'email' => 'rechnung@firma.example'], ['name' => '', 'email' => 'info@firma.example']])];
        self::assertSame(['name' => 'Lena Schmidt', 'email' => 'lena@firma.example'], Accounts::sender($acc, null));
        self::assertSame(['name' => 'Rechnungen', 'email' => 'rechnung@firma.example'], Accounts::sender($acc, 'Rechnung@Firma.example'));
        self::assertSame(['name' => 'Lena Schmidt', 'email' => 'info@firma.example'], Accounts::sender($acc, 'info@firma.example'));
        // Unbekannte Adresse → Hauptadresse, niemals frei wählbarer Absender
        self::assertSame('lena@firma.example', Accounts::sender($acc, 'chef@bank.example')['email']);
    }
}
