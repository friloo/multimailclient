<?php
declare(strict_types=1);

namespace App\Mail\Mime;

/** Wandelt Text beliebiger Zeichensätze robust nach UTF-8. */
final class Charset
{
    private const ALIASES = [
        'utf8' => 'UTF-8',
        'unicode-1-1-utf-7' => 'UTF-7',
        'latin1' => 'Windows-1252',
        'latin-1' => 'Windows-1252',
        'iso-8859-1' => 'Windows-1252', // in der Praxis fast immer cp1252
        'iso8859-1' => 'Windows-1252',
        'us-ascii' => 'Windows-1252',
        'ascii' => 'Windows-1252',
        'ansi_x3.4-1968' => 'Windows-1252',
        'cp1252' => 'Windows-1252',
        'x-unknown' => 'Windows-1252',
        'unknown-8bit' => 'Windows-1252',
        'ks_c_5601-1987' => 'CP949',
        'gb2312' => 'GB18030',
        'gbk' => 'GB18030',
        'x-gbk' => 'GB18030',
        'big5-hkscs' => 'BIG-5',
        'big5' => 'BIG-5',
        'shift_jis' => 'SJIS',
        'x-sjis' => 'SJIS',
        'windows-874' => 'CP874',
        'macintosh' => 'MacRoman',
    ];

    public static function toUtf8(string $text, ?string $charset): string
    {
        if ($text === '') {
            return '';
        }
        $cs = strtolower(trim((string) $charset, " \t\"'"));
        if ($cs === '' || $cs === 'utf-8' || $cs === 'utf8' || $cs === 'us-ascii' || $cs === 'ascii') {
            if (mb_check_encoding($text, 'UTF-8')) {
                return $text;
            }
            if ($cs === 'utf-8' || $cs === 'utf8') {
                return mb_scrub($text, 'UTF-8');
            }
            $cs = 'windows-1252';
        }
        $target = self::ALIASES[$cs] ?? $cs;
        try {
            $out = mb_convert_encoding($text, 'UTF-8', $target);
            if ($out !== false && $out !== '') {
                return mb_scrub($out, 'UTF-8');
            }
        } catch (\ValueError) {
            // unbekannt für mbstring → iconv versuchen
        }
        if (function_exists('iconv')) {
            $out = @iconv($target, 'UTF-8//IGNORE', $text);
            if ($out !== false && $out !== '') {
                return $out;
            }
        }
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }
}
