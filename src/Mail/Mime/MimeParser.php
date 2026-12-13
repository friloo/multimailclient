<?php
declare(strict_types=1);

namespace App\Mail\Mime;

/** Zerlegt eine Rohnachricht (RFC 5322 / MIME) in einen Baum aus MimeParts. */
final class MimeParser
{
    private const MAX_DEPTH = 20;

    public static function parse(string $raw): MimePart
    {
        return self::parsePart($raw, '', 0);
    }

    /** @return array{0: string, 1: string} Kopfblock, Rumpf */
    public static function splitHeaderBody(string $raw): array
    {
        $raw = ltrim($raw, "\r\n");
        $p1 = strpos($raw, "\r\n\r\n");
        $p2 = strpos($raw, "\n\n");
        if ($p1 === false && $p2 === false) {
            // Nur Kopfzeilen (oder kaputt)
            return [$raw, ''];
        }
        if ($p1 !== false && ($p2 === false || $p1 <= $p2)) {
            return [substr($raw, 0, $p1), substr($raw, $p1 + 4)];
        }
        return [substr($raw, 0, (int) $p2), substr($raw, (int) $p2 + 2)];
    }

    private static function parsePart(string $raw, string $partId, int $depth): MimePart
    {
        [$head, $body] = self::splitHeaderBody($raw);
        // Teile ohne eigene Kopfzeilen beginnen direkt mit einer Leerzeile
        if ($partId !== '' && (str_starts_with($raw, "\r\n") || str_starts_with($raw, "\n"))) {
            $head = '';
            $body = preg_replace('/^\r?\n/', '', $raw) ?? $raw;
        }
        $part = new MimePart($partId === '' ? '0' : $partId, HeaderDecoder::parseBlock($head), $body);

        if ($part->isMultipart() && $depth < self::MAX_DEPTH) {
            $boundary = $part->ctParams['boundary'] ?? '';
            if ($boundary !== '') {
                $i = 0;
                foreach (self::splitMultipart($body, $boundary) as $chunk) {
                    $i++;
                    $childId = $partId === '' ? (string) $i : $partId . '.' . $i;
                    $part->parts[] = self::parsePart($chunk, $childId, $depth + 1);
                }
                $part->rawBody = '';
            }
            if (!$part->parts) {
                // Multipart ohne erkennbare Teile → als Text behandeln
                $part->contentType = 'text/plain';
            }
        }
        return $part;
    }

    /** @return string[] */
    private static function splitMultipart(string $body, string $boundary): array
    {
        $re = '/^--' . preg_quote($boundary, '/') . '(--)?[ \t]*\r?$/m';
        if (!preg_match_all($re, $body, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return [];
        }
        $chunks = [];
        $count = count($matches);
        for ($i = 0; $i < $count; $i++) {
            $m = $matches[$i];
            if (!empty($m[1][0])) {
                break; // Schlussgrenze
            }
            $start = $m[0][1] + strlen($m[0][0]);
            // Zeilenumbruch nach der Grenze überspringen
            if (substr($body, $start, 2) === "\r\n") {
                $start += 2;
            } elseif (substr($body, $start, 1) === "\n") {
                $start += 1;
            }
            $end = isset($matches[$i + 1]) ? $matches[$i + 1][0][1] : strlen($body);
            $chunk = substr($body, $start, max(0, $end - $start));
            // Zeilenumbruch vor der nächsten Grenze gehört zur Grenze
            if (str_ends_with($chunk, "\r\n")) {
                $chunk = substr($chunk, 0, -2);
            } elseif (str_ends_with($chunk, "\n")) {
                $chunk = substr($chunk, 0, -1);
            }
            $chunks[] = $chunk;
        }
        return $chunks;
    }
}
