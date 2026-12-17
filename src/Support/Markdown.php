<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Kleiner, sicherer Markdown-Renderer (Überschriften, Listen, Absätze, Zitate,
 * Code, Fett/Kursiv, Links). Rohes HTML wird immer escaped; Links sind nur mit
 * http(s) oder mailto erlaubt – unsichere Links werden zu reinem Text.
 */
final class Markdown
{
    public static function toHtml(string $md): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $md) ?: [];
        $html = [];
        $para = [];
        $list = null; // 'ul' | 'ol'
        $inCode = false;
        $code = [];
        $quote = [];

        $flushPara = static function () use (&$para, &$html): void {
            if ($para) {
                $html[] = '<p>' . self::inline(implode(' ', $para)) . '</p>';
                $para = [];
            }
        };
        $closeList = static function () use (&$list, &$html): void {
            if ($list !== null) {
                $html[] = "</{$list}>";
                $list = null;
            }
        };
        $flushQuote = static function () use (&$quote, &$html): void {
            if ($quote) {
                $html[] = '<blockquote>' . self::toHtml(implode("\n", $quote)) . '</blockquote>';
                $quote = [];
            }
        };

        foreach ($lines as $line) {
            if ($inCode) {
                if (preg_match('/^\s*```/', $line)) {
                    $html[] = '<pre><code>' . self::esc(implode("\n", $code)) . '</code></pre>';
                    $code = [];
                    $inCode = false;
                } else {
                    $code[] = $line;
                }
                continue;
            }
            if (preg_match('/^\s*```/', $line)) {
                $flushPara();
                $closeList();
                $flushQuote();
                $inCode = true;
                continue;
            }
            if (preg_match('/^\s*>\s?(.*)$/', $line, $m)) {
                $flushPara();
                $closeList();
                $quote[] = $m[1];
                continue;
            }
            $flushQuote();
            if (trim($line) === '') {
                $flushPara();
                $closeList();
                continue;
            }
            if (preg_match('/^(#{1,6})\s+(.+?)\s*#*\s*$/', $line, $m)) {
                $flushPara();
                $closeList();
                $lvl = min(6, strlen($m[1]) + 1); // # → h2, damit die Seitenüberschrift h1 bleibt
                $html[] = "<h{$lvl}>" . self::inline($m[2]) . "</h{$lvl}>";
                continue;
            }
            if (preg_match('/^\s*[-*+]\s+(.*)$/', $line, $m)) {
                $flushPara();
                if ($list !== 'ul') {
                    $closeList();
                    $html[] = '<ul>';
                    $list = 'ul';
                }
                $html[] = '<li>' . self::inline($m[1]) . '</li>';
                continue;
            }
            if (preg_match('/^\s*\d+[.)]\s+(.*)$/', $line, $m)) {
                $flushPara();
                if ($list !== 'ol') {
                    $closeList();
                    $html[] = '<ol>';
                    $list = 'ol';
                }
                $html[] = '<li>' . self::inline($m[1]) . '</li>';
                continue;
            }
            if ($list !== null && preg_match('/^\s{2,}(\S.*)$/', $line, $m)) {
                // Fortsetzung eines Listenpunkts
                $last = array_pop($html);
                $html[] = substr($last, 0, -5) . ' ' . self::inline($m[1]) . '</li>';
                continue;
            }
            $closeList();
            $para[] = trim($line);
        }
        if ($inCode) {
            $html[] = '<pre><code>' . self::esc(implode("\n", $code)) . '</code></pre>';
        }
        $flushPara();
        $closeList();
        $flushQuote();
        return implode("\n", $html);
    }

    public static function inline(string $text): string
    {
        $codes = [];
        $text = preg_replace_callback('/`([^`]+)`/', static function ($m) use (&$codes) {
            $codes[] = '<code>' . self::esc($m[1]) . '</code>';
            return "\x00" . (count($codes) - 1) . "\x00";
        }, $text) ?? $text;

        $links = [];
        $text = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', static function ($m) use (&$links) {
            $url = trim($m[2]);
            $label = self::emphasis(self::esc($m[1]));
            if (preg_match('#^(https?://|mailto:)#i', $url)) {
                $links[] = '<a href="' . self::esc($url) . '" target="_blank" rel="noopener noreferrer">' . $label . '</a>';
            } else {
                $links[] = $label; // unsicherer Link → nur Text
            }
            return "\x01" . (count($links) - 1) . "\x01";
        }, $text) ?? $text;

        $text = self::emphasis(self::esc($text));
        $text = preg_replace_callback('/\x01(\d+)\x01/', static fn ($m) => $links[(int) $m[1]], $text) ?? $text;
        // Muster in einfachen Anführungszeichen: PCRE liest \x00 selbst – PHP 8.1 verbietet ein echtes Nullbyte im Muster
        return preg_replace_callback('/\x00(\d+)\x00/', static fn ($m) => $codes[(int) $m[1]], $text) ?? $text;
    }

    private static function emphasis(string $escaped): string
    {
        $s = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $escaped) ?? $escaped;
        $s = preg_replace('/__(.+?)__/s', '<strong>$1</strong>', $s) ?? $s;
        $s = preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/s', '<em>$1</em>', $s) ?? $s;
        return preg_replace('/(?<![\w])_(?!\s)(.+?)(?<!\s)_(?![\w])/s', '<em>$1</em>', $s) ?? $s;
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
