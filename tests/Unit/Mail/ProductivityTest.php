<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Mail\Contacts;
use App\Mail\Sieve\ManageSieve;
use App\Mail\Sieve\Vacation;
use App\Mail\Threads;
use App\Support\Backup;
use PHPUnit\Framework\TestCase;

/** Verlauf, Adressbuch, Abwesenheitsnotiz und Sicherung – Teile ohne Datenbank. */
final class ProductivityTest extends TestCase
{
    public function testThreadKeyUsesFirstReference(): void
    {
        self::assertSame('root@a.example', Threads::key('<c@a.example>', '<b@a.example>', '<ROOT@a.example> <b@a.example>'));
        self::assertSame('b@a.example', Threads::key('<c@a.example>', '<b@a.example>', null));
        self::assertSame('c@a.example', Threads::key('<c@a.example>', null, null));
        self::assertNull(Threads::key(null, '  ', null));
        $long = str_repeat('x', 200) . '@a.example';
        self::assertSame('h:' . sha1($long), Threads::key("<{$long}>", null, null));
    }

    public function testAutomatedSendersAreNotContacts(): void
    {
        self::assertTrue(Contacts::isAutomated('noreply@shop.example'));
        self::assertTrue(Contacts::isAutomated('no-reply@shop.example'));
        self::assertTrue(Contacts::isAutomated('mailer-daemon@mx.example'));
        self::assertFalse(Contacts::isAutomated('anna.meyer@firma.example'));
    }

    public function testVacationNormalize(): void
    {
        $acc = ['email' => 'Lena@Firma.example', 'aliases' => json_encode([['name' => 'Info', 'email' => 'info@firma.example']])];
        $c = Vacation::normalize($acc, ['subject' => '', 'text' => "Bin weg\r\nbis Montag", 'from' => '2026-12-20', 'until' => '2027-01-05', 'days' => 99]);
        self::assertSame('Abwesenheitsnotiz', $c['subject']);
        self::assertSame("Bin weg\nbis Montag", $c['text']);
        self::assertSame(30, $c['days']);
        self::assertSame(['lena@firma.example', 'info@firma.example'], $c['addresses']);
    }

    public function testVacationRejectsBadInput(): void
    {
        $acc = ['email' => 'a@b.example'];
        foreach ([['text' => ''], ['text' => 'x', 'from' => '2026-13-01'], ['text' => 'x', 'from' => '2027-01-02', 'until' => '2027-01-01']] as $in) {
            try {
                Vacation::normalize($acc, $in);
                self::fail('Erwartet: InvalidArgumentException für ' . json_encode($in));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testVacationScript(): void
    {
        $cfg = ['subject' => 'Urlaub "bis" Montag', 'text' => 'Back\\slash', 'from' => '2026-12-20', 'until' => null, 'days' => 3, 'addresses' => ['a@b.example']];
        $s = Vacation::build($cfg, 'hoster-filter');
        self::assertStringContainsString('require ["vacation", "date", "relational", "include"];', $s);
        self::assertStringContainsString('if currentdate :value "ge" "date" "2026-12-20" {', $s);
        self::assertStringContainsString(':subject "Urlaub \\"bis\\" Montag"', $s);
        self::assertStringContainsString('"Back\\\\slash";', $s);
        self::assertStringContainsString('include :personal "hoster-filter";', $s);
        self::assertMatchesRegularExpression('/^# mmc-previous: ' . preg_quote(base64_encode('hoster-filter'), '/') . '\r$/m', $s);
        // Ohne Zeitraum und ohne vorheriges Skript: nur vacation
        $plain = Vacation::build(['from' => null, 'until' => null] + $cfg, null);
        self::assertStringContainsString('require ["vacation"];', $plain);
        self::assertStringNotContainsString('include', $plain);
        self::assertStringStartsWith('vacation :days 3', explode("\r\n", trim($plain))[3]);
    }

    public function testSieveQuote(): void
    {
        self::assertSame('"a\\"b\\\\c"', ManageSieve::quote('a"b\\c'));
    }

    public function testBackupRejectsForeignFiles(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Backup::import(['format' => 'etwas-anderes', 'version' => 1]);
    }

    public function testBackupRejectsNewerVersion(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('neueren Version');
        Backup::import(['format' => Backup::FORMAT, 'version' => Backup::VERSION + 1]);
    }
}
