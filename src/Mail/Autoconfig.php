<?php
declare(strict_types=1);

namespace App\Mail;

use App\Support\SafeHttp;

/**
 * Serverdaten zu einer E-Mail-Adresse ermitteln – wie Thunderbird:
 *  1. Autoconfig-Datei des Anbieters (autoconfig.<domain>, /.well-known/autoconfig)
 *  2. Thunderbird-Verzeichnis (ISPDB) für die Domain
 *  3. DNS-SRV-Einträge (RFC 6186/8314)
 *  4. ISPDB für die Domain des Mailservers (MX) – z. B. Google Workspace, Microsoft 365
 *  5. Verbindungsprobe: imap./smtp./mail.<domain> und der MX-Server selbst (mit gültigem Zertifikat)
 *
 * Übermittelt wird nur die Domain, nie die vollständige Adresse oder ein Passwort.
 */
final class Autoconfig
{
    private const ISPDB = 'https://autoconfig.thunderbird.net/v1.1/';

    /** @var callable(string): ?string */
    private $fetch;
    /** @var callable(string, int): array */
    private $dns;
    /** @var callable(string, string, int, string): bool */
    private $probe;
    private float $deadline;

    public function __construct(?callable $fetch = null, ?callable $dns = null, ?callable $probe = null, int $budgetSeconds = 25)
    {
        $this->fetch = $fetch ?? [self::class, 'httpGet'];
        $this->dns = $dns ?? static fn (string $name, int $type): array => @dns_get_record($name, $type) ?: [];
        $this->probe = $probe ?? [self::class, 'probeServer'];
        $this->deadline = microtime(true) + $budgetSeconds;
    }

    /**
     * @return array{found: bool, source?: string, imap?: array{host: string, port: int, security: string}, smtp?: array{host: string, port: int, security: string}, username?: ?string}
     */
    public function discover(string $email): array
    {
        $email = trim($email);
        $at = strrpos($email, '@');
        $domain = $at === false ? '' : strtolower(substr($email, $at + 1));
        if ($domain !== '' && function_exists('idn_to_ascii')) {
            try {
                $domain = (string) @idn_to_ascii($domain) ?: $domain;
            } catch (\ValueError) {
                $domain = ''; // PHP 8.4 wirft bei leeren oder zu langen Namen
            }
        }
        if ($at === false || !preg_match('/^(?=.{3,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}$/', $domain)) {
            throw new \InvalidArgumentException('Bitte eine gültige E-Mail-Adresse eingeben.');
        }

        foreach ([
            ['https://autoconfig.' . $domain . '/mail/config-v1.1.xml', 'Autoconfig des Anbieters'],
            ['https://' . $domain . '/.well-known/autoconfig/mail/config-v1.1.xml', 'Autoconfig des Anbieters'],
            [self::ISPDB . rawurlencode($domain), 'Thunderbird-Verzeichnis'],
        ] as [$url, $source]) {
            if ($r = $this->fromXml($url, $email)) {
                return $r + ['source' => $source];
            }
        }

        if ($r = $this->fromSrv($domain)) {
            return $r + ['source' => 'DNS-Einträge (SRV)'];
        }

        $mx = $this->mxHost($domain);
        if ($mx !== null) {
            $base = self::baseDomain($mx);
            if ($base !== $domain && ($r = $this->fromXml(self::ISPDB . rawurlencode($base), $email))) {
                return $r + ['source' => 'Thunderbird-Verzeichnis (Mailserver ' . $base . ')'];
            }
        }

        if ($r = $this->fromProbe($domain, $mx)) {
            return $r + ['source' => 'Verbindungsprobe'];
        }
        return ['found' => false];
    }

    /** Autoconfig-XML laden und auswerten. */
    private function fromXml(string $url, string $email): ?array
    {
        if ($this->late()) {
            return null;
        }
        $xml = ($this->fetch)($url);
        return $xml === null ? null : self::parseConfig($xml, $email);
    }

