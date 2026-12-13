<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Paths;
use App\Support\SafeHttp;

/**
 * Absender-Logos: das Favicon der Absender-Domain, vom Server geholt und zwischengespeichert.
 * Der Browser lädt nie direkt von fremden Seiten – so erfährt kein Absender, wann eine Mail gelesen wird.
 * Freemail-Anbieter werden übersprungen (das Gmail-Logo sagt nichts über die Person).
 */
final class Favicons
{
    private const TTL_HIT = 30 * 86400;
    private const TTL_MISS = 7 * 86400;
    private const MAX_ICON = 200 * 1024;
    private const MAX_HTML = 300 * 1024;

    public const FREEMAIL = [
        'gmail.com', 'googlemail.com', 'gmx.de', 'gmx.net', 'gmx.at', 'gmx.ch', 'gmx.com', 'web.de', 't-online.de', 'magenta.de',
        'outlook.com', 'outlook.de', 'hotmail.com', 'hotmail.de', 'live.com', 'live.de', 'msn.com', 'yahoo.com', 'yahoo.de',
        'icloud.com', 'me.com', 'mac.com', 'aol.com', 'aol.de', 'posteo.de', 'posteo.net', 'mailbox.org', 'freenet.de', 'arcor.de',
        'online.de', 'mail.de', 'email.de', 'vodafone.de', 'kabelmail.de', 'proton.me', 'protonmail.com', 'protonmail.ch', 'pm.me',
        'tutanota.com', 'tutanota.de', 'tuta.io', 'tuta.com', 'zoho.com', 'yandex.com', 'mail.ru', 'gmx.li', 'bluewin.ch', 'a1.net',
    ];

