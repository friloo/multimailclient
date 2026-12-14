<?php
declare(strict_types=1);

namespace App\Mail\Imap;

use App\Mail\Mime\HeaderDecoder;

/**
 * IMAP-BODYSTRUCTURE auswerten: Blätter mit Teilnummer, Typ, Dateiname und Größe –
 * damit Anhänge-Übersicht und Kalendererkennung ohne Herunterladen der Nachricht auskommen.
 */
final class BodyStructure
{
    /**
     * @return list<array{part: string, type: string, filename: string, size: int, disposition: string, cid: bool}>
     */
    public static function leaves(mixed $bs, string $prefix = ''): array
    {
        if (!is_array($bs) || !$bs) {
            return [];
        }
        // Multipart: Kinder sind Listen, danach folgt der Untertyp als Zeichenkette
        if (is_array($bs[0])) {
            $out = [];
            $n = 0;
            foreach ($bs as $child) {
                if (!is_array($child)) {
                    break;
                }
                $n++;
                $out = array_merge($out, self::leaves($child, $prefix === '' ? (string) $n : $prefix . '.' . $n));
            }
            return $out;
        }
        $type = strtolower((string) ($bs[0] ?? '')) . '/' . strtolower((string) ($bs[1] ?? ''));
        $part = $prefix === '' ? '1' : $prefix;
        if ($type === 'message/rfc822') {
            // Weitergeleitete Nachricht als Ganzes wie ein Anhang behandeln
            $dispIdx = 11;
        } else {
            $dispIdx = str_starts_with($type, 'text/') ? 9 : 8;
        }
        $params = self::pairs($bs[2] ?? null);
        $disp = $bs[$dispIdx] ?? null;
        $disposition = '';
        $dparams = [];
        if (is_array($disp) && isset($disp[0]) && is_string($disp[0])) {
            $disposition = strtolower($disp[0]);
            $dparams = self::pairs($disp[1] ?? null);
        }
        $filename = self::filename($dparams) ?? self::filename($params) ?? '';
        return [[
            'part' => $part,
            'type' => $type,
            'filename' => $filename,
            'size' => (int) ($bs[6] ?? 0),
            'disposition' => $disposition,
            'cid' => is_string($bs[3] ?? null) && $bs[3] !== '',
        ]];
    }

    /** Echte Anhänge (keine Textkörper, keine eingebetteten Bilder, keine Signaturen). */
    public static function attachments(mixed $bs): array
    {
        $out = [];
        foreach (self::leaves($bs) as $l) {
            if (in_array($l['type'], ['application/pgp-signature', 'application/pkcs7-signature', 'application/x-pkcs7-signature', 'application/pgp-encrypted', 'application/ms-tnef'], true)) {
                continue;
            }
            $isBodyText = in_array($l['type'], ['text/plain', 'text/html', 'text/calendar'], true) && $l['disposition'] !== 'attachment' && $l['filename'] === '';
            if ($isBodyText || $l['type'] === 'multipart/alternative') {
                continue;
            }
            if ($l['disposition'] === 'inline' && $l['cid'] && str_starts_with($l['type'], 'image/')) {
                continue;
            }
            if ($l['disposition'] !== 'attachment' && $l['filename'] === '' && !str_starts_with($l['type'], 'application/') && $l['type'] !== 'message/rfc822') {
                continue;
            }
            if ($l['filename'] === '') {
                $l['filename'] = $l['type'] === 'message/rfc822' ? 'nachricht.eml' : 'anhang';
            }
            $out[] = $l;
        }
        return $out;
    }

    public static function hasCalendar(mixed $bs): bool
    {
        foreach (self::leaves($bs) as $l) {
            if ($l['type'] === 'text/calendar' || $l['type'] === 'application/ics' || str_ends_with(strtolower($l['filename']), '.ics')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Signiert oder verschlüsselt? Nur die äußerste Hülle zählt (eine weitergeleitete signierte Mail nicht).
     * @return int 0 = nein, 1 = signiert, 2 = verschlüsselt
     */
    public static function crypto(mixed $bs): int
    {
        if (!is_array($bs) || !$bs) {
            return 0;
        }
        if (!is_array($bs[0])) {
            $type = strtolower((string) ($bs[0] ?? '')) . '/' . strtolower((string) ($bs[1] ?? ''));
            if ($type === 'application/pkcs7-mime' || $type === 'application/x-pkcs7-mime') {
                return str_contains(strtolower(self::pairs($bs[2] ?? null)['smime-type'] ?? ''), 'signed') ? 1 : 2;
            }
            return 0;
        }
        $i = 0;
        while (isset($bs[$i]) && is_array($bs[$i])) {
            $i++;
        }
        $sub = strtolower((string) ($bs[$i] ?? ''));
        if ($sub === 'encrypted') {
            return 2;
        }
        if ($sub === 'signed') {
            return max(1, self::crypto($bs[0]));
        }
        return 0;
    }

    /** ["NAME", "wert", …] → ['name' => 'wert'] */
    private static function pairs(mixed $list): array
    {
        $out = [];
        if (!is_array($list)) {
            return $out;
        }
        for ($i = 0; $i + 1 < count($list); $i += 2) {
            if (is_string($list[$i])) {
                $out[strtolower($list[$i])] = is_string($list[$i + 1]) ? $list[$i + 1] : '';
            }
        }
        return $out;
    }

    private static function filename(array $p): ?string
    {
        foreach (['filename*', 'name*'] as $k) {
            if (isset($p[$k]) && preg_match("/^([^']*)'[^']*'(.*)$/s", $p[$k], $m)) {
                $v = rawurldecode($m[2]);
                $cs = strtoupper($m[1] ?: 'UTF-8');
                if ($cs !== 'UTF-8') {
                    $v = (string) @mb_convert_encoding($v, 'UTF-8', $cs);
                }
                return self::clean($v);
            }
        }
        // Fortsetzungen nach RFC 2231: filename*0*, filename*1 …
        foreach (['filename', 'name'] as $base) {
            $chunks = [];
            foreach ($p as $k => $v) {
                if (preg_match('/^' . $base . '\*(\d+)(\*)?$/', $k, $m)) {
                    $chunks[(int) $m[1]] = [$v, isset($m[2])];
                }
            }
            if ($chunks) {
                ksort($chunks);
                $v = '';
                $cs = 'UTF-8';
                foreach ($chunks as $i => [$c, $enc]) {
                    if ($enc && $i === 0 && preg_match("/^([^']*)'[^']*'(.*)$/s", $c, $m)) {
                        $cs = strtoupper($m[1] ?: 'UTF-8');
                        $c = $m[2];
                    }
                    $v .= $enc ? rawurldecode($c) : $c;
                }
                if ($cs !== 'UTF-8') {
                    $v = (string) @mb_convert_encoding($v, 'UTF-8', $cs);
                }
                return self::clean($v);
            }
        }
        foreach (['filename', 'name'] as $k) {
            if (isset($p[$k]) && $p[$k] !== '') {
                return self::clean(HeaderDecoder::decode($p[$k]));
            }
        }
        return null;
    }

    private static function clean(string $v): string
    {
        $v = mb_scrub(trim(str_replace(["\r", "\n", "\0", '/', '\\'], ['', '', '', '_', '_'], $v)), 'UTF-8');
        return mb_substr($v, 0, 255);
    }
}