    /** Mozilla-Autoconfig-Format auswerten (öffentlich für Tests). */
    public static function parseConfig(string $xml, string $email): ?array
    {
        if (!str_contains($xml, 'clientConfig')) {
            return null;
        }
        $prev = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($doc === false || !isset($doc->emailProvider)) {
            return null;
        }
        $p = $doc->emailProvider;
        $imap = $smtp = null;
        $user = null;
        foreach ([[$p->incomingServer, 'imap'], [$p->outgoingServer, 'smtp']] as [$list, $type]) {
            $best = null;
            foreach ($list as $s) {
                if ((string) $s['type'] !== $type) {
                    continue;
                }
                $auth = array_map(static fn ($a) => strtolower(trim((string) $a)), iterator_to_array($s->authentication, false));
                if ($auth && !array_intersect($auth, ['password-cleartext', 'password-encrypted', 'plain', 'secure'])) {
                    continue; // nur OAuth o. ä. – geht hier nicht
                }
                $sec = ['ssl' => 'ssl', 'tls' => 'ssl', 'starttls' => 'starttls'][strtolower(trim((string) $s->socketType))] ?? null;
                $host = self::subst(trim((string) $s->hostname), $email);
                $port = (int) $s->port;
                if ($sec === null || $host === '' || $port < 1 || $port > 65535) {
                    continue;
                }
                $cand = ['host' => strtolower($host), 'port' => $port, 'security' => $sec, 'user' => trim((string) $s->username)];
                if ($best === null || ($best['security'] !== 'ssl' && $sec === 'ssl')) {
                    $best = $cand;
                }
            }
            if ($type === 'imap') {
                $imap = $best;
            } else {
                $smtp = $best;
            }
        }
        if ($imap === null || $smtp === null) {
            return null;
        }
        $tpl = $imap['user'];
        if ($tpl !== '' && $tpl !== '%EMAILADDRESS%') {
            $user = self::subst($tpl, $email);
        }
        unset($imap['user'], $smtp['user']);
        return ['found' => true, 'imap' => $imap, 'smtp' => $smtp, 'username' => $user];
    }

    private static function subst(string $s, string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
        return strtr($s, ['%EMAILADDRESS%' => $email, '%EMAILLOCALPART%' => $local, '%EMAILDOMAIN%' => strtolower($domain)]);
    }

    /** RFC 6186/8314: _imaps._tcp, _imap._tcp, _submissions._tcp, _submission._tcp */
    private function fromSrv(string $domain): ?array
    {
        $pick = function (string $name): ?array {
            if ($this->late()) {
                return null;
            }
            $recs = array_filter(($this->dns)($name, DNS_SRV), static fn ($r) => ($r['target'] ?? '.') !== '.' && ($r['target'] ?? '') !== '' && (int) ($r['port'] ?? 0) > 0);
            usort($recs, static fn ($a, $b) => [(int) $a['pri'], -(int) $a['weight']] <=> [(int) $b['pri'], -(int) $b['weight']]);
            $r = $recs[0] ?? null;
            return $r ? ['host' => strtolower(rtrim((string) $r['target'], '.')), 'port' => (int) $r['port']] : null;
        };
        $imap = ($x = $pick('_imaps._tcp.' . $domain)) ? $x + ['security' => 'ssl'] : (($x = $pick('_imap._tcp.' . $domain)) ? $x + ['security' => 'starttls'] : null);
        $smtp = ($x = $pick('_submissions._tcp.' . $domain)) ? $x + ['security' => 'ssl'] : (($x = $pick('_submission._tcp.' . $domain)) ? $x + ['security' => $x['port'] === 465 ? 'ssl' : 'starttls'] : null);
        return $imap && $smtp ? ['found' => true, 'imap' => $imap, 'smtp' => $smtp, 'username' => null] : null;
    }

    private function mxHost(string $domain): ?string
    {
        $recs = ($this->dns)($domain, DNS_MX);
        usort($recs, static fn ($a, $b) => (int) ($a['pri'] ?? 0) <=> (int) ($b['pri'] ?? 0));
        $t = strtolower(rtrim((string) ($recs[0]['target'] ?? ''), '.'));
        return $t !== '' ? $t : null;
    }