    /** Normalisierte Domain oder null, wenn dafür kein Logo gesucht werden soll. */
    public static function domain(string $emailOrDomain): ?string
    {
        $d = strtolower(trim($emailOrDomain));
        if (str_contains($d, '@')) {
            $d = substr($d, strrpos($d, '@') + 1);
        }
        $d = rtrim($d, '.');
        if (!preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $d)) {
            return null;
        }
        if (in_array($d, self::FREEMAIL, true) || preg_match('/\.(local|localhost|internal|lan|home|test|example|invalid)$/', $d)) {
            return null;
        }
        return $d;
    }

    /** Domain plus übergeordnete Domain (news.firma.de → firma.de). @return list<string> */
    public static function candidates(string $domain): array
    {
        $labels = explode('.', $domain);
        $n = count($labels);
        $keep = 2;
        if ($n >= 3 && strlen($labels[$n - 1]) === 2 && in_array($labels[$n - 2], ['co', 'com', 'net', 'org', 'gov', 'ac', 'or', 'ne'], true)) {
            $keep = 3; // firma.co.uk
        }
        $out = [$domain];
        if ($n > $keep) {
            $base = implode('.', array_slice($labels, -$keep));
            if (!in_array($base, self::FREEMAIL, true)) {
                $out[] = $base;
            }
        }
        return $out;
    }

    /** @return array{mime: string, path: string}|null */
    public static function get(string $domain): ?array
    {
        $dir = Paths::storage('cache/favicons');
        $key = sha1($domain);
        foreach (glob($dir . '/' . $key . '.*') ?: [] as $f) {
            $ext = pathinfo($f, PATHINFO_EXTENSION);
            $age = time() - (int) @filemtime($f);
            if ($ext === 'none') {
                if ($age < self::TTL_MISS) {
                    return null;
                }
            } elseif ($age < self::TTL_HIT) {
                return ['mime' => self::mimeForExt($ext), 'path' => $f];
            }
            @unlink($f);
        }
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $deadline = microtime(true) + 12;
        foreach (self::candidates($domain) as $host) {
            $icon = self::fetchFor($host, $deadline);
            if ($icon !== null) {
                [$data, $mime] = $icon;
                $path = $dir . '/' . $key . '.' . self::extForMime($mime);
                @file_put_contents($path, $data, LOCK_EX);
                return ['mime' => $mime, 'path' => $path];
            }
        }
        @file_put_contents($dir . '/' . $key . '.none', '');
        return null;
    }

    /** @return array{0: string, 1: string}|null [Daten, MIME] */
    private static function fetchFor(string $host, float $deadline): ?array
    {
        $urls = [];
        try {
            $page = SafeHttp::fetch('https://' . $host . '/', self::MAX_HTML, 5, ['Accept: text/html']);
            if ($page['status'] === 200 && stripos($page['type'], 'html') !== false) {
                $urls = self::iconLinks($page['body'], $page['url']);
            }
        } catch (\Throwable) {
            // Seite nicht erreichbar – /favicon.ico trotzdem versuchen
        }
        $urls[] = 'https://' . $host . '/favicon.ico';
        foreach (array_unique($urls) as $u) {
            if (microtime(true) > $deadline) {
                return null;
            }
            try {
                $r = SafeHttp::fetch($u, self::MAX_ICON, 5, ['Accept: image/*']);
            } catch (\Throwable) {
                continue;
            }
            if ($r['status'] === 200 && ($mime = self::sniff($r['body'])) !== null) {
                return [$r['body'], $mime];
            }
        }
        return null;
    }

    /**
     * Icon-Verweise aus dem HTML, bestes zuerst (apple-touch-icon, dann große PNG-Icons). SVG wird nicht verwendet.
     * @return list<string>
     */
    public static function iconLinks(string $html, string $baseUrl): array
    {
        $found = [];
        if (!preg_match_all('/<link\b[^>]*>/i', $html, $m)) {
            return [];
        }
        foreach ($m[0] as $tag) {
            $attrs = [];
            preg_match_all('/([a-z-]+)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $am, PREG_SET_ORDER);
            foreach ($am as $a) {
                $attrs[strtolower($a[1])] = html_entity_decode($a[3] !== '' ? $a[3] : ($a[4] ?? '') . ($a[5] ?? ''), ENT_QUOTES | ENT_HTML5);
            }
            $rel = ' ' . strtolower($attrs['rel'] ?? '') . ' ';
            $href = trim($attrs['href'] ?? '');
            if ($href === '' || !preg_match('/\s(icon|apple-touch-icon|apple-touch-icon-precomposed)\s/', $rel)) {
                continue;
            }
            if (str_contains(strtolower($attrs['type'] ?? ''), 'svg') || preg_match('/\.svg(\?|#|$)/i', $href) || str_starts_with(strtolower($href), 'data:')) {
                continue;
            }
            $size = preg_match('/(\d+)x\d+/', $attrs['sizes'] ?? '', $sm) ? (int) $sm[1] : 0;
            $score = str_contains($rel, 'apple-touch-icon') ? 1000 + ($size ?: 180) : ($size ?: 16);
            if ($score > 1000 + 512 || ($score < 1000 && $size > 512)) {
                $score = 10; // riesige Bilder nur als Notlösung
            }
            $abs = self::absolute($href, $baseUrl);
            if ($abs !== null) {
                $found[$abs] = max($found[$abs] ?? 0, $score);
            }
        }
        arsort($found);
        return array_keys($found);
    }

    public static function absolute(string $href, string $base): ?string
    {
        $b = parse_url($base);
        if (!isset($b['host'])) {
            return null;
        }
        if (preg_match('#^https?://#i', $href)) {
            $url = preg_replace('#^http://#i', 'https://', $href);
        } elseif (str_starts_with($href, '//')) {
            $url = 'https:' . $href;
        } elseif (str_starts_with($href, '/')) {
            $url = 'https://' . $b['host'] . $href;
        } elseif (preg_match('#^[a-z][a-z0-9+.-]*:#i', $href)) {
            return null; // javascript:, mailto: …
        } else {
            $dir = preg_replace('#/[^/]*$#', '/', $b['path'] ?? '/') ?: '/';
            $url = 'https://' . $b['host'] . $dir . $href;
        }
        return mb_substr((string) $url, 0, 1000);
    }

    /** Bildformat anhand der ersten Bytes – nur echte Rasterbilder. */
    public static function sniff(string $data): ?string
    {
        if (strlen($data) < 16) {
            return null;
        }
        return match (true) {
            str_starts_with($data, "\x89PNG\r\n\x1a\n") => 'image/png',
            str_starts_with($data, "\x00\x00\x01\x00") => 'image/x-icon',
            str_starts_with($data, 'GIF87a'), str_starts_with($data, 'GIF89a') => 'image/gif',
            str_starts_with($data, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($data, 'RIFF') && substr($data, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };
    }

    private static function extForMime(string $mime): string
    {
        return ['image/png' => 'png', 'image/x-icon' => 'ico', 'image/gif' => 'gif', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$mime] ?? 'bin';
    }

    private static function mimeForExt(string $ext): string
    {
        return ['png' => 'image/png', 'ico' => 'image/x-icon', 'gif' => 'image/gif', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'][$ext] ?? 'application/octet-stream';
    }
}
