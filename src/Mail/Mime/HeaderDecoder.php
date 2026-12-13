<?php
declare(strict_types=1);

namespace App\Mail\Mime;

/** Kopfzeilen: Entfalten, RFC 2047 (encoded words), RFC 2231 (Parameter), Datumsangaben. */
final class HeaderDecoder
{
    /**
     * Zerlegt einen Kopfzeilenblock.
     * @return array<string, string[]> kleingeschriebener Name => Rohwerte (in Reihenfolge)
     */
    public static function parseBlock(string $block): array
    {
        $block = str_replace("\r\n", "\n", $block);
        $headers = [];
        $current = null;
        foreach (explode("\n", $block) as $line) {
            if ($line === '') {
                continue;
            }
            if (($line[0] === ' ' || $line[0] === "\t") && $current !== null) {
                $headers[$current[0]][$current[1]] .= ' ' . ltrim($line);
                continue;
            }
            $pos = strpos($line, ':');
            if ($pos === false || $pos === 0) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $pos)));
            $headers[$name][] = trim(substr($line, $pos + 1));
            $current = [$name, count($headers[$name]) - 1];
        }
        return $headers;
    }

    /** RFC 2047 dekodieren, Ergebnis UTF-8. Rohe 8-Bit-Kopfzeilen werden ebenfalls repariert. */
    public static function decode(string $value): string
    {
        if ($value === '') {
            return '';
        }
        if (!str_contains($value, '=?')) {
            return Charset::toUtf8($value, 'utf-8');
        }
        $pattern = '/=\?([^?\s]+)\?([QqBb])\?([^?]*)\?=/';
        $out = '';
        $pos = 0;
        $pending = null; // [charset, bytes]
        $len = strlen($value);
        while ($pos < $len && preg_match($pattern, $value, $m, PREG_OFFSET_CAPTURE, $pos)) {
            $start = $m[0][1];
            $between = substr($value, $pos, $start - $pos);
            $charset = strtolower(explode('*', $m[1][0])[0]);
            $enc = strtoupper($m[2][0]);
            $data = $m[3][0];
            $bytes = $enc === 'B'
                ? (string) base64_decode(str_replace(' ', '', $data), false)
                : quoted_printable_decode(str_replace('_', ' ', $data));

            $onlyWs = $pending !== null && trim($between) === '';
            if (!$onlyWs) {
                if ($pending !== null) {
                    $out .= Charset::toUtf8($pending[1], $pending[0]);
                    $pending = null;
                }
                $out .= Charset::toUtf8($between, 'utf-8');
            }
            if ($pending !== null && $pending[0] === $charset) {
                $pending[1] .= $bytes; // zusammengehörige Wörter (geteilte Multibyte-Zeichen)
            } else {
                if ($pending !== null) {
                    $out .= Charset::toUtf8($pending[1], $pending[0]);
                }
                $pending = [$charset, $bytes];
            }
            $pos = $start + strlen($m[0][0]);
        }
        if ($pending !== null) {
            $out .= Charset::toUtf8($pending[1], $pending[0]);
        }
        $out .= Charset::toUtf8(substr($value, $pos), 'utf-8');
        return self::clean($out);
    }

    /** Steuerzeichen entfernen (außer Tab). */
    public static function clean(string $s): string
    {
        return preg_replace('/[\x00-\x08\x0A-\x1F\x7F]/u', ' ', $s) ?? $s;
    }

    /**
     * Wert mit Parametern zerlegen, z. B. Content-Type / Content-Disposition.
     * @return array{0: string, 1: array<string,string>}
     */
    public static function parseParams(string $value): array
    {
        $parts = self::splitParams($value);
        $main = strtolower(trim((string) array_shift($parts)));
        $raw = [];
        foreach ($parts as $p) {
            $eq = strpos($p, '=');
            if ($eq === false) {
                continue;
            }
            $k = strtolower(trim(substr($p, 0, $eq)));
            $v = trim(substr($p, $eq + 1));
            if (strlen($v) >= 2 && $v[0] === '"' && str_ends_with($v, '"')) {
                $v = stripcslashes(substr($v, 1, -1));
            }
            $raw[$k] = $v;
        }

        // RFC 2231: name*=charset'lang'value bzw. name*0*=…; name*1*=…
        $params = [];
        $cont = [];
        foreach ($raw as $k => $v) {
            if (preg_match('/^([^*]+)\*(\d+)(\*?)$/', $k, $m)) {
                $cont[$m[1]][(int) $m[2]] = [$v, $m[3] === '*'];
            } elseif (str_ends_with($k, '*')) {
                $params[substr($k, 0, -1)] = self::decode2231($v, true);
            } elseif (!isset($params[$k])) {
                $params[$k] = self::decode($v);
            }
        }
        foreach ($cont as $name => $pieces) {
            ksort($pieces);
            $charset = null;
            $bytes = '';
            foreach ($pieces as $i => [$v, $encoded]) {
                if ($encoded) {
                    if ($i === 0 && preg_match("/^([^']*)'[^']*'(.*)$/s", $v, $m)) {
                        $charset = $m[1] ?: null;
                        $v = $m[2];
                    }
                    $bytes .= rawurldecode($v);
                } else {
                    $bytes .= $v;
                }
            }
            $params[$name] = Charset::toUtf8($bytes, $charset ?? 'utf-8');
        }
        return [$main, $params];
    }

    private static function decode2231(string $v, bool $withCharset): string
    {
        $charset = 'utf-8';
        if ($withCharset && preg_match("/^([^']*)'[^']*'(.*)$/s", $v, $m)) {
            $charset = $m[1] !== '' ? $m[1] : 'utf-8';
            $v = $m[2];
        }
        return Charset::toUtf8(rawurldecode($v), $charset);
    }

    /** Trennt an ";" außerhalb von Anführungszeichen. */
    private static function splitParams(string $value): array
    {
        $out = [];
        $buf = '';
        $inQuote = false;
        $len = strlen($value);
        for ($i = 0; $i < $len; $i++) {
            $c = $value[$i];
            if ($c === '\\' && $inQuote && $i + 1 < $len) {
                $buf .= $c . $value[++$i];
                continue;
            }
            if ($c === '"') {
                $inQuote = !$inQuote;
            }
            if ($c === ';' && !$inQuote) {
                $out[] = $buf;
                $buf = '';
                continue;
            }
            $buf .= $c;
        }
        $out[] = $buf;
        return $out;
    }

    /** Datum aus Kopfzeile → "Y-m-d H:i:s" (UTC) oder null. */
    public static function parseDate(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $v = preg_replace('/\([^)]*\)/', '', $value) ?? $value; // Kommentare wie (CET)
        $v = trim(preg_replace('/\s+/', ' ', $v) ?? $v);
        $v = preg_replace('/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun)[a-z]*\b,?\s*/i', '', $v) ?? $v; // Wochentag
        // Zweistellige Jahre (RFC 822): 00–49 → 20xx, 50–99 → 19xx
        $v = preg_replace_callback('/^(\d{1,2}[ -][A-Za-z]{3}[ -])(\d{2})(?=\s)/', static fn ($m) => $m[1] . ((int) $m[2] < 50 ? '20' : '19') . $m[2], $v) ?? $v;
        $formats = ['d M Y H:i:s O', 'd M Y H:i O', 'd-M-Y H:i:s O', 'd M Y H:i:s T', 'd M Y H:i:s'];
        foreach ($formats as $f) {
            $dt = \DateTimeImmutable::createFromFormat($f, $v, new \DateTimeZone('UTC'));
            if ($dt !== false) {
                return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
        }
        // Fallback nur für Werte, die wie ein Datum aussehen (Jahreszahl), sonst rät strtotime()
        if (!preg_match('/\b(19|20)\d\d\b/', $v)) {
            return null;
        }
        $ts = strtotime($v);
        if ($ts === false || $ts < 0 || $ts > time() + 366 * 86400) {
            return null;
        }
        return gmdate('Y-m-d H:i:s', $ts);
    }
}