    /** Registrierbare Domain (grob: zwei Stufen, bei kurzen zweiten Stufen wie co.uk drei). */
    public static function baseDomain(string $host): string
    {
        $parts = explode('.', $host);
        $n = count($parts);
        if ($n <= 2) {
            return $host;
        }
        $take = strlen($parts[$n - 2]) <= 3 && strlen($parts[$n - 1]) === 2 && in_array($parts[$n - 2], ['co', 'com', 'net', 'org', 'ac', 'gv', 'or'], true) ? 3 : 2;
        return implode('.', array_slice($parts, -$take));
    }

    /** Übliche Namen ausprobieren – nur Server mit gültigem Zertifikat zählen. */
    private function fromProbe(string $domain, ?string $mx): ?array
    {
        $cands = fn (string $prefix) => array_values(array_unique(array_filter([$prefix . '.' . $domain, 'mail.' . $domain, $mx, $domain])));
        $imap = null;
        foreach ($cands('imap') as $host) {
            if ($this->late()) {
                return null;
            }
            if (($this->probe)('imap', $host, 993, 'ssl')) {
                $imap = ['host' => $host, 'port' => 993, 'security' => 'ssl'];
                break;
            }
        }
        if ($imap === null) {
            return null;
        }
        // Postausgang: zuerst derselbe Server wie der Posteingang
        $hosts = array_values(array_unique(array_merge([$imap['host']], $cands('smtp'))));
        foreach ($hosts as $host) {
            foreach ([[465, 'ssl'], [587, 'starttls']] as [$port, $sec]) {
                if ($this->late()) {
                    return null;
                }
                if (($this->probe)('smtp', $host, $port, $sec)) {
                    return ['found' => true, 'imap' => $imap, 'smtp' => ['host' => $host, 'port' => $port, 'security' => $sec], 'username' => null];
                }
            }
        }
        return null;
    }

    private function late(): bool
    {
        return microtime(true) > $this->deadline;
    }

    private static function httpGet(string $url): ?string
    {
        try {
            $r = SafeHttp::fetch($url, 131072, 5);
        } catch (\Throwable) {
            return null;
        }
        return $r['status'] === 200 ? $r['body'] : null;
    }

    /** Verbindung mit gültigem Zertifikat und passender Begrüßung des Servers? */
    public static function probeServer(string $proto, string $host, int $port, string $security): bool
    {
        $ips = @gethostbynamel($host) ?: [];
        if (!$ips || !SafeHttp::isPublicIp($ips[0])) {
            return false;
        }
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true]]);
        $scheme = $security === 'ssl' ? 'ssl' : 'tcp';
        $fp = @stream_socket_client("{$scheme}://{$ips[0]}:{$port}", $errno, $err, 4, STREAM_CLIENT_CONNECT, $ctx);
        if ($fp === false) {
            return false;
        }
        stream_set_timeout($fp, 4);
        try {
            $line = (string) fgets($fp, 1024);
            if ($proto === 'imap') {
                return str_starts_with($line, '* OK') || str_starts_with($line, '* PREAUTH');
            }
            if (!str_starts_with($line, '220')) {
                return false;
            }
            if ($security === 'ssl') {
                return true;
            }
            // STARTTLS: EHLO, Fähigkeit prüfen, dann verschlüsseln (mit Zertifikatsprüfung)
            while (str_starts_with($line, '220-')) {
                $line = (string) fgets($fp, 1024);
            }
            fwrite($fp, "EHLO multimailclient\r\n");
            $caps = '';
            do {
                $l = (string) fgets($fp, 1024);
                $caps .= $l;
            } while (preg_match('/^250-/', $l));
            if (!preg_match('/^250[ -]STARTTLS/mi', $caps)) {
                return false;
            }
            fwrite($fp, "STARTTLS\r\n");
            if (!str_starts_with((string) fgets($fp, 1024), '220')) {
                return false;
            }
            return (bool) @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        } finally {
            @fwrite($fp, $proto === 'imap' ? "a1 LOGOUT\r\n" : "QUIT\r\n");
            fclose($fp);
        }
    }
}
