<?php
declare(strict_types=1);

namespace App\Mail;

/** Klartext → einfaches HTML: Leerzeilen trennen Absätze, einfache Umbrüche werden <br>. */
final class TextToHtml
{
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
        return implode('', $out);
    }
}
