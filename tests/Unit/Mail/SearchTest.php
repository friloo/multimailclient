<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Mail\MailService;
use App\Mail\SearchIndex;
use PHPUnit\Framework\TestCase;

final class SearchTest extends TestCase
{
    protected function setUp(): void
    {
        SearchIndex::setAvailable(false);
        \App\Core\Vault::setKey(''); // Klartext-Suche (ohne Schlüssel)
    }

    protected function tearDown(): void
    {
        SearchIndex::setAvailable(null);
        \App\Core\Vault::setKey(null);
    }

    public function testBooleanQueryUsesPrefixesAndDropsOperators(): void
    {
        $this->assertSame('+angebot* +müller*', SearchIndex::booleanQuery(['Angebot', 'Müller']));
        $this->assertSame('+foo* +bar*', SearchIndex::booleanQuery(['"foo" -bar']));
        $this->assertNull(SearchIndex::booleanQuery(['ab', 'x']));
    }

    public function testStripQuotesRemovesHistory(): void
    {
        $text = "Hallo Lena,\npasst gut.\n\nAm 12.12.2026 um 10:00 schrieb Max Muster <max@example.org>:\n> Alte Nachricht\n> mehr";
        $this->assertSame("Hallo Lena,\npasst gut.", SearchIndex::stripQuotes($text));
        $this->assertSame("Neu\nweiter", SearchIndex::stripQuotes("Neu\n> zitiert\nweiter"));
        $this->assertSame('Antwort', SearchIndex::stripQuotes("Antwort\n-----Original Message-----\nFrom: x"));
    }

    public function testDurationsDatesAndSizes(): void
    {
        $this->assertSame(30 * 86400, MailService::durationSeconds('30d'));
        $this->assertSame(14 * 86400, MailService::durationSeconds('2w'));
        $this->assertSame(365 * 86400, MailService::durationSeconds('1j'));
        $this->assertNull(MailService::durationSeconds('bald'));
        $this->assertSame('2026-01-31', MailService::parseDay('31.01.2026'));
        $this->assertSame('2026-02-03', MailService::parseDay('2026-2-3'));
        $this->assertNull(MailService::parseDay('31.02.2026'));
        $this->assertSame(5 * 1048576, MailService::sizeBytes('5M'));
        $this->assertSame(512000, MailService::sizeBytes('500k'));
        $this->assertSame(1536, MailService::sizeBytes('1,5kb'));
        $this->assertNull(MailService::sizeBytes('groß'));
    }

    public function testSearchFilterBuildsDateAndSizeConditions(): void
    {
        [$where, $params] = MailService::searchFilter('Angebot larger:5m before:2026-01-01');
        $this->assertStringContainsString('m.size >= :q1', $where);
        $this->assertSame(5 * 1048576, $params['q1']);
        $this->assertStringContainsString('m.received_at < :q2', $where);
        $this->assertSame('2026-01-01 00:00:00', $params['q2']);
        $this->assertSame('%Angebot%', $params['q0']);
        $this->assertStringNotContainsString('MATCH', $where);
    }

    public function testUnknownDurationIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MailService::searchFilter('older_than:irgendwann');
    }

    public function testUnknownPrefixIsSearchedAsWord(): void
    {
        [, $params] = MailService::searchFilter('Termin:morgen');
        $this->assertSame('%Termin:morgen%', $params['q0']);
    }

    public function testGermanPrefixesWithUmlauts(): void
    {
        [$where, $params] = MailService::searchFilter('Älter_als:1y größer:1m');
        $this->assertStringContainsString('m.received_at < :q0', $where);
        $this->assertSame(1048576, $params['q1']);
    }
}
