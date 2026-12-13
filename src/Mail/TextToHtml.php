<?php
declare(strict_types=1);

namespace App\Mail;

/**
 * Klartext → einfaches HTML im Stil des Editors (Quill): jede Zeile ein Absatz-Element,
 * Leerzeilen als leerer Absatz <p><br></p>. So sieht ein Text im Editor genauso aus,
 * wie ihn der Empfänger später sieht.
 */
final class TextToHtml
{
    private const EMPTY = '<p><br></p>';

    public static function convert(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", trim($text));
        if ($text === '') {
            return '';
        }
        $out = [];
        foreach (preg_split('/\n\s*\n/', $text) ?: [] as $para) {
            $lines = array_map(static fn ($l) => htmlspecialchars($l, ENT_QUOTES, 'UTF-8'), explode("\n", $para));
            $out[] = '<p>' . implode('<br>', $lines) . '</p>';
        }
        return implode(self::EMPTY, $out);
    }

    /**
     * Fügt zwischen zwei gefüllten Absätzen einen leeren Absatz ein (z. B. für HTML einer KI,
     * die Absätze nur als <p>…</p><p>…</p> liefert – im Editor sähe das sonst gedrängt aus).
     */
    public static function spaceParagraphs(string $html): string
    {
        $parts = preg_split('#(?<=</p>)\s*(?=<p[\s>])#i', trim($html)) ?: [];
        $out = [];
        $prevFilled = false;
        foreach ($parts as $part) {
            $isP = (bool) preg_match('#^<p[\s>].*</p>$#is', $part);
            $isEmpty = $isP && (bool) preg_match('#^<p[^>]*>\s*(<br\s*/?>)?\s*</p>$#i', $part);
            $filled = $isP && !$isEmpty;
            if ($filled && $prevFilled) {
                $out[] = self::EMPTY;
            }
            $out[] = $part;
            $prevFilled = $filled;
        }
        return implode('', $out);
    }
}
