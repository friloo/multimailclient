<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Mail\Autoconfig;
use Tests\TestCase;

/** Serverdaten ermitteln: Autoconfig-XML, ISPDB, SRV, MX, Probe – ohne Netz. */
final class AutoconfigTest extends TestCase
{
    private const XML = <<<'XML'
<?xml version="1.0"?>
<clientConfig version="1.1">
  <emailProvider id="example.org">
    <domain>example.org</domain>
    <incomingServer type="pop3"><hostname>pop.example.org</hostname><port>995</port><socketType>SSL</socketType><username>%EMAILADDRESS%</username></incomingServer>
    <incomingServer type="imap"><hostname>imap.%EMAILDOMAIN%</hostname><port>143</port><socketType>STARTTLS</socketType><username>%EMAILLOCALPART%</username><authentication>password-cleartext</authentication></incomingServer>
    <incomingServer type="imap"><hostname>imap.%EMAILDOMAIN%</hostname><port>993</port><socketType>SSL</socketType><username>%EMAILLOCALPART%</username><authentication>password-cleartext</authentication></incomingServer>
    <outgoingServer type="smtp"><hostname>oauth.example.org</hostname><port>465</port><socketType>SSL</socketType><authentication>OAuth2</authentication></outgoingServer>
    <outgoingServer type="smtp"><hostname>smtp.example.org</hostname><port>587</port><socketType>STARTTLS</socketType><username>%EMAILADDRESS%</username><authentication>password-cleartext</authentication></outgoingServer>
  </emailProvider>
</clientConfig>
XML;

    public function testParsePrefersSslAndSkipsOauthOnly(): void
    {
        $r = Autoconfig::parseConfig(self::XML, 'max@Example.org');
        self::assertSame(['host' => 'imap.example.org', 'port' => 993, 'security' => 'ssl'], $r['imap']);
        self::assertSame(['host' => 'smtp.example.org', 'port' => 587, 'security' => 'starttls'], $r['smtp']);
        self::assertSame('max', $r['username']);
        self::assertNull(Autoconfig::parseConfig('<html>nope</html>', 'a@b.de'));
        self::assertNull(Autoconfig::parseConfig('<clientConfig><emailProvider/></clientConfig>', 'a@b.de'));
    }

    public function testOrderAndOnlyDomainIsSent(): void
    {
        $urls = [];
        $fetch = function (string $url) use (&$urls): ?string {
            $urls[] = $url;
            return str_starts_with($url, 'https://autoconfig.thunderbird.net/') ? self::XML : null;
        };
        $r = (new Autoconfig($fetch, fn () => [], fn () => false))->discover('max@example.org');
        self::assertTrue($r['found']);
        self::assertSame('Thunderbird-Verzeichnis', $r['source']);
        self::assertSame([
            'https://autoconfig.example.org/mail/config-v1.1.xml',
            'https://example.org/.well-known/autoconfig/mail/config-v1.1.xml',
            'https://autoconfig.thunderbird.net/v1.1/example.org',
        ], $urls);
        foreach ($urls as $u) {
            self::assertStringNotContainsString('max', $u, 'die Adresse selbst verlässt den Server nicht');
        }
    }

    public function testSrvRecords(): void
    {
        $dns = fn (string $name, int $type): array => match ($name) {
            '_imaps._tcp.firma.de' => [['target' => 'mail.hoster.net', 'port' => 993, 'pri' => 0, 'weight' => 1]],
            '_submission._tcp.firma.de' => [['target' => 'out2.hoster.net', 'port' => 587, 'pri' => 10, 'weight' => 1], ['target' => 'out.hoster.net', 'port' => 587, 'pri' => 0, 'weight' => 1]],
            default => [],
        };
        $r = (new Autoconfig(fn () => null, $dns, fn () => false))->discover('info@firma.de');
        self::assertSame('DNS-Einträge (SRV)', $r['source']);
        self::assertSame(['host' => 'mail.hoster.net', 'port' => 993, 'security' => 'ssl'], $r['imap']);
        self::assertSame(['host' => 'out.hoster.net', 'port' => 587, 'security' => 'starttls'], $r['smtp']);
    }

    public function testMxDomainInIspdb(): void
    {
        $fetch = fn (string $url): ?string => $url === 'https://autoconfig.thunderbird.net/v1.1/google.com' ? self::XML : null;
        $dns = fn (string $name, int $type): array => $type === DNS_MX && $name === 'firma.de' ? [['target' => 'aspmx.l.google.com', 'pri' => 1]] : [];
        $r = (new Autoconfig($fetch, $dns, fn () => false))->discover('info@firma.de');
        self::assertStringContainsString('google.com', $r['source']);
    }

    public function testProbeFindsMxHostWithValidCertificate(): void
    {
        // wie bei vielen Hostern: imap.<domain> hat ein fremdes Zertifikat, der MX-Server selbst passt
        $dns = fn (string $name, int $type): array => $type === DNS_MX && $name === 'verein.de' ? [['target' => 'w0123.kasserver.com.', 'pri' => 10]] : [];
        $tried = [];
        $probe = function (string $proto, string $host, int $port, string $sec) use (&$tried): bool {
            $tried[] = "$proto:$host:$port";
            return $host === 'w0123.kasserver.com' && ($proto === 'imap' || $port === 465);
        };
        $r = (new Autoconfig(fn () => null, $dns, $probe))->discover('kasse@verein.de');
        self::assertSame('Verbindungsprobe', $r['source']);
        self::assertSame(['host' => 'w0123.kasserver.com', 'port' => 993, 'security' => 'ssl'], $r['imap']);
        self::assertSame(['host' => 'w0123.kasserver.com', 'port' => 465, 'security' => 'ssl'], $r['smtp']);
        self::assertSame(['imap:imap.verein.de:993', 'imap:mail.verein.de:993', 'imap:w0123.kasserver.com:993', 'smtp:w0123.kasserver.com:465'], $tried);
    }

    public function testNothingFoundAndInvalidInput(): void
    {
        self::assertSame(['found' => false], (new Autoconfig(fn () => null, fn () => [], fn () => false))->discover('a@nirgends.example'));
        $this->expectException(\InvalidArgumentException::class);
        (new Autoconfig(fn () => null, fn () => [], fn () => false))->discover('kein-at-zeichen');
    }

    public function testBaseDomain(): void
    {
        self::assertSame('google.com', Autoconfig::baseDomain('aspmx.l.google.com'));
        self::assertSame('example.co.uk', Autoconfig::baseDomain('mx1.example.co.uk'));
        self::assertSame('outlook.com', Autoconfig::baseDomain('firma-de.mail.protection.outlook.com'));
    }
}
