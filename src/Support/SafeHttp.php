<?php
declare(strict_types=1);

namespace App\Support;

/**
 * HTTP-Aufrufe an Adressen aus E-Mails (z. B. Abmelde-Links) – mit SSRF-Schutz:
 * nur https, keine privaten/reservierten Ziel-IPs, DNS-Ergebnis wird festgenagelt,
 * Weiterleitungen werden einzeln erneut geprüft.
 */
final class SafeHttp
{
    /** @return array{status: int, body: string} */
    public static function request(string $method, string $url, ?string $body = null, array $headers = [], int $maxRedirects = 3): array
    {
        $r = self::send($method, $url, $body, $headers, $maxRedirects, 2 * 1024 * 1024, 8, 15);
        return ['status' => $r['status'], 'body' => mb_substr($r['body'], 0, 2000)];
    }

    /**
     * GET mit ungekürztem (binärem) Inhalt, für kleine Dateien wie Favicons.
     * @return array{status: int, body: string, type: string, url: string}
     */
    public static function fetch(string $url, int $maxBytes = 262144, int $timeout = 6, array $headers = []): array
    {
        return self::send('GET', $url, null, $headers, 3, $maxBytes, min(4, $timeout), $timeout);
    }

    /** @return array{status: int, body: string, type: string, url: string} */
    private static function send(string $method, string $url, ?string $body, array $headers, int $maxRedirects, int $maxBytes, int $connectTimeout, int $timeout): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('Die PHP-Erweiterung „curl“ fehlt.');
        }
        for ($i = 0; $i <= $maxRedirects; $i++) {
            [$host, $port, $ip] = self::validate($url);
            $ch = curl_init($url);
            $buf = '';
            $opts = [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => $connectTimeout,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; MultiMailClient)',
                CURLOPT_RESOLVE => [$host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
                CURLOPT_HTTPHEADER => $headers,
                // Größe beim Empfang begrenzen (Content-Length kann fehlen oder lügen)
                CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$buf, $maxBytes): int {
                    if (strlen($buf) + strlen($chunk) > $maxBytes) {
                        return 0;
                    }
                    $buf .= $chunk;
                    return strlen($chunk);
                },
            ];
            if (defined('CURLOPT_PROTOCOLS_STR')) {
                $opts[CURLOPT_PROTOCOLS_STR] = 'https';
            } else {
                $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            }
            if ($body !== null) {
                $opts[CURLOPT_POSTFIELDS] = $body;
            }
            curl_setopt_array($ch, $opts);
            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $location = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
            $errno = curl_errno($ch);
            $err = curl_error($ch);
            curl_close($ch);
            if ($ok === false) {
                throw new \RuntimeException($errno === CURLE_WRITE_ERROR ? 'Antwort zu groß.' : 'Gegenstelle nicht erreichbar: ' . $err);
            }
            if ($status >= 300 && $status < 400 && $location !== '') {
                $url = $location;
                if ($status === 303) {
                    $method = 'GET';
                    $body = null;
                }
                continue;
            }
            return ['status' => $status, 'body' => $buf, 'type' => $type, 'url' => $url];
        }
        throw new \RuntimeException('Zu viele Weiterleitungen.');
    }

    /** @return array{0: string, 1: int, 2: string} host, port, geprüfte IP */
    public static function validate(string $url): array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            throw new \RuntimeException('Nur https-Adressen sind erlaubt.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new \RuntimeException('Adressen mit Zugangsdaten sind nicht erlaubt.');
        }
        $host = strtolower(trim($parts['host'], '[]'));
        $port = (int) ($parts['port'] ?? 443);
        if (!in_array($port, [443, 8443], true)) {
            throw new \RuntimeException('Ungewöhnlicher Port – Aufruf abgelehnt.');
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : self::resolve($host);
        if (!$ips) {
            throw new \RuntimeException('Hostname nicht auflösbar: ' . $host);
        }
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                throw new \RuntimeException('Ziel liegt in einem internen Netz – Aufruf abgelehnt.');
            }
        }
        return [$host, $port, $ips[0]];
    }

    public static function isPublicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        // Zusätzliche Bereiche: CGNAT, Link-Local, IPv6 ULA/Link-Local, IPv4-mapped
        $deny = ['100.64.0.0/10', '169.254.0.0/16', '0.0.0.0/8', '192.0.0.0/24', '198.18.0.0/15', 'fc00::/7', 'fe80::/10', '::ffff:0:0/96', '64:ff9b::/96'];
        foreach ($deny as $cidr) {
            if (self::inCidr($ip, $cidr)) {
                return false;
            }
        }
        return true;
    }

    private static function inCidr(string $ip, string $cidr): bool
    {
        [$net, $bits] = explode('/', $cidr);
        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton($net);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }
        $rem = $bits % 8;
        if ($rem === 0) {
            return true;
        }
        $mask = chr((0xff << (8 - $rem)) & 0xff);
        return (($ipBin[$bytes] & $mask) === ($netBin[$bytes] & $mask));
    }

    private static function resolve(string $host): array
    {
        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        foreach ($records as $r) {
            if (!empty($r['ip'])) {
                $ips[] = $r['ip'];
            } elseif (!empty($r['ipv6'])) {
                $ips[] = $r['ipv6'];
            }
        }
        if (!$ips) {
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) {
                $ips = $v4;
            }
        }
        return array_values(array_unique($ips));
    }
}
